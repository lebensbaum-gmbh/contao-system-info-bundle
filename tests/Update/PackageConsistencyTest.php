<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Lebensbaum\ContaoSystemInfoBundle\Update\PackageConsistency;
use Lebensbaum\ContaoSystemInfoBundle\Update\UpdatePreparationException;
use PHPUnit\Framework\TestCase;

final class PackageConsistencyTest extends TestCase
{
    private string $dir;
    private const LOCK = [
        'packages' => [['name' => 'contao/core-bundle', 'version' => '5.3.55']],
        'packages-dev' => [['name' => 'phpunit/phpunit', 'version' => '11.5.0']],
    ];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/packages-'.bin2hex(random_bytes(8));
        mkdir($this->dir.'/vendor/composer', 0700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/vendor/composer/installed.json');
        rmdir($this->dir.'/vendor/composer');
        rmdir($this->dir.'/vendor');
        rmdir($this->dir);
    }

    public function testInterruptedInstallIsBlockedWithCorrectVersions(): void
    {
        file_put_contents($this->dir.'/vendor/composer/installed.json', '{"packages":[{"name":"contao/core-bundle","version":"5.3.52"}]}');
        $this->expectException(UpdatePreparationException::class);
        $this->expectExceptionMessage('contao/core-bundle (5.3.52 → 5.3.55)');
        PackageConsistency::verify($this->dir, self::LOCK);
    }

    public function testBothComposerFormatsWithAndWithoutDevPackages(): void
    {
        foreach ([self::LOCK['packages'], ['packages' => array_merge(...array_values(self::LOCK))]] as $data) {
            file_put_contents($this->dir.'/vendor/composer/installed.json', json_encode($data, JSON_THROW_ON_ERROR));
            self::assertSame([], PackageConsistency::differences($this->dir, self::LOCK));
        }
    }

    public function testSameBranchWithDifferentCommitsBlocksVerification(): void
    {
        $package = ['name' => 'contao/conflicts', 'version' => 'dev-main'];
        $actual = $package + ['source' => ['reference' => str_repeat('a', 40)]];
        $planned = $package + ['source' => ['reference' => str_repeat('b', 40)]];
        file_put_contents($this->dir.'/vendor/composer/installed.json', json_encode(['packages' => [$actual]], JSON_THROW_ON_ERROR));
        $lock = ['packages' => [$planned]];
        self::assertSame(['contao/conflicts (dev-main, Commit aaaaaaaaaa → bbbbbbbbbb)'], PackageConsistency::differences($this->dir, $lock));
        $this->expectException(UpdatePreparationException::class);
        PackageConsistency::verify($this->dir, $lock);
    }

    public function testMissingAndUnusableReferencesDoNotTriggerRepairs(): void
    {
        $package = self::LOCK['packages'][0];
        $sha = str_repeat('a', 40);
        $lock = ['packages' => [$package + ['source' => ['reference' => $sha]]]];
        foreach ([null, '', 'dev-main', 'abcdef1', strtoupper($sha), str_repeat('f', 64)] as $ref) {
            $installed = [$package + ['dist' => ['reference' => $ref]]];
            file_put_contents($this->dir.'/vendor/composer/installed.json', json_encode($installed, JSON_THROW_ON_ERROR));
            self::assertSame([], PackageConsistency::differences($this->dir, $lock));
        }
    }

    public function testDistFallbackUsesFullHashesAndCountsEachPackageOnce(): void
    {
        $package = self::LOCK['packages'][0];
        $a = str_repeat('a', 64);
        $b = str_repeat('a', 63).'b';
        $package['dist']['reference'] = $a;
        file_put_contents($this->dir.'/vendor/composer/installed.json', json_encode([$package], JSON_THROW_ON_ERROR));
        $package['dist']['reference'] = $b;
        self::assertSame(["contao/core-bundle (5.3.55, Commit $a → $b)"], PackageConsistency::differences($this->dir, ['packages' => [$package]]));
        $package['version'] = '5.3.56';
        self::assertSame(['contao/core-bundle (5.3.55 → 5.3.56)'], PackageConsistency::differences($this->dir, ['packages' => [$package]]));
    }

    public function testMissingAndUnexpectedPackages(): void
    {
        file_put_contents($this->dir.'/vendor/composer/installed.json', '[{"name":"extra/package","version":"1"}]');
        self::assertCount(2, PackageConsistency::differences($this->dir, self::LOCK));
    }

    public function testUnreadableMetadataNeverCountsAsSuccess(): void
    {
        $this->expectException(UpdatePreparationException::class);
        PackageConsistency::verify($this->dir, self::LOCK);
    }

    public function testGithubDiagnosticDoesNotEchoInput(): void
    {
        self::assertNull(PackageConsistency::githubError('network failure'));
        $message = PackageConsistency::githubError('Could not authenticate against github.com secret-value');
        self::assertNotNull($message);
        self::assertStringNotContainsString('secret-value', $message);
    }
}
