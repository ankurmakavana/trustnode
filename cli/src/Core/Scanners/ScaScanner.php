<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Scanners;

use TrustNode\Cli\Core\Dependencies\ComposerLockParser;
use TrustNode\Cli\Core\Dependencies\NpmLockParser;
use TrustNode\Cli\Core\Dependencies\PnpmLockParser;
use TrustNode\Cli\Core\Dependencies\YarnLockParser;
use TrustNode\Cli\Core\NormalizedFinding;
use TrustNode\Cli\Core\Vulnerability\OsvApiClient;

class ScaScanner implements ScannerInterface
{
    public function __construct(
        protected ComposerLockParser $composerParser,
        protected NpmLockParser $npmParser,
        protected YarnLockParser $yarnParser,
        protected PnpmLockParser $pnpmParser,
        protected OsvApiClient $osvClient
    ) {}

    public function getOsvClient(): OsvApiClient
    {
        return $this->osvClient;
    }

    public function scan(string $content, array $lines, string $relativePath, string $repositoryUrl): array
    {
        $filename = basename($relativePath);
        $dependencies = [];

        if ($filename === 'composer.lock') {
            $dependencies = $this->composerParser->parse($content);
        } elseif ($filename === 'package-lock.json') {
            $dependencies = $this->npmParser->parse($content);
        } elseif ($filename === 'yarn.lock') {
            $dependencies = $this->yarnParser->parse($content);
        } elseif ($filename === 'pnpm-lock.yaml') {
            $dependencies = $this->pnpmParser->parse($content);
        } else {
            return [];
        }

        if (empty($dependencies)) {
            return [];
        }

        $vulnerableDeps = $this->osvClient->query($dependencies);
        $findings = [];

        foreach ($vulnerableDeps as $dep) {
            foreach ($dep['vulns'] as $vuln) {
                $cve = null;
                if (!empty($vuln['aliases'])) {
                    foreach ($vuln['aliases'] as $alias) {
                        if (str_starts_with($alias, 'CVE-')) {
                            $cve = $alias;
                            break;
                        }
                    }
                }

                $title = $vuln['id'];
                if (!empty($vuln['summary'])) {
                    $title .= ' - ' . $vuln['summary'];
                }

                $fixedVersion = null;
                if (!empty($vuln['affected'])) {
                    foreach ($vuln['affected'] as $affected) {
                        if (isset($affected['package']['name']) && $affected['package']['name'] === $dep['package']) {
                            if (!empty($affected['ranges'])) {
                                foreach ($affected['ranges'] as $range) {
                                    if (!empty($range['events'])) {
                                        foreach ($range['events'] as $event) {
                                            if (isset($event['fixed'])) {
                                                $fixedVersion = $event['fixed'];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                $techDetails = "Ecosystem: {$dep['ecosystem']}\n";
                $techDetails .= "Package: {$dep['package']}\n";
                $techDetails .= "Installed Version: {$dep['version']}\n";
                if ($fixedVersion) {
                    $techDetails .= "Fixed Version: {$fixedVersion}\n";
                }
                $techDetails .= "Lockfile Path: {$relativePath}\n";
                $techDetails .= "OSV ID: {$vuln['id']}\n";
                if (!empty($vuln['aliases'])) {
                    $techDetails .= 'Aliases: ' . implode(', ', $vuln['aliases']) . "\n";
                }

                $evidence = json_encode([
                    'ecosystem' => $dep['ecosystem'],
                    'package' => $dep['package'],
                    'version' => $dep['version'],
                    'vuln_id' => $vuln['id'],
                ]);

                $limitedTitle = mb_strlen($title) > 255 ? mb_substr($title, 0, 255) . '...' : $title;

                $findings[] = new NormalizedFinding([
                    'scanner' => 'ScaScanner',
                    'category' => 'SCA',
                    'scannerRuleId' => 'SEC-SCA-VULN',
                    'title' => $limitedTitle,
                    'cve' => $cve,
                    'path' => $relativePath,
                    'parameter' => "{$dep['package']}@{$dep['version']}",
                    'description' => $vuln['details'] ?? 'No description provided.',
                    'technicalDetails' => $techDetails,
                    'evidence' => $evidence,
                    'severity' => 'High',
                    'metadata' => [
                        'ecosystem' => $dep['ecosystem'],
                        'package' => $dep['package'],
                        'installed_version' => $dep['version'],
                        'fixed_version' => $fixedVersion,
                        'osv_id' => $vuln['id'],
                    ],
                ]);
            }
        }

        return $findings;
    }
}
