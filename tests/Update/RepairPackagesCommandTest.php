<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Lebensbaum\ContaoSystemInfoBundle\Backup\BackupService;
use Lebensbaum\ContaoSystemInfoBundle\Command\RepairPackagesCommand;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\MaintenanceJobStore;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use Lebensbaum\ContaoSystemInfoBundle\Security\CredentialStore;
use Lebensbaum\ContaoSystemInfoBundle\Update\PhpCliResolver;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateInstallationFinalizer;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdatePreparationService;
use PHPUnit\Framework\TestCase;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageRepair;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class RepairPackagesCommandTest extends TestCase
{
    public function testPreviewAndStaleApprovalNeverStartComposer(): void
    {
        $dir = sys_get_temp_dir().'/repair-'.bin2hex(random_bytes(8));
        mkdir($dir.'/vendor/composer', 0700, true);
        $vendor = $dir.'/vendor/composer/installed.json';
        $data = '{"packages":[{"name":"contao/core-bundle","version":"5.3.55"}]}';
        file_put_contents($dir.'/composer.json', '{}');
        file_put_contents($dir.'/composer.lock', $data);
        file_put_contents($vendor, str_replace('5.3.55', '5.3.52', $data));
        $php = new PhpCliResolver($dir);
        $tester = new CommandTester(new RepairPackagesCommand(
            new MaintenanceJobStore($dir), new PackageRepair($dir, new WebsiteMaintenanceGuard($dir),
            (new ReflectionClass(BackupService::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(CredentialStore::class))->newInstanceWithoutConstructor(),
            $php, (new ReflectionClass(UpdatePreparationService::class))->newInstanceWithoutConstructor(),
            new UpdateInstallationFinalizer($dir, $php), new PublicAssetPermissionGuard($dir))
        ));
        try {
            self::assertSame(1, $tester->execute([]));
            self::assertSame(1, preg_match('/--apply=([0-9a-f]{64})/', $tester->getDisplay(), $matches));
            self::assertFileDoesNotExist($dir.'/var/maintenance.html');
            file_put_contents($dir.'/composer.json', '{ }');
            try {
                $tester->execute(['--apply' => $matches[1]]);
                self::fail('Stale confirmation accepted');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Paketstand geändert', $exception->getMessage());
            }
            file_put_contents($vendor, $data);
            self::assertSame(0, $tester->execute([]));
        } finally {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($dir);
        }
    }
}
