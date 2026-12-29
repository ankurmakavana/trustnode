# TrustNode Community Edition

TrustNode scans a local folder or a GitHub repository for unsafe code, exposed secrets, vulnerable dependencies and configuration issues. It saves scan history in SQLite and writes HTML and JSON reports.

## Quick Start

Install Composer and PHP 8.2+ with `pdo_sqlite`, `json`, `mbstring`, `zip`, `curl`, and `openssl`.

### 1. Install CLI dependencies
```bash
git clone https://github.com/ankurmakavana/trustnode.git
cd trustnode/cli
composer install
cd ..
```

### 2. Set up the local database
```bash
php cli/bin/trustnode setup
```

### 3. Scan a GitHub repository or local folder
```bash
php cli/bin/trustnode scan https://github.com/owner/repo
php cli/bin/trustnode scan path/to/folder
```

For a private GitHub repository, pass the name of an environment variable holding your token (never the token itself):
```bash
php cli/bin/trustnode scan https://github.com/owner/private-repo --token-env=GITHUB_TOKEN
```

### 4. Report & CI options
Reports are written to `trustnode-reports/` (configurable with `--output`) in HTML, PDF, and JSON formats.
```bash
php cli/bin/trustnode scan . --format=html,pdf,json --output=trustnode-reports
php cli/bin/trustnode scan . --fail-on=high
```
Exit code `0`: no finding at or above `--fail-on`. `1`: findings found. `2`: scan failed.

Each report includes:
- **Cover:** project, target, scan date with time zone, TrustNode version, commit scanned (`N/A (local folder)` for local scans)
- **Summary:** overall risk rating with reason, counts by severity, top 3 actions
- **Scope:** files scanned and skipped with reasons, checks run, checks failed
- **Findings index & detail:** ID, severity, confidence, engine, `file:line`, masked snippet, attacker impact, fix with before/after example, CWE/CVE/fixed version
- **Dependencies:** vulnerable package, installed version, fixed version, severity, advisory ID
- **Changes since last scan:** new, recurring, resolved, regression, net change, posture assessment
- **Method and limitations**

### 5. View history & run diagnostics
```bash
php cli/bin/trustnode history
php cli/bin/trustnode doctor
```

---

## Commands

| Command | Purpose |
|---|---|
| `setup` | Check requirements and write permissions, create the local SQLite database in `~/.trustnode/` |
| `scan <url or folder>` | Scan a GitHub repository URL or local folder and write reports |
| `history` | List earlier scans stored locally |
| `doctor` | Diagnose local environment problems |

---

## Capabilities

| Category | Status | Coverage |
|---|---|---|
| Code Security (SAST) | Partial | PHP static rules for SQL injection, command injection (including direct superglobal sinks such as `system($_GET["cmd"])`), `eval`, and path traversal |
| Secret Detection | Implemented | AWS, GitHub, GitLab, Stripe, Slack, GCP, private keys, JWT, and high-entropy generic secret assignments; values are redacted in output, logs, database, and reports |
| Dependency / SCA | Partial | Lockfiles: `composer.lock`, `package-lock.json` (v1-v3), `yarn.lock` (v1), `pnpm-lock.yaml` (v5-v9) via [OSV.dev](https://osv.dev); uses advisory severity / CVSS v3 score when available |
| Container | Partial | `Dockerfile` (unpinned `:latest`/implicit latest, `USER root`, curl/wget pipe to shell, `ADD`) and `docker-compose` (`privileged`, Docker socket mount, `network_mode: host`) |
| Kubernetes | Partial | Raw YAML manifests for privileged containers, `hostNetwork`, `hostPID`, `hostPath`, `allowPrivilegeEscalation`, `runAsUser: 0`, and `LoadBalancer` services |

## Data and limitations

Set `TRUSTNODE_HOME` to change the local data directory. GitHub URLs require an archive download. Dependency checks send package names and versions to OSV.dev; when OSV cannot be reached, the report shows a failed-check warning and must not be read as "no vulnerabilities". Static rules can miss issues or report false positives. Keep reports private.

See the [capability baseline](SECURITY_CAPABILITY_BASELINE.md), [contribution guide](CONTRIBUTING.md), [security policy](SECURITY.md) and [Apache 2.0 license](LICENSE).
