<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

/** Read project rules only. Never boot a plugin or rely on a user's global Composer home. */
final class ComposerPluginPermissions
{
    /** @return array{state:string,message:string,missing:list<string>} */
    public static function inspect(array $manifest, array $lock): array
    {
        if (!is_array($lock['packages'] ?? null) || !array_is_list($lock['packages'])) {
            return self::review('Paketliste in composer.lock nicht lesbar.');
        }
        $config = array_key_exists('config', $manifest) ? $manifest['config'] : [];
        if (!is_array($config)) {
            return self::review('Ungültiger config-Abschnitt in composer.json.');
        }
        $rules = array_key_exists('allow-plugins', $config) ? $config['allow-plugins'] : [];
        if (!is_bool($rules)) {
            if (!is_array($rules)) {
                return self::review('Ungültige Plugin-Regeln in composer.json.');
            }
            foreach ($rules as $pattern => $grant) {
                if (!is_string($pattern) || !preg_match('~^[a-z0-9_.*\/-]+$~iD', $pattern) || !is_bool($grant)) {
                    return self::review('Ungültige Plugin-Regel in composer.json.');
                }
            }
        }

        $missing = $denied = $other = [];
        foreach ($lock['packages'] as $package) {
            $name = $package['name'] ?? '';
            $contao = in_array($name, ComposerPluginGrant::PACKAGES, true);
            if (!$contao && (!in_array($package['type'] ?? '', ['composer-plugin', 'composer-installer'], true)
                || true === ($package['extra']['plugin-optional'] ?? false))) {
                continue;
            }
            if (!is_string($name) || !preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D', $name)) {
                return self::review('Ungültiger Plugin-Name in composer.lock.');
            }
            $allowed = IsolatedAgentUpdate::pluginDecision($name, $rules);
            if (null === $allowed) {
                if ($contao) {
                    $missing[] = $name;
                } else {
                    $other[] = $name;
                }
            } elseif (!$allowed && $contao) {
                $denied[] = $name;
            }
        }

        if ($denied || $other) {
            $message = $denied ? 'Ausdrücklich gesperrt – '.implode(', ', $denied).'. ' : '';
            $message .= $other ? 'Weitere Plugins ohne Freigabe – '.implode(', ', array_slice($other, 0, 4)).'. ' : '';
            $message .= $missing ? 'Fehlende Contao-Freigaben – '.implode(', ', $missing).'. ' : '';

            return self::review($message.'Bitte config.allow-plugins in composer.json manuell prüfen. Bestehende Regeln bleiben erhalten.');
        }
        if ($missing) {
            sort($missing);

            return ['state' => 'missing', 'missing' => $missing, 'message' => 'Plugin-Freigabe fehlt für '.implode(', ', $missing).'. Bitte „Wartung und Pakete prüfen“ öffnen und die Freigabe separat bestätigen.'];
        }

        return ['state' => 'ok', 'missing' => [], 'message' => 'Benötigte Plugin-Freigaben geprüft.'];
    }

    private static function review(string $message): array
    {
        return ['state' => 'review', 'missing' => [], 'message' => $message];
    }
}
