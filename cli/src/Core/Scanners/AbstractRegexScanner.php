<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Scanners;

use TrustNode\Cli\Core\NormalizedFinding;
use TrustNode\Cli\Core\SecretRedactor;

abstract class AbstractRegexScanner implements ScannerInterface
{
    abstract protected function getRules(): array;

    protected function isValidMatch(array $rule, string $matchedText): bool
    {
        return true;
    }

    public function scan(string $content, array $lines, string $relativePath, string $repositoryUrl): array
    {
        $findings = [];
        $now = gmdate('c');

        foreach ($this->getRules() as $rule) {
            if (preg_match_all($rule['regex'], $content, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $matchedText = $match[0];
                    $offset = $match[1];

                    if (!$this->isValidMatch($rule, $matchedText)) {
                        continue;
                    }

                    $lineNumber = substr_count(substr($content, 0, $offset), "\n") + 1;
                    $lineContent = $lines[$lineNumber - 1] ?? '';

                    $evidence = mb_convert_encoding(trim($lineContent), 'UTF-8', 'UTF-8');

                    if ($rule['category'] === 'Secret') {
                        $evidence = '[REDACTED: ' . $rule['id'] . ']';
                    } else {
                        $evidence = SecretRedactor::redact($evidence);

                        if (mb_strlen($evidence) > 2000) {
                            $matchPos = mb_strpos($evidence, $matchedText);
                            if ($matchPos !== false) {
                                $start = max(0, $matchPos - 1000);
                                $truncatedEvidence = mb_substr($evidence, $start, 2000);
                                if ($start > 0) {
                                    $truncatedEvidence = '[truncated] ...' . $truncatedEvidence;
                                }
                                if ($start + 2000 < mb_strlen($evidence)) {
                                    $truncatedEvidence .= '... [truncated]';
                                }
                                $evidence = $truncatedEvidence;
                            } else {
                                $evidence = mb_substr($evidence, 0, 2000) . '... [truncated]';
                            }
                        }
                    }

                    $findings[] = new NormalizedFinding([
                        'scanner' => 'RepositoryScanner',
                        'scannerRuleId' => $rule['id'],
                        'title' => $rule['title'],
                        'severity' => $rule['severity'],
                        'category' => $rule['category'],
                        'cwe' => $rule['cwe'] ?? null,
                        'description' => $rule['description'],
                        'remediation' => $rule['remediation'],
                        'technicalDetails' => "Vulnerability found in {$relativePath} on line {$lineNumber}.",
                        'evidence' => $evidence,
                        'url' => $repositoryUrl !== '' ? $repositoryUrl . '/blob/main/' . $relativePath . '#L' . $lineNumber : null,
                        'path' => $relativePath,
                        'lineNumber' => $lineNumber,
                        'port' => null,
                        'protocol' => null,
                        'firstSeen' => $now,
                        'lastSeen' => $now,
                        'assetIdentifier' => $relativePath,
                    ]);
                }
            }
        }

        return $findings;
    }
}
