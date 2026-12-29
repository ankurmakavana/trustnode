<?php

declare(strict_types=1);

namespace TrustNode\Cli\Core\Storage;

use PDO;
use TrustNode\Cli\Core\FingerprintService;
use TrustNode\Cli\Core\NormalizedFinding;
use TrustNode\Cli\Core\SecretRedactor;

class LocalStore
{
    private PDO $pdo;
    private string $dbPath;
    private FingerprintService $fingerprintService;

    public function __construct(?string $dbPath = null)
    {
        $this->dbPath = $dbPath ?? self::defaultDbPath();
        $dir = dirname($this->dbPath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create TrustNode data directory: {$dir}");
            }
        }

        $this->pdo = new PDO('sqlite:' . $this->dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');

        $this->fingerprintService = new FingerprintService();
    }

    public static function defaultHomeDir(): string
    {
        $override = getenv('TRUSTNODE_HOME');
        if (is_string($override) && $override !== '') {
            return rtrim($override, '/\\');
        }

        $home = getenv('HOME') ?: getenv('USERPROFILE');
        if (!is_string($home) || $home === '') {
            throw new \RuntimeException('Cannot determine home directory. Set HOME or TRUSTNODE_HOME.');
        }

        return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.trustnode';
    }

    public static function defaultDbPath(): string
    {
        return self::defaultHomeDir() . DIRECTORY_SEPARATOR . 'trustnode.db';
    }

    public static function defaultCacheDir(): string
    {
        return self::defaultHomeDir() . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'osv';
    }

    public function getDbPath(): string
    {
        return $this->dbPath;
    }

    public function init(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS scans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target TEXT NOT NULL,
    target_type TEXT NOT NULL,
    commit_sha TEXT,
    status TEXT NOT NULL,
    files_scanned INTEGER NOT NULL DEFAULT 0,
    files_skipped INTEGER NOT NULL DEFAULT 0,
    findings_count INTEGER NOT NULL DEFAULT 0,
    severity_counts_json TEXT NOT NULL DEFAULT '{}',
    lifecycle_counts_json TEXT NOT NULL DEFAULT '{}',
    checks_run_json TEXT NOT NULL DEFAULT '[]',
    checks_failed_json TEXT NOT NULL DEFAULT '[]',
    started_at TEXT NOT NULL,
    completed_at TEXT
);

CREATE TABLE IF NOT EXISTS scan_reports (
    scan_id INTEGER PRIMARY KEY REFERENCES scans(id) ON DELETE CASCADE,
    pdf_path TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS finding_identities (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    lifecycle_status TEXT NOT NULL,
    first_seen_at TEXT NOT NULL,
    last_seen_at TEXT NOT NULL,
    resolved_at TEXT,
    resolved_by_scan_id INTEGER,
    UNIQUE(target, fingerprint)
);

CREATE TABLE IF NOT EXISTS findings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scan_id INTEGER NOT NULL,
    finding_identity_id INTEGER NOT NULL,
    scanner TEXT,
    scanner_rule_id TEXT,
    category TEXT,
    title TEXT NOT NULL,
    severity TEXT NOT NULL,
    cvss REAL,
    cve TEXT,
    cwe TEXT,
    path TEXT,
    line_number INTEGER,
    parameter TEXT,
    description TEXT,
    remediation TEXT,
    technical_details TEXT,
    evidence TEXT,
    url TEXT,
    lifecycle_status TEXT NOT NULL,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    FOREIGN KEY (scan_id) REFERENCES scans(id) ON DELETE CASCADE,
    FOREIGN KEY (finding_identity_id) REFERENCES finding_identities(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS finding_lifecycle_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    finding_identity_id INTEGER NOT NULL,
    scan_id INTEGER NOT NULL,
    state TEXT NOT NULL,
    recorded_at TEXT NOT NULL,
    UNIQUE(finding_identity_id, scan_id),
    FOREIGN KEY (finding_identity_id) REFERENCES finding_identities(id) ON DELETE CASCADE,
    FOREIGN KEY (scan_id) REFERENCES scans(id) ON DELETE CASCADE
);
SQL);

