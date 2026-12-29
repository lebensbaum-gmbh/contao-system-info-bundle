<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Tests\Update;

use Lebensbaum\ContaoSystemInfoBundle\Update\IsolatedAgentUpdate as Agent;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IsolatedAgentUpdateTest extends TestCase
{
    private string $dir;
    private array $base;
    private array $next;
    private array $prefix;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/maintend-agent-'.bin2hex(random_bytes(6));
        foreach (['var', 'vendor/composer', 'vendor/bin'] as $path) {
            mkdir($this->dir.'/'.$path, 0700, true);
        }
        $old = 'dev-feature/project-wide-update-plan';
        $this->base = ['packages' => [
            ['name' => Agent::PACKAGE, 'version' => $old, 'source' => ['reference' => str_repeat('a', 40)]],
            ['name' => 'contao/core-bundle', 'version' => '5.7.15'],
        ]];
        $this->next = $this->base;
        $ref = str_repeat('b', 40);
        $this->next['packages'][0] = [
            'name' => Agent::PACKAGE, 'version' => Agent::TARGET,
            'source' => ['type' => 'git', 'reference' => $ref, 'url' => 'https://github.com/lebensbaum-gmbh/contao-system-info-bundle.git'],
            'dist' => ['reference' => $ref, 'type' => 'zip', 'url' => 'https://api.github.com/repos/lebensbaum-gmbh/contao-system-info-bundle/zipball/'.$ref],
        ];
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => [Agent::PACKAGE => $old]]));
        file_put_contents($this->dir.'/composer.lock', json_encode($this->base));
        copy($this->dir.'/composer.lock', $this->dir.'/vendor/composer/installed.json');
        file_put_contents($this->dir.'/vendor/bin/contao-console', '<?php exit(0);');
        $this->prefix = [PHP_BINARY, $this->dir.'/fixture.php'];
        file_put_contents($this->dir.'/fixture.php', <<<'PHP'
<?php
if ('update' === $argv[1]) {
    if (getcwd() === __DIR__ || !in_array('--no-install', $argv, true) || in_array('--with-dependencies', $argv, true)) exit(2);
    copy(__DIR__.'/next', 'composer.lock');
    exit(0);
}
if (is_file(__DIR__.'/expect-plugin') || is_file(__DIR__.'/expect-no-plugin')) {
    $file = getenv('COMPOSER');
    $cfg = json_decode(file_get_contents($file), true);
    $allow = is_file(__DIR__.'/expect-plugin');
    if (getcwd() !== __DIR__ || $allow === in_array('--no-plugins', $argv, true)
        || is_file(dirname($file).'/auth.json')
        || ($cfg['config']['allow-plugins'] ?? null) !== ['contao-components/installer' => $allow, '*' => false]) exit(7);
}
if (in_array('--dry-run', $argv, true)) {
    if (is_file(__DIR__.'/extra')) {
        echo "Package operations: 1 install, 1 update, 0 removals\n";
    } else {
        echo "Package operations: 0 installs, 1 update, 0 removals\n";
    }
    echo "  - Upgrading lebensbaum/contao-system-info-bundle (old => new)\n";
    exit(0);
}
if (in_array('--download-only', $argv, true)) {
    if (is_file(__DIR__.'/bad-auth')) { fwrite(STDERR, 'Bad credentials'); exit(1); }
    exit(0);
}
if ('install' !== $argv[1] || !is_file('var/maintenance.html')) exit(3);
touch('started');
if (is_file('fail')) exit(4);
copy('composer.lock', 'vendor/composer/installed.json');
PHP);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function runPlan(?string $hash = null): array
    {
        file_put_contents($this->dir.'/next', json_encode($this->next));
        return Agent::run($this->dir, $this->prefix, PHP_BINARY, $hash);
    }

    public function testInstallerPermissionIsTemporaryAndDoesNotChangeLocalAuth(): void
    {
        file_put_contents($this->dir.'/auth.json', 'private');
        file_put_contents($this->dir.'/next', json_encode($this->next));
        touch($this->dir.'/expect-plugin');
        $plan = Agent::run($this->dir, $this->prefix, PHP_BINARY, null, true, true);
        Agent::run($this->dir, $this->prefix, PHP_BINARY, $plan['hash'], true, true);
        self::assertSame('private', file_get_contents($this->dir.'/auth.json'));
        self::assertStringNotContainsString('allow-plugins', file_get_contents($this->dir.'/composer.json'));
        self::assertSame([], glob($this->dir.'/var/.agent-*'));
    }

    public function testExistingProjectRulesApplyOnlyToTheContaoInstallerInFirstMatchOrder(): void
    {
        $name = 'contao-components/installer';
        foreach ([
            [true, true],
            [[$name => true, '*' => false], true],
            [['contao-components/*' => true, '*' => false], true],
            [['other/plugin' => true, 'contao-*/*' => true], true],
            [[$name => false, '*' => true], false],
            [['contao-components/*' => false, $name => true], false],
            [['*' => false, $name => true], false],
            [['contao/manager-plugin' => true], false],
            [['contao-components/installe?' => true], false],
            [false, false],
        ] as [$rules, $expected]) {
            $project = json_decode(file_get_contents($this->dir.'/composer.json'), true);
            $project['config']['allow-plugins'] = $rules;
            $json = json_encode($project, JSON_THROW_ON_ERROR);
            file_put_contents($this->dir.'/composer.json', $json);
            $marker = $this->dir.($expected ? '/expect-plugin' : '/expect-no-plugin');
            touch($marker);
            self::assertFalse($this->runPlan()['current']);
            self::assertSame($json, file_get_contents($this->dir.'/composer.json'));
            self::assertFileDoesNotExist($this->dir.'/started');
            unlink($marker);
        }
    }

    public function testTemporaryInstallerOptionCannotOverrideAnExplicitDenial(): void
    {
        $project = json_decode(file_get_contents($this->dir.'/composer.json'), true);
        $project['config']['allow-plugins'] = ['contao-components/*' => false];
        file_put_contents($this->dir.'/composer.json', json_encode($project, JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/next', json_encode($this->next));
        touch($this->dir.'/expect-no-plugin');
        self::assertFalse(Agent::run($this->dir, $this->prefix, PHP_BINARY, null, true)['current']);
        self::assertFileDoesNotExist($this->dir.'/started');
    }

    public function testApprovedAgentOnlyInstall(): void
    {
        $plan = $this->runPlan();
        self::assertFileDoesNotExist($this->dir.'/started');
        self::assertSame(json_encode($this->base), file_get_contents($this->dir.'/composer.lock'));
        $this->runPlan($plan['hash']);
        self::assertSame(json_encode($this->next), file_get_contents($this->dir.'/vendor/composer/installed.json'));
        self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        self::assertSame([], glob($this->dir.'/var/.agent-*'));
    }

    public function testGroupPermissionDoesNotOverrideAnAdditionalComponentOperation(): void
    {
        $project = json_decode(file_get_contents($this->dir.'/composer.json'), true);
        $project['config']['allow-plugins'] = ['contao-components/*' => true];
        $json = json_encode($project, JSON_THROW_ON_ERROR);
        file_put_contents($this->dir.'/composer.json', $json);
        touch($this->dir.'/expect-plugin');
        touch($this->dir.'/extra');
        $this->expectExceptionMessage('nicht auf den Agenten begrenzt');
        try {
            $this->runPlan();
        } finally {
            self::assertFileDoesNotExist($this->dir.'/started');
            self::assertSame($json, file_get_contents($this->dir.'/composer.json'));
            self::assertSame(json_encode($this->base), file_get_contents($this->dir.'/composer.lock'));
            self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        }
    }

    public function testMirrorPlanWith115UpdatesAndOneInstallCannotReachInstallation(): void
    {
        for ($i = 0; $i < 114; ++$i) {
            $this->base['packages'][] = ['name' => 'acme/package'.$i, 'version' => '1.0'];
            $this->next['packages'][] = ['name' => 'acme/package'.$i, 'version' => '1.1'];
        }
        $this->next['packages'][] = ['name' => 'spomky-labs/aes-key-wrap', 'version' => '7.0.1'];
        file_put_contents($this->dir.'/composer.lock', json_encode($this->base));
        copy($this->dir.'/composer.lock', $this->dir.'/vendor/composer/installed.json');
        $this->expectExceptionMessage('Weitere Pakete');
        try {
            $this->runPlan();
        } finally {
            self::assertFileDoesNotExist($this->dir.'/started');
            self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
            self::assertSame(json_encode($this->base), file_get_contents($this->dir.'/composer.lock'));
        }
    }

    public function testForeignCommitAndRemovalAndAdditionalDevDependencyAreRejected(): void
    {
        $other = $removed = $dev = $foreign = $this->next;
        $other['packages'][1]['source']['reference'] = str_repeat('e', 40);
        unset($removed['packages'][1]);
        $dev['packages-dev'][] = ['name' => 'test/extra', 'version' => '1'];
        $foreign['packages'][0]['dist']['url'] = 'https://example.test/other.zip';
        foreach ([$other, $removed, $dev, $foreign] as $change) {
            try {
                Agent::compare($this->base, $change);
                self::fail('Unsafe plan accepted');
            } catch (RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }

    public function testDiagnosticNamesFailedFieldsWithoutDisclosingCredentials(): void
    {
        $agent = &$this->next['packages'][0];
        $agent['source']['url'] = 'git@github.com:lebensbaum-gmbh/contao-system-info-bundle.git';
        $agent['dist']['reference'] = str_repeat('c', 40);
        $agent['dist']['url'] = 'https://private-token@example.test/test.zip?secret=hidden';
        try {
            Agent::compare($this->base, $this->next);
            self::fail('Untrusted metadata accepted');
        } catch (RuntimeException $error) {
            self::assertSame('Fehler bei der Agentenprüfung für Git-Quelle (SSH statt HTTPS), Archiv-Commit, GitHub-Archivadresse.', $error->getMessage());
        }
    }

    public function testMissingArchiveReportsAllArchiveFields(): void
    {
        unset($this->next['packages'][0]['dist']);
        $this->expectExceptionMessage('Archiv-Commit, Archivtyp (zip), GitHub-Archivadresse');
        Agent::compare($this->base, $this->next);
    }

    public function testCommitDriftRejectsApproval(): void
    {
        $plan = $this->runPlan();
        $this->next = json_decode(str_replace(str_repeat('b', 40), str_repeat('c', 40), json_encode($this->next)), true);
        $this->expectExceptionMessage('Kein identischer');
        try {
            $this->runPlan($plan['hash']);
        } finally {
            self::assertFileDoesNotExist($this->dir.'/started');
            self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        }
    }

    public function testRejectedDownloadLeavesProjectOnlineAndUnchanged(): void
    {
        $plan = $this->runPlan();
        touch($this->dir.'/bad-auth');
        $this->expectExceptionMessage('GitHub-Anmeldung abgelehnt');
        try {
            $this->runPlan($plan['hash']);
        } finally {
            self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
            self::assertFileDoesNotExist($this->dir.'/started');
            self::assertSame(json_encode($this->base), file_get_contents($this->dir.'/composer.lock'));
        }
    }

    public function testAdditionalInstallDespiteCleanLockDiffIsBlocked(): void
    {
        touch($this->dir.'/extra');
        $this->expectExceptionMessage('nicht auf den Agenten begrenzt');
        try {
            $this->runPlan();
        } finally {
            self::assertFileDoesNotExist($this->dir.'/started');
            self::assertFileDoesNotExist($this->dir.'/var/maintenance.html');
        }
    }

    public function testLateFailureKeepsProtection(): void
    {
        $plan = $this->runPlan();
        touch($this->dir.'/fail');
        $this->expectExceptionMessage('Composer konnte');
        try {
            $this->runPlan($plan['hash']);
        } finally {
            self::assertFileExists($this->dir.'/started');
            self::assertFileExists($this->dir.'/var/maintenance.html');
        }
    }

    public function testMissingBackupRejected(): void
    {
        $this->expectException(RuntimeException::class);
        Agent::backup($this->dir, str_repeat('a', 32), str_repeat('b', 32));
    }
}
