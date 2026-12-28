<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Lebensbaum\ContaoSystemInfoBundle\Update\IsolatedAgentUpdate;
use Lebensbaum\ContaoSystemInfoBundle\Update\PackageAudit;
use PHPUnit\Framework\TestCase;

final class PackageAuditTest extends TestCase
{
    private const LOCK = ['packages' => [
        ['name' => 'symfony/cache', 'version' => 'v6.4.47'],
        ['name' => 'contao/core-bundle', 'version' => '5.3.57'],
        ['name' => IsolatedAgentUpdate::PACKAGE, 'version' => 'dev-main'],
    ]];

    public function testAuditIncludesTransitivePackagesButPreservesTargetPinsAndAgentIsolation(): void
    {
        $items = [];
        foreach (self::LOCK['packages'] as $package) {
            $items[$package['name']] = [['packageName' => $package['name'], 'advisoryId' => 'id', 'severity' => 'high', 'title' => 'not forwarded']];
        }
        $items['symfony/cache'][] = ['packageName' => 'symfony/cache', 'advisoryId' => 'id2', 'severity' => 'critical'];
        $audit = PackageAudit::summarize(['advisories' => $items], 1, self::LOCK);
        self::assertSame('findings', $audit['status']);
        self::assertSame(['version' => 'v6.4.47', 'count' => 2, 'high' => 1, 'critical' => 1, 'ignored' => 0], $audit['packages']['symfony/cache']);
        self::assertSame(['contao/core-bundle:5.3.57', 'symfony/cache'], PackageAudit::extend(['contao/core-bundle:5.3.57'], $audit));
        $ignored = PackageAudit::summarize(['advisories' => [], 'ignored-advisories' => $items], 0, self::LOCK);
        self::assertSame('findings', $ignored['status']);
        self::assertSame([], PackageAudit::extend([], $ignored));
    }

    public function testUnavailableIsNeverInterpretedAsClear(): void
    {
        foreach ([[], ['advisories' => null], ['advisories' => ['a/b' => []]], ['advisories' => ['symfony/cache' => [[]]]],
            ['advisories' => ['symfony/cache' => [['packageName' => 'elsewhere', 'advisoryId' => 'id']]]],
            ['advisories' => [], 'filter' => ['malware' => ['a/b']]]] as $report) {
            self::assertSame(['status' => 'unavailable'], PackageAudit::summarize($report, 0, self::LOCK));
        }
        self::assertSame('unavailable', PackageAudit::summarize(['advisories' => []], 1, self::LOCK)['status']);
        self::assertSame('clear', PackageAudit::summarize(['advisories' => [], 'abandoned' => ['old/lib' => null]], 0, self::LOCK)['status']);
    }

    public function testReadOnlyCliAndOfflineFallback(): void
    {
        $script = <<<'CODE'
if ('audit' !== $argv[1] || array_diff(['--no-plugins','--no-scripts','--no-dev','--locked','--format=json'], $argv)) exit(2);
echo '{"advisories": []}';
CODE;
        self::assertSame('clear', PackageAudit::run([PHP_BINARY, '-r', $script, '--'], __DIR__, self::LOCK)['status']);
        self::assertSame('unavailable', PackageAudit::run([PHP_BINARY, '-r', $script.'fwrite(STDERR,"Repository not fully loaded");', '--'], __DIR__, self::LOCK)['status']);
        self::assertSame('unavailable', PackageAudit::run([PHP_BINARY, '-r', 'echo "not JSON";', '--'], __DIR__, self::LOCK)['status']);
    }
}
