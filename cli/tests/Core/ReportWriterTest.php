<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests\Core;

use PHPUnit\Framework\TestCase;
use TrustNode\Cli\Core\Fetch\GitHubArchiveFetcher;
use TrustNode\Cli\Core\Report\ReportWriter;

class ReportWriterTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tn_report_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        GitHubArchiveFetcher::removeDirectory($this->tmpDir);
    }

    public function test_writes_only_a_branded_pdf_with_no_raw_secret(): void
    {
        $fakeAws = 'AKIAFAKEFAKEFAKEFAKE';
        $scan = [
            'id' => 7,
            'target' => '/home/demo/my-app',
            'target_type' => 'local',
            'commit_sha' => null,
            'completed_at' => '2026-12-29T14:00:00+05:30',
            'version' => '2.0.0',
            'files_scanned' => 15,
            'files_skipped' => 1,
            'skipped_reasons' => ['size_limit' => 1],
            'checks_run' => ['SAST', 'Secret', 'SCA', 'Container', 'Kubernetes'],
            'checks_failed' => [],
            'severity_counts' => ['critical' => 2, 'high' => 1, 'medium' => 0, 'low' => 0, 'info' => 0],
            'lifecycle_counts' => ['new' => 2, 'recurring' => 1, 'resolved' => 0, 'regression' => 0],
            'posture' => [
                'previous_scan_id' => 6,
                'previous_open_count' => 1,
                'current_open_count' => 3,
                'net_change' => 2,
                'assessment' => 'worsening',
            ],
            'findings' => [
                [
                    'scanner' => 'RepositoryScanner',
                    'scanner_rule_id' => 'SEC-SECRET-AWS',
                    'category' => 'Secret',
                    'title' => 'Hardcoded AWS Access Key',
                    'severity' => 'critical',
                    'path' => 'config/aws.php',
                    'line_number' => 4,
                    'lifecycle_status' => 'new',
                    'evidence' => $fakeAws,
                    'technical_details' => 'Secret detected',
                    'description' => "Key {$fakeAws} hardcoded",
                    'remediation' => 'Use environment variables.',
                    'metadata' => [],
                ],
                [
                    'scanner' => 'RepositoryScanner',
                    'scanner_rule_id' => 'SEC-SAST-CMD',
                    'category' => 'SAST',
                    'title' => 'Unsafe Command Execution',
                    'severity' => 'critical',
                    'cwe' => 'CWE-78',
                    'path' => 'src/cmd.php',
                    'line_number' => 10,
                    'lifecycle_status' => 'new',
                    'evidence' => 'system($_GET["cmd"]);',
                    'technical_details' => 'source -> sink without sanitizer (direct user-controlled input)',
                    'description' => 'Direct shell call.',
                    'remediation' => 'Use allowlist.',
                    'metadata' => [],
                ],
                [
                    'scanner' => 'ScaScanner',
                    'scanner_rule_id' => 'SEC-SCA-VULN',
                    'category' => 'SCA',
                    'title' => 'GHSA-fake-1',
                    'severity' => 'high',
                    'cve' => 'CVE-2026-0001',
                    'path' => 'composer.lock',
                    'line_number' => null,
                    'lifecycle_status' => 'recurring',
                    'evidence' => '{"package":"vendor/lib","version":"1.0.0"}',
                    'technical_details' => 'OSV advisory',
                    'description' => 'Known vulnerability.',
                    'remediation' => 'Upgrade to 1.1.0.',
                    'metadata' => [
                        'package' => 'vendor/lib',
                        'installed_version' => '1.0.0',
                        'fixed_version' => '1.1.0',
                        'osv_id' => 'GHSA-fake-1',
                    ],
                ],
            ],
        ];

        $writer = new ReportWriter();
        $paths = $writer->write($scan, $this->tmpDir);
        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('.pdf', $paths[0]);
        $this->assertSame($paths, glob($this->tmpDir . '/*'));
        $pdfRaw = file_get_contents($paths[0]);
        $model = $writer->buildReportModel($scan);
        $html = $writer->renderHtml($model);

        $this->assertStringStartsWith('%PDF-', $pdfRaw);
        $this->assertStringContainsString('data:image/jpeg;base64,', $html);
        $this->assertStringContainsString('alt="TrustNode"', $html);
        $this->assertStringContainsString('/Subtype /Image', $pdfRaw);
        $this->assertStringNotContainsString($fakeAws, $html);
        $this->assertStringNotContainsString($fakeAws, json_encode($model, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($fakeAws, $pdfRaw);

        // Verify local scan omits misleading server metadata
        $this->assertStringNotContainsString('Branch: main', $html);
        $this->assertStringNotContainsString('Visibility: UNKNOWN', $html);
        $this->assertStringNotContainsString('LOCALSCANNER', $html);

        // Verify report sections
        $this->assertSame('N/A (local folder)', $model['cover']['commit_scanned']);
        $this->assertSame('Critical', $model['summary']['overall_risk']);
        $this->assertCount(3, $model['summary']['top_actions']);
        $this->assertSame(15, $model['scope']['files_scanned']);
        $this->assertSame('config/aws.php:4', $model['findings_index'][0]['location']);
        $this->assertSame('SecretScanner', $model['findings'][0]['scanner']);
        $this->assertSame('1.1.0', $model['dependencies'][0]['fixed_version']);
        $this->assertSame(2, $model['changes_since_last_scan']['net_change']);
        $this->assertArrayHasKey('method_and_limitations', $model);
    }
}
