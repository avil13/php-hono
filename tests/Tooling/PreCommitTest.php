<?php

declare(strict_types=1);

namespace PhpHono\Tests\Tooling;

use Testo\Assert;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
final class PreCommitTest
{
    private Repository $repository;

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[BeforeTest]
    private function setUp(): void
    {
        $this->repository = new Repository();
    }

    // @phpstan-ignore method.unused (Invoked by Testo.)
    #[AfterTest]
    private function tearDown(): void
    {
        $this->repository->remove();
    }

    public function testPartialStagingChecksIndexAndPreservesBothCopies(): void
    {
        $repo = $this->repository;
        $repo->write('src/example.php', '<?php // BAD');
        $repo->run(['git', 'add', 'src/example.php']);
        $repo->write('src/example.php', '<?php // repaired, not staged');
        $before = file_get_contents($repo->path . '/.git/index');
        Assert::notSame($repo->check()['code'], 0);
        Assert::same(file_get_contents($repo->path . '/.git/index'), $before);
        Assert::same(file_get_contents($repo->path . '/src/example.php'), '<?php // repaired, not staged');
        Assert::same(glob($repo->path . '/tmp/*'), []);

        $repo->run(['git', 'add', 'src/example.php']);
        $repo->write('src/example.php', '<?php // BAD, not staged');
        $before = file_get_contents($repo->path . '/.git/index');
        $result = $repo->check();
        Assert::same($result['code'], 0, $result['output']);
        Assert::same(file_get_contents($repo->path . '/.git/index'), $before);
        Assert::same(file_get_contents($repo->path . '/src/example.php'), '<?php // BAD, not staged');
        Assert::same(glob($repo->path . '/tmp/*'), []);
    }

    public function testStagedConfigRenameDeletionAndPathsWithSpaces(): void
    {
        $repo = $this->repository;
        $repo->run(['git', 'mv', 'src/example.php', 'src/with spaces.php']);
        $repo->write('src/deleted.php', '<?php // BAD');
        $repo->run(['git', 'add', 'src/deleted.php']);
        $repo->run(['git', 'rm', '--force', 'src/deleted.php']);
        $repo->write('src/deleted.php', '<?php // BAD, untracked');
        Assert::same($repo->check()['code'], 0);

        $repo->write('mago.toml', "version = \"0.0.0\"\n");
        $repo->run(['git', 'add', 'mago.toml']);
        $repo->write('mago.toml', "version = \"1.59.0\"\n");
        Assert::notSame($repo->check()['code'], 0);
        Assert::same(glob($repo->path . '/tmp/*'), []);
    }

    public function testMissingBinaryFailsWithoutDownloading(): void
    {
        $repo = $this->repository;
        unlink($repo->path . '/' . Repository::binaryPath());
        $result = $repo->check();
        Assert::notSame($result['code'], 0);
        Assert::string($result['output'])->contains('Prepared Mago binary missing');
        Assert::false(file_exists($repo->path . '/' . Repository::binaryPath()));
        Assert::same(glob($repo->path . '/tmp/*'), []);
    }

    public function testOnlyTheCurrentPlatformBinaryIsExecuted(): void
    {
        $repo = $this->repository;
        $wrong = 'vendor/carthage-software/mago/composer/bin/1.59.0/mago-1.59.0-000-other-platform/mago';
        $repo->write($wrong, "#!/bin/sh\nexit 89\n");
        chmod($repo->path . '/' . $wrong, permissions: 0o755);
        Assert::same($repo->check()['code'], 0);
        unlink($repo->path . '/' . Repository::binaryPath());
        $result = $repo->check();
        Assert::notSame($result['code'], 0);
        Assert::string($result['output'])->contains('Prepared Mago binary missing');
    }

    public function testActualGitCommitRunsHookAgainstIndexWithoutComposer(): void
    {
        $repo = $this->repository;
        $commit = [
            'git',
            '-c',
            'core.hooksPath=.githooks',
            '-c',
            'user.name=Hook Test',
            '-c',
            'user.email=hook@example.test',
            'commit',
            '--quiet',
            '-m',
            'Verify staged hook',
        ];
        $repo->write('src/example.php', '<?php // BAD staged');
        $repo->run(['git', 'add', 'src/example.php']);
        $repo->write('src/example.php', '<?php // repaired working tree');
        Assert::notSame($repo->run($commit)['code'], 0);
        $repo->run(['git', 'add', 'src/example.php']);
        $repo->write('src/example.php', '<?php // BAD unstaged');
        $result = $repo->run($commit);
        Assert::same($result['code'], 0, $result['output']);
        Assert::same($repo->run(['git', 'show', 'HEAD:src/example.php'])['output'], '<?php // repaired working tree');
        Assert::same(file_get_contents($repo->path . '/src/example.php'), '<?php // BAD unstaged');
    }

    public function testInstallerPreservesExistingHooks(): void
    {
        $repo = $this->repository;
        $command = [PHP_BINARY, dirname(__DIR__, levels: 2) . '/tools/install-hooks.php'];
        $repo->run(['git', 'config', '--local', 'core.hooksPath', 'custom-hooks']);
        Assert::notSame($repo->run($command)['code'], 0);
        Assert::same($repo->run(['git', 'config', '--get', 'core.hooksPath'])['output'], "custom-hooks\n");
        $repo->run(['git', 'config', '--local', '--unset', 'core.hooksPath']);
        $repo->write('.git/hooks/pre-commit', 'existing hook');
        Assert::notSame($repo->run($command)['code'], 0);
        Assert::same(file_get_contents($repo->path . '/.git/hooks/pre-commit'), 'existing hook');
        unlink($repo->path . '/.git/hooks/pre-commit');
        Assert::same($repo->run($command)['code'], 0);
        Assert::same($repo->run(['git', 'config', '--get', 'core.hooksPath'])['output'], ".githooks\n");
        Assert::true(is_executable($repo->path . '/.githooks/pre-commit'));
    }
}
