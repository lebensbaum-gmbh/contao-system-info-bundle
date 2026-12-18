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

    /** @return array{hash:string,differences:list<string>,maintenance:string} */
    public function inspect(): array
    {
        $hash = $this->fingerprint();
        $lock = $this->lock();
        $diff = PackageConsistency::differences($this->projectDir, $lock);
        if (!hash_equals($hash, $this->fingerprint())) {
            throw new RuntimeException('Paketstand während der Prüfung geändert.');
        }

        return ['hash' => $hash, 'differences' => $diff, 'maintenance' => $this->guard->notice()];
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
