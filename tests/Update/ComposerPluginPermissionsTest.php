<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Lebensbaum\ContaoSystemInfoBundle\Update\ComposerPluginGrant;
use Lebensbaum\ContaoSystemInfoBundle\Update\ComposerPluginPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ComposerPluginPermissionsTest extends TestCase
{
    private const INSTALLER = 'contao-components/installer';
    private const MANAGER = 'contao/manager-plugin';
    private const LOCK = [
        'packages' => [
            ['name' => self::MANAGER, 'type' => 'composer-plugin'],
            ['name' => self::INSTALLER, 'type' => 'composer-plugin'],
            ['name' => 'php-http/discovery', 'type' => 'composer-plugin', 'extra' => ['plugin-optional' => true]],
            ['name' => 'local/library', 'type' => 'library'],
        ],
        'packages-dev' => [['name' => 'local/dev', 'type' => 'composer-plugin']],
    ];

    public static function rules(): iterable
    {
        yield 'missing section' => [[], 'missing', [self::INSTALLER, self::MANAGER]];
        yield 'one missing' => [['allow-plugins' => [self::INSTALLER => true]], 'missing', [self::MANAGER]];
        yield 'direct rules' => [['allow-plugins' => [self::INSTALLER => true, self::MANAGER => true, '*' => false]], 'ok', []];
        yield 'group rules' => [['allow-plugins' => ['contao-components/*' => true, 'CONTAO/*' => true]], 'ok', []];
        yield 'wildcard denial first' => [['allow-plugins' => ['contao/*' => false, self::MANAGER => true, '*' => true]], 'review', []];
        yield 'group grant first' => [['allow-plugins' => ['contao*' => true, self::MANAGER => false]], 'ok', []];
        yield 'deny all' => [['allow-plugins' => false], 'review', []];
        yield 'allow all already present' => [['allow-plugins' => true], 'ok', []];
        yield 'invalid string' => [['allow-plugins' => [self::MANAGER => 'true']], 'review', []];
        yield 'invalid null' => [['allow-plugins' => null], 'review', []];
        yield 'missing and denied' => [['allow-plugins' => [self::INSTALLER => false]], 'review', []];
    }

    /**
     * PHPUnit 9 (Contao 4.13 and 5.3) reads annotations, PHPUnit 11 uses the attribute.
     *
     * @dataProvider rules
     */
    #[DataProvider('rules')]
    public function testOrderedProductionRules(array $config, string $state, array $missing): void
    {
        $result = ComposerPluginPermissions::inspect(['config' => $config], self::LOCK);
        self::assertSame($state, $result['state']);
        self::assertSame($missing, $result['missing']);
    }

    public function testUntrustedPluginsDoNotReceiveGrants(): void
    {
        $lock = self::LOCK;
        $lock['packages'][] = ['name' => 'contao/other-plugin', 'type' => 'composer-plugin'];
        $result = ComposerPluginPermissions::inspect([], $lock);
        self::assertSame('review', $result['state']);
        self::assertStringContainsString('contao/other-plugin', $result['message']);
        self::assertSame([], $result['missing']);
        self::assertSame('ok', ComposerPluginPermissions::inspect([], ['packages' => []])['state']);
    }

    public function testInsertsOnlyExactNamesPreservingObjectsAndExistingBytes(): void
    {
        $method = new ReflectionMethod(ComposerPluginGrant::class, 'candidate');
        foreach (['{}', '{"config":{}}', '{"config":{"allow-plugins":{}}}',
            '{"require":{},"config":{"allow-plugins":{"other/*":false,"tools/x":true},"sort-packages":true},"extra":{"message":"München"}}'] as $raw) {
            $candidate = $method->invoke(null, $raw, [self::INSTALLER, self::MANAGER]);
            $result = json_decode($candidate, false, 512, JSON_THROW_ON_ERROR);
            $rules = $result->config->{'allow-plugins'};
            self::assertTrue($rules->{self::INSTALLER});
            self::assertTrue($rules->{self::MANAGER});
            self::assertObjectNotHasProperty('*', $rules);
            self::assertSame('ok', ComposerPluginPermissions::inspect(json_decode($candidate, true), self::LOCK)['state']);
        }
        self::assertStringContainsString('"other/*":false,"tools/x":true', $candidate);
        self::assertStringContainsString('"require":{}', $candidate);
        self::assertStringContainsString('"extra":{"message":"München"}', $candidate);
    }

    public function testAmbiguousConfigurationIsNotRewritten(): void
    {
        $this->expectException(RuntimeException::class);
        (new ReflectionMethod(ComposerPluginGrant::class, 'candidate'))->invoke(null, '{"config":{"allow-plugins":{},"allow-plugins":{}}}', [self::MANAGER]);
    }
}
