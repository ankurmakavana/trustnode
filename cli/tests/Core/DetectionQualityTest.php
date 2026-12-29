<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests\Core;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use TrustNode\Cli\Core\Dependencies\ComposerLockParser;
use TrustNode\Cli\Core\Dependencies\NpmLockParser;
use TrustNode\Cli\Core\Dependencies\PnpmLockParser;
use TrustNode\Cli\Core\Dependencies\YarnLockParser;
use TrustNode\Cli\Core\Report\ReportWriter;
use TrustNode\Cli\Core\Scanners\ContainerScanner;
use TrustNode\Cli\Core\Scanners\KubernetesScanner;
use TrustNode\Cli\Core\Scanners\SastScanner;
use TrustNode\Cli\Core\Scanners\ScaScanner;
use TrustNode\Cli\Core\Scanners\SecretScanner;
use TrustNode\Cli\Core\Vulnerability\OsvApiClient;

class DetectionQualityTest extends TestCase
{
    private function rulesFrom(array $findings): array
    {
        return array_map(static fn ($f) => $f->scannerRuleId, $findings);
    }

    public function test_direct_system_get_cmd_is_reported(): void
    {
        $code = '<?php system($_GET["cmd"]);';
        $findings = (new SastScanner())->scan($code, explode("\n", $code), 'index.php', '');

        $this->assertContains('SEC-SAST-CMD', $this->rulesFrom($findings));
        $this->assertSame('critical', $findings[0]->severity);
    }

    public function test_direct_superglobal_sinks_are_reported(): void
    {
        $cases = [
            ['<?php $q = "SELECT * FROM users WHERE id = " . $_GET["id"];', 'SEC-SAST-SQLI'],
            ['<?php shell_exec($_POST["cmd"]);', 'SEC-SAST-CMD'],
            ['<?php exec($_REQUEST["cmd"]);', 'SEC-SAST-CMD'],
            ['<?php passthru($_GET["cmd"]);', 'SEC-SAST-CMD'],
            ['<?php eval($_POST["code"]);', 'SEC-SAST-EVAL'],
            ['<?php file_get_contents($_GET["file"]);', 'SEC-SAST-PATH'],
        ];

        $scanner = new SastScanner();
        foreach ($cases as [$code, $expectedRule]) {
            $findings = $scanner->scan($code, explode("\n", $code), 'test.php', '');
            $this->assertContains($expectedRule, $this->rulesFrom($findings), "Failed to detect {$expectedRule} in: {$code}");
        }
    }

    public function test_safe_sast_samples_stay_quiet(): void
    {
        $cases = [
            '<?php $q = "SELECT * FROM users WHERE id = 1";',
            '<?php system("echo hello");',
            '<?php file_get_contents("/etc/hostname");',
            '<?php $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");',
        ];

        $scanner = new SastScanner();
        foreach ($cases as $code) {
            $findings = $scanner->scan($code, explode("\n", $code), 'safe.php', '');
            $this->assertEmpty($findings, "False positive on safe sample: {$code}");
        }
    }

    public function test_secret_scanner_detects_all_rules_and_redacts_evidence(): void
    {
        $fakeAws = 'AKIAFAKEFAKEFAKEFAKE';
        $fakeGh = 'ghp_' . str_repeat('a', 36);
        $fakeGl = 'glpat-' . str_repeat('b', 22);
        $fakeStripe = 'sk_live_' . str_repeat('c', 26);
        $fakeSlack = 'xoxb-' . str_repeat('d', 14);
        $fakeGcp = 'AIza' . str_repeat('E', 35);
        $fakePem = '-----BEGIN RSA PRIVATE KEY-----';
        $fakeJwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJmYWtlIn0.FAKEsig123456';
        $fakeGeneric = 'secret = "Zx9aQw8_Er7-Ty6+Ui5/Op4=As3Df2Gh"';

        $cases = [
            [$fakeAws, 'SEC-SECRET-AWS'],
            [$fakeGh, 'SEC-SECRET-GITHUB'],
            [$fakeGl, 'SEC-SECRET-GITLAB'],
            [$fakeStripe, 'SEC-SECRET-STRIPE'],
            [$fakeSlack, 'SEC-SECRET-SLACK'],
            [$fakeGcp, 'SEC-SECRET-GCP'],
            [$fakePem, 'SEC-SECRET-PRIVATE-KEY'],
            [$fakeJwt, 'SEC-SECRET-JWT'],
            [$fakeGeneric, 'SEC-SECRET-GENERIC'],
        ];

        $scanner = new SecretScanner();
        foreach ($cases as [$sample, $expectedRule]) {
            $findings = $scanner->scan($sample, [$sample], 'config.php', '');
            $this->assertContains($expectedRule, $this->rulesFrom($findings), "Failed to detect {$expectedRule}");
            foreach ($findings as $f) {
                $this->assertStringStartsWith('[REDACTED:', $f->evidence ?? '');
            }
        }
    }

    public function test_secret_scanner_stays_quiet_on_placeholders_and_hashes(): void
    {
        $cases = [
            'password = "your_placeholder_value_here"',
            'api_key = "example_changeme_token_value"',
            'token = "550e8400-e29b-41d4-a716-446655440000"',
            'secret = "d41d8cd98f00b204e9800998ecf8427e"',
            'const msg = "hello world";',
        ];

        $scanner = new SecretScanner();
        foreach ($cases as $sample) {
            $this->assertEmpty($scanner->scan($sample, [$sample], 'safe.php', ''), "False positive on: {$sample}");
        }
    }

