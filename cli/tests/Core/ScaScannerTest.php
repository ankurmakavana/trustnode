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
use TrustNode\Cli\Core\Scanners\ScaScanner;
use TrustNode\Cli\Core\Vulnerability\OsvApiClient;

class ScaScannerTest extends TestCase
{
    private string $fixturesDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixturesDir = dirname(__DIR__, 3) . '/tests/Fixtures/SCA';
    }

    private function findByPackage(array $deps, string $package): ?array
    {
        foreach ($deps as $dep) {
            if ($dep['package'] === $package) {
                return $dep;
            }
        }
        return null;
    }

    private function mockHttp(array $responses): Client
    {
        $mock = new MockHandler($responses);
        return new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
    }

    public function test_it_parses_composer_lock_correctly(): void
    {
        $parser = new ComposerLockParser();
        $deps = $parser->parse(file_get_contents($this->fixturesDir . '/composer_vulnerable.lock'));

        $this->assertCount(3, $deps);
        $this->assertEquals('guzzlehttp/guzzle', $deps[0]['package']);
        $this->assertEquals('7.4.1', $deps[0]['version']);
        $this->assertEquals('laravel/framework', $deps[1]['package']);
        $this->assertEquals('phpunit/phpunit', $deps[2]['package']);
    }

    public function test_it_parses_package_lock_v1_correctly(): void
    {
        $parser = new NpmLockParser();
        $deps = $parser->parse(file_get_contents($this->fixturesDir . '/package-lock-v1.json'));

        $this->assertCount(3, $deps);
        $this->assertEquals('lodash', $deps[0]['package']);
        $this->assertEquals('4.17.15', $deps[0]['version']);
        $this->assertEquals('@scope/package', $deps[1]['package']);
        $this->assertEquals('1.0.0', $deps[1]['version']);
        $this->assertEquals('nested-package', $deps[2]['package']);
        $this->assertEquals('2.0.0', $deps[2]['version']);
    }

    public function test_it_parses_package_lock_v2_correctly(): void
    {
        $parser = new NpmLockParser();
        $deps = $parser->parse(file_get_contents($this->fixturesDir . '/package-lock-v2.json'));

        $this->assertCount(2, $deps);
        $this->assertEquals('moment', $deps[0]['package']);
        $this->assertEquals('2.29.1', $deps[0]['version']);
        $this->assertEquals('@scope/utils', $deps[1]['package']);
        $this->assertEquals('1.5.0', $deps[1]['version']);
    }

    public function test_it_parses_package_lock_v3_correctly(): void
    {
        $parser = new NpmLockParser();
        $deps = $parser->parse(file_get_contents($this->fixturesDir . '/package-lock-v3.json'));

        $this->assertCount(2, $deps);
        $this->assertEquals('axios', $deps[0]['package']);
        $this->assertEquals('0.21.0', $deps[0]['version']);
        $this->assertEquals('follow-redirects', $deps[1]['package']);
        $this->assertEquals('1.13.0', $deps[1]['version']);
    }

    public function test_it_parses_yarn_v1_normal_dependency(): void
    {
        $deps = (new YarnLockParser())->parse(file_get_contents($this->fixturesDir . '/yarn-v1.lock'));
        $react = $this->findByPackage($deps, 'react');
        $this->assertNotNull($react);
        $this->assertEquals('18.2.0', $react['version']);
    }

    public function test_it_parses_yarn_v1_scoped_dependency(): void
    {
        $deps = (new YarnLockParser())->parse(file_get_contents($this->fixturesDir . '/yarn-v1.lock'));
        $babel = $this->findByPackage($deps, '@babel/code-frame');
        $this->assertNotNull($babel);
        $this->assertEquals('7.12.11', $babel['version']);
    }

    public function test_it_deduplicates_yarn_v1_multiple_descriptors(): void
    {
        $deps = (new YarnLockParser())->parse(file_get_contents($this->fixturesDir . '/yarn-v1.lock'));
        $lodashDeps = array_values(array_filter($deps, static fn ($d) => $d['package'] === 'lodash'));
        $this->assertCount(1, $lodashDeps);
        $this->assertEquals('4.17.21', $lodashDeps[0]['version']);
    }

    public function test_it_rejects_yarn_berry_format(): void
    {
        $deps = (new YarnLockParser())->parse(file_get_contents($this->fixturesDir . '/yarn-berry.lock'));
        $this->assertEmpty($deps);
    }

    public function test_it_parses_pnpm_v5_format(): void
    {
        $deps = (new PnpmLockParser())->parse(file_get_contents($this->fixturesDir . '/pnpm-v5.yaml'));
        $lodash = $this->findByPackage($deps, 'lodash');
        $this->assertNotNull($lodash);
        $this->assertEquals('4.17.21', $lodash['version']);
    }

    public function test_it_parses_pnpm_v6_format(): void
    {
        $deps = (new PnpmLockParser())->parse(file_get_contents($this->fixturesDir . '/pnpm-lock-supported.yaml'));
        $lodash = $this->findByPackage($deps, 'lodash');
        $this->assertNotNull($lodash);
        $this->assertEquals('4.17.21', $lodash['version']);
    }

    public function test_it_parses_pnpm_v9_format(): void
    {
        $deps = (new PnpmLockParser())->parse(file_get_contents($this->fixturesDir . '/pnpm-v9.yaml'));
        $lodash = $this->findByPackage($deps, 'lodash');
        $this->assertNotNull($lodash);
        $this->assertEquals('4.17.21', $lodash['version']);
    }

    public function test_it_parses_pnpm_scoped_package(): void
    {
        $deps = (new PnpmLockParser())->parse(file_get_contents($this->fixturesDir . '/pnpm-v9.yaml'));
        $babel = $this->findByPackage($deps, '@babel/core');
        $this->assertNotNull($babel);
        $this->assertEquals('7.12.3', $babel['version']);
    }

    public function test_it_normalizes_pnpm_peer_dependency_suffix(): void
    {
        $deps = (new PnpmLockParser())->parse(file_get_contents($this->fixturesDir . '/pnpm-v9.yaml'));
        $vite = $this->findByPackage($deps, 'vite');
        $this->assertNotNull($vite);
        $this->assertEquals('5.0.0', $vite['version']);
    }

    public function test_it_queries_osv_and_returns_findings(): void
    {
        $http = $this->mockHttp([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'results' => [
                    [
                        'vulns' => [
                            [
                                'id' => 'GHSA-c3h2-8vjw-963g',
                                'summary' => 'Cross-site Scripting in guzzlehttp/guzzle',
                                'details' => 'Guzzle is a PHP HTTP client...',
                                'aliases' => ['CVE-2022-27776'],
                                'affected' => [
                                    [
                                        'package' => [
                                            'ecosystem' => 'Packagist',
                                            'name' => 'guzzlehttp/guzzle',
                                        ],
                                        'ranges' => [
                                            [
                                                'events' => [
                                                    ['introduced' => '0'],
                                                    ['fixed' => '7.4.3'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [],
                    [],
                ],
            ])),
        ]);

        $scanner = new ScaScanner(
            new ComposerLockParser(),
            new NpmLockParser(),
            new YarnLockParser(),
            new PnpmLockParser(),
            new OsvApiClient($http)
        );
        $content = file_get_contents($this->fixturesDir . '/composer_vulnerable.lock');
        $findings = $scanner->scan($content, [], 'composer.lock', 'https://github.com/repo');

        $this->assertCount(1, $findings);
        $this->assertEquals('ScaScanner', $findings[0]->scanner);
        $this->assertEquals('SCA', $findings[0]->category);
        $this->assertEquals('SEC-SCA-VULN', $findings[0]->scannerRuleId);
        $this->assertEquals('GHSA-c3h2-8vjw-963g - Cross-site Scripting in guzzlehttp/guzzle', $findings[0]->title);
        $this->assertEquals('CVE-2022-27776', $findings[0]->cve);
        $this->assertEquals('composer.lock', $findings[0]->path);
        $this->assertEquals('guzzlehttp/guzzle@7.4.1', $findings[0]->parameter);
        $this->assertStringContainsString('Ecosystem: Packagist', $findings[0]->technicalDetails);
        $this->assertStringContainsString('Fixed Version: 7.4.3', $findings[0]->technicalDetails);
    }

    public function test_it_does_not_fail_scan_if_osv_is_down_and_records_error(): void
    {
        $http = $this->mockHttp([
            new Response(500, [], ''),
            new Response(500, [], ''),
            new Response(500, [], ''),
        ]);

        $osv = new OsvApiClient($http);
        $scanner = new ScaScanner(
            new ComposerLockParser(),
            new NpmLockParser(),
            new YarnLockParser(),
            new PnpmLockParser(),
            $osv
        );
        $content = file_get_contents($this->fixturesDir . '/composer_vulnerable.lock');
        $findings = $scanner->scan($content, [], 'composer.lock', 'https://github.com/repo');

        $this->assertCount(0, $findings);
        $this->assertNotEmpty($osv->getLastErrors());
    }
}
