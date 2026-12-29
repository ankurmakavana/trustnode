<?php

declare(strict_types=1);

namespace TrustNode\Cli\Tests\Core;

use PHPUnit\Framework\TestCase;
use TrustNode\Cli\Core\Scanners\KubernetesScanner;

class KubernetesScannerTest extends TestCase
{
    private KubernetesScanner $scanner;
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->scanner = new KubernetesScanner();
        $this->fixturesDir = dirname(__DIR__, 3) . '/tests/Fixtures/IaC';
    }

    public function test_it_detects_insecure_configurations(): void
    {
        $content = file_get_contents($this->fixturesDir . '/kubernetes-insecure.yaml');
        $findings = $this->scanner->scan($content, explode("\n", $content), 'kubernetes-insecure.yaml', 'http://repo');

        $this->assertCount(7, $findings);

        $ruleIds = array_map(static fn ($f) => $f->scannerRuleId, $findings);
        $this->assertContains('SEC-IAC-K8S-HOST-NETWORK', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-HOST-PID', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-PRIVILEGED', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-PRIVILEGE-ESCALATION', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-RUN-AS-ROOT', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-HOST-PATH', $ruleIds);
        $this->assertContains('SEC-IAC-K8S-PUBLIC-SERVICE', $ruleIds);

        foreach ($findings as $finding) {
            $this->assertEquals('IAC', $finding->category);
            $this->assertEquals('KubernetesScanner', $finding->scanner);
            $this->assertNotEmpty($finding->evidence);
            $this->assertNotEmpty($finding->remediation);
            $this->assertEquals('kubernetes-insecure.yaml', $finding->path);
        }

        $privFinding = array_values(array_filter($findings, static fn ($f) => $f->scannerRuleId === 'SEC-IAC-K8S-PRIVILEGED'))[0];
        $this->assertEquals('CRITICAL', $privFinding->severity);
        $this->assertStringContainsString('Deployment', $privFinding->technicalDetails);
    }

    public function test_it_ignores_secure_configurations(): void
    {
        $content = file_get_contents($this->fixturesDir . '/kubernetes-secure.yaml');
        $findings = $this->scanner->scan($content, explode("\n", $content), 'kubernetes-secure.yaml', 'http://repo');

        $this->assertCount(0, $findings);
    }

    public function test_it_ignores_configmaps_and_false_positives(): void
    {
        $content = file_get_contents($this->fixturesDir . '/kubernetes-false-positive.yaml');
        $findings = $this->scanner->scan($content, explode("\n", $content), 'kubernetes-false-positive.yaml', 'http://repo');

        $this->assertCount(0, $findings);
    }

    public function test_it_ignores_non_yaml_files(): void
    {
        $content = "privileged: true\nhostNetwork: true";
        $findings = $this->scanner->scan($content, explode("\n", $content), 'test.txt', 'http://repo');

        $this->assertCount(0, $findings);
    }

    public function test_it_ignores_docker_compose(): void
    {
        $content = "privileged: true\nhostNetwork: true";
        $findings = $this->scanner->scan($content, explode("\n", $content), 'docker-compose.yml', 'http://repo');

        $this->assertCount(0, $findings);
    }
}
