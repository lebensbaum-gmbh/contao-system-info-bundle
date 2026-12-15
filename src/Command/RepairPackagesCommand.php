<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Command;

use Lebensbaum\ContaoSystemInfoBundle\Backup\BackupService;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use Lebensbaum\ContaoSystemInfoBundle\Security\CredentialStore;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageConsistency;
use Lebensbaum\ContaoSystemInfoBundle\Update\PhpCliResolver;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateInstallationFinalizer;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdatePreparationService;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'maintend:repair-packages', description: 'Prüft die installierten Pakete und stellt auf Wunsch den Stand der composer.lock wieder her.')]
final class RepairPackagesCommand extends Command
{
    public function __construct(
        private readonly string $projectDir,
        private readonly MaintenanceJobStore $jobs,
        private readonly WebsiteMaintenanceGuard $guard,
        private readonly BackupService $backups,
        private readonly CredentialStore $credentials,
        private readonly PhpCliResolver $php,
        private readonly UpdatePreparationService $preparation,
        private readonly UpdateInstallationFinalizer $finalizer,
        private readonly PublicAssetPermissionGuard $assets,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_REQUIRED, 'Bestätigte Prüfsumme aus der vorherigen Prüfung. Erstellt eine Sicherung, installiert Pakete und migriert die Datenbank.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->jobs->runWhenIdle(function () use ($input, $output): int {
            $notice = $this->guard->notice();
            if ('' !== $notice) {
                $output->writeln($notice);
            }
            $hash = $this->fingerprint();
            $lock = json_decode(file_get_contents($this->projectDir.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
            $diff = PackageConsistency::differences($this->projectDir, $lock);
            if (!$diff) {
                $output->writeln('Die Paketversionen stimmen überein. Keine Reparatur erforderlich.');

                return Command::SUCCESS;
            }
            $output->writeln($diff, OutputInterface::OUTPUT_RAW);
            $apply = $input->getOption('apply');
            if (null === $apply) {
                $output->writeln('Für die Reparatur nach Prüfung erneut aufrufen mit --apply='.$hash);

                return Command::FAILURE;
            }
            if (!hash_equals($hash, $apply) || '' !== $notice) {
                throw new RuntimeException('Paketstand geändert oder Wartungsseite aktiv. Keine Reparatur gestartet.');
            }

            [$php] = $this->php->resolve();
            [$prefix] = $this->preparation->resolveComposerCommand($php);
            $id = bin2hex(random_bytes(16));
            $manifest = $this->backups->create($this->credentials->getCredentials()['system_id'], $id);
            if ('completed' !== ($manifest['backup']['status'] ?? null)
                || ($manifest['backup']['database']['size'] ?? 0) < 1
                || ($manifest['backup']['project']['size'] ?? 0) < 1) {
                throw new RuntimeException('Keine vollständige Sicherung. Reparatur abgebrochen.');
            }
            $output->writeln('Sicherung erstellt: '.$id);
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
            $output->writeln('Pakete installiert und Datenbankmigration abgeschlossen.');

            return Command::SUCCESS;
        });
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
