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
Reports are written to `trustnode-reports/` (configurable with `--output`).
```bash
php cli/bin/trustnode scan . --format=html,json --output=trustnode-reports
php cli/bin/trustnode scan . --fail-on=high
```
Exit code `0`: no finding at or above `--fail-on`. `1`: findings found. `2`: scan failed.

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

## Data and limitations

Set `TRUSTNODE_HOME` to change the local data directory. GitHub URLs require an archive download. Dependency checks send package names and versions to OSV. Review warnings for incomplete checks. Static analysis can miss issues or flag safe code. Keep reports private.

See the [capability baseline](SECURITY_CAPABILITY_BASELINE.md), [contribution guide](CONTRIBUTING.md), [security policy](SECURITY.md) and [Apache 2.0 license](LICENSE).
