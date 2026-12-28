<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Only direct, exact requirements for synchronized Contao bundles can be widened. */
final class PatchConstraints
{
    /** @return array<string,string> */
    public static function pins(array $manifest, array $lock): array
    {
        $versions = array_column($lock['packages'] ?? [], 'version', 'name');
        $core = ltrim($versions['contao/core-bundle'] ?? '', 'vV');
        if (!preg_match('/^\d+\.\d+\.\d+$/D', $core)) {
            return [];
        }
        $pins = [];
        foreach (($manifest['require'] ?? []) as $package => $constraint) {
            if (preg_match('~^contao/(calendar|comments|core|faq|listing|manager|news|newsletter)-bundle$~D', (string) $package)
                && is_string($constraint) && preg_match('/^(?:={1,2}\s*)?v?(\d+\.\d+\.\d+)$/iD', $constraint, $m)
                && $m[1] === $core && ltrim($versions[$package] ?? '', 'vV') === $core) {
                $pins[$package] = $constraint;
            }
        }
        ksort($pins);
        return $pins;
    }

    public static function changes(array $pins): array
    {
        $list = [];
        foreach ($pins as $name => $from) {
            $list[] = $name.' · '.$from.' → '.self::branch($from);
        }
        return $list;
    }

    private static function branch(string $value): string
    {
        preg_match('/(\d+\.\d+)\.\d+$/D', $value, $parts);
        return $parts[1].'.*';
    }

    /** Reproduce the Composer lock content hash. Require both the old hash and Composer validation. */
    private static function contentHash(array $manifest): string
    {
        $keys = ['name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide',
            'minimum-stability', 'prefer-stable', 'repositories', 'extra'];
        $content = array_intersect_key($manifest, array_flip($keys));
        foreach (['platform', 'policy'] as $setting) {
            if (isset($manifest['config'][$setting])) {
                $content['config'][$setting] = $manifest['config'][$setting];
            }
        }
        ksort($content);
        return hash('md5', json_encode($content, JSON_THROW_ON_ERROR));
    }

    public static function candidate(string $json, string $lockText): array
    {
        $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode($lockText, true, 512, JSON_THROW_ON_ERROR);
        $pins = self::pins($manifest, $lock);
        if (!$pins || ($lock['content-hash'] ?? '') !== self::contentHash($manifest)) {
            throw new RuntimeException('Keine passenden festen Versionen oder Lockdatei nicht aktuell.');
        }
        foreach ($pins as $name => $before) {
            $to = self::branch($before);
            $manifest['require'][$name] = $to;
            $json = preg_replace('~("'.preg_quote($name, '~').'"\s*:\s*")'.preg_quote($before, '~').'"~',
                '${1}'.$to.'"', $json, -1, $count);
            if (1 !== $count) {
                throw new RuntimeException('Projektvorgabe nicht eindeutig zuordenbar.');
            }
        }
        $after = self::contentHash($manifest);
        $lockText = preg_replace('~("content-hash"\s*:\s*")'.$lock['content-hash'].'"~', '${1}'.$after.'"', $lockText, -1, $count);
        $lock['content-hash'] = $after;
        if (1 !== $count || json_decode($json, true, 512, JSON_THROW_ON_ERROR) !== $manifest
            || json_decode($lockText, true, 512, JSON_THROW_ON_ERROR) !== $lock) {
            throw new RuntimeException('Unerwartete Änderung an den Projektdateien.');
        }
        return [$json, $lockText];
    }

    public static function apply(string $dir, array $prefix, string $expectedJson, string $expectedLock): void
    {
        if (is_link($dir.'/composer.json') || is_link($dir.'/composer.lock')) {
            throw new RuntimeException('Verlinkte Projektdateien werden nicht geändert.');
        }
        [$json, $lock] = self::candidate($expectedJson, $expectedLock);
        $tmp = $dir.'/var/maintend-pins-'.bin2hex(random_bytes(12));
        if (!mkdir($tmp, 0700)) {
            throw new RuntimeException('Temporäres Verzeichnis nicht verfügbar.');
        }
        try {
            foreach (['composer.json' => $json, 'composer.lock' => $lock, 'original.json' => $expectedJson] as $file => $value) {
                $original = $dir.'/'.('composer.lock' === $file ? 'composer.lock' : 'composer.json');
                if (strlen($value) !== file_put_contents($tmp.'/'.$file, $value)
                    || !chmod($tmp.'/'.$file, fileperms($original) & 0777)) {
                    throw new RuntimeException('Prüfdatei konnte nicht geschrieben werden.');
                }
            }
            $command = new Process(array_merge($prefix, ['validate', '--no-plugins', '--no-scripts',
                '--no-check-publish', '--no-interaction', '--no-ansi', '--check-lock', $tmp.'/composer.json']),
                $tmp, ['COMPOSER' => $tmp.'/composer.json', 'COMPOSER_DISABLE_NETWORK' => '1']);
            $command->setTimeout(60);
            $command->run();
            if (!$command->isSuccessful() || $expectedJson !== file_get_contents($dir.'/composer.json')
                || $expectedLock !== file_get_contents($dir.'/composer.lock')
                || $json !== file_get_contents($tmp.'/composer.json') || $lock !== file_get_contents($tmp.'/composer.lock')) {
                throw new RuntimeException('Composer-Prüfung fehlgeschlagen oder Projektstand geändert.');
            }
            if (!rename($tmp.'/composer.json', $dir.'/composer.json')) {
                throw new RuntimeException('Projektvorgaben konnten nicht geschrieben werden.');
            }
            if (!@rename($tmp.'/composer.lock', $dir.'/composer.lock')) {
                if (!@rename($tmp.'/original.json', $dir.'/composer.json')) {
                    throw new RuntimeException('Rücknahme fehlgeschlagen. Sicherung prüfen.');
                }
                throw new RuntimeException('Lockdatei konnte nicht ersetzt werden. Vorgaben zurückgesetzt.');
            }
        } finally {
            foreach (['composer.json', 'composer.lock', 'original.json'] as $file) {
                @unlink($tmp.'/'.$file);
            }
            @rmdir($tmp);
        }
    }
}
