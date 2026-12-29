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

    public function testSchebFindingUnlocksOnlyTheInstalledVersionCoupledExtensions(): void
    {
        $base = 'scheb/2fa-bundle';
        $module = static fn (string $name, string $constraint = 'self.version'): array => [
            'name' => $name, 'version' => 'v8.6.1', 'require' => [$base => $constraint],
        ];
        $lock = ['packages' => [
            $module('scheb/2fa-backup-code'),
            ['name' => $base, 'version' => 'v8.6.1'],
            $module('scheb/2fa-trusted-device'),
            $module('scheb/2fa-email', '^8.0'),
            $module('other/2fa-helper'),
            $module('scheb/2fa-untrusted:dev-main'),
            $module(IsolatedAgentUpdate::PACKAGE),
        ], 'packages-dev' => [$module('scheb/2fa-totp')]];
        $issues = [$base => [['packageName' => $base, 'advisoryId' => 'test-2fa']]];
        $audit = PackageAudit::summarize(['advisories' => $issues], 1, $lock);
        $root = ['contao/core-bundle:5.7.20'];
        self::assertSame([$base], array_keys($audit['packages']));
        self::assertSame([...$root, $base, 'scheb/2fa-backup-code', 'scheb/2fa-trusted-device'],
            PackageAudit::extend($root, $audit, $lock));
        $direct = [...$root, $base, 'scheb/2fa-trusted-device:^8.0'];
        self::assertSame([...$direct, 'scheb/2fa-backup-code'], PackageAudit::extend($direct, $audit, $lock));
        $ignored = PackageAudit::summarize(['advisories' => [], 'ignored-advisories' => $issues], 0, $lock);
        self::assertSame($root, PackageAudit::extend($root, $ignored, $lock));
        self::assertSame($root, PackageAudit::extend($root, ['status' => 'unavailable'], $lock));
        self::assertSame($direct, PackageAudit::extend($direct, ['status' => 'clear', 'packages' => []], $lock));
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
