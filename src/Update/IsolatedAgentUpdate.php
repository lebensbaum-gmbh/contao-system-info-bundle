<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** Internal beta. Neither target nor Composer arguments come from an HTTP request. */
final class IsolatedAgentUpdate
{
    public const PACKAGE = 'lebensbaum/contao-system-info-bundle';
    public const TARGET = 'dev-feature/maintenance-repair-ui-20261215';
    private const LEGACY = 'dev-feature/project-wide-update-plan';
    private const INSTALLER = 'contao-components/installer';

    private static function read(string $path): string
    {
        $raw = is_link($path) ? false : @file_get_contents($path);
        if (!is_string($raw) || '' === $raw) {
            throw new RuntimeException('Projektdatei nicht lesbar: '.basename($path));
        }
        return $raw;
    }

    private static function packages(array $list): array
    {
        $result = [];
        foreach ($list as $item) {
            $name = $item['name'] ?? '';
            if (!is_string($name) || '' === $name || !is_string($item['version'] ?? null) || isset($result[$name])) {
                throw new RuntimeException('Ungültiger oder doppelter Paketeintrag.');
            }
            $result[$name] = $item;
        }
        ksort($result);
        return $result;
    }

    private static function identity(array $package): array
    {
        return [$package['version'], $package['source']['reference'] ?? null, $package['dist']['reference'] ?? null];
    }

