<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Lebensbaum\ContaoSystemInfoBundle\Backup\BackupService;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\PublicAssetPermissionGuard;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use Lebensbaum\ContaoSystemInfoBundle\Security\CredentialStore;
use Lebensbaum\ContaoSystemInfoBundle\Security\SecretCipher;
use Lebensbaum\ContaoSystemInfoBundle\Update\ComposerDryRunParser;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageRepair;
use Lebensbaum\ContaoSystemInfoBundle\Update\PhpCliResolver;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdateInstallationFinalizer;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdatePolicy;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdatePreparationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class PackageRepairTest extends TestCase
{
    private string $dir;
    private string $backup;
    private PackageRepair $service;

    protected function setUp(): void
    {
        $dir = $this->dir = sys_get_temp_dir().'/maintend-repair-'.bin2hex(random_bytes(6));
        $system = str_repeat('a', 32);
        $id = $this->backup = bin2hex(random_bytes(16));
        $folder = $dir.'/var/domain-manager/backups/'.$id;
        foreach ([$folder, $dir.'/vendor/composer', $dir.'/vendor/bin'] as $path) {
            mkdir($path, 0700, true);
        }
        $backup = ['id' => $id, 'status' => 'completed', 'completed_at' => date(DATE_ATOM)];
        foreach (['database' => 'database.sql.gz', 'project' => 'project.zip'] as $key => $name) {
            file_put_contents($folder.'/'.$name, 'fixture');
            $backup[$key] = ['size' => 7, 'sha256' => hash('sha256', 'fixture')];
        }
        file_put_contents($folder.'/manifest.json', json_encode(['system_id' => $system, 'backup' => $backup], JSON_THROW_ON_ERROR));
        $lock = '{"packages":[{"name":"contao/core-bundle","version":"5.3.55"}]}';
        file_put_contents($dir.'/composer.json', '{}');
        file_put_contents($dir.'/composer.lock', $lock);
        file_put_contents($dir.'/vendor/composer/installed.json', str_replace('5.3.55', '5.3.52', $lock));
        file_put_contents($dir.'/composer.phar', <<<'STUB'
<?php
if ($argv[1] !== 'install' || !is_file('var/maintenance.html')) exit(1);
copy('composer.lock', 'vendor/composer/installed.json');
STUB);
        file_put_contents($dir.'/vendor/bin/contao-console', <<<'STUB'
<?php
if ($argv[1] !== 'contao:migrate' || !is_file('var/maintenance.html')) exit(1);
touch('migration');
STUB);
        $schema = $this->createMock(AbstractSchemaManager::class);
        $schema->method('tablesExist')->willReturn(false);
        $db = $this->createMock(Connection::class);
        $db->method('createSchemaManager')->willReturn($schema);
        $php = new PhpCliResolver($dir, PHP_BINARY);
        $this->service = new PackageRepair(
            $dir, new WebsiteMaintenanceGuard($dir),
            (new ReflectionClass(BackupService::class))->newInstanceWithoutConstructor(),
            new CredentialStore($db, new SecretCipher('test'), $system, str_repeat('b', 64)),
            $php, new UpdatePreparationService(new ComposerDryRunParser(), new UpdatePolicy(), $dir, $php),
            new UpdateInstallationFinalizer($dir, $php), new PublicAssetPermissionGuard($dir)
        );
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testConfirmedRepairUsesInstallThenMigration(): void
    {
        $plan = $this->service->inspect();
        self::assertCount(1, $plan['differences']);
        self::assertSame($this->backup, $this->service->apply($plan['hash'], $this->backup));
        self::assertFileExists($this->dir.'/migration');
        self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        self::assertSame([], $this->service->inspect()['differences']);
    }

    public function testCorruptedBackupStopsBeforeChanges(): void
    {
        file_put_contents($this->dir.'/var/domain-manager/backups/'.$this->backup.'/project.zip', 'invalid');
        try {
            $this->service->apply($this->service->inspect()['hash'], $this->backup);
            self::fail('Corrupted backup accepted');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Prüfsumme', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        self::assertCount(1, $this->service->inspect()['differences']);
    }

    public function testManualPageCannotBeReplaced(): void
    {
        file_put_contents($this->dir.'/var/maintenance.html', 'manual');
        try {
            $this->service->apply($this->service->inspect()['hash'], $this->backup);
            self::fail('Manual maintenance ignored');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Wartungsseite', $exception->getMessage());
        }
        self::assertSame('manual', file_get_contents($this->dir.'/var/maintenance.html'));
    }
}
