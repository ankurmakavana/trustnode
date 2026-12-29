<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use TrustNode\Cli\Commands\UpdateCommand;
use TrustNode\Cli\Core\Fetch\GitHubArchiveFetcher;

final class UpdateCommandTest extends TestCase
{
    private string $dir;

    private function git(string $repo, string ...$args): void
    {
        $process = proc_open(['git', '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid', ...$args], [], $pipes, $repo);
        self::assertSame(0, proc_close($process));
    }

    protected function tearDown(): void
    {
        GitHubArchiveFetcher::removeDirectory($this->dir);
    }

    public static function branches(): array
    {
        return [['main'], ['master']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('branches')]
    public function test_check_and_safe_install_from_local_origin(string $branch): void
    {
        $this->dir = sys_get_temp_dir() . '/tn-update-' . bin2hex(random_bytes(6));
        $origin = $this->dir . '/origin';
        $local = $this->dir . '/installed copy';
        mkdir($origin . '/cli', 0700, true);
        $this->git($origin, 'init', '-q', '-b', $branch);
        file_put_contents($origin . '/cli/composer.json', '{"name":"trustnode/fixture","require":{"php":">=8.2"}}');
        file_put_contents($origin . '/README.md', 'original');
        $this->git($origin, 'add', '.');
        $this->git($origin, 'commit', '-qm', 'initial');
        $this->git($origin, 'clone', '-q', '.', $local);
        $tester = new CommandTester(new UpdateCommand($local));
        self::assertSame(0, $tester->execute(['--check' => true]));
        self::assertStringContainsString('up to date', $tester->getDisplay());

        file_put_contents($origin . '/README.md', 'updated');
        $this->git($origin, 'commit', '-qam', 'update');
        self::assertSame(0, $tester->execute(['--check' => true]));
        self::assertStringContainsString('Update available', $tester->getDisplay());
        self::assertSame('original', file_get_contents($local . '/README.md'));

        file_put_contents($local . '/README.md', 'personal edit');
        self::assertSame(1, $tester->execute([]));
        self::assertSame('personal edit', file_get_contents($local . '/README.md'));
        $this->git($local, 'restore', 'README.md');
        self::assertSame(0, $tester->execute([]));
        self::assertSame('updated', file_get_contents($local . '/README.md'));
        self::assertFileExists($local . '/cli/vendor/autoload.php');
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('up to date', $tester->getDisplay());

        file_put_contents($local . '/README.md', 'local commit');
        $this->git($local, 'commit', '-qam', 'local work');
        file_put_contents($origin . '/README.md', 'new upstream change');
        $this->git($origin, 'commit', '-qam', 'upstream work');
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Local commits', $tester->getDisplay());
        self::assertSame('local commit', file_get_contents($local . '/README.md'));

        $this->git($local, 'switch', '-qc', 'work');
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('Switch', $tester->getDisplay());
    }
}
