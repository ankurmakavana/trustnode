<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Fetch;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use ZipArchive;

class GitHubArchiveFetcher
{
    private const MAX_FILES = 50000;
    private const MAX_UNCOMPRESSED_BYTES = 200 * 1024 * 1024;

    private ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 60, 'http_errors' => false]);
    }

    public static function isGitHubUrl(string $target): bool
    {
        return self::parseOwnerRepo($target) !== null;
    }

    /**
     * @return array{owner:string, repo:string}|null
     */
    public static function parseOwnerRepo(string $target): ?array
    {
        $trimmed = trim($target);
        if (preg_match('#^https?://github\.com/([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?/?$#i', $trimmed, $m)) {
            return ['owner' => $m[1], 'repo' => $m[2]];
        }
        return null;
    }

    /**
     * Downloads a GitHub repository archive and extracts it into a temporary directory.
     *
     * @return array{path:string, commit_sha:?string, canonical_url:string}
     */
    public function fetch(string $url, ?string $token = null): array
    {
        $parsed = self::parseOwnerRepo($url);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Only GitHub repository URLs (https://github.com/owner/repo) are supported.');
        }

        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to fetch GitHub repository archives.');
        }

        $owner = $parsed['owner'];
        $repo = $parsed['repo'];
        $apiUrl = "https://api.github.com/repos/{$owner}/{$repo}/zipball";

        $headers = [
            'User-Agent' => 'TrustNode-CLI/1.0',
            'Accept' => 'application/vnd.github+json',
        ];
        if ($token !== null && $token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $tempZip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trustnode_repo_' . bin2hex(random_bytes(8)) . '.zip';
        $extractDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trustnode_src_' . bin2hex(random_bytes(8));

        try {
            $response = $this->http->request('GET', $apiUrl, [
                'headers' => $headers,
                'sink' => $tempZip,
                'allow_redirects' => ['max' => 5],
                'timeout' => 60,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            @unlink($tempZip);
            throw new \RuntimeException('Failed to download repository archive from GitHub: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403 || $status === 404) {
            @unlink($tempZip);
            throw new \RuntimeException(
                $status === 404
                    ? 'Repository not found or requires authentication (HTTP 404). Use --token-env=GITHUB_TOKEN for private repositories.'
                    : "GitHub rejected access (HTTP {$status}). Check your token permissions or rate limit."
            );
        }
        if ($status < 200 || $status >= 300) {
            @unlink($tempZip);
            throw new \RuntimeException("GitHub archive download failed with HTTP {$status}.");
        }

        $zip = new ZipArchive();
        if ($zip->open($tempZip) !== true) {
            @unlink($tempZip);
            throw new \RuntimeException('Downloaded archive could not be opened as a valid ZIP file.');
        }

        if (!mkdir($extractDir, 0700, true) && !is_dir($extractDir)) {
            $zip->close();
            @unlink($tempZip);
            throw new \RuntimeException('Cannot create temporary extraction directory.');
        }

        $totalBytes = 0;
        $fileCount = 0;
        $rootPrefix = null;
        $commitSha = null;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $entryName = str_replace('\\', '/', $stat['name']);

                if ($rootPrefix === null && str_contains($entryName, '/')) {
                    $rootPrefix = explode('/', $entryName, 2)[0];
                    if (preg_match('/-([0-9a-f]{7,40})$/i', $rootPrefix, $m)) {
                        $commitSha = $m[1];
                    }
                }

                // Prevent path traversal / zip slip
                if (str_contains($entryName, '../') || str_starts_with($entryName, '/') || preg_match('/^[a-zA-Z]:/', $entryName)) {
                    throw new \RuntimeException('Archive contains unsafe file path.');
                }

                $fileCount++;
                if ($fileCount > self::MAX_FILES) {
                    throw new \RuntimeException('Archive exceeds maximum allowed file count.');
                }

                $totalBytes += (int) ($stat['size'] ?? 0);
                if ($totalBytes > self::MAX_UNCOMPRESSED_BYTES) {
                    throw new \RuntimeException('Archive exceeds maximum allowed uncompressed size.');
                }

                if (str_ends_with($entryName, '/')) {
                    continue;
                }

                $relative = ($rootPrefix !== null && str_starts_with($entryName, $rootPrefix . '/'))
                    ? substr($entryName, strlen($rootPrefix) + 1)
                    : $entryName;

                if ($relative === '') {
                    continue;
                }

                $dest = $extractDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $destDir = dirname($dest);
                if (!is_dir($destDir)) {
                    mkdir($destDir, 0700, true);
                }

                $stream = $zip->getStream($stat['name']);
                if ($stream === false) {
                    continue;
                }
                $out = @fopen($dest, 'wb');
                if ($out !== false) {
                    stream_copy_to_stream($stream, $out);
                    fclose($out);
                }
                fclose($stream);
            }
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($tempZip);
            self::removeDirectory($extractDir);
            throw $e;
        }

        $zip->close();
        @unlink($tempZip);

        return [
            'path' => $extractDir,
            'commit_sha' => $commitSha,
            'canonical_url' => "https://github.com/{$owner}/{$repo}",
        ];
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
