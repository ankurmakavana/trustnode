<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'update', description: 'Update the current main or master checkout from origin')]
final class UpdateCommand extends Command
{
    public function __construct(private readonly string $root = __DIR__ . '/../../..')
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Check for updates without installing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!is_dir($this->root . '/.git') && !is_file($this->root . '/.git')) {
            $io->error('Updates require a Git checkout of TrustNode.');
            return self::FAILURE;
        }

        $check = $input->getOption('check');
        $branch = $this->runTool(['git', 'branch', '--show-current']);
        if (!$check && !in_array($branch, ['main', 'master'], true)) {
            $io->error('Switch the TrustNode checkout to main or master before updating.');
            return self::FAILURE;
        }
        if (!$check && $this->runTool(['git', 'status', '--porcelain', '--untracked-files=no']) !== '') {
            $io->error('Commit or stash tracked changes in the TrustNode checkout before updating.');
            return self::FAILURE;
        }

        $upstream = $branch === 'master' ? 'master' : 'main';
        $io->text("Checking origin/{$upstream}...");
        $this->runTool(['git', 'fetch', '--quiet', '--no-tags', 'origin', 'refs/heads/' . $upstream]);
        $current = $this->runTool(['git', 'rev-parse', 'HEAD']);
        $latest = $this->runTool(['git', 'rev-parse', 'FETCH_HEAD']);
        if ($current === $latest) {
            $io->text('TrustNode is up to date.');
            return self::SUCCESS;
        }
        if ($this->runTool(['git', 'merge-base', 'HEAD', $latest]) !== $current) {
            $io->error("Local commits differ from origin/{$upstream}. Review the checkout manually.");
            return self::FAILURE;
        }

        $io->text('Update available: ' . substr($current, 0, 8) . ' -> ' . substr($latest, 0, 8));
        if ($check) {
            return self::SUCCESS;
        }

        $this->runTool(['composer', '--version']);
        $this->runTool(['git', 'merge', '--ff-only', '--no-overwrite-ignore', $latest]);
        try {
            $this->runTool(['composer', 'install', '--working-dir=cli', '--no-interaction', '--no-plugins', '--no-scripts', '--prefer-dist']);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            $io->text('Code updated. Retry composer install --working-dir=cli from ' . realpath($this->root));
            return self::FAILURE;
        }
        $io->success('TrustNode updated to ' . substr($latest, 0, 8));
        return self::SUCCESS;
    }

    private function runTool(array $command): string
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new \RuntimeException("Cannot start {$command[0]}.");
        }
        fclose($pipes[0]);
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException("{$command[0]} failed: " . trim($result));
        }
        return trim($result);
    }
}
