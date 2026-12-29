<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Scanners;

use TrustNode\Cli\Core\NormalizedFinding;

class KubernetesScanner implements ScannerInterface
{
    public function scan(string $content, array $lines, string $relativePath, string $repositoryUrl): array
    {
        $findings = [];
        $basename = strtolower(basename($relativePath));

        if (!str_ends_with($basename, '.yaml') && !str_ends_with($basename, '.yml')) {
            return [];
        }

        if (in_array($basename, ['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'], true)) {
            return [];
        }

        $documents = explode('---', $content);
        $globalLineOffset = 0;

        foreach ($documents as $docContent) {
            $docLines = explode("\n", $docContent);
            foreach ($this->scanDocument($docLines, $relativePath, $repositoryUrl, $globalLineOffset) as $f) {
                $findings[] = $f;
            }
            $globalLineOffset += count($docLines);
        }

        return $findings;
    }

    private function scanDocument(array $lines, string $relativePath, string $repositoryUrl, int $globalLineOffset): array
    {
        $apiVersion = null;
        $kind = null;

        foreach ($lines as $line) {
            if (preg_match('/^apiVersion:\s*([^\s]+)/', ltrim($line), $matches)) {
                $apiVersion = $matches[1];
            }
            if (preg_match('/^kind:\s*([^\s]+)/', ltrim($line), $matches)) {
                $kind = $matches[1];
            }
        }

        if (!$apiVersion || !$kind) {
            return [];
        }

        $validKinds = [
            'Pod', 'Deployment', 'StatefulSet', 'DaemonSet', 'Job', 'CronJob',
            'Service', 'Ingress', 'ConfigMap', 'Secret', 'Role', 'RoleBinding',
            'ClusterRole', 'ClusterRoleBinding',
        ];

        if (!in_array($kind, $validKinds, true)) {
            return [];
        }

        $findings = [];
        $contextStack = [];

        foreach ($lines as $localLineNum => $rawLine) {
            $realLineNum = $globalLineOffset + $localLineNum + 1;

            $trimmedLine = trim($rawLine);
            if ($trimmedLine === '' || str_starts_with($trimmedLine, '#')) {
                continue;
            }

            $line = preg_replace('/#.*$/', '', $rawLine);

            preg_match('/^(\s*)/', $line, $matches);
            $indent = strlen($matches[1]);

            $key = null;
            if (preg_match('/^(\s*-?\s*)([a-zA-Z0-9_-]+):/', $line, $matches)) {
                $key = $matches[2];
            }

            while (count($contextStack) > 0 && end($contextStack)['indent'] >= $indent) {
                array_pop($contextStack);
            }

            if ($key !== null) {
                $contextStack[] = ['key' => $key, 'indent' => $indent];
            }

            $currentPath = implode('.', array_column($contextStack, 'key'));

            if (preg_match('/^\s*privileged:\s*(true|"true"|\'true\')\b/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && str_contains($currentPath, 'securityContext')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-PRIVILEGED',
                        'Privileged Kubernetes Container',
                        'CRITICAL',
                        'Container is running as privileged, granting full host access.',
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*hostNetwork:\s*(true|"true"|\'true\')\b/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && !str_contains($currentPath, 'containers') && str_contains($currentPath, 'spec')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-HOST-NETWORK',
                        'Kubernetes HostNetwork Enabled',
                        'HIGH',
                        "Pod shares the host's network namespace.",
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*hostPID:\s*(true|"true"|\'true\')\b/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && !str_contains($currentPath, 'containers') && str_contains($currentPath, 'spec')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-HOST-PID',
                        'Kubernetes HostPID Enabled',
                        'HIGH',
                        "Pod shares the host's PID namespace.",
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*hostPath:/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && !str_contains($currentPath, 'containers') && str_contains($currentPath, 'spec')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-HOST-PATH',
                        'Kubernetes HostPath Mount',
                        'HIGH',
                        'Pod mounts a directory from the host filesystem.',
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*allowPrivilegeEscalation:\s*(true|"true"|\'true\')\b/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && str_contains($currentPath, 'securityContext')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-PRIVILEGE-ESCALATION',
                        'Kubernetes Privilege Escalation Allowed',
                        'HIGH',
                        'Container allows privilege escalation.',
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*runAsUser:\s*(0|"0"|\'0\')\b/i', $line)) {
                if ($kind !== 'ConfigMap' && $kind !== 'Secret' && str_contains($currentPath, 'securityContext')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-RUN-AS-ROOT',
                        'Kubernetes Container Runs as Root',
                        'HIGH',
                        'Container is explicitly configured to run as root (user 0).',
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }

            if (preg_match('/^\s*type:\s*LoadBalancer\b/i', $line)) {
                if ($kind === 'Service' && str_contains($currentPath, 'spec')) {
                    $findings[] = $this->createFinding(
                        'SEC-IAC-K8S-PUBLIC-SERVICE',
                        'Kubernetes Public LoadBalancer Service',
                        'MEDIUM',
                        'Service exposes internal workloads to the internet via LoadBalancer.',
                        $realLineNum,
                        trim($line),
                        $relativePath,
                        $repositoryUrl,
                        $kind
                    );
                }
            }
        }

        return $findings;
    }

    private function createFinding(
        string $id,
        string $title,
        string $severity,
        string $desc,
        int $lineNum,
        string $evidence,
        string $path,
        string $repoUrl,
        string $kind
    ): NormalizedFinding {
        return new NormalizedFinding([
            'scanner' => 'KubernetesScanner',
            'scannerRuleId' => $id,
            'title' => $title,
            'severity' => $severity,
            'category' => 'IAC',
            'description' => $desc,
            'remediation' => 'Review the configuration and apply least privilege principles.',
            'technicalDetails' => "Vulnerability found in Kubernetes {$kind} manifest at {$path} on line {$lineNum}.",
            'evidence' => mb_strlen($evidence) > 2000 ? mb_substr($evidence, 0, 2000) . '...' : $evidence,
            'url' => $repoUrl !== '' ? rtrim($repoUrl, '/') . '/blob/main/' . $path . '#L' . $lineNum : null,
            'path' => $path,
            'lineNumber' => $lineNum,
        ]);
    }
}
