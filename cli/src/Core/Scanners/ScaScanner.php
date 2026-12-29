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
                [$severity, $cvss, $severitySource] = $this->resolveSeverity($vuln);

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
                    'severity' => $severity,
                    'cvss' => $cvss,
                    'metadata' => [
                        'ecosystem' => $dep['ecosystem'],
                        'package' => $dep['package'],
                        'installed_version' => $dep['version'],
                        'fixed_version' => $fixedVersion,
                        'osv_id' => $vuln['id'],
                        'severity_source' => $severitySource,
                    ],
                ]);
            }
        }

        return $findings;
    }

    /**
     * Resolve normalized severity and optional CVSS base score from an OSV advisory.
     *
     * @return array{0:string, 1:?float, 2:string} [severity, cvssScore, source]
     */
    private function resolveSeverity(array $vuln): array
    {
        $dbSeverity = $vuln['database_specific']['severity'] ?? null;
        if (is_string($dbSeverity) && $dbSeverity !== '') {
            $mapped = match (strtoupper(trim($dbSeverity))) {
                'CRITICAL' => 'critical',
                'HIGH' => 'high',
                'MODERATE', 'MEDIUM' => 'medium',
                'LOW' => 'low',
                default => null,
            };
            if ($mapped !== null) {
                $cvss = $this->extractCvssScore($vuln);
                return [$mapped, $cvss, 'osv_database_specific'];
            }
        }

        $cvss = $this->extractCvssScore($vuln);
        if ($cvss !== null) {
            $mapped = match (true) {
                $cvss >= 9.0 => 'critical',
                $cvss >= 7.0 => 'high',
                $cvss >= 4.0 => 'medium',
                $cvss > 0.0 => 'low',
                default => 'info',
            };
            return [$mapped, $cvss, 'osv_cvss'];
        }

        return ['info', null, 'osv_unspecified'];
    }

    private function extractCvssScore(array $vuln): ?float
    {
        if (empty($vuln['severity']) || !is_array($vuln['severity'])) {
            return null;
        }

        foreach ($vuln['severity'] as $entry) {
            $score = $entry['score'] ?? null;
            if (!is_string($score) && !is_numeric($score)) {
                continue;
            }
            if (is_numeric($score)) {
                return (float) $score;
            }
            if (str_starts_with($score, 'CVSS:3.')) {
                $computed = $this->computeCvssV3BaseScore($score);
                if ($computed !== null) {
                    return $computed;
                }
            }
        }

        return null;
    }

    private function computeCvssV3BaseScore(string $vector): ?float
    {
        $metrics = [];
        foreach (explode('/', $vector) as $part) {
            if (!str_contains($part, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $part, 2);
            $metrics[strtoupper($k)] = strtoupper($v);
        }

        foreach (['AV', 'AC', 'PR', 'UI', 'S', 'C', 'I', 'A'] as $req) {
            if (!isset($metrics[$req])) {
                return null;
            }
        }

        $av = ['N' => 0.85, 'A' => 0.62, 'L' => 0.55, 'P' => 0.20][$metrics['AV']] ?? null;
        $ac = ['L' => 0.77, 'H' => 0.44][$metrics['AC']] ?? null;
        $scopeChanged = $metrics['S'] === 'C';
        $prMap = $scopeChanged
            ? ['N' => 0.85, 'L' => 0.68, 'H' => 0.50]
            : ['N' => 0.85, 'L' => 0.62, 'H' => 0.27];
        $pr = $prMap[$metrics['PR']] ?? null;
        $ui = ['N' => 0.85, 'R' => 0.62][$metrics['UI']] ?? null;
        $ciaMap = ['H' => 0.56, 'L' => 0.22, 'N' => 0.0];
        $c = $ciaMap[$metrics['C']] ?? null;
        $i = $ciaMap[$metrics['I']] ?? null;
        $a = $ciaMap[$metrics['A']] ?? null;

        if ($av === null || $ac === null || $pr === null || $ui === null || $c === null || $i === null || $a === null) {
            return null;
        }

        $iss = 1.0 - ((1.0 - $c) * (1.0 - $i) * (1.0 - $a));
        if ($iss <= 0.0) {
            return 0.0;
        }

        $impact = $scopeChanged
            ? 7.52 * ($iss - 0.029) - 3.25 * (($iss - 0.02) ** 15)
            : 6.42 * $iss;

        if ($impact <= 0.0) {
            return 0.0;
        }

        $exploitability = 8.22 * $av * $ac * $pr * $ui;
        $raw = $scopeChanged
            ? min(1.08 * ($impact + $exploitability), 10.0)
            : min($impact + $exploitability, 10.0);

        return ceil($raw * 10) / 10;
    }
}
