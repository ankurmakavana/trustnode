<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Report;

use Dompdf\Dompdf;
use Dompdf\Options;
use TrustNode\Cli\Core\SecretRedactor;

class ReportWriter
{
    public const VERSION = '2.0.0';

    private const SEVERITY_ORDER = [
        'critical' => 0,
        'high' => 1,
        'medium' => 2,
        'low' => 3,
        'info' => 4,
    ];

    /**
     * @param array<string, mixed> $scanResult
     * @param string[] $formats
     * @return string[] Paths of written report files
     */
    public function write(array $scanResult, string $outputDir, array $formats = ['html', 'pdf', 'json']): array
    {
        if (!is_dir($outputDir)) {
            if (!@mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
                throw new \RuntimeException("Cannot create report output directory: {$outputDir}");
            }
        }

        $report = $this->buildReportModel($scanResult);
        $safeSlug = preg_replace('/[^a-zA-Z0-9._-]+/', '-', basename((string) ($report['cover']['target'] ?? 'scan')));
        $safeSlug = trim((string) $safeSlug, '-') ?: 'scan';
        $timestamp = gmdate('Ymd-His');
        $baseName = "trustnode-{$safeSlug}-{$timestamp}-scan{$report['cover']['scan_id']}";

        $written = [];
        foreach ($formats as $format) {
            $fmt = strtolower(trim($format));
            if ($fmt === 'json') {
                $path = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $baseName . '.json';
                file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $written[] = $path;
            } elseif ($fmt === 'html') {
                $path = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $baseName . '.html';
                file_put_contents($path, $this->renderHtml($report, false));
                $written[] = $path;
            } elseif ($fmt === 'pdf') {
                $path = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $baseName . '.pdf';
                $this->writePdf($this->renderHtml($report, true), $path);
                $written[] = $path;
            }
        }

        return $written;
    }

