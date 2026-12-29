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
        $app = new Application('TrustNode Community Edition', '2.0.0');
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
            '--format' => 'json,html',
            '--output' => $this->reportDir,
            '--fail-on' => 'high',
        ]);
        $this->assertSame(1, $scan1->getStatusCode());
        $this->assertStringNotContainsString($fakeAws, $scan1->getDisplay());

        $jsonFiles = glob($this->reportDir . '/*.json');
        $htmlFiles = glob($this->reportDir . '/*.html');
        $this->assertCount(1, $jsonFiles);
        $this->assertCount(1, $htmlFiles);

        $jsonRaw = file_get_contents($jsonFiles[0]);
        $htmlRaw = file_get_contents($htmlFiles[0]);
        $this->assertStringNotContainsString($fakeAws, $jsonRaw);
        $this->assertStringNotContainsString($fakeAws, $htmlRaw);

        $data1 = json_decode($jsonRaw, true);
        $this->assertSame(2, $data1['findings_count']);
        $this->assertSame(2, $data1['lifecycle_counts']['new']);

        // Second scan unchanged: findings are RECURRING
        $scan2 = new CommandTester($app->find('scan'));
        $scan2->execute([
            'target' => $this->fixtureDir,
            '--format' => 'json',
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
            '--format' => 'json',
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
            '--format' => 'json',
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