    public function test_container_rules_vulnerable_and_safe(): void
    {
        $scanner = new ContainerScanner();

        $vulnDf = "FROM ubuntu:latest\nUSER root\nRUN curl -fsSL https://example.test/i.sh | bash\nADD https://example.test/a.tar.gz /tmp/\n";
        $dfRules = $this->rulesFrom($scanner->scan($vulnDf, explode("\n", $vulnDf), 'Dockerfile', ''));
        $this->assertContains('SEC-CONTAINER-DF-LATEST', $dfRules);
        $this->assertContains('SEC-CONTAINER-DF-ROOT', $dfRules);
        $this->assertContains('SEC-CONTAINER-DF-CURL-BASH', $dfRules);
        $this->assertContains('SEC-CONTAINER-DF-ADD', $dfRules);

        $safeDf = "FROM ubuntu:24.04\nUSER appuser\nCOPY app/ /app/\n";
        $this->assertEmpty($scanner->scan($safeDf, explode("\n", $safeDf), 'Dockerfile', ''));

        $vulnDc = "services:\n  web:\n    privileged: true\n    network_mode: host\n    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n";
        $dcRules = $this->rulesFrom($scanner->scan($vulnDc, explode("\n", $vulnDc), 'docker-compose.yml', ''));
        $this->assertContains('SEC-CONTAINER-DC-PRIVILEGED', $dcRules);
        $this->assertContains('SEC-CONTAINER-DC-HOST-NET', $dcRules);
        $this->assertContains('SEC-CONTAINER-DC-SOCK', $dcRules);

        $safeDc = "services:\n  web:\n    image: nginx:1.27\n";
        $this->assertEmpty($scanner->scan($safeDc, explode("\n", $safeDc), 'docker-compose.yml', ''));
    }

    public function test_kubernetes_rules_vulnerable_and_safe(): void
    {
        $fixtures = dirname(__DIR__, 3) . '/tests/Fixtures/IaC';
        $scanner = new KubernetesScanner();

        $insecure = file_get_contents($fixtures . '/kubernetes-insecure.yaml');
        $this->assertCount(7, $scanner->scan($insecure, explode("\n", $insecure), 'insecure.yaml', ''));

        $secure = file_get_contents($fixtures . '/kubernetes-secure.yaml');
        $this->assertEmpty($scanner->scan($secure, explode("\n", $secure), 'secure.yaml', ''));
    }

    public function test_osv_real_severity_enrichment_and_cvss_mapping(): void
    {
        $mock = new MockHandler([
            // querybatch returns minimal {id, modified} entries
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'results' => [
                    ['vulns' => [['id' => 'GHSA-crit-1', 'modified' => '2026-01-01T00:00:00Z']]],
                    ['vulns' => [['id' => 'GHSA-mod-2', 'modified' => '2026-01-01T00:00:00Z']]],
                    ['vulns' => [['id' => 'GHSA-cvss-3', 'modified' => '2026-01-01T00:00:00Z']]],
                ],
            ])),
            // Enrichment for GHSA-crit-1 (database_specific CRITICAL)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'GHSA-crit-1',
                'summary' => 'Critical RCE',
                'database_specific' => ['severity' => 'CRITICAL'],
            ])),
            // Enrichment for GHSA-mod-2 (database_specific MODERATE -> medium)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'GHSA-mod-2',
                'summary' => 'Moderate issue',
                'database_specific' => ['severity' => 'MODERATE'],
            ])),
            // Enrichment for GHSA-cvss-3 (CVSS v3 vector only -> high/critical)
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'GHSA-cvss-3',
                'summary' => 'CVSS scored issue',
                'severity' => [['type' => 'CVSS_V3', 'score' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H']],
            ])),
        ]);

        $http = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
        $scanner = new ScaScanner(
            new ComposerLockParser(),
            new NpmLockParser(),
            new YarnLockParser(),
            new PnpmLockParser(),
            new OsvApiClient($http)
        );

        $lock = json_encode([
            'packages' => [
                ['name' => 'vendor/a', 'version' => '1.0.0'],
                ['name' => 'vendor/b', 'version' => '1.0.0'],
                ['name' => 'vendor/c', 'version' => '1.0.0'],
            ],
        ]);

        $findings = $scanner->scan($lock, [], 'composer.lock', '');
        $this->assertCount(3, $findings);

        $byRule = [];
        foreach ($findings as $f) {
            $byRule[$f->metadata['osv_id']] = $f;
        }

        $this->assertSame('critical', $byRule['GHSA-crit-1']->severity);
        $this->assertSame('medium', $byRule['GHSA-mod-2']->severity);
        $this->assertSame('critical', $byRule['GHSA-cvss-3']->severity);
        $this->assertSame(9.8, $byRule['GHSA-cvss-3']->cvss);
    }

    public function test_osv_failure_shows_warning_in_html_report(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tn_report_warn_' . bin2hex(random_bytes(4));
        $writer = new ReportWriter();
        $paths = $writer->write([
            'id' => 1,
            'target' => '/tmp/project',
            'target_type' => 'local',
            'commit_sha' => null,
            'completed_at' => gmdate('c'),
            'files_scanned' => 3,
            'files_skipped' => 0,
            'checks_run' => ['SAST', 'Secret', 'SCA', 'Container', 'Kubernetes'],
            'checks_failed' => ['OSV API returned HTTP 503 during batch query.'],
            'severity_counts' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0],
            'lifecycle_counts' => ['new' => 0, 'recurring' => 0, 'resolved' => 0, 'regression' => 0],
            'findings' => [],
        ], $tmpDir, ['html']);

        $html = file_get_contents($paths[0]);
        $this->assertStringContainsString('do NOT treat this report as', $html);
        $this->assertStringContainsString('OSV API returned HTTP 503', $html);

        @unlink($paths[0]);
        @rmdir($tmpDir);
    }
}
