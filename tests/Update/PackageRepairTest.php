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
use Lebensbaum\ContaoSystemInfoBundle\Update\ProductionCacheCheck;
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

    public function testUnverifiedPluginCannotBeActivatedEvenWithAValidBackup(): void
    {
        $manifest = '{"require":{"contao/core-bundle":"5.7.*"}}';
        $lock = json_encode(['packages' => [
            ['name' => 'contao/core-bundle', 'version' => '5.7.20'],
            ['name' => 'contao/manager-plugin', 'type' => 'composer-plugin', 'version' => '2.13.6'],
        ]]);
        file_put_contents($this->dir.'/composer.json', $manifest);
        file_put_contents($this->dir.'/composer.lock', $lock);
        file_put_contents($this->dir.'/vendor/composer/installed.json', $lock);
        $php = new PhpCliResolver($this->dir, PHP_BINARY);
        $prepare = new UpdatePreparationService(new ComposerDryRunParser(), new UpdatePolicy(), $this->dir, $php);
        $response = $prepare->prepare(str_repeat('a', 32), str_repeat('b', 32))['update_preparation'];
        self::assertSame('blocked', $response['status']);
        self::assertSame('missing', $response['plugin_state']);
        self::assertStringContainsString('contao/manager-plugin', $response['blocked_reason']);
        self::assertSame('missing', $this->service->checkPlugins()['state']);
        $plan = $this->service->inspect();
        self::assertSame('review', $plan['plugins']['state']);
        self::assertArrayNotHasKey('correction', $plan);
        try {
            $this->service->correct('plugins-apply', $plan['hash'], $this->backup);
            self::fail('Unverified plugin accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('nicht mehr eindeutig', $exception->getMessage());
        }
        self::assertSame($manifest, file_get_contents($this->dir.'/composer.json'));
        self::assertSame($lock, file_get_contents($this->dir.'/composer.lock'));
        self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        self::assertFileDoesNotExist($this->dir.'/migration');
    }

    public function testSevenExactPinsRequireApprovalAndDoNotChangeInstalledPackages(): void
    {
        $require = [];
        $packages = [];
        foreach (['calendar', 'comments', 'faq', 'listing', 'manager', 'news', 'newsletter', 'core'] as $name) {
            $package = 'contao/'.$name.'-bundle';
            $packages[] = ['name' => $package, 'version' => '5.3.51', 'type' => 'metapackage'];
            if ('core' !== $name) {
                $require[$package] = '5.3.51';
            }
        }
        $json = json_encode(['require' => $require], JSON_UNESCAPED_SLASHES);
        $lock = json_encode(['content-hash' => hash('md5', json_encode(['require' => $require])),
            'packages' => $packages, 'packages-dev' => [], 'aliases' => [], 'minimum-stability' => 'stable',
            'stability-flags' => [], 'prefer-stable' => true, 'prefer-lowest' => false, 'platform' => [], 'platform-dev' => []]);
        file_put_contents($this->dir.'/composer.json', $json);
        file_put_contents($this->dir.'/composer.lock', $lock);
        file_put_contents($this->dir.'/vendor/composer/installed.json', $lock);
        $php = new PhpCliResolver($this->dir, PHP_BINARY);
        $service = new UpdatePreparationService(new ComposerDryRunParser(), new UpdatePolicy(), $this->dir, $php);
        $result = $service->prepare(str_repeat('a', 32), str_repeat('b', 32), '5.3.57')['update_preparation'];
        self::assertSame('blocked', $result['status']);
        self::assertStringContainsString('5.3.57', $result['blocked_reason']);
        foreach (array_keys($require) as $name) {
            self::assertStringContainsString($name.' · 5.3.51 → 5.3.*', $result['blocked_reason']);
        }
        $plan = $this->service->inspect()['correction'];
        self::assertSame('pins-apply', $plan['mode']);
        self::assertCount(7, $plan['changes']);
        self::assertSame($json, file_get_contents($this->dir.'/composer.json'));
        try {
            $this->service->correct('cache-apply', $plan['hash'], $this->backup);
            self::fail('Mismatched approval accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('bestätigt', $e->getMessage());
        }
        $phar = getenv('MAINTEND_TEST_COMPOSER_PHAR');
        if ($phar) {
            copy($phar, $this->dir.'/composer.phar');
        } else {
            file_put_contents($this->dir.'/composer.phar', '<?php exit("validate" === $argv[1] && in_array("--check-lock", $argv, true) ? 0 : 1);');
        }
        $this->service->correct('pins-apply', $plan['hash'], $this->backup);
        self::assertSame(str_replace('5.3.51', '5.3.*', $json), file_get_contents($this->dir.'/composer.json'));
        self::assertSame($lock, file_get_contents($this->dir.'/vendor/composer/installed.json'));
        self::assertSame($packages, json_decode(file_get_contents($this->dir.'/composer.lock'), true)['packages']);
        self::assertArrayNotHasKey('correction', $this->service->inspect());
        self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
    }

    public function testOnlyActiveGeneratedCallsAreCheckedEvenWhenConsoleBoots(): void
    {
        $prod = $this->dir.'/var/cache/prod';
        $kernel = 'Contao_ManagerBundle_HttpKernel_ContaoKernelProdContainer.php';
        mkdir($prod.'/ContainerActive', 0700, true);
        mkdir($prod.'/ContainerOld', 0700, true);
        file_put_contents($prod.'/'.$kernel, "<?php include __DIR__.'/ContainerActive/".$kernel."';");
        $csp = \Contao\CoreBundle\Routing\ResponseContext\Csp\CspHandlerFactory::class;
        $listener = \Contao\CoreBundle\EventListener\PrettyErrorScreenListener::class;
        $badCsp = 'new \\'.$csp.'(getParser($a, $b), 3072, $logger);';
        $badListener = 'new \\'.$listener.'(true, $a, make($x, $y), $b, $c, $d, $e);';
        file_put_contents($prod.'/ContainerOld/'.$kernel, $badCsp."\n".$badListener);
        $service = $prod.'/ContainerActive/getContao_Routing_ResponseContext_CspHandlerFactoryService.php';
        $active = $prod.'/ContainerActive/'.$kernel;
        file_put_contents($active, str_replace('$d, $e', '$d, $e, $f', $badListener));
        file_put_contents($service, str_replace('3072', '$url, 3072', $badCsp)."\n// ".$badCsp);
        self::assertNull(ProductionCacheCheck::mismatch($this->dir));
        file_put_contents($service, $badCsp);
        $requiresUrl = method_exists($csp, '__construct')
            && (string) ((new \ReflectionMethod($csp, '__construct'))->getParameters()[1] ?? null)?->getType() === \Symfony\Component\Routing\Generator\UrlGeneratorInterface::class;
        self::assertSame($requiresUrl ? ProductionCacheCheck::CSP : null, ProductionCacheCheck::mismatch($this->dir));
        unlink($service);
        file_put_contents($active, $badListener);
        $requiresEight = method_exists($listener, '__construct')
            && 8 === (new \ReflectionMethod($listener, '__construct'))->getNumberOfRequiredParameters();
        self::assertSame($requiresEight ? ProductionCacheCheck::LISTENER : null, ProductionCacheCheck::mismatch($this->dir));
    }

    public function testCacheRepairNeedsFreshSpecificFailureAndBackup(): void
    {
        $dir = $this->dir;
        copy($dir.'/composer.lock', $dir.'/vendor/composer/installed.json');
        mkdir($dir.'/var/cache/prod', 0700, true);
        $cli = $dir.'/vendor/bin/contao-console';
        file_put_contents($cli, '<?php echo "Unrelated error /var/cache/prod/"; exit(1);');
        self::assertArrayNotHasKey('correction', $this->service->inspect());
        file_put_contents($cli, '<?php echo "PrettyErrorScreenListener::__construct(), 7 passed in /var/cache/prod/file.php and exactly 8 expected";exit(1);');
        self::assertSame('cache-apply', $this->service->inspect()['correction']['mode']);
        file_put_contents($cli, '<?php if (in_array("--no-debug", $argv, true)) exit(2); if (is_file("rebuilt")) exit(0); echo "CspHandlerFactory::__construct(): Argument #2 must be of type UrlGeneratorInterface, int given, called in /var/cache/prod/file.php";exit(1);');
        file_put_contents($dir.'/vendor/bin/contao-setup', '<?php if (!file_exists("var/maintenance.html")) exit(1); touch("rebuilt");');
        $plan = $this->service->inspect()['correction'];
        self::assertSame('cache-apply', $plan['mode']);
        self::assertFileDoesNotExist($dir.'/rebuilt');
        try {
            $this->service->correct('cache-apply', $plan['hash'], 'wrong');
            self::fail('Missing backup accepted');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($dir.'/rebuilt');
        }
        $this->service->correct('cache-apply', $plan['hash'], $this->backup);
        self::assertFileExists($dir.'/rebuilt');
        self::assertArrayNotHasKey('correction', $this->service->inspect());
        self::assertFileDoesNotExist($dir.'/var/maintenance.html');
        self::assertFileDoesNotExist($dir.'/migration');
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
