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
        $actual = self::versions($installed['packages'] ?? $installed);
        $expected = self::versions($lock['packages']);
        $differences = [];
        foreach ($expected as $name => $version) {
            if (($actual[$name] ?? null) !== $version) {
                $differences[$name] = sprintf('%s (%s → %s)', $name, $actual[$name] ?? 'fehlt', $version);
            }
        }
        // Development packages can legitimately be absent on production hosts.
        foreach (array_diff_key($actual, $expected, self::versions($lock['packages-dev'] ?? [])) as $name => $version) {
            $differences[$name] = sprintf('%s (%s, fehlt im Paketplan)', $name, $version);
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

    private static function versions(mixed $packages): array
    {
        if (!is_array($packages) || !array_is_list($packages)) {
            throw new UpdatePreparationException('Ungültige Composer-Paketliste.');
        }
        $versions = [];
        foreach ($packages as $package) {
            $name = $package['name'] ?? null;
            $version = $package['version'] ?? null;
            if (!is_string($name) || !is_string($version) || '' === $name || '' === $version || isset($versions[$name])) {
                throw new UpdatePreparationException('Ungültiger oder doppelter Composer-Paketeintrag.');
            }
            $versions[$name] = $version;
        }

        return $versions;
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