    /**
     * @param array<string, mixed> $scan
     * @return array<string, mixed>
     */
    public function buildReportModel(array $scan): array
    {
        $target = (string) ($scan['target'] ?? 'unknown');
        $targetType = (string) ($scan['target_type'] ?? 'local');
        $completedAtRaw = (string) ($scan['completed_at'] ?? gmdate('c'));
        $completedDate = $this->formatDateWithZone($completedAtRaw);
        $commitSha = !empty($scan['commit_sha']) ? (string) $scan['commit_sha'] : null;

        $severityCounts = array_merge([
            'critical' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0,
            'info' => 0,
        ], $scan['severity_counts'] ?? []);

        $lifecycleCounts = array_merge([
            'new' => 0,
            'recurring' => 0,
            'resolved' => 0,
            'regression' => 0,
        ], $scan['lifecycle_counts'] ?? []);

        $rawFindings = $scan['findings'] ?? [];
        usort($rawFindings, static function (array $a, array $b): int {
            $sa = self::SEVERITY_ORDER[strtolower((string) ($a['severity'] ?? 'info'))] ?? 4;
            $sb = self::SEVERITY_ORDER[strtolower((string) ($b['severity'] ?? 'info'))] ?? 4;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return strcmp((string) ($a['path'] ?? ''), (string) ($b['path'] ?? ''));
        });

        $findings = [];
        $dependencies = [];
        foreach ($rawFindings as $index => $f) {
            $ruleId = (string) ($f['scanner_rule_id'] ?? 'UNKNOWN');
            $sev = strtolower((string) ($f['severity'] ?? 'info'));
            $path = (string) ($f['path'] ?? '-');
            $line = isset($f['line_number']) && $f['line_number'] ? (int) $f['line_number'] : null;
            $location = $line !== null ? "{$path}:{$line}" : $path;

            $rawEvidence = (string) ($f['evidence'] ?? '');
            $snippet = ($f['category'] ?? '') === 'Secret'
                ? "[REDACTED: {$ruleId}]"
                : (string) SecretRedactor::redact($rawEvidence);

            $guidance = $this->guidanceForRule($ruleId);
            $meta = is_array($f['metadata'] ?? null) ? $f['metadata'] : [];
            $fixedVersion = !empty($meta['fixed_version']) ? (string) $meta['fixed_version'] : null;

            $item = [
                'id' => 'TN-' . str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'scanner' => $this->friendlyScannerName((string) ($f['scanner'] ?? ''), (string) ($f['category'] ?? '')),
                'rule_id' => $ruleId,
                'category' => (string) ($f['category'] ?? ''),
                'severity' => $sev,
                'confidence' => $this->confidenceForRule($ruleId, (string) ($f['technical_details'] ?? '')),
                'title' => (string) ($f['title'] ?? ''),
                'location' => $location,
                'path' => $path,
                'line_number' => $line,
                'lifecycle_status' => (string) ($f['lifecycle_status'] ?? 'new'),
                'snippet' => $snippet,
                'what_is_wrong' => (string) SecretRedactor::redact((string) ($f['description'] ?? $guidance['wrong'])),
                'attacker_impact' => $guidance['impact'],
                'how_to_fix' => (string) SecretRedactor::redact((string) ($f['remediation'] ?? $guidance['fix'])),
                'before_example' => $guidance['before'],
                'after_example' => $guidance['after'],
                'cwe' => $f['cwe'] ?? null,
                'cve' => $f['cve'] ?? null,
                'fixed_version' => $fixedVersion,
                'metadata' => $meta,
            ];
            $findings[] = $item;

            if (($f['category'] ?? '') === 'SCA') {
                $dependencies[] = [
                    'package' => (string) ($meta['package'] ?? ($f['parameter'] ?? '-')),
                    'installed_version' => (string) ($meta['installed_version'] ?? '-'),
                    'fixed_version' => $fixedVersion ?? 'No fix listed',
                    'severity' => $sev,
                    'advisory_id' => (string) ($meta['osv_id'] ?? ($f['cve'] ?? '-')),
                    'cve' => $f['cve'] ?? null,
                    'lockfile' => $path,
                ];
            }
        }

        [$overallRisk, $riskReason] = $this->computeOverallRisk($severityCounts, $scan['checks_failed'] ?? []);
        $topActions = $this->computeTopActions($findings);

        $posture = is_array($scan['posture'] ?? null) ? $scan['posture'] : [];
        $prevCount = (int) ($posture['previous_open_count'] ?? 0);
        $currCount = (int) ($posture['current_open_count'] ?? count($findings));
        $netChange = (int) ($posture['net_change'] ?? ($currCount - $prevCount));

        return [
            'cover' => [
                'project' => basename($target) ?: $target,
                'target' => $target,
                'target_type' => $targetType,
                'scan_id' => (int) ($scan['id'] ?? 0),
                'date_with_timezone' => $completedDate,
                'trustnode_version' => (string) ($scan['version'] ?? self::VERSION),
                'commit_scanned' => $commitSha ?? ($targetType === 'local' ? 'N/A (local folder)' : 'Unknown'),
            ],
            'summary' => [
                'overall_risk' => $overallRisk,
                'risk_reason' => $riskReason,
                'severity_counts' => $severityCounts,
                'findings_count' => count($findings),
                'top_actions' => $topActions,
            ],
            'scope' => [
                'files_scanned' => (int) ($scan['files_scanned'] ?? 0),
                'files_skipped' => (int) ($scan['files_skipped'] ?? 0),
                'skipped_reasons' => is_array($scan['skipped_reasons'] ?? null) ? $scan['skipped_reasons'] : [],
                'checks_run' => array_values($scan['checks_run'] ?? []),
                'checks_failed' => array_values($scan['checks_failed'] ?? []),
            ],
            'findings_index' => array_map(static fn (array $f): array => [
                'id' => $f['id'],
                'severity' => $f['severity'],
                'title' => $f['title'],
                'location' => $f['location'],
                'lifecycle_status' => $f['lifecycle_status'],
            ], $findings),
            'findings' => $findings,
            'dependencies' => $dependencies,
            'changes_since_last_scan' => [
                'previous_scan_id' => $posture['previous_scan_id'] ?? null,
                'previous_open_count' => $prevCount,
                'current_open_count' => $currCount,
                'net_change' => $netChange,
                'assessment' => (string) ($posture['assessment'] ?? 'initial_baseline'),
                'lifecycle_counts' => $lifecycleCounts,
            ],
            'method_and_limitations' => [
                'method' => 'Static pattern and context analysis across PHP/JS/TS source files, container files, Kubernetes manifests, and dependency lockfiles queried against OSV.dev.',
                'limitations' => 'TrustNode uses static rules and public vulnerability advisories. It can miss vulnerabilities and report false positives. A clean report does not prove that code is secure.',
                'privacy' => 'Source code is scanned locally. Only package names and versions are sent to OSV.dev. Secret values are redacted before storage and reporting.',
            ],
            // Backward-compatible top-level keys used by earlier Phase 2 tests/tools
            'id' => (int) ($scan['id'] ?? 0),
            'target' => $target,
            'target_type' => $targetType,
            'commit_sha' => $commitSha,
            'completed_at' => $completedAtRaw,
            'files_scanned' => (int) ($scan['files_scanned'] ?? 0),
            'files_skipped' => (int) ($scan['files_skipped'] ?? 0),
            'checks_run' => array_values($scan['checks_run'] ?? []),
            'checks_failed' => array_values($scan['checks_failed'] ?? []),
            'findings_count' => count($findings),
            'severity_counts' => $severityCounts,
            'lifecycle_counts' => $lifecycleCounts,
            'posture' => [
                'previous_scan_id' => $posture['previous_scan_id'] ?? null,
                'previous_open_count' => $prevCount,
                'current_open_count' => $currCount,
                'net_change' => $netChange,
                'assessment' => (string) ($posture['assessment'] ?? 'initial_baseline'),
            ],
        ];
    }

