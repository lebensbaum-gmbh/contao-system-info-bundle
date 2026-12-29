<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Command;

use Lebensbaum\ContaoSystemInfoBundle\Backup\RestoreService;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceProbeFailureException;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateInstallationFinalizer;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateInstallationService;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateProgressStore;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageRepair;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'maintend:maintenance-job', description: 'Führt einen signiert angenommenen Wartungsauftrag im getrennten CLI-Prozess aus.')]
final class MaintenanceWorkerCommand extends Command
{
    public function __construct(
        private readonly MaintenanceJobStore $jobStore,
        private readonly UpdateInstallationService $updateInstallation,
        private readonly UpdateInstallationFinalizer $updateFinalizer,
        private readonly UpdateProgressStore $updateProgress,
        private readonly RestoreService $restoreService,
        private readonly PublicAssetPermissionGuard $publicAssetPermissionGuard,
        private readonly LoggerInterface $logger,
        private readonly WebsiteMaintenanceGuard $websiteMaintenanceGuard,
        private readonly ?PackageRepair $repair = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('request-id', InputArgument::REQUIRED, 'Zuvor signiert angenommene Auftrags-ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Also enforce the intended CLI creation mask when run manually,
        // not just when launched through MaintenanceJobLauncher.
        if ('Windows' !== PHP_OS_FAMILY) {
            umask(0022);
        }

        $requestId = (string) $input->getArgument('request-id');

        return $this->jobStore->runExclusively(
            $requestId,
            fn (): int => $this->executeLocked($requestId)
        );
    }

    private function executeLocked(string $requestId): int
    {
        $job = $this->jobStore->read($requestId);
        $operation = (string) ($job['operation'] ?? '');
        $systemId = (string) ($job['system_id'] ?? '');
        $payload = $job['payload'] ?? null;

        if (!in_array($operation, ['update', 'restore', 'probe', 'repair'], true)
            || !is_array($payload)
            || ($job['status'] ?? null) !== 'pending'
            || 1 !== preg_match('/\A[a-f0-9]{32}\z/', $systemId)
        ) {
            throw new RuntimeException('Der Auftrag wurde bereits gestartet oder ist ungültig.');
        }

        $this->jobStore->progress($requestId, 'preflight', 'running', 'CLI-Prozess gestartet.');

        try {
            if ($job['await_request'] ?? false) {
                $this->jobStore->awaitRequest($requestId);
            }
            if ('repair' === $operation) {
                $hash = $payload['hash'] ?? '';
                if (null === $this->repair || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                    throw new RuntimeException('Ungültiger Reparaturauftrag.');
                }
                if (true === ($payload['agent'] ?? false)) {
                    $backup = $payload['backup_id'] ?? '';
                    $plan = $this->repair->agent($hash, $backup);
                    $this->jobStore->progress($requestId, 'completed', 'success', 'Remote-Agent aktualisiert und geprüft.', [
                        'backup_id' => $backup, 'agent_commit' => $plan['to'],
                    ]);

                    return Command::SUCCESS;
                }
                if (in_array($payload['mode'] ?? '', PackageRepair::CORRECTIONS, true)) {
                    $backup = $payload['backup_id'] ?? '';
                    $this->repair->correct($payload['mode'], $hash, $backup);
                    $this->jobStore->progress($requestId, 'completed', 'success', 'Korrektur abgeschlossen und geprüft.', [
                        'backup_id' => $backup, 'mode' => $payload['mode'],
                    ]);
                    return Command::SUCCESS;
                }
                if ('apply' !== ($payload['mode'] ?? 'apply')) {
                    throw new RuntimeException('Unbekannte Korrektur.');
                }
                $backup = $this->repair->apply($hash, $payload['backup_id'] ?? '');
                $this->jobStore->progress($requestId, 'completed', 'success', 'Paketstand geprüft und Datenbankmigration abgeschlossen.', ['backup_id' => $backup]);

                return Command::SUCCESS;
            }
            if ('update' === $operation && null !== ($reason = $this->updateInstallation->pluginBlock())) {
                throw new RuntimeException($reason);
            }
            $maintenancePage = $payload['maintenance_page'] ?? false;
            if ('probe' === $operation && !is_bool($maintenancePage)) {
                throw new RuntimeException('Ungültige Optionen für den CLI-Selbsttest.');
            }

            $mutationStarted = false;
            $beforeMutation = static function () use (&$mutationStarted): void {
                $mutationStarted = true;
            };
            $keepPageOnFailure = static function () use ($operation, &$mutationStarted): bool {
                return 'restore' === $operation || ('update' === $operation && $mutationStarted);
            };
            $perform = fn (): array => $this->perform($requestId, $operation, $systemId, $payload, $beforeMutation);
            $result = 'probe' !== $operation || $maintenancePage
                ? $this->websiteMaintenanceGuard->run($perform, $keepPageOnFailure)
                : $perform();

            // Publish terminal success only after our maintenance page is removed.
            if ('update' === $operation) {
                $result['completed_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
                $this->updateProgress->write($requestId, 'completed', 'success', 'Update erfolgreich abgeschlossen.', null, $result);
            }

            $message = match ($operation) {
                'update' => 'Update erfolgreich abgeschlossen.',
                'restore' => 'Wiederherstellung vollständig abgeschlossen.',
                default => 'Separater CLI-Prozess erfolgreich gestartet.',
            };
            $this->jobStore->progress($requestId, 'completed', 'success', $message, $result);

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $context = [
                'request_id' => $requestId,
                'operation' => $operation,
                'exception' => $exception,
            ];

            if ('probe' === $operation && $exception instanceof MaintenanceProbeFailureException) {
                $this->logger->notice('Maintend CLI-Selbsttest absichtlich fehlgeschlagen.', $context);
            } else {
                $this->logger->error('Maintend CLI-Wartungsauftrag fehlgeschlagen.', $context);
            }
            $message = mb_substr(trim(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? ''), 0, 950);

            $notice = $this->websiteMaintenanceGuard->notice();
            if ('' !== $notice) {
                $message = $notice.' '.$message;
            }

            if ('update' === $operation) {
                $this->updateProgress->write($requestId, 'error', 'error', 'Update fehlgeschlagen: '.$message);
            }

            $this->jobStore->progress($requestId, 'error', 'error', $message);

            return Command::FAILURE;
        }
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    private function perform(string $requestId, string $operation, string $systemId, array $payload, callable $beforeMutation): array
    {
        if ('probe' === $operation) {
            $holdSeconds = $payload['hold_seconds'] ?? 0;
            $fail = $payload['fail'] ?? false;
            if (!is_int($holdSeconds) || $holdSeconds < 0 || $holdSeconds > 120 || !is_bool($fail)) {
                throw new RuntimeException('Ungültige Optionen für den CLI-Selbsttest.');
            }
            if ($holdSeconds > 0) {
                $this->jobStore->progress($requestId, 'probe', 'running', 'CLI-Selbsttest hält die Wartungssperre aktiv.');
                sleep($holdSeconds);
            }
            if ($fail) {
                throw new MaintenanceProbeFailureException('Absichtlicher Abbruch des CLI-Selbsttests.');
            }

            return [
                'worker' => 'cli',
                'started_at' => time(),
            ];
        }

        if ('update' === $operation) {
            $result = $this->updateInstallation->install($systemId, $payload, $beforeMutation);
            $update = $result['update_installation'] ?? null;

            if (!is_array($update)) {
                throw new RuntimeException('Die Update-Installation hat kein gültiges Ergebnis geliefert.');
            }

            $this->jobStore->progress($requestId, 'migration', 'running', 'Datenbankmigration wird ausgeführt.');
            $this->updateProgress->write($requestId, 'migration', 'running', 'Datenbankmigration wird ausgeführt.');
            $migration = $this->updateFinalizer->migrate();
            $this->jobStore->progress($requestId, 'verify', 'running', 'Öffentliche Asset-Dateien und Verzeichnisrechte werden geprüft.');
            $this->publicAssetPermissionGuard->assertWebReadable();
            $update['database_migrated'] = true;
            $update['php_cli_version'] = $migration['php_cli_version'];
            $update['completed_at'] = $migration['completed_at'];
            return $update;
        } else {
            $backupId = $payload['backup_id'] ?? null;

            if (!is_string($backupId) || 1 !== preg_match('/\A[a-f0-9]{32}\z/', $backupId)) {
                throw new RuntimeException('Der Restore-Auftrag enthält keine gültige Sicherungs-ID.');
            }

            $progress = function (string $phase, string $message) use ($requestId): void {
                $this->jobStore->progress($requestId, $phase, 'running', $message);
            };

            $result = $this->restoreService->restore($systemId, $requestId, $backupId, $progress);
            $restore = $result['restore'] ?? null;

            if (!is_array($restore) || 'completed' !== ($restore['status'] ?? null)) {
                throw new RuntimeException('Die Wiederherstellung wurde nicht vollständig bestätigt.');
            }

            return $restore;
        }
    }
}
