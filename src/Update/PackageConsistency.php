<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

final class PackageConsistency
{
    /** @param array<string,mixed> $lock */
    public static function differences(string $project, array $lock): array
    {
        $raw = @file_get_contents($project.'/vendor/composer/installed.json');
        $installed = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($installed) || !is_array($lock['packages'] ?? null) || !$lock['packages']) {
            throw new UpdatePreparationException('Paketstand nicht lesbar. Bitte composer.lock und vendor/composer/installed.json prüfen.');
        }
        $actual = self::packagesByName($installed['packages'] ?? $installed);
        $expected = self::packagesByName($lock['packages']);
        $differences = [];
        foreach ($expected as $name => $package) {
            $current = $actual[$name] ?? null;
            if (($current['version'] ?? null) !== $package['version']) {
                $differences[$name] = sprintf('%s (%s → %s)', $name, $current['version'] ?? 'fehlt', $package['version']);
                continue;
            }

            // A branch can advance without changing its Composer version.
            $from = $current['reference'];
            $to = $package['reference'];
            if (null !== $from && null !== $to && strlen($from) === strlen($to) && $from !== $to) {
                $length = substr($from, 0, 10) === substr($to, 0, 10) ? strlen($from) : 10;
                $differences[$name] = sprintf('%s (%s, Commit %s → %s)', $name, $package['version'], substr($from, 0, $length), substr($to, 0, $length));
            }
        }
        // Development packages can legitimately be absent on production hosts.
        foreach (array_diff_key($actual, $expected, self::packagesByName($lock['packages-dev'] ?? [])) as $name => $package) {
            $differences[$name] = sprintf('%s (%s, fehlt im Paketplan)', $name, $package['version']);
        }
        if (isset($differences['contao/core-bundle'])) {
            $differences = ['contao/core-bundle' => $differences['contao/core-bundle']] + $differences;
        }

        return array_values($differences);
    }

    /** @param array<string,mixed> $lock */
    public static function verify(string $project, array $lock): void
    {
        $diff = self::differences($project, $lock);
        if ($diff) {
            throw new UpdatePreparationException(sprintf(
                'Installation unvollständig. %d Abweichungen zwischen installed.json und composer.lock. %s. Sicherung prüfen und im Contao Manager unter Systemwartung → Composer-Abhängigkeiten den Installer ausführen. Anschließend Datenbank prüfen.',
                count($diff), implode(', ', array_slice($diff, 0, 3))
            ));
        }
    }

    /** @return array<string, array{version: string, reference: ?string}> */
    private static function packagesByName(mixed $packages): array
    {
        if (!is_array($packages) || !array_is_list($packages)) {
            throw new UpdatePreparationException('Ungültige Composer-Paketliste.');
        }
        $indexed = [];
        foreach ($packages as $package) {
            $name = $package['name'] ?? null;
            $version = $package['version'] ?? null;
            if (!is_string($name) || !is_string($version) || '' === $name || '' === $version || isset($indexed[$name])) {
                throw new UpdatePreparationException('Ungültiger oder doppelter Composer-Paketeintrag.');
            }
            $indexed[$name] = ['version' => $version, 'reference' => self::commit($package)];
        }

        return $indexed;
    }

    private static function commit(array $package): ?string
    {
        // Prefer the source commit. Ignore branch names, paths and partial hashes.
        foreach (['source', 'dist'] as $key) {
            $value = $package[$key]['reference'] ?? null;
            if (is_string($value) && preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/iD', $value)) {
                return strtolower($value);
            }
        }

        return null;
    }

    public static function githubError(string $output): ?string
    {
        if (false === stripos($output, 'Could not authenticate against github.com')
            && !(false !== stripos($output, 'api.github.com') && false !== stripos($output, 'Bad credentials'))) {
            return null;
        }

        return 'GitHub hat die Composer-Anmeldung abgelehnt. Bitte die GitHub-Zugangsdaten in der lokalen und globalen auth.json sowie COMPOSER_AUTH prüfen. Keine Token weitergeben.';
    }
}
