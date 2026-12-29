<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use Symfony\Component\Process\Process;
use Throwable;

/** Audit production dependencies. Only validated package names and counts leave the project. */
final class PackageAudit
{
    /** @param list<string> $prefix */
    public static function run(array $prefix, string $dir, array $lock): array
    {
        try {
            $process = new Process(array_merge($prefix, [
                'audit', '--locked', '--no-dev', '--format=json', '--abandoned=report',
                '--no-plugins', '--no-scripts', '--no-ansi', '--no-interaction',
            ]), $dir, ['COMPOSER' => 'composer.json', 'PWD' => $dir, 'COMPOSER_MEMORY_LIMIT' => '-1']);
            $process->setTimeout(60);
            $exit = $process->run();
            $stderr = $process->getErrorOutput();
            // An offline cache, disabled policy or unavailable repository cannot prove a clean result.
            if (preg_match('/failed|cannot |could not|unreachable|disabled|not fully loaded|cache[d ]|timed out|error|warning/i', $stderr)) {
                return ['status' => 'unavailable'];
            }

            return self::summarize(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $exit, $lock);
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }
    }

    public static function summarize(array $report, int $exit, array $lock): array
    {
        $invalid = ['status' => 'unavailable'];
        $versions = array_column($lock['packages'] ?? [], 'version', 'name');
        if (!$versions || !is_array($report['advisories'] ?? null) || !in_array($exit, [0, 1, 2, 3], true)) {
            return $invalid;
        }
        $packages = [];
        foreach (['advisories', 'ignored-advisories'] as $field) {
            if (array_key_exists($field, $report) && !is_array($report[$field])) {
                return $invalid;
            }
            foreach ($report[$field] ?? [] as $name => $items) {
                if (!is_string($name) || !preg_match('~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~D', $name)
                    || !isset($versions[$name]) || !$items || !is_array($items) || !array_is_list($items)) {
                    return $invalid;
                }
                $packages[$name] ??= ['version' => $versions[$name], 'count' => 0, 'high' => 0, 'critical' => 0, 'ignored' => 0];
                foreach ($items as $item) {
                    if (!is_array($item) || ($item['packageName'] ?? null) !== $name
                        || !is_string($item['advisoryId'] ?? null) || '' === $item['advisoryId']) {
                        return $invalid;
                    }
                    ++$packages[$name]['count'];
                    if ('ignored-advisories' === $field) {
                        ++$packages[$name]['ignored'];
                    }
                    $severity = $item['severity'] ?? null;
                    if (in_array($severity, ['critical', 'high'], true)) {
                        ++$packages[$name][$severity];
                    }
                }
            }
        }
        if (!$packages && (0 !== $exit || !empty($report['filter']) || !empty($report['malware']))) {
            return $invalid;
        }
        ksort($packages);
        return ['status' => $packages ? 'findings' : 'clear', 'packages' => $packages];
    }

    /** Extend the scoped plan from the local audit and production lock, never from a remote plan. */
    public static function extend(array $arguments, array $audit, array $lock = []): array
    {
        $roots = array_map(static fn (string $arg): string => explode(':', $arg, 2)[0], $arguments);
        $updates = [];
        foreach ($audit['packages'] ?? [] as $name => $info) {
            if ($info['count'] === $info['ignored'] || IsolatedAgentUpdate::PACKAGE === $name) {
                continue;
            }
            $updates[$name] = true;
        }

        // With --minimal-changes, a locked extension requiring self.version can
        // hold the whole 2FA family back even when the bundle is explicitly listed.
        if (isset($updates['scheb/2fa-bundle'])) {
            foreach ($lock['packages'] ?? [] as $package) {
                $name = $package['name'] ?? null;
                if (is_string($name) && preg_match('~^scheb/2fa-[a-z0-9][a-z0-9_.-]*$~D', $name)
                    && 'self.version' === ($package['require']['scheb/2fa-bundle'] ?? null)) {
                    $updates[$name] = true;
                }
            }
        }

        return array_merge($arguments, array_diff(array_keys($updates), $roots));
    }
}
