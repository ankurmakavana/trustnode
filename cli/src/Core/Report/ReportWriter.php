<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Report;

class ReportWriter
{
    /**
     * @param array<string, mixed> $scanResult
     * @param string[] $formats
     * @return string[] Paths of written report files
     */
    public function write(array $scanResult, string $outputDir, array $formats = ['html', 'json']): array
    {
        if (!is_dir($outputDir)) {
            if (!@mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
                throw new \RuntimeException("Cannot create report output directory: {$outputDir}");
            }
        }

        $safeSlug = preg_replace('/[^a-zA-Z0-9._-]+/', '-', basename((string) ($scanResult['target'] ?? 'scan')));
        $safeSlug = trim((string) $safeSlug, '-') ?: 'scan';
        $timestamp = gmdate('Ymd-His');
        $baseName = "trustnode-{$safeSlug}-{$timestamp}-scan{$scanResult['id']}";

        $written = [];
        foreach ($formats as $format) {
            $fmt = strtolower(trim($format));
            if ($fmt === 'json') {
                $path = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $baseName . '.json';
                file_put_contents($path, json_encode($scanResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $written[] = $path;
            } elseif ($fmt === 'html') {
                $path = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $baseName . '.html';
                file_put_contents($path, $this->renderHtml($scanResult));
                $written[] = $path;
            }
        }

        return $written;
    }

    /** @param array<string, mixed> $scan */
    private function renderHtml(array $scan): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $sev = $scan['severity_counts'] ?? [];
        $lc = $scan['lifecycle_counts'] ?? [];
        $checksFailed = $scan['checks_failed'] ?? [];
        $findings = $scan['findings'] ?? [];

        $rows = '';
        $details = '';
        foreach ($findings as $i => $f) {
            $num = $i + 1;
            $loc = ($f['path'] ?? '-') . (isset($f['line_number']) && $f['line_number'] ? ':' . $f['line_number'] : '');
            $s = strtoupper((string) ($f['severity'] ?? 'info'));
            $rows .= "<tr><td>{$num}</td><td><span class=\"sev sev-{$esc(strtolower($s))}\">{$esc($s)}</span></td><td>{$esc($f['title'] ?? '')}</td><td><code>{$esc($loc)}</code></td><td>{$esc($f['lifecycle_status'] ?? '')}</td></tr>\n";

            $meta = [];
            if (!empty($f['cwe'])) {
                $meta[] = 'CWE: ' . $esc($f['cwe']);
            }
            if (!empty($f['cve'])) {
                $meta[] = 'CVE: ' . $esc($f['cve']);
            }
            if (!empty($f['metadata']['fixed_version'])) {
                $meta[] = 'Fixed: ' . $esc($f['metadata']['fixed_version']);
            }
            $metaLine = $meta ? '<p class="meta">' . implode(' &middot; ', $meta) . '</p>' : '';

            $details .= <<<HTML
<article class="finding">
  <h3>#{$num} [{$esc($s)}] {$esc($f['title'] ?? '')}</h3>
  <p class="meta">Rule: <code>{$esc($f['scanner_rule_id'] ?? '-')}</code> &middot; Location: <code>{$esc($loc)}</code> &middot; Status: {$esc($f['lifecycle_status'] ?? '')}</p>
  {$metaLine}
  <p><strong>What is wrong:</strong> {$esc($f['description'] ?? '')}</p>
  <pre>{$esc($f['evidence'] ?? '')}</pre>
  <p><strong>How to fix:</strong> {$esc($f['remediation'] ?? '')}</p>
</article>
HTML;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="5">No findings reported.</td></tr>';
        }

        $failedHtml = '';
        if (!empty($checksFailed)) {
            $items = implode('', array_map(static fn ($e): string => '<li>' . $esc($e) . '</li>', $checksFailed));
            $failedHtml = "<div class=\"warning\"><strong>Warning: Some checks failed.</strong> Dependency or advisory results are incomplete — do NOT treat this report as \"no vulnerabilities\".<ul>{$items}</ul></div>";
        }

        $commit = !empty($scan['commit_sha']) ? $esc($scan['commit_sha']) : 'N/A';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>TrustNode Security Report - {$esc($scan['target'] ?? '')}</title>
<style>
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #111827; margin: 2rem auto; max-width: 980px; line-height: 1.5; }
  h1, h2, h3 { color: #0f172a; }
  table { width: 100%; border-collapse: collapse; margin: 1rem 0; }
  th, td { border: 1px solid #e5e7eb; padding: 0.5rem 0.75rem; text-align: left; vertical-align: top; }
  th { background: #f8fafc; }
  pre { background: #f1f5f9; padding: 0.75rem; overflow-x: auto; border-radius: 4px; }
  .summary-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 0.5rem; margin: 1rem 0; }
  .card { border: 1px solid #e5e7eb; border-radius: 6px; padding: 0.75rem; text-align: center; }
  .finding { border: 1px solid #e5e7eb; border-radius: 6px; padding: 1rem; margin: 1rem 0; }
  .meta { color: #475569; font-size: 0.9rem; }
  .warning { background: #fef3c7; border: 1px solid #f59e0b; padding: 0.75rem 1rem; border-radius: 6px; margin: 1rem 0; }
  .sev { font-weight: 600; font-size: 0.85rem; }
  .sev-critical { color: #991b1b; }
  .sev-high { color: #c2410c; }
  .sev-medium { color: #a16207; }
  .sev-low { color: #1d4ed8; }
</style>
</head>
<body>
<h1>TrustNode Community Edition — Security Report</h1>
<p class="meta">Target: <code>{$esc($scan['target'] ?? '')}</code> &middot; Type: {$esc($scan['target_type'] ?? '')} &middot; Commit: <code>{$commit}</code> &middot; Completed: {$esc($scan['completed_at'] ?? '')} &middot; Scan ID: {$esc($scan['id'] ?? '')}</p>
{$failedHtml}
<h2>Summary</h2>
<div class="summary-grid">
  <div class="card"><strong>Critical</strong><br>{$esc($sev['critical'] ?? 0)}</div>
  <div class="card"><strong>High</strong><br>{$esc($sev['high'] ?? 0)}</div>
  <div class="card"><strong>Medium</strong><br>{$esc($sev['medium'] ?? 0)}</div>
  <div class="card"><strong>Low</strong><br>{$esc($sev['low'] ?? 0)}</div>
  <div class="card"><strong>Info</strong><br>{$esc($sev['info'] ?? 0)}</div>
</div>
<p>Files scanned: {$esc($scan['files_scanned'] ?? 0)} &middot; Skipped: {$esc($scan['files_skipped'] ?? 0)} &middot; Checks run: {$esc(implode(', ', $scan['checks_run'] ?? []))}</p>
<p>Lifecycle: New {$esc($lc['new'] ?? 0)} &middot; Recurring {$esc($lc['recurring'] ?? 0)} &middot; Resolved {$esc($lc['resolved'] ?? 0)} &middot; Regression {$esc($lc['regression'] ?? 0)}</p>
<h2>Findings Index</h2>
<table>
  <thead><tr><th>#</th><th>Severity</th><th>Title</th><th>Location</th><th>Status</th></tr></thead>
  <tbody>{$rows}</tbody>
</table>
<h2>Findings Detail</h2>
{$details}
<h2>Method &amp; Limitations</h2>
<p>TrustNode uses static rules and OSV.dev vulnerability lookups. It can miss issues and report false positives. A clean report does not prove that code is secure.</p>
</body>
</html>
HTML;
    }
}
