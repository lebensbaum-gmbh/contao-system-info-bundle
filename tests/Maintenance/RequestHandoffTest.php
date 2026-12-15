<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Maintenance;

use Lebensbaum\ContaoSystemInfoBundle\Maintenance\RequestHandoff;
use Lebensbaum\ContaoSystemInfoBundle\Maintenance\WebsiteMaintenanceGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class RequestHandoffTest extends TestCase
{
    public function testReleaseIsOnlyPublishedAtShutdownAndConsumedOnce(): void
    {
        $dir = sys_get_temp_dir().'/handoff-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $id = bin2hex(random_bytes(16));
        $script = 'require $argv[1]; '.RequestHandoff::class.'::defer($argv[2], $argv[3]); '
            .'if (file_exists($argv[2]."/".$argv[3].".request")) exit(1);';
        try {
            $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $dir, $id]);
            $process->mustRun();
            self::assertFileExists($dir.'/'.$id.'.request');
            RequestHandoff::awaitRelease($dir, $id, 0);
            self::assertFileDoesNotExist($dir.'/'.$id.'.request');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('nicht rechtzeitig');
            RequestHandoff::awaitRelease($dir, $id, 0);
        } finally {
            @unlink($dir.'/'.$id.'.request');
            rmdir($dir);
        }
    }

    public function testManualAndOwnPageAreDistinguishedWithoutRemovingEither(): void
    {
        $dir = sys_get_temp_dir().'/page-'.bin2hex(random_bytes(8));
        mkdir($dir.'/var', 0700, true);
        $guard = new WebsiteMaintenanceGuard($dir);
        $file = $dir.'/var/maintenance.html';
        try {
            self::assertSame('', $guard->notice());
            file_put_contents($file, 'manual');
            self::assertStringContainsString('unverändert', $guard->notice());
            self::assertSame('manual', file_get_contents($file));
            unlink($file);
            $guard->run(static function () use ($guard): void {
                self::assertStringContainsString('maintend-Kennung', $guard->notice());
            });
            self::assertSame('', $guard->notice());
        } finally {
            @unlink($file);
            rmdir($dir.'/var');
            rmdir($dir);
        }
    }
}
