# TrustNode

TrustNode scans a local folder or a GitHub repository for unsafe code, exposed secrets, vulnerable dependencies and configuration issues. It saves scan history in SQLite and writes one PDF per scan.

## Quick Start

If the CLI is already on your PATH, run `trustnode setup` once to check requirements and initialize SQLite. TrustNode runs locally without Docker.



Install Git, Composer and PHP 8.2+ with `pdo_sqlite`, `json`, `mbstring`, `zip`, `curl`, and `openssl`.

### 1. Install the CLI

**Linux and macOS**
```bash
git clone --branch master https://github.com/ankurmakavana/trustnode.git
cd trustnode
composer install --working-dir=cli
mkdir -p "$HOME/.local/bin"
ln -s "$PWD/cli/bin/trustnode" "$HOME/.local/bin/trustnode"
export PATH="$HOME/.local/bin:$PATH"
```

Keep the checkout in place because the command links to it. If `~/.local/bin` is missing from your PATH in new terminals, add the export line to `~/.bashrc` or `~/.zshrc`. You can now run `trustnode` from any folder.

**Windows (PowerShell)**

From the repository root, run `composer install --working-dir=cli`. Add the full path of the `cli\bin` folder to your user PATH and open a new terminal. For the current PowerShell session:

```powershell
$env:Path = "$(Resolve-Path .\cli\bin);$env:Path"
```

### 2. Run setup once
```bash
trustnode setup
```

### 3. Scan a GitHub repository or local folder
```bash
trustnode scan https://github.com/owner/repo
trustnode scan path/to/folder
```

For a private GitHub repository, pass the name of an environment variable holding your token (never the token itself):
```bash
trustnode scan https://github.com/owner/private-repo --token-env=GITHUB_TOKEN
```

### 4. Report & CI options
Reports are written to `trustnode-reports/` (configurable with `--output`) as a single PDF per scan.
```bash
trustnode scan . --output=trustnode-reports
trustnode scan . --fail-on=high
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
trustnode history
trustnode doctor
```

---

## Commands

| Command | Purpose |
|---|---|
| `trustnode setup` | Check requirements and initialize local SQLite storage |
| `trustnode scan <url or folder>` | Scan a GitHub repository or local folder and write one PDF |
| `trustnode history --limit=5` | Show the last five scans (default 20 without `--limit`) |
| `trustnode doctor` | Diagnose local environment problems |
| `trustnode update --check` | Check the remote branch without installing changes |
| `trustnode update` | Apply the latest fast-forward update and install locked CLI dependencies |
| `trustnode uninstall` | Confirm removal of the launcher, local history and advisory cache |
| `trustnode list` | List available commands |
| `trustnode help scan` | Show usage for a command, e.g. `scan` |
| `trustnode completion bash` | Print a shell completion script |
| `trustnode --version` | Print the CLI version |

## Scan history and PDF commands

Use the local scan ID from `trustnode history`. Scans run in the foreground. Only saved scans appear in history.

| Command | Local behavior |
|---|---|
| `trustnode scan list` | Same as `trustnode history`. Use `trustnode scan ./list` for a folder named list. |
| `trustnode scan status <id>` | Show the saved scan status, target and finding count |
| `trustnode repositories` | List previously scanned targets with scan counts and latest IDs |
| `trustnode findings [id]` | Show finding titles, severity and locations for the latest or specified scan |
| `trustnode report <id>` | Show the original PDF path |
| `trustnode report status <id>` | Check whether the PDF is still available |
| `trustnode report download <id> -o review.pdf` | Copy the saved PDF to a new file. Omit `-o` to use the original filename in the current directory. |
| `trustnode status` | Show standalone mode and the latest saved scan |
| `trustnode start`, `trustnode stop`, `trustnode restart` | Explain why these service commands have no effect in standalone mode |

PDF paths are recorded locally for new scans. For older scans or moved files, open the original PDF manually. Report commands never rescan a target.

## Update

Run from any folder with Git and Composer on your PATH. The command uses the installation checkout and its configured `origin`. Verify that remote points to the TrustNode source you trust.

```sh
trustnode update --check
trustnode update
```

Use a clean checkout. The updater follows `origin/main` on `main` and `origin/master` on `master`. The updater stops on tracked edits or divergent commits. It never resets your checkout. If Composer fails after the code changes, run `composer install --working-dir=cli` from the checkout root before using the CLI again.

For older installations where `trustnode update` is missing, run these commands once from the TrustNode checkout on `main`:

```sh
git pull --ff-only origin main
composer install --working-dir=cli
trustnode list
```

## Uninstall

Run `trustnode uninstall` and review the paths before confirming. Stop active scans first. Use `trustnode uninstall --yes` for unattended removal. This permanently deletes scan history in the active TrustNode home (`TRUSTNODE_HOME` or `~/.trustnode`) and its OSV cache.

The command removes the Linux/macOS link in `~/.local/bin` if it points to this installation. On Windows, remove the checkout's `cli\bin` entry from your user PATH. Open a new terminal after changing PATH.

To finish removing the program and its Composer dependencies, delete the checkout manually after saving any local changes and reports. PDFs in other folders stay in place. PHP and Composer are shared system tools.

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
