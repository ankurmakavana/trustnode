<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use TrustNode\Cli\Core\Fetch\GitHubArchiveFetcher;
use TrustNode\Cli\Core\Report\ReportWriter;
use TrustNode\Cli\Core\RepositoryScanner;
use TrustNode\Cli\Core\Storage\LocalStore;
use TrustNode\Cli\Core\Vulnerability\OsvApiClient;

#[AsCommand(name: 'scan', description: 'Scan a GitHub repository URL or local folder and write a report')]
class StandaloneScanCommand extends Command
{
    public const EXIT_CLEAN = 0;
    public const EXIT_FINDINGS = 1;
    public const EXIT_ERROR = 2;

    private const SEVERITY_RANK = [
        'info' => 1,
        'low' => 2,
        'medium' => 3,
        'high' => 4,
        'critical' => 5,
    ];

    public function __construct(
        private ?RepositoryScanner $scanner = null,
        private ?LocalStore $store = null,
        private ?GitHubArchiveFetcher $fetcher = null,
        private ?ReportWriter $reportWriter = null
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::REQUIRED, 'GitHub URL, local folder, list or status <id>')
            ->addArgument('scan_id', InputArgument::OPTIONAL, 'Scan ID for scan status <id>')
            ->addOption('token-env', null, InputOption::VALUE_REQUIRED, 'Environment variable containing a GitHub token for private repositories')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'Exit 1 if findings exist at or above severity (low|medium|high|critical)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report format (pdf)', 'pdf')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Report output directory', 'trustnode-reports');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = (string) $input->getArgument('target');
        $id = $input->getArgument('scan_id');
        if ($target === 'list' && $id === null) {
            return (new HistoryCommand($this->store))->run(new ArrayInput([]), $output);
        }
        if ($target === 'status' && $id !== null) {
            return (new LocalHistoryCommand('status', $this->store))->run(new ArrayInput(['id' => $id]), $output);
        }
        if ($id !== null) {
            $output->writeln('<error>Expected scan <target>, scan list or scan status <id>.</error>');
            return self::EXIT_ERROR;
        }
        $failOn = $input->getOption('fail-on');
        if ($failOn !== null) {
            $failOn = strtolower(trim((string) $failOn));
            if (!isset(self::SEVERITY_RANK[$failOn])) {
                $output->writeln("<error>Invalid --fail-on value '{$failOn}'. Use low, medium, high, or critical.</error>");
                return self::EXIT_ERROR;
            }
        }

        if (strtolower(trim((string) $input->getOption('format'))) !== 'pdf') {
            $output->writeln('<error>Only PDF reports are supported. Use --format=pdf.</error>');
            return self::EXIT_ERROR;
        }

        $outputDir = (string) $input->getOption('output');
        $startedAt = gmdate('c');
        $startTime = microtime(true);

        $tempDir = null;
        $commitSha = null;
        $targetType = 'local';
        $canonicalTarget = $target;
        $repoUrl = '';

        try {
            // Stage 1: Fetch / resolve target
            if (is_dir($target)) {
                $workspacePath = realpath($target) ?: $target;
                $canonicalTarget = $workspacePath;
                $output->writeln("[1/4] Local folder: {$workspacePath}");
            } elseif (GitHubArchiveFetcher::isGitHubUrl($target)) {
                $targetType = 'github';
                $token = $this->resolveToken($input, $output);
                $output->writeln('[1/4] Downloading repository archive from GitHub...');
                $fetcher = $this->fetcher ?? new GitHubArchiveFetcher();
                $fetched = $fetcher->fetch($target, $token);
                $workspacePath = $fetched['path'];
                $tempDir = $workspacePath;
                $commitSha = $fetched['commit_sha'];
                $canonicalTarget = $fetched['canonical_url'];
                $repoUrl = $fetched['canonical_url'];
            } else {
                $output->writeln("<error>Target is neither an existing folder nor a supported GitHub URL: {$target}</error>");
                return self::EXIT_ERROR;
            }

            // Stage 2: Scan files & dependencies
            $output->writeln('[2/4] Scanning files and dependencies...');
            $scanner = $this->scanner ?? new RepositoryScanner(
                null,
                new OsvApiClient(null, LocalStore::defaultCacheDir())
            );

            $lastPrinted = 0;
            $findings = $scanner->scan($workspacePath, $repoUrl, function (int $scanned, int $total, int $found) use ($output, &$lastPrinted, $startTime): void {
                if ($scanned === $total || $scanned - $lastPrinted >= 25) {
                    $elapsed = gmdate('i:s', (int) round(microtime(true) - $startTime));
                    $output->writeln(sprintf('[2/4] Scanning files   %d/%d   findings: %d   %s', $scanned, $total, $found, $elapsed));
                    $lastPrinted = $scanned;
                }
            });
            $stats = $scanner->getLastStats();

            if (!empty($stats['checks_failed'])) {
                $output->writeln('<comment>WARNING: Dependency vulnerability check could not be fully completed (do NOT treat missing dependency findings as clean):</comment>');
                foreach ($stats['checks_failed'] as $err) {
                    $output->writeln("<comment>  - {$err}</comment>");
                }
            }

            // Stage 3: Save to SQLite store
            $output->writeln('[3/4] Saving scan results locally...');
            $completedAt = gmdate('c');
            $store = $this->store ?? new LocalStore();
            $scanRecord = $store->recordScan(
                $canonicalTarget,
                $targetType,
                $findings,
                $stats,
                $startedAt,
                $completedAt,
                $commitSha
            );

            // Stage 4: Write reports
            $output->writeln('[4/4] Writing PDF report...');
            $scanRecord['version'] = $this->getApplication()?->getVersion() ?? '2.0.0';
            $writer = $this->reportWriter ?? new ReportWriter();
            $reportPaths = $writer->write($scanRecord, $outputDir);
            $store->saveReportPath((int) $scanRecord['id'], $reportPaths[0]);

            $sev = $scanRecord['severity_counts'];
            $output->writeln('');
            $output->writeln("Scan #{$scanRecord['id']} completed.");
            $output->writeln(sprintf(
                'Files scanned: %d   Findings: %d (critical: %d, high: %d, medium: %d, low: %d, info: %d)',
                $scanRecord['files_scanned'],
                $scanRecord['findings_count'],
                $sev['critical'],
                $sev['high'],
                $sev['medium'],
                $sev['low'],
                $sev['info']
            ));
            foreach ($reportPaths as $path) {
                $output->writeln("Report: {$path}");
            }

            if ($failOn !== null) {
                $threshold = self::SEVERITY_RANK[$failOn];
                foreach ($scanRecord['findings'] as $f) {
                    $rank = self::SEVERITY_RANK[strtolower((string) ($f['severity'] ?? 'info'))] ?? 1;
                    if ($rank >= $threshold) {
                        return self::EXIT_FINDINGS;
                    }
                }
            }

            return self::EXIT_CLEAN;
        } catch (\Throwable $e) {
            $output->writeln('<error>Scan failed: ' . $e->getMessage() . '</error>');
            return self::EXIT_ERROR;
        } finally {
            if ($tempDir !== null) {
                GitHubArchiveFetcher::removeDirectory($tempDir);
            }
        }
    }

    private function resolveToken(InputInterface $input, OutputInterface $output): ?string
    {
        $tokenEnv = $input->getOption('token-env');
        if ($tokenEnv !== null && $tokenEnv !== '') {
            $val = getenv((string) $tokenEnv);
            if ($val === false || $val === '') {
                throw new \RuntimeException("Environment variable '{$tokenEnv}' is not set or empty.");
            }
            return $val;
        }

        // Only prompt if explicitly interactive and no env var passed
        if ($input->isInteractive() && function_exists('stream_isatty') && @stream_isatty(STDIN)) {
            $envDefault = getenv('GITHUB_TOKEN');
            if (is_string($envDefault) && $envDefault !== '') {
                return $envDefault;
            }
            return null;
        }

        return null;
    }

    protected function promptForToken(InputInterface $input, OutputInterface $output): ?string
    {
        $helper = $this->getHelper('question');
        $question = new Question('GitHub token (leave blank for public repo): ');
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $token = $helper->ask($input, $output, $question);
        return is_string($token) && $token !== '' ? $token : null;
    }
}
