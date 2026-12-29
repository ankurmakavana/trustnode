<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TrustNode\Cli\Core\Storage\LocalStore;

#[AsCommand(name: 'history', description: 'List earlier scans stored locally')]
class HistoryCommand extends Command
{
    public function __construct(private ?LocalStore $store = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Maximum number of scans to show', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, (int) $input->getOption('limit'));

        try {
            $store = $this->store ?? new LocalStore();
            $scans = $store->listScans($limit);
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to read scan history: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (empty($scans)) {
            $output->writeln('No scans recorded yet. Run: trustnode scan <url or folder>');
            return Command::SUCCESS;
        }

        $output->writeln(sprintf('%-5s %-22s %-8s %-9s %-10s %s', 'ID', 'Completed (UTC)', 'Files', 'Findings', 'C/H/M/L', 'Target'));
        $output->writeln(str_repeat('-', 90));

        foreach ($scans as $scan) {
            $sev = $scan['severity_counts'] ?? [];
            $breakdown = sprintf(
                '%d/%d/%d/%d',
                (int) ($sev['critical'] ?? 0),
                (int) ($sev['high'] ?? 0),
                (int) ($sev['medium'] ?? 0),
                (int) ($sev['low'] ?? 0)
            );
            $completed = isset($scan['completed_at']) ? substr((string) $scan['completed_at'], 0, 19) . 'Z' : '-';
            $output->writeln(sprintf(
                '%-5d %-22s %-8d %-9d %-10s %s',
                (int) $scan['id'],
                $completed,
                (int) ($scan['files_scanned'] ?? 0),
                (int) ($scan['findings_count'] ?? 0),
                $breakdown,
                (string) $scan['target']
            ));
        }

        return Command::SUCCESS;
    }
}
