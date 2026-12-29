<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use TrustNode\Cli\Core\Dependencies\ComposerLockParser;
use TrustNode\Cli\Core\Dependencies\NpmLockParser;
use TrustNode\Cli\Core\Dependencies\PnpmLockParser;
use TrustNode\Cli\Core\Dependencies\YarnLockParser;
use TrustNode\Cli\Core\Scanners\ContainerScanner;
use TrustNode\Cli\Core\Scanners\KubernetesScanner;
use TrustNode\Cli\Core\Scanners\SastScanner;
use TrustNode\Cli\Core\Scanners\ScannerInterface;
use TrustNode\Cli\Core\Scanners\ScaScanner;
use TrustNode\Cli\Core\Scanners\SecretScanner;
use TrustNode\Cli\Core\Vulnerability\OsvApiClient;

class RepositoryScanner
{
    /** @var ScannerInterface[] */
    protected array $scanners = [];
    protected ScaScanner $scaScanner;

    /** @var array{files_scanned:int, files_skipped:int, skipped_reasons:array<string,int>, checks_run:string[], checks_failed:string[]} */
    protected array $lastStats = [
        'files_scanned' => 0,
        'files_skipped' => 0,
        'skipped_reasons' => [],
        'checks_run' => [],
        'checks_failed' => [],
    ];

    /**
     * @param ScannerInterface[]|null $scanners
     */
    public function __construct(?array $scanners = null, ?OsvApiClient $osvClient = null)
    {
        if ($scanners !== null) {
            $this->scanners = $scanners;
            $this->scaScanner = new ScaScanner(
                new ComposerLockParser(),
                new NpmLockParser(),
                new YarnLockParser(),
                new PnpmLockParser(),
                $osvClient ?? new OsvApiClient()
            );
            return;
        }

        $this->scaScanner = new ScaScanner(
            new ComposerLockParser(),
            new NpmLockParser(),
            new YarnLockParser(),
            new PnpmLockParser(),
            $osvClient ?? new OsvApiClient()
        );

        $this->scanners = [
            new SastScanner(),
            new SecretScanner(),
            $this->scaScanner,
            new ContainerScanner(),
            new KubernetesScanner(),
        ];
    }

    /** @return ScannerInterface[] */
    public function getScanners(): array
    {
        return $this->scanners;
    }

    public function getLastStats(): array
    {
        return $this->lastStats;
    }

    /**
     * @param callable(int,int,int):void|null $onProgress callback($scanned, $total, $findingsCount)
     * @return NormalizedFinding[]
     */
    public function scan(string $workspacePath, string $repositoryUrl = '', ?callable $onProgress = null): array
    {
        $this->lastStats = [
            'files_scanned' => 0,
            'files_skipped' => 0,
            'skipped_reasons' => [],
            'checks_run' => ['SAST', 'Secret', 'SCA', 'Container', 'Kubernetes'],
            'checks_failed' => [],
        ];
        $this->scaScanner->getOsvClient()->resetErrors();

        if (!is_dir($workspacePath)) {
            return [];
        }

        $files = $this->discoverFiles($workspacePath);
        $total = count($files);
        $findings = [];
        $scanned = 0;

        foreach ($files as [$realPath, $relativePath]) {
            if ($this->shouldSkip($relativePath)) {
                $this->recordSkip('excluded_pattern');
                continue;
            }

            $size = @filesize($realPath);
            if ($size === false || $size > 1024 * 1024) {
                $this->recordSkip('size_limit');
                continue;
            }

            $content = @file_get_contents($realPath);
            if ($content === false) {
                $this->recordSkip('unreadable');
                continue;
            }

            $scanned++;
            $lines = explode("\n", $content);

            foreach ($this->scanners as $scanner) {
                foreach ($scanner->scan($content, $lines, $relativePath, $repositoryUrl) as $finding) {
                    $findings[] = $finding;
                }
            }

            if ($onProgress !== null) {
                $onProgress($scanned, $total, count($findings));
            }
        }

        $this->lastStats['files_scanned'] = $scanned;
        $osvErrors = $this->scaScanner->getOsvClient()->getLastErrors();
        if (!empty($osvErrors)) {
            $this->lastStats['checks_failed'] = array_merge($this->lastStats['checks_failed'], $osvErrors);
        }

        return $findings;
    }

    /**
     * @return array<int, array{0:string,1:string}>
     */
    protected function discoverFiles(string $workspacePath): array
    {
        $excludedDirs = ['vendor', 'node_modules', '.git', 'storage', 'public'];
        $files = [];
        $base = rtrim(str_replace('\\', '/', realpath($workspacePath) ?: $workspacePath), '/');

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS)
        );

        foreach ($it as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if (!$fileInfo->isFile()) {
                continue;
            }

            $realPath = str_replace('\\', '/', $fileInfo->getPathname());
            $relativePath = ltrim(substr($realPath, strlen($base)), '/');

            $parts = explode('/', $relativePath);
            $dirParts = array_slice($parts, 0, -1);
            $inExcluded = false;
            foreach ($dirParts as $dir) {
                if (in_array($dir, $excludedDirs, true)) {
                    $inExcluded = true;
                    break;
                }
            }
            if ($inExcluded) {
                continue;
            }

            if (!$this->isCandidateFile(basename($relativePath))) {
                continue;
            }

            $files[] = [$realPath, $relativePath];
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a[1], $b[1]));

        return $files;
    }

    protected function isCandidateFile(string $basename): bool
    {
        $lower = strtolower($basename);
        foreach (['.php', '.js', '.ts', '.yaml', '.yml'] as $ext) {
            if (str_ends_with($lower, $ext)) {
                return true;
            }
        }
        if (str_starts_with($lower, 'dockerfile')) {
            return true;
        }
        return in_array($lower, ['composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml'], true);
    }

    protected function shouldSkip(string $path): bool
    {
        $skippedPatterns = [
            '/^\.git\//',
            '/^vendor\//',
            '/^node_modules\//',
            '/\.(png|jpg|jpeg|gif|ico|zip|tar|gz|exe|bin|pdf|woff|woff2|eot|ttf|mp4|db|sqlite|sqlite3)$/i',
        ];

        foreach ($skippedPatterns as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    private function recordSkip(string $reason): void
    {
        $this->lastStats['files_skipped']++;
        $this->lastStats['skipped_reasons'][$reason] = ($this->lastStats['skipped_reasons'][$reason] ?? 0) + 1;
    }
}