    private function writePdf(string $html, string $path): void
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        $output = $dompdf->output();
        if (file_put_contents($path, $output) === false) {
            throw new \RuntimeException("Failed to write PDF report: {$path}");
        }
    }

    /** @param array<string, mixed> $report */
    private function renderHtml(array $report, bool $forPdf): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $cover = $report['cover'];
        $summary = $report['summary'];
        $scope = $report['scope'];
        $sev = $summary['severity_counts'];
        $changes = $report['changes_since_last_scan'];
        $lc = $changes['lifecycle_counts'];
        $findings = $report['findings'];
        $deps = $report['dependencies'];
        $method = $report['method_and_limitations'];

        $actionsHtml = '';
        if (!empty($summary['top_actions'])) {
            $items = '';
            foreach ($summary['top_actions'] as $action) {
                $items .= '<li><strong>' . $esc($action['title']) . '</strong> (' . $esc($action['location']) . ') — ' . $esc($action['action']) . '</li>';
            }
            $actionsHtml = "<ol class=\"actions\">{$items}</ol>";
        } else {
            $actionsHtml = '<p>No immediate remediation actions identified.</p>';
        }

        $failedHtml = '';
        if (!empty($scope['checks_failed'])) {
            $items = implode('', array_map(static fn ($e): string => '<li>' . $esc($e) . '</li>', $scope['checks_failed']));
            $failedHtml = "<div class=\"warning\"><strong>Warning: Some checks failed.</strong> Dependency or advisory results are incomplete — do NOT treat this report as \"no vulnerabilities\".<ul>{$items}</ul></div>";
        }

        $skippedHtml = 'None';
        if (!empty($scope['skipped_reasons'])) {
            $parts = [];
            foreach ($scope['skipped_reasons'] as $reason => $count) {
                $parts[] = $esc("{$reason}: {$count}");
            }
            $skippedHtml = implode(', ', $parts);
        }

        $indexRows = '';
        foreach ($report['findings_index'] as $row) {
            $s = strtoupper($row['severity']);
            $indexRows .= '<tr>'
                . '<td><code>' . $esc($row['id']) . '</code></td>'
                . '<td><span class="sev sev-' . $esc($row['severity']) . '">' . $esc($s) . '</span></td>'
                . '<td>' . $esc($row['title']) . '</td>'
                . '<td class="mono wrap">' . $esc($row['location']) . '</td>'
                . '</tr>' . "\n";
        }
        if ($indexRows === '') {
            $indexRows = '<tr><td colspan="4">No findings reported.</td></tr>';
        }

        $findingsHtml = '';
        foreach ($findings as $f) {
            $s = strtoupper($f['severity']);
            $badges = [];
            if (!empty($f['cwe'])) {
                $badges[] = 'CWE: ' . $esc($f['cwe']);
            }
            if (!empty($f['cve'])) {
                $badges[] = 'CVE: ' . $esc($f['cve']);
            }
            if (!empty($f['fixed_version'])) {
                $badges[] = 'Fixed version: ' . $esc($f['fixed_version']);
            }
            $badgeLine = $badges ? '<p class="meta">' . implode(' &middot; ', $badges) . '</p>' : '';

            $examplesHtml = '';
            if (!empty($f['before_example']) || !empty($f['after_example'])) {
                $examplesHtml = '<table class="example-grid"><tr>'
                    . '<th>Before (unsafe)</th><th>After (safer)</th>'
                    . '</tr><tr>'
                    . '<td><pre class="snippet">' . $esc($f['before_example']) . '</pre></td>'
                    . '<td><pre class="snippet">' . $esc($f['after_example']) . '</pre></td>'
                    . '</tr></table>';
            }

            $findingsHtml .= <<<HTML
<div class="finding">
  <div class="finding-header">
    <span class="sev sev-{$esc($f['severity'])}">{$esc($s)}</span>
    <strong>{$esc($f['id'])}: {$esc($f['title'])}</strong>
  </div>
  <p class="meta">Confidence: {$esc($f['confidence'])} &middot; Engine: {$esc($f['scanner'])} &middot; Rule: <code>{$esc($f['rule_id'])}</code> &middot; Location: <code class="wrap">{$esc($f['location'])}</code></p>
  {$badgeLine}
  <pre class="snippet">{$esc($f['snippet'])}</pre>
  <p><strong>What is wrong:</strong> {$esc($f['what_is_wrong'])}</p>
  <p><strong>What an attacker could do:</strong> {$esc($f['attacker_impact'])}</p>
  <p><strong>How to fix:</strong> {$esc($f['how_to_fix'])}</p>
  {$examplesHtml}
</div>
HTML;
        }
        if ($findingsHtml === '') {
            $findingsHtml = '<p>No security findings were detected in the scanned files.</p>';
        }

        $depsRows = '';
        foreach ($deps as $d) {
            $depsRows .= '<tr>'
                . '<td class="wrap">' . $esc($d['package']) . '</td>'
                . '<td><code>' . $esc($d['installed_version']) . '</code></td>'
                . '<td><code>' . $esc($d['fixed_version']) . '</code></td>'
                . '<td><span class="sev sev-' . $esc($d['severity']) . '">' . $esc(strtoupper($d['severity'])) . '</span></td>'
                . '<td class="wrap"><code>' . $esc($d['advisory_id']) . '</code></td>'
                . '</tr>' . "\n";
        }
        if ($depsRows === '') {
            $depsRows = '<tr><td colspan="5">' . (!empty($scope['checks_failed']) ? 'Dependency check incomplete — see warning above.' : 'No vulnerable dependencies reported.') . '</td></tr>';
        }

        $netSign = $changes['net_change'] > 0 ? '+' . $changes['net_change'] : (string) $changes['net_change'];
        $riskClass = 'risk-' . strtolower($summary['overall_risk']);
        $pageBreakCover = $forPdf ? 'page-break-after: always;' : 'margin-bottom: 2rem; border-bottom: 2px solid #e2e8f0; padding-bottom: 1.5rem;';
        $bodyMargin = $forPdf ? 'margin: 0;' : 'margin: 20px auto; max-width: 960px; padding: 0 20px;';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>TrustNode Security Report — {$esc($cover['project'])}</title>
