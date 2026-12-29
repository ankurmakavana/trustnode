<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TrustNode\Cli\Core\Storage\LocalStore;

final class LocalHistoryCommand extends Command
{
    public function __construct(string $name, private ?LocalStore $store = null)
    {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        switch ($this->getName()) {
            case 'repositories':
                $this->setDescription('List previously scanned folders and repositories');
                break;
            case 'findings':
                $this->setDescription('List saved findings for a scan (latest by default)')
                    ->addArgument('id', InputArgument::OPTIONAL, 'Scan ID');
                break;
            case 'report':
                $this->setDescription('Locate, check or copy a saved PDF by scan ID')
                    ->addArgument('action', InputArgument::REQUIRED, 'Scan ID, status or download')
                    ->addArgument('id', InputArgument::OPTIONAL, 'Scan ID for status or download')
                    ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Destination PDF file for download');
                break;
            case 'status':
                $this->setDescription('Show local CLI and most recent scan status')
                    ->addArgument('id', InputArgument::OPTIONAL, 'Scan ID');
                break;
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->store ?? new LocalStore();
        if ($this->getName() === 'repositories') {
            $output->writeln('Latest ID | Scans | Target');
            foreach ($store->listTargets() as $row) {
                $output->writeln("{$row['latest']} | {$row['total']} | {$row['target']}", OutputInterface::OUTPUT_RAW);
            }
            return self::SUCCESS;
        }

        $id = $input->getArgument('id');
        $action = null;
        if ($this->getName() === 'report') {
            $action = $input->getArgument('action');
            if (ctype_digit($action) && $id === null) {
                $id = $action;
                $action = 'show';
            } elseif (!in_array($action, ['status', 'download'], true) || $id === null) {
                $output->writeln('Usage: trustnode report [status|download] <id>');
                return self::INVALID;
            }
        }

        if ($id === null) {
            if ($this->getName() === 'status') {
                $output->writeln('Standalone mode. Scans run in the foreground.');
            }
            $scan = $store->listScans(1)[0] ?? null;
            if (!$scan) {
                $output->writeln('No scans recorded yet.');
                return self::SUCCESS;
            }
        } else {
            if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $output->writeln('Expected a positive scan ID.');
                return self::INVALID;
            }
            $scan = $store->getScan((int) $id);
            if (!$scan) {
                $output->writeln('Scan ID not found in local history.');
                return self::FAILURE;
            }
        }

        if ($action !== null) {
            return $this->report($scan, $action, $input, $output);
        }
        $output->writeln("Scan #{$scan['id']} | {$scan['status']} | {$scan['findings_count']} findings | {$scan['target']}", OutputInterface::OUTPUT_RAW);
        if ($this->getName() === 'findings') {
            foreach ($store->listFindings((int) $scan['id']) as $finding) {
                $output->writeln(sprintf('%s | %s | %s:%s', $finding['severity'], $finding['title'], $finding['path'], $finding['line_number']), OutputInterface::OUTPUT_RAW);
            }
        }
        return self::SUCCESS;
    }

    private function report(array $scan, string $action, InputInterface $input, OutputInterface $output): int
    {
        $path = $scan['pdf_path'];
        if (!$path || !is_file($path) || !is_readable($path)) {
            $output->writeln($path ? 'Report unavailable: PDF moved or deleted.' : 'No PDF path recorded for this scan.');
            return self::FAILURE;
        }
        if ($action === 'download') {
            $destination = $input->getOption('output') ?? basename($path);
            if (strtolower(pathinfo($destination, PATHINFO_EXTENSION)) !== 'pdf' || !stream_is_local($destination)) {
                $output->writeln('Choose a local .pdf file.');
                return self::INVALID;
            }
            $source = @fopen($path, 'rb');
            if (!$source) {
                $output->writeln('Cannot read the saved PDF.');
                return self::FAILURE;
            }
            $file = @fopen($destination, 'xb');
            if (!$file) {
                fclose($source);
                $output->writeln('Cannot create PDF. Check permissions and choose an unused filename.');
                return self::FAILURE;
            }
            $size = fstat($source)['size'];
            $bytes = stream_copy_to_stream($source, $file);
            fclose($source);
            if (!fclose($file) || $bytes !== $size) {
                unlink($destination);
                $output->writeln('PDF copy failed.');
                return self::FAILURE;
            }
            $path = $destination;
        }
        $output->writeln("Report ready: $path", OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
