<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TrustNode\Cli\Core\Storage\LocalStore;

#[AsCommand(name: 'setup', description: 'Check requirements and prepare the local TrustNode database')]
class SetupCommand extends Command
{
    public function __construct(private ?LocalStore $store = null)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Setting up TrustNode Community Edition...');

        if (version_compare(PHP_VERSION, '8.2.0', '<')) {
            $output->writeln('<error>PHP 8.2 or higher is required. Found: ' . PHP_VERSION . '</error>');
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info> PHP ' . PHP_VERSION);

        $required = ['pdo_sqlite', 'json', 'mbstring', 'zip', 'curl'];
        $missing = [];
        foreach ($required as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }
        if (!empty($missing)) {
            $output->writeln('<error>Missing required PHP extensions: ' . implode(', ', $missing) . '</error>');
            return Command::FAILURE;
        }
        $output->writeln('<info>OK</info> Required PHP extensions (' . implode(', ', $required) . ')');

        $homeDir = LocalStore::defaultHomeDir();
        if (!is_dir($homeDir) && !@mkdir($homeDir, 0700, true) && !is_dir($homeDir)) {
            $output->writeln("<error>Cannot create data directory: {$homeDir}</error>");
            return Command::FAILURE;
        }
        if (!is_writable($homeDir)) {
            $output->writeln("<error>Data directory is not writable: {$homeDir}</error>");
            return Command::FAILURE;
        }
        $output->writeln("<info>OK</info> Data directory writable: {$homeDir}");

        try {
            $store = $this->store ?? new LocalStore();
            $store->init();
            $output->writeln('<info>OK</info> Local database ready: ' . $store->getDbPath());
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to initialize database: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $output->writeln('');
        $output->writeln('TrustNode is ready. Run: trustnode scan <url or folder>');

        return Command::SUCCESS;
    }
}