<style>
  @page { margin: 18mm 14mm 18mm 14mm; }
  body { font-family: "DejaVu Sans", Arial, sans-serif; color: #0f172a; font-size: 9.5pt; line-height: 1.4; {$bodyMargin} }
  h1 { font-size: 20pt; margin: 0 0 8px 0; color: #0f172a; }
  h2 { font-size: 13pt; margin: 16px 0 8px 0; padding-bottom: 3px; border-bottom: 1.5px solid #cbd5e1; color: #0f172a; page-break-after: avoid; }
  h3 { font-size: 10.5pt; margin: 10px 0 4px 0; page-break-after: avoid; }
  p { margin: 4px 0; }
  code, .mono { font-family: "DejaVu Sans Mono", monospace; font-size: 8.5pt; }
  .wrap { word-wrap: break-word; overflow-wrap: break-word; word-break: break-word; }
  .cover { {$pageBreakCover} padding-top: 24px; }
  .cover-badge { display: inline-block; background: #0f172a; color: #ffffff; padding: 3px 8px; font-size: 8pt; font-weight: bold; letter-spacing: 0.5px; margin-bottom: 10px; }
  .cover-table { width: 100%; border-collapse: collapse; margin-top: 18px; table-layout: fixed; }
  .cover-table th { width: 28%; background: #f8fafc; text-align: left; }
  table { width: 100%; border-collapse: collapse; margin: 8px 0 12px 0; table-layout: fixed; }
  th, td { border: 1px solid #cbd5e1; padding: 5px 6px; text-align: left; vertical-align: top; font-size: 8.5pt; word-wrap: break-word; }
  th { background: #f1f5f9; font-weight: bold; color: #1e293b; }
  thead { display: table-header-group; }
  tr { page-break-inside: avoid; }
  .meta { color: #475569; font-size: 8.2pt; }
  .risk-box { border: 1px solid #cbd5e1; border-left: 5px solid #475569; padding: 8px 10px; margin: 8px 0; background: #f8fafc; page-break-inside: avoid; }
  .risk-critical { border-left-color: #991b1b; background: #fef2f2; }
  .risk-high { border-left-color: #c2410c; background: #fff7ed; }
  .risk-medium { border-left-color: #a16207; background: #fefce8; }
  .risk-low { border-left-color: #1d4ed8; background: #eff6ff; }
  .risk-minimal { border-left-color: #15803d; background: #f0fdf4; }
  .warning { background: #fef3c7; border: 1px solid #d97706; padding: 8px 10px; margin: 10px 0; page-break-inside: avoid; }
  .keep-together { page-break-inside: avoid; }
  .finding { border: 1px solid #cbd5e1; padding: 8px 10px; margin: 10px 0; page-break-inside: avoid; }
  .finding-header { border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; margin-bottom: 4px; page-break-after: avoid; }
  .snippet { background: #f1f5f9; border: 1px solid #e2e8f0; padding: 6px; font-family: "DejaVu Sans Mono", monospace; font-size: 7.8pt; white-space: pre-wrap; word-wrap: break-word; margin: 6px 0; }
  .example-grid { width: 100%; table-layout: fixed; margin: 6px 0 0 0; }
  .example-grid td { width: 50%; padding: 4px; }
  .sev { font-weight: bold; font-size: 8pt; padding: 1px 4px; border: 1px solid #cbd5e1; display: inline-block; }
  .sev-critical { color: #991b1b; background: #fee2e2; border-color: #fca5a5; }
  .sev-high { color: #9a3412; background: #ffedd5; border-color: #fdba74; }
  .sev-medium { color: #854d0e; background: #fef9c3; border-color: #fde047; }
  .sev-low { color: #1e40af; background: #dbeafe; border-color: #93c5fd; }
  .sev-info { color: #334155; background: #f1f5f9; border-color: #cbd5e1; }
  .actions { margin: 6px 0 6px 18px; padding: 0; }
  .actions li { margin-bottom: 4px; }
  .num { text-align: center; }
</style>
</head>
<body>

<section class="cover">
  <div class="cover-badge">TRUSTNODE COMMUNITY EDITION</div>
  <h1>Security Assessment Report</h1>
  <p>Static code, secret, dependency, container, and Kubernetes analysis.</p>
  <table class="cover-table">
    <tr><th>Project</th><td class="wrap">{$esc($cover['project'])}</td></tr>
    <tr><th>Target</th><td class="wrap mono">{$esc($cover['target'])}</td></tr>
    <tr><th>Scan Date</th><td>{$esc($cover['date_with_timezone'])}</td></tr>
    <tr><th>TrustNode Version</th><td>{$esc($cover['trustnode_version'])}</td></tr>
    <tr><th>Commit Scanned</th><td class="mono">{$esc($cover['commit_scanned'])}</td></tr>
    <tr><th>Scan ID</th><td>#{$esc($cover['scan_id'])}</td></tr>
  </table>
</section>

<h2>1. Summary</h2>
<div class="risk-box {$riskClass}">
  <strong>Overall Risk: {$esc($summary['overall_risk'])}</strong><br>
  <span>{$esc($summary['risk_reason'])}</span>
</div>
<table>
  <thead>
    <tr>
      <th class="num" style="width:20%">Critical</th>
      <th class="num" style="width:20%">High</th>
      <th class="num" style="width:20%">Medium</th>
      <th class="num" style="width:20%">Low</th>
      <th class="num" style="width:20%">Info</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td class="num"><strong>{$esc($sev['critical'])}</strong></td>
      <td class="num"><strong>{$esc($sev['high'])}</strong></td>
      <td class="num"><strong>{$esc($sev['medium'])}</strong></td>
      <td class="num"><strong>{$esc($sev['low'])}</strong></td>
      <td class="num"><strong>{$esc($sev['info'])}</strong></td>
    </tr>
  </tbody>
</table>
<h3>Top 3 Actions</h3>
{$actionsHtml}

<h2>2. Scope</h2>
{$failedHtml}
<table>
  <tr><th style="width:28%">Files Scanned</th><td>{$esc($scope['files_scanned'])}</td></tr>
  <tr><th>Files Skipped</th><td>{$esc($scope['files_skipped'])} ({$skippedHtml})</td></tr>
  <tr><th>Checks Run</th><td>{$esc(implode(', ', $scope['checks_run']))}</td></tr>
  <tr><th>Checks Failed</th><td>{$esc(empty($scope['checks_failed']) ? 'None' : count($scope['checks_failed']) . ' failed — see warning above')}</td></tr>
</table>

<h2>3. Findings Index</h2>
<table>
  <thead>
    <tr>
      <th style="width:12%">ID</th>
      <th style="width:14%">Severity</th>
      <th style="width:40%">Title</th>
      <th style="width:34%">Location</th>
    </tr>
  </thead>
  <tbody>
    {$indexRows}
  </tbody>
</table>

<h2>4. Findings Detail</h2>
{$findingsHtml}

<h2>5. Dependencies</h2>
<table>
  <thead>
    <tr>
      <th style="width:30%">Package</th>
      <th style="width:14%">Installed</th>
      <th style="width:16%">Fixed</th>
      <th style="width:14%">Severity</th>
      <th style="width:26%">Advisory</th>
    </tr>
  </thead>
  <tbody>
    {$depsRows}
  </tbody>
</table>

<div class="keep-together">
<h2>6. Changes Since the Last Scan</h2>
<table>
  <thead>
    <tr>
      <th class="num" style="width:14%">New</th>
      <th class="num" style="width:16%">Recurring</th>
      <th class="num" style="width:14%">Resolved</th>
      <th class="num" style="width:16%">Regression</th>
      <th class="num" style="width:14%">Previous</th>
      <th class="num" style="width:12%">Current</th>
      <th class="num" style="width:14%">Net Change</th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td class="num">{$esc($lc['new'])}</td>
      <td class="num">{$esc($lc['recurring'])}</td>
      <td class="num">{$esc($lc['resolved'])}</td>
      <td class="num">{$esc($lc['regression'])}</td>
      <td class="num">{$esc($changes['previous_open_count'])}</td>
      <td class="num">{$esc($changes['current_open_count'])}</td>
      <td class="num"><strong>{$esc($netSign)}</strong></td>
    </tr>
  </tbody>
</table>
<p class="meta">Posture assessment: <strong>{$esc($changes['assessment'])}</strong></p>
</div>

<h2>7. Method and Limitations</h2>
<p><strong>Method:</strong> {$esc($method['method'])}</p>
<p><strong>Limitations:</strong> {$esc($method['limitations'])}</p>
<p><strong>Privacy:</strong> {$esc($method['privacy'])}</p>

</body>
</html>
HTML;
    }

    /**
     * @param array<string, int> $sev
     * @param string[] $checksFailed
     * @return array{0:string, 1:string}
     */
    private function computeOverallRisk(array $sev, array $checksFailed): array
    {
        if (!empty($sev['critical'])) {
            return ['Critical', "{$sev['critical']} critical finding(s) require immediate remediation."];
        }
        if (!empty($sev['high'])) {
            return ['High', "{$sev['high']} high-severity finding(s) should be fixed promptly."];
        }
        if (!empty($sev['medium'])) {
            return ['Medium', "{$sev['medium']} medium-severity finding(s) increase exposure and should be scheduled for remediation."];
        }
        if (!empty($sev['low'])) {
            return ['Low', "Only low-severity finding(s) ({$sev['low']}) were detected."];
        }
        if (!empty($checksFailed)) {
            return ['Unknown', 'No findings were reported, but one or more checks failed; results are incomplete.'];
        }
        return ['Minimal', 'No findings were detected across the completed checks.'];
    }

    /**
     * @param array<int, array<string, mixed>> $findings
     * @return array<int, array{title:string, location:string, action:string}>
     */
    private function computeTopActions(array $findings): array
    {
        $actions = [];
        foreach (array_slice($findings, 0, 3) as $f) {
            $actions[] = [
                'title' => (string) $f['title'],
                'location' => (string) $f['location'],
                'action' => (string) $f['how_to_fix'],
            ];
        }
        return $actions;
    }

    private function formatDateWithZone(string $raw): string
    {
        try {
            $dt = new \DateTimeImmutable($raw);
            return $dt->format('Y-m-d H:i:s T');
        } catch (\Throwable) {
            return $raw;
        }
    }

    private function friendlyScannerName(string $scanner, string $category): string
    {
        if ($scanner !== '' && strtoupper($scanner) !== 'LOCALSCANNER' && strtoupper($scanner) !== 'REPOSITORYSCANNER') {
            return $scanner;
        }
        return match (strtoupper($category)) {
            'SAST' => 'SastScanner',
            'SECRET' => 'SecretScanner',
            'SCA' => 'ScaScanner',
            'CONTAINER' => 'ContainerScanner',
            'IAC' => 'KubernetesScanner',
            default => $scanner !== '' ? $scanner : 'StaticAnalyzer',
        };
    }

    private function confidenceForRule(string $ruleId, string $technicalDetails): string
    {
        if (str_starts_with($ruleId, 'SEC-SECRET-') && $ruleId !== 'SEC-SECRET-GENERIC') {
            return 'High';
        }
        if (str_starts_with($ruleId, 'SEC-CONTAINER-') || str_starts_with($ruleId, 'SEC-IAC-') || $ruleId === 'SEC-SCA-VULN') {
            return 'High';
        }
        if (str_contains($technicalDetails, 'source -> sink without sanitizer')) {
            return 'High';
        }
        if (str_contains($technicalDetails, 'sanitizer detected')) {
            return 'Low';
        }
        return 'Medium';
    }

    /**
     * @return array{wrong:string, impact:string, fix:string, before:string, after:string}
     */
    private function guidanceForRule(string $ruleId): array
    {
        return match ($ruleId) {
            'SEC-SAST-SQLI' => [
                'wrong' => 'User input is concatenated directly into a SQL query string.',
                'impact' => 'An attacker can manipulate the query to read, modify, or delete database records.',
                'fix' => 'Use parameterized queries (prepared statements).',
                'before' => '$pdo->query("SELECT * FROM users WHERE id = " . $_GET["id"]);',
                'after' => '$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");' . "\n" . '$stmt->execute([$_GET["id"]]);',
            ],
            'SEC-SAST-CMD' => [
                'wrong' => 'Dynamic input is passed to a shell execution function.',
                'impact' => 'An attacker can inject shell commands and execute arbitrary code on the server.',
                'fix' => 'Avoid shell commands; validate against an allowlist and escape arguments.',
                'before' => 'system($_GET["cmd"]);',
                'after' => '$allowed = ["status" => "/usr/bin/uptime"];' . "\n" . 'if (isset($allowed[$_GET["cmd"]])) { passthru($allowed[$_GET["cmd"]]); }',
            ],
            'SEC-SAST-EVAL' => [
                'wrong' => 'Dynamic input is passed to eval().',
                'impact' => 'An attacker can execute arbitrary PHP code with application privileges.',
                'fix' => 'Remove eval() and replace it with explicit data structures or safe parsers.',
                'before' => 'eval($_POST["expr"]);',
                'after' => '// Parse allowed operations explicitly without eval().',
            ],
            'SEC-SAST-PATH' => [
                'wrong' => 'Dynamic input is used to build a filesystem path.',
                'impact' => 'An attacker may traverse directories (../) and read sensitive files.',
                'fix' => 'Restrict paths with basename() and verify the resolved path stays inside the base directory.',
                'before' => 'echo file_get_contents($_GET["file"]);',
                'after' => '$name = basename($_GET["file"]);' . "\n" . 'echo file_get_contents($baseDir . "/" . $name);',
            ],
            'SEC-SECRET-AWS', 'SEC-SECRET-GITHUB', 'SEC-SECRET-GITLAB', 'SEC-SECRET-STRIPE',
            'SEC-SECRET-SLACK', 'SEC-SECRET-GCP', 'SEC-SECRET-PRIVATE-KEY', 'SEC-SECRET-JWT',
            'SEC-SECRET-GENERIC' => [
                'wrong' => 'A credential or high-entropy secret appears hardcoded in source control.',
                'impact' => 'Anyone with repository access can impersonate your service or access protected resources.',
                'fix' => 'Revoke/rotate the credential and load it from an environment variable or secret manager.',
                'before' => '$apiKey = "[REDACTED]";',
                'after' => '$apiKey = getenv("API_KEY");',
            ],
            'SEC-SCA-VULN' => [
                'wrong' => 'An installed dependency version has a known vulnerability.',
                'impact' => 'An attacker may exploit the published flaw to compromise confidentiality, integrity, or availability.',
                'fix' => 'Upgrade the package to the listed fixed version and rerun tests.',
                'before' => '"package": "vulnerable-version"',
                'after' => '"package": "fixed-version"',
            ],
            'SEC-CONTAINER-DF-ROOT' => [
                'wrong' => 'The container explicitly runs as the root user.',
                'impact' => 'A container escape or RCE immediately gains root privileges inside the container.',
                'fix' => 'Create and switch to a non-root user in the Dockerfile.',
                'before' => 'USER root',
                'after' => 'USER appuser',
            ],
            'SEC-CONTAINER-DF-LATEST' => [
                'wrong' => 'The base image tag is unpinned or uses :latest.',
                'impact' => 'Builds are non-reproducible and may silently pull breaking or compromised images.',
                'fix' => 'Pin the image to an explicit version tag or SHA-256 digest.',
                'before' => 'FROM ubuntu:latest',
                'after' => 'FROM ubuntu:24.04',
            ],
            default => [
                'wrong' => 'A potentially insecure pattern or configuration was detected.',
                'impact' => 'Depending on runtime exposure, this may increase attack surface or weaken isolation.',
                'fix' => 'Review the configuration and apply least-privilege defaults.',
                'before' => '// Review flagged configuration at reported location',
                'after' => '// Apply least-privilege, pinned, validated configuration',
            ],
        };
    }
}
