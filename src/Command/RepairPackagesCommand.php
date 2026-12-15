<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Command;

use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageRepair;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'maintend:repair-packages', description: 'Prüft die installierten Pakete und stellt auf Wunsch den Stand der composer.lock wieder her.')]
final class RepairPackagesCommand extends Command
{
    public function __construct(private readonly MaintenanceJobStore $jobs, private readonly PackageRepair $repair)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_REQUIRED, 'Bestätigte Prüfsumme aus der vorherigen Prüfung. Erstellt eine Sicherung, installiert Pakete und migriert die Datenbank.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->jobs->runWhenIdle(function () use ($input, $output): int {
            $plan = $this->repair->inspect();
            $notice = $plan['maintenance'];
            $diff = $plan['differences'];
            $hash = $plan['hash'];
            if ('' !== $notice) {
                $output->writeln($notice);
            }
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
            $id = $this->repair->apply($apply);
            $output->writeln('Sicherung erstellt: '.$id);
            $output->writeln('Pakete installiert und Datenbankmigration abgeschlossen.');

            return Command::SUCCESS;
        });
    }
}
