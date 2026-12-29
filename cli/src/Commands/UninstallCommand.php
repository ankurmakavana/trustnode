<?php

declare(strict_types=1);

namespace TrustNode\Cli\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TrustNode\Cli\Core\Storage\LocalStore;

#[AsCommand(name: 'uninstall', description: 'Remove the TrustNode launcher, scan history and advisory cache')]
final class UninstallCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('yes', 'y', InputOption::VALUE_NONE, 'Confirm removal without prompting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = LocalStore::defaultHomeDir();
        $db = LocalStore::defaultDbPath();
        $cache = LocalStore::defaultCacheDir();
        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $link = $home . '/.local/bin/trustnode';
        $launcher = dirname(__DIR__, 2) . '/bin/trustnode';
        $removeLink = $home && is_link($link) && realpath($link) === realpath($launcher);

        $io->text(["Scan history: $db", "Advisory cache: $cache"]);
        if ($removeLink) {
            $io->text("Launcher: $link");
        }
        if (!$input->getOption('yes') && !$io->confirm('Permanently remove these TrustNode files?', false)) {
            $io->text('Uninstall cancelled.');
            return Command::SUCCESS;
        }

        if ($dir === '' || is_link($dir) || is_link($db) || is_link(dirname($cache)) || is_link($cache)) {
            $io->error('Refusing an empty or linked data path. Check TRUSTNODE_HOME.');
            return Command::FAILURE;
        }

        if (is_file($db)) {
            $pdo = new \PDO('sqlite:' . $db);
            $tables = $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='table' AND name IN ('scans','findings','finding_identities')")->fetchColumn();
            unset($pdo);
            if ((int) $tables !== 3) {
                $io->error('Unrecognized database. Check TRUSTNODE_HOME.');
                return Command::FAILURE;
            }
            foreach (['-wal', '-shm', '-journal', ''] as $suffix) {
                $file = $db . $suffix;
                if (is_file($file) && !unlink($file)) {
                    return Command::FAILURE;
                }
            }
        }

        if (is_dir($cache)) {
            foreach (new \DirectoryIterator($cache) as $entry) {
                if (preg_match('/^osv_(?:vuln_)?[a-f0-9]{32}\.json$/D', $entry->getFilename())
                    && $entry->isFile() && !$entry->isLink() && !unlink($entry->getPathname())) {
                    return Command::FAILURE;
                }
            }
        }
        foreach ([$cache, dirname($cache), $dir] as $folder) {
            if (is_dir($folder) && count(scandir($folder)) === 2 && !rmdir($folder)) {
                return Command::FAILURE;
            }
        }
        if ($removeLink && !unlink($link)) {
            return Command::FAILURE;
        }
        $io->text('Local cleanup complete. Project files and PDFs were preserved.');
        if (PHP_OS_FAMILY === 'Windows') {
            $io->text('Remove the TrustNode cli/bin entry from your user PATH.');
        }
        $io->text('To remove the software, review and delete the checkout at ' . dirname(__DIR__, 3));
        return Command::SUCCESS;
    }
}
