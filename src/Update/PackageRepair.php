<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use Lebensbaum\ContaoSystemInfoBundle\Backup\BackupService;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use Lebensbaum\ContaoSystemInfoBundle\Security\CredentialStore;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PackageRepair
{
    public const CORRECTIONS = ['pins-apply', 'cache-apply', 'plugins-apply'];

    public function __construct(
        private readonly string $projectDir,
        private readonly WebsiteMaintenanceGuard $guard,
        private readonly BackupService $backups,
        private readonly CredentialStore $credentials,
        private readonly PhpCliResolver $php,
        private readonly UpdatePreparationService $preparation,
        private readonly UpdateInstallationFinalizer $finalizer,
        private readonly PublicAssetPermissionGuard $assets,
    ) {
    }

    /** @return array{hash:string,differences:list<string>,maintenance:string,plugins:array,correction?:array} */
    public function inspect(): array
    {
        $hash = $this->fingerprint();
        $lock = $this->lock();
        $diff = PackageConsistency::differences($this->projectDir, $lock);
        $plan = ['hash' => $hash, 'differences' => $diff, 'maintenance' => $this->guard->notice()];
        $manifest = json_decode(file_get_contents($this->projectDir.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $plan['plugins'] = ComposerPluginPermissions::inspect($manifest, $lock);
        if ('missing' === $plan['plugins']['state'] && !$diff && '' === $plan['maintenance']) {
            try {
                $proposal = ComposerPluginGrant::proposal($this->projectDir, $lock, $plan['plugins']['missing']);
                $plan['correction'] = ['mode' => 'plugins-apply', 'changes' => $proposal['changes'],
                    'hash' => hash('sha256', 'plugins-apply'.$hash.json_encode($proposal, JSON_THROW_ON_ERROR))];
            } catch (\Throwable) {
                $plan['plugins']['state'] = 'review';
                $plan['plugins']['message'] = 'Freigabe fehlt für '.implode(', ', $plan['plugins']['missing']).'. Version, Herkunft, Dateien oder Schreibrechte nicht bestätigt. Bitte manuell prüfen.';
            }
        } elseif ('ok' === $plan['plugins']['state'] && !$diff && '' === $plan['maintenance']) {
            $pins = PatchConstraints::pins($manifest, $lock);
            $failure = $this->cacheFailure();
            if ($failure || $pins) {
                $mode = $failure ? 'cache-apply' : 'pins-apply';
                $changes = $failure ? [$failure] : PatchConstraints::changes($pins);
                $plan['correction'] = ['mode' => $mode, 'changes' => $changes,
                    'hash' => hash('sha256', $mode.$hash.json_encode($changes, JSON_THROW_ON_ERROR))];
            }
        }
        if (!hash_equals($hash, $this->fingerprint())) {
            throw new RuntimeException('Paketstand während der Prüfung geändert.');
        }

        return $plan;
    }

    /** Fast check before a potentially rotating security backup. No CLI process is started. */
    public function checkPlugins(): array
    {
        $hash = $this->fingerprint();
        $lock = $this->lock();
        PackageConsistency::verify($this->projectDir, $lock);
        $raw = file_get_contents($this->projectDir.'/composer.json');
        $result = ComposerPluginPermissions::inspect(json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $lock);
        $result['composer_json_sha256'] = hash('sha256', $raw);
        $result['composer_lock_sha256'] = hash_file('sha256', $this->projectDir.'/composer.lock');
        if ('' !== $this->guard->notice() || !hash_equals($hash, $this->fingerprint())) {
            throw new RuntimeException('Wartung aktiv oder Paketstand während der Prüfung geändert.');
        }

        return $result;
    }

    public function audit(): array
    {
        $hash = $this->fingerprint();
        $lock = $this->lock();
        PackageConsistency::verify($this->projectDir, $lock);
        [$php] = $this->php->resolve();
        [$prefix] = $this->preparation->resolveComposerCommand($php);
        $audit = PackageAudit::run($prefix, $this->projectDir, $lock);

        return hash_equals($hash, $this->fingerprint()) ? $audit : ['status' => 'unavailable'];
    }

    /** Check active HTTP wiring as well as a fresh console boot. Ignore historic logs. */
    private function cacheFailure(bool $verify = false): ?string
    {
        $cli = $this->projectDir.'/vendor/bin/contao-console';
        if (!$verify && (!is_dir($this->projectDir.'/var/cache/prod') || !is_file($cli))) {
            return null;
        }
        if (null !== ($problem = ProductionCacheCheck::mismatch($this->projectDir))) {
            if ($verify) {
                throw new RuntimeException('Cache-Neuaufbau hat die Abweichung nicht behoben.');
            }
            return $problem;
        }
        [$php] = $this->php->resolve();
        $check = new Process([$php, $cli, 'list', '--raw', '--env=prod', '--no-ansi', '--no-interaction'],
            $this->projectDir, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
        $check->setTimeout(45);
        $check->run();
        if ($check->isSuccessful()) {
            return null;
        }
        if ($verify) {
            throw new RuntimeException('Produktionscache nach Neuaufbau nicht bestätigt.');
        }
        $error = $check->getErrorOutput()."\n".$check->getOutput();
        if (!str_contains($error, '/var/cache/prod/')) {
            return null;
        }
        if (preg_match('~CspHandlerFactory::__construct\(\).{0,80}Argument #2.{0,200}UrlGeneratorInterface.{0,60}int given~s', $error)) {
            return ProductionCacheCheck::CSP;
        }
        if (preg_match('~PrettyErrorScreenListener::__construct\(\).{0,40}7 passed.{0,512}8 expected~s', $error)) {
            return ProductionCacheCheck::LISTENER;
        }
        return null;
    }

    public function correct(string $mode, string $hash, string $backup): void
    {
        IsolatedAgentUpdate::backup($this->projectDir, $backup, $this->credentials->getCredentials()['system_id']);
        $plan = $this->inspect();
        $correction = $plan['correction'] ?? [];
        if (!in_array($mode, self::CORRECTIONS, true)
            || $mode !== ($correction['mode'] ?? '') || !hash_equals($correction['hash'] ?? '', $hash)) {
            throw new RuntimeException('Korrektur nicht mehr eindeutig bestätigt.');
        }
        [$php] = $this->php->resolve();
        if ('plugins-apply' === $mode) {
            [$prefix] = $this->preparation->resolveComposerCommand($php);
            ComposerPluginGrant::apply($this->projectDir, $prefix, $plan, fn (): bool =>
                '' === $this->guard->notice() && hash_equals($plan['hash'], $this->fingerprint()));

            return;
        }
        $this->guard->run(function () use ($mode, $plan, $php): void {
            $manifest = file_get_contents($this->projectDir.'/composer.json');
            $lock = file_get_contents($this->projectDir.'/composer.lock');
            if (!hash_equals($plan['hash'], $this->fingerprint())) {
                throw new RuntimeException('Projektstand inzwischen geändert.');
            }
            if ('pins-apply' === $mode) {
                [$prefix] = $this->preparation->resolveComposerCommand($php);
                PatchConstraints::apply($this->projectDir, $prefix, $manifest, $lock);
            } else {
                $setup = new Process([$php, $this->projectDir.'/vendor/bin/contao-setup', '--no-ansi', '--no-interaction'],
                    $this->projectDir, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
                $setup->setTimeout(300);
                $setup->run();
                if (!$setup->isSuccessful() || !hash_equals($plan['hash'], $this->fingerprint())) {
                    throw new RuntimeException('Cache-Neuaufbau fehlgeschlagen oder Paketstand verändert.');
                }
                $this->cacheFailure(true);
                $this->assets->assertWebReadable();
            }
            PackageConsistency::verify($this->projectDir, $this->lock());
        }, true);
    }

    public function agent(?string $approval = null, ?string $backup = null): array
    {
        if (null !== $approval) {
            IsolatedAgentUpdate::backup($this->projectDir, $backup ?? '', $this->credentials->getCredentials()['system_id']);
        }
        [$php] = $this->php->resolve();
        [$prefix] = $this->preparation->resolveComposerCommand($php);

        return IsolatedAgentUpdate::run($this->projectDir, $prefix, $php, $approval);
    }

    private function lock(): array
    {
        return json_decode(file_get_contents($this->projectDir.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Caller holds the queue reservation or the exclusive worker lock. */
    public function apply(string $hash, ?string $backupId = null): string
    {
        $preview = $this->inspect();
        if ('ok' !== $preview['plugins']['state']) {
            throw new RuntimeException($preview['plugins']['message']);
        }
        if (!hash_equals($preview['hash'], $hash) || !$preview['differences'] || '' !== $preview['maintenance']) {
            throw new RuntimeException('Paketstand geändert oder Wartungsseite aktiv. Keine Reparatur gestartet.');
        }
        $lock = $this->lock();
        [$php] = $this->php->resolve();
        [$prefix] = $this->preparation->resolveComposerCommand($php);
        $id = $backupId ?? bin2hex(random_bytes(16));
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new RuntimeException('Ungültige Sicherungs-ID.');
        }
        $system = $this->credentials->getCredentials()['system_id'];
        $directory = $this->projectDir.'/var/domain-manager/backups/'.$id;
        $manifest = null === $backupId
            ? $this->backups->create($system, $id)
            : json_decode((string) @file_get_contents($directory.'/manifest.json'), true);
        if (($manifest['system_id'] ?? null) !== $system || ($manifest['backup']['id'] ?? null) !== $id
            || strtotime($manifest['backup']['completed_at'] ?? '') < time() - 1800) {
            throw new RuntimeException('Die Sicherung fehlt, ist zu alt oder gehört zu einer anderen Installation.');
        }
        foreach (['database' => 'database.sql.gz', 'project' => 'project.zip'] as $key => $file) {
            $checksum = @hash_file('sha256', $directory.'/'.$file);
            if (false === $checksum || $checksum !== ($manifest['backup'][$key]['sha256'] ?? null)) {
                throw new RuntimeException('Prüfsumme der Sicherung stimmt nicht überein.');
            }
        }
        if ('completed' !== ($manifest['backup']['status'] ?? null)
            || ($manifest['backup']['database']['size'] ?? 0) < 1
            || ($manifest['backup']['project']['size'] ?? 0) < 1) {
            throw new RuntimeException('Keine vollständige Sicherung. Reparatur abgebrochen.');
        }
        if (!hash_equals($hash, $this->fingerprint())) {
            throw new RuntimeException('Paketstand seit der Prüfung geändert. Reparatur abgebrochen.');
        }
        $this->guard->run(function () use ($prefix, $lock, $hash): void {
            if (!hash_equals($hash, $this->fingerprint())) {
                throw new RuntimeException('Paketstand hat sich geändert.');
            }
            $before = $this->fingerprint(false);
            $process = new Process(array_merge($prefix, [
                'install', '--no-dev', '--no-interaction', '--no-progress', '--no-ansi', '--optimize-autoloader',
            ]), $this->projectDir, ['COMPOSER_MEMORY_LIMIT' => '-1']);
            $process->setTimeout(900);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new RuntimeException(PackageConsistency::githubError($process->getErrorOutput().$process->getOutput())
                    ?? 'Composer-Installation fehlgeschlagen. Wartungsseite bleibt aktiv. Bitte den Paketstand prüfen.');
            }
            if (!hash_equals($before, $this->fingerprint(false))) {
                throw new RuntimeException('Composer-Dateien wurden während der Reparatur geändert.');
            }
            PackageConsistency::verify($this->projectDir, $lock);
            $this->finalizer->migrate();
            $this->assets->assertWebReadable();
        }, true);

        return $id;
    }

    private function fingerprint(bool $includeVendor = true): string
    {
        $hashes = [];
        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.json'] as $path) {
            if (!$includeVendor && str_starts_with($path, 'vendor/')) {
                continue;
            }
            $digest = @hash_file('sha256', $this->projectDir.'/'.$path);
            if (false === $digest) {
                throw new RuntimeException($path.' ist nicht lesbar.');
            }
            $hashes[] = $digest;
        }

        return hash('sha256', implode('', $hashes));
    }
}
