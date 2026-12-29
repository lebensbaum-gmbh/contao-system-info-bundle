<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Throwable;

/** The list of executable packages is local policy, never input from the operator or the API. */
final class ComposerPluginGrant
{
    private const VERIFIED = [
        // Version, upstream commit, SHA-256 of sorted relative file => SHA-256 map (composer.json and src/**/*.php).
        'contao-components/installer' => ['1.4.1', 'eb0c34f0f61a3338dd985a55bd865483e78c3bb7', 'b2d51b975162c7c8358007f9c170face46b8811acb51ac316dcedb08d1e4105b'],
        'contao/manager-plugin' => ['2.13.6', '747e947d64123d869b5b97c3be3581f10467ca08', 'a8edb1bebcf5c26b8d809b4546a8a3a42cc41897f053190cdf9e2471a01a7579'],
    ];
    public const PACKAGES = ['contao-components/installer', 'contao/manager-plugin'];

    /** @return array{changes:list<string>,candidate:string,classes:array} */
    public static function proposal(string $dir, array $lock, array $missing): array
    {
        $raw = self::read($dir.'/composer.json');
        $check = ComposerPluginPermissions::inspect(json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $lock);
        if (!$missing || $missing !== $check['missing'] || array_diff($missing, self::PACKAGES)
            || realpath($dir.'/vendor') !== $dir.'/vendor' || realpath($dir.'/var') !== $dir.'/var'
            || !is_writable($dir) || !is_writable($dir.'/composer.json') || !is_writable($dir.'/var')) {
            throw new RuntimeException('Projektstand oder Verzeichnis nicht geeignet.');
        }
        $installed = json_decode(self::read($dir.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
        $vendor = array_column($installed['packages'] ?? $installed, null, 'name');
        $packages = array_column($lock['packages'], null, 'name');
        $classes = $changes = [];
        foreach (self::VERIFIED as $name => [$version, $ref, $digest]) {
            if (!isset($packages[$name])) {
                continue;
            }
            $root = $dir.'/vendor/'.$name;
            if (realpath($root) !== $root || realpath($root.'/src') !== $root.'/src'
                || ($vendor[$name]['install-path'] ?? '') !== '../'.$name) {
                throw new RuntimeException('Abweichender Plugin-Pfad.');
            }
            $metadata = json_decode(self::read($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
            $files = ['composer.json' => hash_file('sha256', $root.'/composer.json')];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $entry) {
                if ($entry->isLink()) {
                    throw new RuntimeException('Verlinkte Plugin-Datei.');
                }
                if ($entry->isFile() && str_ends_with($entry->getFilename(), '.php')) {
                    $path = $entry->getPathname();
                    $files[substr($path, strlen($root) + 1)] = hash_file('sha256', $path);
                }
            }
            ksort($files);
            if (!hash_equals($digest, hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)))) {
                throw new RuntimeException('Plugin-Dateien nicht bestätigt.');
            }
            foreach ([$packages[$name], $vendor[$name]] as $package) {
                if (($package['type'] ?? '') !== 'composer-plugin' || ($package['version'] ?? '') !== $version
                    || ($package['source']['url'] ?? '') !== 'https://github.com/'.$name.'.git'
                    || ($package['source']['reference'] ?? '') !== $ref || ($package['dist']['reference'] ?? '') !== $ref
                    || ($package['extra']['class'] ?? null) !== $metadata['extra']['class']
                    || ($package['autoload'] ?? null) !== $metadata['autoload']) {
                    throw new RuntimeException('Plugin-Herkunft oder Version nicht bestätigt.');
                }
            }
            $classes[$name] = (array) $metadata['extra']['class'];
            if (in_array($name, $missing, true)) {
                $changes[] = $name.' '.$version;
            }
        }

        return ['changes' => $changes, 'classes' => $classes, 'candidate' => self::candidate($raw, $missing)];
    }

    /** Insert only new keys. Reject ambiguous JSON instead of silently rewriting unrelated content. */
    private static function candidate(string $raw, array $missing): string
    {
        $root = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (!is_object($root) || (property_exists($root, 'config') && !is_object($root->config))
            || ($root->config->{'vendor-dir'} ?? 'vendor') !== 'vendor'
            || (isset($root->config->{'allow-plugins'}) && !is_object($root->config->{'allow-plugins'}))) {
            throw new RuntimeException('Abweichende Projektkonfiguration.');
        }
        $insert = array_fill_keys($missing, true);
        $key = 'allow-plugins';
        if (!isset($root->config->{'allow-plugins'})) {
            $insert = ['allow-plugins' => $insert];
            $key = 'config';
        }
        if (!isset($root->config)) {
            $insert = ['config' => $insert];
            $key = null;
        }
        $pattern = null === $key ? '/^\s*\{/' : '/"'.$key.'"\s*:\s*\{/';
        if (1 !== preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException('Keine eindeutige Stelle für die Projektregel.');
        }
        [$token, $start] = $matches[0][0];
        $offset = $start + strlen($token);
        $suffix = substr($raw, $offset);
        $empty = str_starts_with(ltrim($suffix), '}');
        $line = str_contains($raw, "\r\n") ? "\r\n" : "\n";
        $indent = preg_match('/\n([ \t]+)"/', $raw, $match) ? $match[1] : '    ';
        $depth = null === $key ? 1 : ('config' === $key ? 2 : 3);
        $pad = str_repeat($indent, $depth);
        $entries = trim(substr(json_encode($insert, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1));
        $entries = preg_replace_callback('/\n( *)/', static fn ($m) => $line.$pad.str_repeat($indent, max(0, intdiv(strlen($m[1]), 4) - 1)), $entries);
        $candidate = substr($raw, 0, $offset).$line.$pad.$entries.($empty ? $line.str_repeat($indent, $depth - 1).ltrim($suffix) : ','.$suffix);
        if (null === $key) {
            $root = (object) ($insert + (array) $root);
        } elseif ('config' === $key) {
            $root->config = (object) ($insert + (array) $root->config);
        } else {
            $root->config->{'allow-plugins'} = (object) ($insert + (array) $root->config->{'allow-plugins'});
        }
        if (json_encode(json_decode($candidate, false, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR) !== json_encode($root, JSON_THROW_ON_ERROR)) {
            throw new RuntimeException('Mehrdeutige Änderung der Projektkonfiguration.');
        }

        return $candidate;
    }

    /** Called under the maintenance worker's exclusive reservation, after backup and fresh approval checks. */
    public static function apply(string $dir, array $prefix, array $plan, callable $unchanged): void
    {
        $manifest = $dir.'/composer.json';
        $original = self::read($manifest);
        $lock = self::read($dir.'/composer.lock');
        $installed = self::read($dir.'/vendor/composer/installed.json');
        $missing = $plan['plugins']['missing'];
        $proposal = self::proposal($dir, json_decode($lock, true, 512, JSON_THROW_ON_ERROR), $missing);
        if (!$unchanged() || $proposal['changes'] !== $plan['correction']['changes']) {
            throw new RuntimeException('Freigabeplan geändert.');
        }
        $mode = fileperms($manifest) & 0777;
        $temp = $dir.'/var/.maintend-plugin-'.bin2hex(random_bytes(12));
        if (!mkdir($temp, 0700)) {
            throw new RuntimeException('Testverzeichnis fehlt.');
        }
        try {
            self::write($temp.'/original', $original, $mode);
            self::write($temp.'/candidate', $proposal['candidate'], $mode);
            self::probe($dir, $temp, $prefix, $proposal, $lock);
            clearstatcache(true);
            if (!$unchanged() || $proposal !== self::proposal($dir, json_decode($lock, true, 512, JSON_THROW_ON_ERROR), $missing)
                || $mode !== (fileperms($manifest) & 0777) || self::read($temp.'/candidate') !== $proposal['candidate']
                || self::read($temp.'/original') !== $original || !rename($temp.'/candidate', $manifest)) {
                throw new RuntimeException('Projektstand geändert oder Übernahme fehlgeschlagen.');
            }
            try {
                clearstatcache(true);
                if (self::read($manifest) !== $proposal['candidate'] || $mode !== (fileperms($manifest) & 0777)
                    || self::read($dir.'/composer.lock') !== $lock || self::read($dir.'/vendor/composer/installed.json') !== $installed) {
                    throw new RuntimeException('Nachprüfung der Plugin-Freigabe fehlgeschlagen.');
                }
            } catch (Throwable $e) {
                if (!is_link($manifest) && @file_get_contents($manifest) === $proposal['candidate']) {
                    rename($temp.'/original', $manifest);
                }
                throw $e;
            }
        } finally {
            (new Filesystem())->remove($temp);
        }
    }

    private static function probe(string $dir, string $temp, array $prefix, array $proposal, string $lock): void
    {
        $home = $temp.'/home';
        $probe = $temp.'/probe';
        if (!mkdir($home, 0700) || !mkdir($probe, 0700)) {
            throw new RuntimeException('Kein isolierter Test möglich.');
        }
        // Never load additional plugins, even if they are allowed by the actual project.
        $root = json_decode($proposal['candidate'], false, 512, JSON_THROW_ON_ERROR);
        $root->config->{'allow-plugins'} = (object) (array_fill_keys(array_keys($proposal['classes']), true) + ['*' => false]);
        $test = json_encode($root, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::write($probe.'/composer.json', $test, 0600);
        self::write($probe.'/composer.lock', $lock, 0600);
        $process = new Process([...$prefix, 'install', '--dry-run', '--no-dev', '--no-scripts', '--no-interaction',
            '--no-progress', '--no-ansi', '--working-dir='.$dir, '-vvv'], $dir, [
                'COMPOSER' => $probe.'/composer.json', 'COMPOSER_VENDOR_DIR' => $dir.'/vendor', 'PWD' => $dir,
                'COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_HOME' => $home, 'COMPOSER_AUTH' => false, 'COMPOSER_MEMORY_LIMIT' => '-1',
            ]);
        $process->setTimeout(90);
        $exit = $process->run();
        $lines = array_map('trim', preg_split('/\R/', $process->getOutput()."\n".$process->getErrorOutput()));
        $required = ['Changed CWD to '.$dir, 'Reading '.$probe.'/composer.json', 'Reading '.$probe.'/composer.lock',
            'Reading '.$dir.'/vendor/composer/installed.json', 'Nothing to install, update or remove'];
        foreach ($proposal['classes'] as $name => $classes) {
            foreach ($classes as $class) {
                $required[] = 'Loading plugin '.$class.' (from '.$name.')';
            }
        }
        if (0 !== $exit || array_diff($required, $lines)
            || preg_match('/^(?:Package operations:|Lock file operations:|- (?:Installing|Updating|Upgrading|Downgrading|Removing) )|not up to date|blocked by|fatal error/im', implode("\n", $lines))
            || $test !== self::read($probe.'/composer.json') || $lock !== self::read($probe.'/composer.lock')) {
            throw new RuntimeException('Offline-Probe der Plugin-Freigabe nicht bestätigt.');
        }
    }

    private static function read(string $path): string
    {
        if (realpath($path) !== $path || !is_file($path) || false === ($raw = @file_get_contents($path)) || '' === $raw) {
            throw new RuntimeException('Projektdatei nicht verlässlich lesbar.');
        }

        return $raw;
    }

    private static function write(string $path, string $data, int $mode): void
    {
        $out = fopen($path, 'xb');
        if (!$out) {
            throw new RuntimeException('Private Testdatei nicht verfügbar.');
        }
        try {
            if (fwrite($out, $data) !== strlen($data) || !fflush($out) || !chmod($path, $mode)) {
                throw new RuntimeException('Testdatei nicht schreibbar.');
            }
        } finally {
            fclose($out);
        }
    }
}