        @chmod($this->dbPath, 0600);
    }

    /**
     * @param NormalizedFinding[] $findings
     * @param array{files_scanned:int, files_skipped:int, checks_run:string[], checks_failed:string[]} $stats
     * @return array<string, mixed>
     */
    public function recordScan(
        string $target,
        string $targetType,
        array $findings,
        array $stats,
        string $startedAt,
        string $completedAt,
        ?string $commitSha = null
    ): array {
        $this->init();

        $this->pdo->beginTransaction();
        try {
            $previousScan = $this->getPreviousCompletedScan($target);

            $stmt = $this->pdo->prepare(
                'INSERT INTO scans (target, target_type, commit_sha, status, files_scanned, files_skipped, findings_count, checks_run_json, checks_failed_json, started_at, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $target,
                $targetType,
                $commitSha,
                'completed',
                $stats['files_scanned'] ?? 0,
                $stats['files_skipped'] ?? 0,
                count($findings),
                json_encode(array_values($stats['checks_run'] ?? [])),
                json_encode(array_values($stats['checks_failed'] ?? [])),
                $startedAt,
                $completedAt,
            ]);
            $scanId = (int) $this->pdo->lastInsertId();

            $previousIdentityIds = [];
            if ($previousScan !== null) {
                $pStmt = $this->pdo->prepare('SELECT DISTINCT finding_identity_id FROM findings WHERE scan_id = ?');
                $pStmt->execute([(int) $previousScan['id']]);
                $previousIdentityIds = array_map('intval', $pStmt->fetchAll(PDO::FETCH_COLUMN));
            }

            $severityCounts = [
                'critical' => 0,
                'high' => 0,
                'medium' => 0,
                'low' => 0,
                'info' => 0,
            ];
            $lifecycleCounts = [
                'new' => 0,
                'recurring' => 0,
                'resolved' => 0,
                'regression' => 0,
            ];

            $currentIdentityIds = [];
            $storedFindings = [];

            foreach ($findings as $finding) {
                $fingerprint = $this->fingerprintService->generate($finding, $target);
                $identity = $this->findOrCreateIdentity($target, $fingerprint, $startedAt);
                $identityId = (int) $identity['id'];
                $currentIdentityIds[$identityId] = true;

                if ($previousScan !== null && in_array($identityId, $previousIdentityIds, true)) {
                    $state = 'recurring';
                } else {
                    $wasPreviouslyKnown = $identity['first_seen_at'] < $startedAt && !$identity['_is_new'];
                    $wasPreviouslyResolved = $identity['resolved_at'] !== null || $identity['lifecycle_status'] === 'resolved';
                    $state = ($wasPreviouslyKnown || $wasPreviouslyResolved) ? 'regression' : 'new';
                }

                $lifecycleCounts[$state]++;

                $severity = strtolower($finding->severity ?? 'info');
                if (!isset($severityCounts[$severity])) {
                    $severity = 'info';
                }
                $severityCounts[$severity]++;

                $evidence = $finding->category === 'Secret'
                    ? '[REDACTED: ' . ($finding->scannerRuleId ?? 'SECRET') . ']'
                    : SecretRedactor::redact($finding->evidence);

                $description = SecretRedactor::redact($finding->description);
                $techDetails = SecretRedactor::redact($finding->technicalDetails);
                $remediation = SecretRedactor::redact($finding->remediation);

                $uId = $this->pdo->prepare(
                    'UPDATE finding_identities SET lifecycle_status = ?, last_seen_at = ?, resolved_at = NULL, resolved_by_scan_id = NULL WHERE id = ?'
                );
                $uId->execute([$state, $startedAt, $identityId]);

                $fStmt = $this->pdo->prepare(
                    'INSERT INTO findings (
                        scan_id, finding_identity_id, scanner, scanner_rule_id, category, title, severity,
                        cvss, cve, cwe, path, line_number, parameter, description, remediation,
                        technical_details, evidence, url, lifecycle_status, metadata_json
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $fStmt->execute([
                    $scanId,
                    $identityId,
                    $finding->scanner,
                    $finding->scannerRuleId,
                    $finding->category,
                    $finding->title,
                    $severity,
                    $finding->cvss,
                    $finding->cve,
                    $finding->cwe,
                    $finding->path,
                    $finding->lineNumber,
                    $finding->parameter,
                    $description,
                    $remediation,
                    $techDetails,
                    $evidence,
                    $finding->url,
                    $state,
                    json_encode($finding->metadata),
                ]);

                $hStmt = $this->pdo->prepare(
                    'INSERT INTO finding_lifecycle_history (finding_identity_id, scan_id, state, recorded_at)
                     VALUES (?, ?, ?, ?)
                     ON CONFLICT(finding_identity_id, scan_id) DO UPDATE SET state = excluded.state, recorded_at = excluded.recorded_at'
                );
                $hStmt->execute([$identityId, $scanId, $state, $completedAt]);

                $storedFindings[] = [
                    'id' => (int) $this->pdo->lastInsertId(),
                    'finding_identity_id' => $identityId,
                    'scanner' => $finding->scanner,
                    'scanner_rule_id' => $finding->scannerRuleId,
                    'category' => $finding->category,
                    'title' => $finding->title,
                    'severity' => $severity,
                    'cvss' => $finding->cvss,
                    'cve' => $finding->cve,
                    'cwe' => $finding->cwe,
                    'path' => $finding->path,
                    'line_number' => $finding->lineNumber,
                    'parameter' => $finding->parameter,
                    'description' => $description,
                    'remediation' => $remediation,
                    'technical_details' => $techDetails,
                    'evidence' => $evidence,
                    'url' => $finding->url,
                    'lifecycle_status' => $state,
                    'metadata' => $finding->metadata,
                ];
            }

            if ($previousScan !== null) {
                $resolvedIds = array_values(array_diff($previousIdentityIds, array_keys($currentIdentityIds)));
                foreach ($resolvedIds as $resolvedId) {
                    $rStmt = $this->pdo->prepare(
                        'UPDATE finding_identities SET lifecycle_status = ?, resolved_at = ?, resolved_by_scan_id = ? WHERE id = ?'
                    );
                    $rStmt->execute(['resolved', $completedAt, $scanId, $resolvedId]);

                    $hStmt = $this->pdo->prepare(
                        'INSERT INTO finding_lifecycle_history (finding_identity_id, scan_id, state, recorded_at)
                         VALUES (?, ?, ?, ?)
                         ON CONFLICT(finding_identity_id, scan_id) DO UPDATE SET state = excluded.state, recorded_at = excluded.recorded_at'
                    );
                    $hStmt->execute([$resolvedId, $scanId, 'resolved', $completedAt]);
                    $lifecycleCounts['resolved']++;
                }
            }

            $uScan = $this->pdo->prepare(
                'UPDATE scans SET severity_counts_json = ?, lifecycle_counts_json = ? WHERE id = ?'
            );
            $uScan->execute([
                json_encode($severityCounts),
                json_encode($lifecycleCounts),
                $scanId,
            ]);

            $this->pdo->commit();

            $prevCount = $previousScan !== null ? (int) $previousScan['findings_count'] : 0;
            $netChange = count($findings) - $prevCount;
            $assessment = $previousScan === null
                ? 'initial_baseline'
                : ($netChange < 0 ? 'improving' : ($netChange > 0 ? 'worsening' : 'unchanged'));

            return [
                'id' => $scanId,
                'target' => $target,
                'target_type' => $targetType,
                'commit_sha' => $commitSha,
                'status' => 'completed',
                'started_at' => $startedAt,
                'completed_at' => $completedAt,
                'files_scanned' => (int) ($stats['files_scanned'] ?? 0),
                'files_skipped' => (int) ($stats['files_skipped'] ?? 0),
                'skipped_reasons' => $stats['skipped_reasons'] ?? [],
                'checks_run' => array_values($stats['checks_run'] ?? []),
                'checks_failed' => array_values($stats['checks_failed'] ?? []),
                'findings_count' => count($findings),
                'severity_counts' => $severityCounts,
                'lifecycle_counts' => $lifecycleCounts,
                'posture' => [
                    'previous_scan_id' => $previousScan !== null ? (int) $previousScan['id'] : null,
                    'previous_open_count' => $prevCount,
                    'current_open_count' => count($findings),
                    'net_change' => $netChange,
                    'assessment' => $assessment,
                ],
                'findings' => $storedFindings,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function listScans(int $limit = 50): array
    {
        $this->init();
        $stmt = $this->pdo->prepare('SELECT * FROM scans ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static function (array $row): array {
            $row['severity_counts'] = json_decode($row['severity_counts_json'] ?? '{}', true) ?: [];
            $row['lifecycle_counts'] = json_decode($row['lifecycle_counts_json'] ?? '{}', true) ?: [];
            $row['checks_run'] = json_decode($row['checks_run_json'] ?? '[]', true) ?: [];
            $row['checks_failed'] = json_decode($row['checks_failed_json'] ?? '[]', true) ?: [];
            unset($row['severity_counts_json'], $row['lifecycle_counts_json'], $row['checks_run_json'], $row['checks_failed_json']);
            return $row;
        }, $stmt->fetchAll());
    }

    public function saveReportPath(int $id, string $path): void
    {
        $absolute = realpath($path);
        if ($absolute === false || !is_file($absolute)) {
            throw new \RuntimeException('PDF report could not be located.');
        }
        $this->pdo->prepare('INSERT INTO scan_reports (scan_id, pdf_path) VALUES (?, ?)')->execute([$id, $absolute]);
    }

    public function getScan(int $id): ?array
    {
        $this->init();
        $query = $this->pdo->prepare('SELECT scans.*, pdf_path FROM scans LEFT JOIN scan_reports ON scans.id = scan_reports.scan_id WHERE scans.id = ?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function listTargets(): array
    {
        $this->init();
        return $this->pdo->query('SELECT target, COUNT(*) AS total, MAX(id) AS latest FROM scans GROUP BY target ORDER BY latest DESC')->fetchAll();
    }

    public function listFindings(int $id): array
    {
        $this->init();
        $query = $this->pdo->prepare('SELECT severity, title, path, line_number FROM findings WHERE scan_id = ? ORDER BY id');
        $query->execute([$id]);
        return $query->fetchAll();
    }

    private function getPreviousCompletedScan(string $target): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM scans WHERE target = ? AND status = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$target, 'completed']);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function findOrCreateIdentity(string $target, string $fingerprint, string $now): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM finding_identities WHERE target = ? AND fingerprint = ?');
        $stmt->execute([$target, $fingerprint]);
        $row = $stmt->fetch();
        if ($row !== false) {
            $row['_is_new'] = false;
            return $row;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO finding_identities (target, fingerprint, lifecycle_status, first_seen_at, last_seen_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $ins->execute([$target, $fingerprint, 'new', $now, $now]);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'target' => $target,
            'fingerprint' => $fingerprint,
            'lifecycle_status' => 'new',
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'resolved_at' => null,
            '_is_new' => true,
        ];
    }
}