    private static function verifyInstalled(string $dir, array $lock): void
    {
        $vendor = json_decode(self::read($dir.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
        $installed = self::packages($vendor['packages'] ?? $vendor);
        $expected = self::packages($lock['packages']);
        if (array_map(self::identity(...), $installed) !== array_map(self::identity(...), $expected)) {
            throw new RuntimeException('Installierte Pakete weichen vom Produktionsstand der Lockdatei ab.');
        }
    }

    public static function compare(array $before, array $after): array
    {
        $old = self::packages($before['packages']);
        $new = self::packages($after['packages']);
        $from = $old[self::PACKAGE] ?? [];
        $to = $new[self::PACKAGE] ?? [];
        unset($old[self::PACKAGE], $new[self::PACKAGE]);
        if ($old !== $new || self::packages($before['packages-dev'] ?? []) !== self::packages($after['packages-dev'] ?? [])) {
            throw new RuntimeException('Weitere Pakete würden geändert. Agentenwechsel abgebrochen.');
        }
        $ref = $to['source']['reference'] ?? '';
        $source = $to['source']['url'] ?? '';
        $dist = $to['dist']['url'] ?? '';
        // Report only fixed labels. Composer URLs may contain private credentials.
        $ssh = is_string($source) && preg_match('~^(?:git@github\.com:|ssh://git@github\.com/)lebensbaum-gmbh/contao-system-info-bundle(?:\.git)?$~iD', $source);
        $checks = [
            'installierter Zweig' => in_array($from['version'] ?? null, [self::LEGACY, self::TARGET], true),
            'Zielzweig' => ($to['version'] ?? null) === self::TARGET,
            'installierter Commit' => is_string($from['source']['reference'] ?? null)
                && preg_match('/^[a-f0-9]{40}$/D', $from['source']['reference']),
            'Ziel-Commit' => is_string($ref) && preg_match('/^[a-f0-9]{40}$/D', $ref),
            ($ssh ? 'Git-Quelle (SSH statt HTTPS)' : 'Git-Quelle (HTTPS-Repository)') => is_string($source)
                && preg_match('~^https://github\.com/lebensbaum-gmbh/contao-system-info-bundle(?:\.git)?$~iD', $source),
            'Quelltyp (git)' => ($to['source']['type'] ?? '') === 'git',
            'Archiv-Commit' => ($to['dist']['reference'] ?? '') === $ref,
            'Archivtyp (zip)' => ($to['dist']['type'] ?? '') === 'zip',
            'GitHub-Archivadresse' => is_string($ref) && is_string($dist)
                && 0 === strcasecmp($dist, 'https://api.github.com/repos/lebensbaum-gmbh/contao-system-info-bundle/zipball/'.$ref),
        ];
        $failed = array_keys(array_filter($checks, static fn (bool $valid): bool => !$valid));
        if ($failed) {
            throw new RuntimeException('Fehler bei der Agentenprüfung für '.implode(', ', $failed).'.');
        }
        return ['from' => $from['source']['reference'], 'to' => $ref, 'current' => self::identity($from) === self::identity($to)];
    }

    /** Shared with the preflight. Keep this helper here so the single-file CLI bootstrap also works on older agents. */
    public static function pluginDecision(string $name, mixed $rules): ?bool
    {
        if (is_bool($rules) || null === $rules) {
            return $rules;
        }
        if (!is_object($rules) && !is_array($rules)) {
            return false;
        }
        foreach ($rules as $pattern => $allowed) {
            $regex = str_replace('\*', '.*', preg_quote((string) $pattern, '~'));
            if (1 === preg_match('~^'.$regex.'$~iD', $name)) {
                return true === $allowed;
            }
        }

        return null;
    }

    private static function composer(array $prefix, string $cwd, array $args, ?string $manifest = null): string
    {
        $env = ['COMPOSER' => $manifest ?? 'composer.json', 'COMPOSER_VENDOR_DIR' => false, 'COMPOSER_MEMORY_LIMIT' => '-1'];
        if (null !== $manifest) {
            // Prevent global plugins from running during the narrowly scoped install.
            $env['COMPOSER_HOME'] = dirname($manifest).'/home';
            $env['COMPOSER_VENDOR_DIR'] = $cwd.'/vendor';
        }
        $process = new Process(array_merge($prefix, $args, [
            '--working-dir='.$cwd, '--no-interaction', '--no-progress', '--no-ansi', '--no-dev',
        ]), $cwd, $env);
        $process->setTimeout(600);
        $process->run();
        $messages = $process->getOutput().$process->getErrorOutput();
        if (preg_match('/Bad credentials|Could not authenticate against github\.com/i', $messages)) {
            throw new RuntimeException('GitHub-Anmeldung abgelehnt.');
        }
        if (!$process->isSuccessful()) {
            throw new RuntimeException('Composer konnte den Schritt '.$args[0].' nicht abschließen.');
        }
        return $messages;
    }

    public static function assertSingleOperation(string $output): void
    {
        if (!preg_match('/Package operations:\\s*0 installs?, 1 update, 0 removals?\\b/i', $output)
            || !preg_match('/^\\s*- (?:Upgrading|Downgrading) '.preg_quote(self::PACKAGE, '/').' \\(/mi', $output)) {
            $detail = 'Composer-Ausgabe nicht eindeutig.';
            if (preg_match('/Package operations:\\s*(\\d+) installs?, (\\d+) updates?, (\\d+) removals?/i', $output, $counts)) {
                $detail = sprintf('%d Installationen, %d Updates, %d Entfernungen.', $counts[1], $counts[2], $counts[3]);
            }
            throw new RuntimeException('Die Installation ist nicht auf den Agenten begrenzt. '.$detail);
        }
    }

    private static function snapshot(string $dir): string
    {
        $hashes = [];
        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.json'] as $name) {
            $hashes[] = hash('sha256', self::read($dir.'/'.$name));
        }
        return hash('sha256', implode('', $hashes));
    }

    private static function write(string $path, string $contents): void
    {
        if (strlen($contents) !== file_put_contents($path, $contents, LOCK_EX)) {
            throw new RuntimeException('Schreiben fehlgeschlagen.');
        }
    }

    /** Caller holds the maintend lock. Applying requires an already verified backup. */
    public static function run(string $dir, array $prefix, string $php, ?string $approval = null, bool $allowInstaller = false, bool $publicAgent = false): array
    {
        if (file_exists($dir.'/var/maintenance.html') || is_link($dir.'/var/maintenance.html')) {
            throw new RuntimeException('Wartungsseite bereits aktiv.');
        }
        $start = self::snapshot($dir);
        $json = self::read($dir.'/composer.json');
        $lock = self::read($dir.'/composer.lock');
        $old = json_decode($lock, true, 512, JSON_THROW_ON_ERROR);
        self::verifyInstalled($dir, $old);
        $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $name = self::PACKAGE;
        if (!in_array($root->require->{$name} ?? '', [self::LEGACY, self::TARGET], true)
            || 'vendor' !== ($root->config->{'vendor-dir'} ?? 'vendor')) {
            throw new RuntimeException('Nur direkte Beta-Agenten mit Standardverzeichnis werden unterstützt.');
        }
        $root->require->{$name} = self::TARGET;
        $candidate = json_encode($root, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
        $temp = $dir.'/var/.agent-'.bin2hex(random_bytes(12));
        $allowInstaller = self::pluginDecision(self::INSTALLER, $root->config->{'allow-plugins'} ?? null) ?? $allowInstaller;
        if (!mkdir($temp, 0700)) {
            throw new RuntimeException('Temporäres Verzeichnis nicht verfügbar.');
        }
        try {
            self::write($temp.'/composer.json', $candidate);
            self::write($temp.'/composer.lock', $lock);
            if (!$publicAgent && is_file($dir.'/auth.json')) {
                self::write($temp.'/auth.json', self::read($dir.'/auth.json'));
            }
            self::composer($prefix, $temp, ['update', self::PACKAGE, '--no-install', '--no-scripts', '--no-plugins']);
            $resolved = self::read($temp.'/composer.lock');
            $next = json_decode($resolved, true, 512, JSON_THROW_ON_ERROR);
            $plan = self::compare($old, $next);
            if ($start !== self::snapshot($dir) || $candidate !== self::read($temp.'/composer.json')) {
                throw new RuntimeException('Projekt während der Prüfung verändert.');
            }
            $options = ['install', '--no-scripts', '--prefer-dist'];
            if (!$allowInstaller) {
                $options[] = '--no-plugins';
            }
            // Keep the original root constraints and lock hash. Plugin permissions
            // are scoped to a disposable manifest, never the project or global config.
            $root->config ??= new \stdClass();
            $root->config->{'allow-plugins'} = (object) [self::INSTALLER => $allowInstaller, '*' => false];
            $manifest = $temp.'/install.json';
            $installJson = json_encode($root, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::write($manifest, $installJson);
            self::write($temp.'/install.lock', $resolved);
            $install = static function (string $option) use ($manifest, $installJson, $resolved, $prefix, $dir, $options): string {
                if (self::read($manifest) !== $installJson || self::read(dirname($manifest).'/install.lock') !== $resolved) {
                    throw new RuntimeException('Temporärer Paketplan verändert.');
                }
                return self::composer($prefix, $dir, [...$options, $option], $manifest);
            };
            if (!$plan['current']) {
                self::assertSingleOperation($install('--dry-run'));
            }
            $plan['hash'] = hash('sha256', $start.hash('sha256', $candidate).hash('sha256', $resolved).hash('sha256', $installJson).(int) $publicAgent);
            if (null === $approval) {
                return $plan;
            }
            if ($plan['current'] || !hash_equals($plan['hash'], $approval)) {
                throw new RuntimeException('Kein identischer freigegebener Agentenplan.');
            }
            // Resolve download/authentication errors before touching production files.
            $install('--download-only');
            self::assertSingleOperation($install('--dry-run'));
            if ($resolved !== self::read($temp.'/composer.lock') || $start !== self::snapshot($dir)) {
                throw new RuntimeException('Paketstand während des Downloads geändert.');
            }

            // Use the approved lock, never repeat "update" against the working project.
            $guard = new WebsiteMaintenanceGuard($dir);
            $assets = new PublicAssetPermissionGuard($dir);
            $guard->run(static function () use ($dir, $start, $candidate, $resolved, $next, $install, $php, $assets): void {
                if ($start !== self::snapshot($dir)) {
                    throw new RuntimeException('Projektstand nicht mehr aktuell.');
                }
                self::write($dir.'/composer.json', $candidate);
                self::write($dir.'/composer.lock', $resolved);
                $install('--optimize-autoloader');
                self::verifyInstalled($dir, $next);
                $clear = new Process([$php, $dir.'/vendor/bin/contao-console', 'cache:clear', '--env=prod', '--no-interaction'], $dir);
                $clear->setTimeout(300);
                $clear->run();
                if (!$clear->isSuccessful() || $candidate !== self::read($dir.'/composer.json')
                    || $resolved !== self::read($dir.'/composer.lock')) {
                    throw new RuntimeException('Cache oder Integritätsprüfung fehlgeschlagen.');
                }
                self::verifyInstalled($dir, $next);
                $assets->assertWebReadable();
            }, true);

            return $plan;
        } finally {
            foreach (['auth.json', 'composer.json', 'composer.lock', 'install.json', 'install.lock'] as $name) {
                if (is_file($temp.'/'.$name)) {
                    unlink($temp.'/'.$name);
                }
            }
            if (is_dir($temp.'/home') && !is_link($temp.'/home')) {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($temp.'/home', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $item) {
                    if ($item->isLink() || !$item->isDir()) {
                        unlink($item->getPathname());
                    } else {
                        rmdir($item->getPathname());
                    }
                }
                rmdir($temp.'/home');
            }
            @rmdir($temp);
        }
    }

    public static function backup(string $dir, string $id, string $system): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !preg_match('/^[a-f0-9]{32}$/D', $system)) {
            throw new RuntimeException('Ungültige Kennung.');
        }
        $path = $dir.'/var/domain-manager/backups/'.$id;
        $data = json_decode(self::read($path.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $backup = $data['backup'] ?? [];
        $time = strtotime($backup['completed_at'] ?? '') ?: 0;
        if (($data['system_id'] ?? null) !== $system || ($backup['id'] ?? null) !== $id
            || ($backup['status'] ?? null) !== 'completed' || $time < time() - 1800 || $time > time() + 60) {
            throw new RuntimeException('Aktuelle vollständige Sicherung erforderlich.');
        }
        foreach (['database' => 'database.sql.gz', 'project' => 'project.zip'] as $key => $file) {
            $archive = $path.'/'.$file;
            if (!is_file($archive) || is_link($archive) || filesize($archive) < 1
                || !hash_equals((string) ($backup[$key]['sha256'] ?? ''), (string) hash_file('sha256', $archive))) {
                throw new RuntimeException('Sicherungsarchiv fehlt oder ist beschädigt.');
            }
        }
    }
}

// One-time local bootstrap for older agents. Never expose a web installer.
if ('cli' === PHP_SAPI && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $dir = getcwd();
        require $dir.'/vendor/autoload.php';
        $allowInstaller = in_array('--contao-installer', $argv, true);
        $publicAgent = in_array('--skip-project-auth', $argv, true);
        $argv = array_values(array_diff($argv, ['--contao-installer', '--skip-project-auth']));
        $composer = $argv[1] ?? '';
        if (!is_file($composer) || !in_array(count($argv), [2, 5], true)) {
            throw new RuntimeException('Aufruf: php IsolatedAgentUpdate.php /pfad/composer.phar [--contao-installer] [--skip-project-auth] [Prüfsumme Sicherungs-ID System-ID]');
        }
        $prefix = [PHP_BINARY, realpath($composer)];
        if (str_ends_with($composer, 'contao-manager.phar.php')) {
            $prefix[] = 'composer';
        }
        (new MaintenanceJobStore($dir))->runWhenIdle(static function () use ($dir, $argv, $prefix, $allowInstaller, $publicAgent): void {
            if (isset($argv[2])) {
                IsolatedAgentUpdate::backup($dir, $argv[3], $argv[4]);
            }
            $result = IsolatedAgentUpdate::run($dir, $prefix, PHP_BINARY, $argv[2] ?? null, $allowInstaller, $publicAgent);
            echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        });
    } catch (Throwable $e) {
        fwrite(STDERR, 'Agentenwechsel abgebrochen. Paketstand und Wartungsseite prüfen. '.($e::class === RuntimeException::class ? $e->getMessage() : $e::class).PHP_EOL);
        exit(1);
    }
}
