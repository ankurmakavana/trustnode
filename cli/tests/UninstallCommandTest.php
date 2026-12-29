<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use TrustNode\Cli\Commands\UninstallCommand;
use TrustNode\Cli\Core\Storage\LocalStore;

final class UninstallCommandTest extends TestCase
{
    private string $home;
    private array $original = [];

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/trustnode-test-' . bin2hex(random_bytes(8));
        mkdir($this->home, 0700);
        foreach (['HOME' => $this->home, 'TRUSTNODE_HOME' => $this->home . '/.trustnode'] as $key => $value) {
            $this->original[$key] = getenv($key);
            putenv("$key=$value");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isLink() || $file->isFile() ? unlink($file->getPathname()) : rmdir($file->getPathname());
        }
        rmdir($this->home);
    }

    public function test_confirmation_and_selective_removal(): void
    {
        (new LocalStore())->init();
        $cache = LocalStore::defaultCacheDir();
        mkdir($cache, 0700, true);
        $entry = $cache . '/osv_' . md5('fixture') . '.json';
        file_put_contents($entry, '{}');
        file_put_contents($cache . '/personal.json', '{}');
        $tester = new CommandTester(new UninstallCommand());
        $tester->setInputs(['no']);
        $tester->execute([]);
        $this->assertFileExists(LocalStore::defaultDbPath());
        $this->assertFileExists($entry);

        $this->assertSame(0, $tester->execute(['--yes' => true]));
        $this->assertFileDoesNotExist(LocalStore::defaultDbPath());
        $this->assertFileDoesNotExist($entry);
        $this->assertFileExists($cache . '/personal.json');
        $this->assertSame(0, $tester->execute(['--yes' => true]));
    }

    public function test_unrecognized_database_is_preserved(): void
    {
        mkdir(LocalStore::defaultHomeDir());
        $db = LocalStore::defaultDbPath();
        (new \PDO('sqlite:' . $db))->exec('CREATE TABLE personal (id INTEGER)');
        $tester = new CommandTester(new UninstallCommand());
        $this->assertSame(1, $tester->execute(['--yes' => true]));
        $this->assertFileExists($db);
    }
}
