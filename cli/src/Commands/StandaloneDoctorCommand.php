<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TrustNode\Cli\Core\Storage\LocalStore;

#[AsCommand(name: 'doctor', description: 'Diagnose local TrustNode environment problems')]
class StandaloneDoctorCommand extends Command
{
    public function __construct(private ?LocalStore $store = null)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('TrustNode Diagnostics');
        $output->writeln('');

        $ok = true;

        if (version_compare(PHP_VERSION, '8.2.0', '>=')) {
            $output->writeln('<info>OK</info> PHP version: ' . PHP_VERSION);
        } else {
            $output->writeln('<error>FAIL</error> PHP 8.2+ required, found ' . PHP_VERSION);
            $ok = false;
        }

        foreach (['pdo_sqlite', 'json', 'mbstring', 'zip', 'curl', 'openssl'] as $ext) {
            if (extension_loaded($ext)) {
                $output->writeln("<info>OK</info> Extension: {$ext}");
            } else {
                $output->writeln("<error>FAIL</error> Missing extension: {$ext}");
                $ok = false;
            }
        }

        $homeDir = LocalStore::defaultHomeDir();
        if (is_dir($homeDir) && is_writable($homeDir)) {
            $output->writeln("<info>OK</info> Data directory: {$homeDir}");
        } else {
            $output->writeln("<comment>WARN</comment> Data directory missing or not writable: {$homeDir} (run 'trustnode setup')");
            $ok = false;
        }

        $dbPath = $this->store?->getDbPath() ?? LocalStore::defaultDbPath();
        if (is_file($dbPath)) {
            $output->writeln("<info>OK</info> Local database: {$dbPath}");
        } else {
            $output->writeln("<comment>WARN</comment> Local database not created yet (run 'trustnode setup')");
        }

        $output->writeln('');
        if ($ok) {
            $output->writeln('<info>All required checks passed.</info>');
            return Command::SUCCESS;
        }

        $output->writeln('<error>One or more checks failed.</error>');
        return Command::FAILURE;
    }
}
