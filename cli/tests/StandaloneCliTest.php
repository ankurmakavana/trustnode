<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TrustNode\Cli\Commands\HistoryCommand;
use TrustNode\Cli\Commands\SetupCommand;
use TrustNode\Cli\Commands\StandaloneDoctorCommand;
use TrustNode\Cli\Commands\StandaloneScanCommand;
use TrustNode\Cli\Core\Fetch\GitHubArchiveFetcher;
use TrustNode\Cli\Core\Storage\LocalStore;

class StandaloneCliTest extends TestCase
{
    private string $tempDir;
    private string $homeDir;
    private string $reportDir;
    private string $fixtureDir;
    private LocalStore $store;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tn_standalone_test_' . bin2hex(random_bytes(6));
        $this->homeDir = $this->tempDir . DIRECTORY_SEPARATOR . 'home';
        $this->reportDir = $this->tempDir . DIRECTORY_SEPARATOR . 'reports';
        $this->fixtureDir = $this->tempDir . DIRECTORY_SEPARATOR . 'fixture';
        mkdir($this->fixtureDir, 0700, true);
        putenv('TRUSTNODE_HOME=' . $this->homeDir);

        $this->store = new LocalStore($this->homeDir . DIRECTORY_SEPARATOR . 'trustnode.db');
    }

    protected function tearDown(): void
    {
        putenv('TRUSTNODE_HOME');
        GitHubArchiveFetcher::removeDirectory($this->tempDir);
    }

    private function createApp(): Application
    {
        $app = new Application('TrustNode', '2.0.0');
        $app->add(new SetupCommand($this->store));
        $app->add(new StandaloneScanCommand(null, $this->store));
        $app->add(new HistoryCommand($this->store));
        $app->add(new StandaloneDoctorCommand($this->store));
        return $app;
    }

    public function test_setup_and_doctor_succeed_without_server(): void
    {
        $app = $this->createApp();

        $setup = new CommandTester($app->find('setup'));
        $setup->execute([]);
        $this->assertSame(0, $setup->getStatusCode());
        $this->assertFileExists($this->store->getDbPath());

        $doctor = new CommandTester($app->find('doctor'));
        $doctor->execute([]);
        $this->assertSame(0, $doctor->getStatusCode());
        $this->assertStringContainsString('All required checks passed.', $doctor->getDisplay());
    }

    public function test_scan_local_fixture_writes_redacted_reports_and_tracks_lifecycle(): void
    {
        $fakeAws = 'AKIAFAKEFAKEFAKEFAKE';
        file_put_contents(
            $this->fixtureDir . '/app.php',
            "<?php\n\$id = \$_GET['id'];\n\$q = \"SELECT * FROM users WHERE id = \" . \$id;\n\$aws = \"{$fakeAws}\";\n"
        );

        $app = $this->createApp();

        // First scan: findings are NEW, --fail-on=high returns exit 1
        $scan1 = new CommandTester($app->find('scan'));
        $scan1->execute([
            'target' => $this->fixtureDir,
            '--output' => $this->reportDir,
            '--fail-on' => 'high',
        ]);
        $this->assertSame(1, $scan1->getStatusCode());
        $this->assertStringNotContainsString($fakeAws, $scan1->getDisplay());

        $files = glob($this->reportDir . '/*');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.pdf', $files[0]);
        $pdf = file_get_contents($files[0]);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString($fakeAws, $pdf);

        $data1 = $this->store->listScans()[0];
        $this->assertSame(2, $data1['findings_count']);
        $this->assertSame(2, $data1['lifecycle_counts']['new']);

        // Second scan unchanged: findings are RECURRING
        $scan2 = new CommandTester($app->find('scan'));
        $scan2->execute([
            'target' => $this->fixtureDir,
            '--format' => 'pdf',
            '--output' => $this->reportDir,
        ]);
        $this->assertSame(0, $scan2->getStatusCode());
        $scans = $this->store->listScans();
        $this->assertCount(2, $scans);
        $this->assertSame(2, $scans[0]['lifecycle_counts']['recurring']);

        // Third scan after removing secret: 1 recurring, 1 resolved
        file_put_contents(
            $this->fixtureDir . '/app.php',
            "<?php\n\$id = \$_GET['id'];\n\$q = \"SELECT * FROM users WHERE id = \" . \$id;\n"
        );
        $scan3 = new CommandTester($app->find('scan'));
        $scan3->execute([
            'target' => $this->fixtureDir,
            '--format' => 'pdf',
            '--output' => $this->reportDir,
        ]);
        $this->assertSame(0, $scan3->getStatusCode());
        $latest = $this->store->listScans()[0];
        $this->assertSame(1, $latest['lifecycle_counts']['recurring']);
        $this->assertSame(1, $latest['lifecycle_counts']['resolved']);

        // Fourth scan after reintroducing secret: 1 recurring, 1 regression
        file_put_contents(
            $this->fixtureDir . '/app.php',
            "<?php\n\$id = \$_GET['id'];\n\$q = \"SELECT * FROM users WHERE id = \" . \$id;\n\$aws = \"{$fakeAws}\";\n"
        );
        $scan4 = new CommandTester($app->find('scan'));
        $scan4->execute([
            'target' => $this->fixtureDir,
            '--format' => 'pdf',
            '--output' => $this->reportDir,
        ]);
        $this->assertSame(0, $scan4->getStatusCode());
        $latest4 = $this->store->listScans()[0];
        $this->assertSame(1, $latest4['lifecycle_counts']['regression']);

        // Secret never stored in SQLite database file
        $dbRaw = file_get_contents($this->store->getDbPath());
        $this->assertStringNotContainsString($fakeAws, $dbRaw);

        // History lists scans
        $history = new CommandTester($app->find('history'));
        $history->execute([]);
        $this->assertSame(0, $history->getStatusCode());
        $this->assertStringContainsString($this->fixtureDir, $history->getDisplay());
    }

    public function test_local_history_and_legacy_command_syntax(): void
    {
        $run = function (array $args, int $expected = 0): string {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/bin/trustnode', ...$args],
                [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
                $pipes,
                $this->tempDir,
                ['TRUSTNODE_HOME' => $this->tempDir . '/isolated'] + getenv()
            );
            fclose($pipes[0]);
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame($expected, proc_close($process), $result);
            return $result;
        };

        foreach (['start', 'stop', 'restart'] as $name) {
            self::assertStringContainsString('foreground', $run([$name]));
        }
        self::assertStringContainsString('No scans', $run(['status']));
        $run(['scan', 'status', '99'], 1);
        $run(['report', 'status'], 2);
        file_put_contents($this->fixtureDir . '/example.php', '<?php echo 42;');
        $run(['scan', $this->fixtureDir, '--output', $this->reportDir]);
        self::assertSame($run(['history']), $run(['scan', 'list']));
        self::assertStringContainsString('completed', $run(['scan', 'status', '1']));
        self::assertStringContainsString('Scan #1', $run(['findings']));
        self::assertStringContainsString('Scan #1', $run(['findings', '1']));
        self::assertStringContainsString('Latest ID', $run(['repositories']));
        $pdf = glob($this->reportDir . '/*.pdf')[0];
        self::assertStringContainsString(basename($pdf), $run(['report', '1']));
        self::assertStringContainsString('Report ready', $run(['report', 'status', '1']));
        $copy = $this->tempDir . '/review copy.pdf';
        $run(['report', 'download', '1', '-o', $copy]);
        self::assertFileEquals($pdf, $copy);
        $run(['report', 'download', '1', '-o', $copy], 1);
        unlink($pdf);
        $run(['report', 'status', '1'], 1);
        self::assertFileExists($copy);
    }

    public function test_invalid_target_exits_2(): void
    {
        $app = $this->createApp();
        $scan = new CommandTester($app->find('scan'));
        $scan->execute(['target' => '/nonexistent/path/that/does/not/exist']);
        $this->assertSame(2, $scan->getStatusCode());
    }

    public function test_missing_token_env_exits_2(): void
    {
        $app = $this->createApp();
        $scan = new CommandTester($app->find('scan'));
        $scan->execute([
            'target' => 'https://github.com/ankurmakavana/trustnode',
            '--token-env' => 'TRUSTNODE_DEFINITELY_UNSET_TOKEN',
        ]);
        $this->assertSame(2, $scan->getStatusCode());
        $this->assertStringContainsString('not set or empty', $scan->getDisplay());
    }
}
