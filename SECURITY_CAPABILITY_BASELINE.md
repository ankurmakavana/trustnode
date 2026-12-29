# TrustNode CLI security capabilities

The [CLI entry point](cli/bin/trustnode) registers setup, scan, history and doctor. Scans read a local folder or a GitHub archive and run in the foreground.

- [Core checks](cli/src/Core/) cover source patterns, secrets, dependency lockfiles, container definitions and Kubernetes manifests. Static rules can miss issues and produce false positives.
- [GitHub downloads](cli/src/Core/Fetch/GitHubArchiveFetcher.php) use repository archives. Supply a private token through the environment and pass the variable name with `--token-env`.
- [Dependency checks](cli/src/Core/Vulnerability/OsvApiClient.php) query OSV with package metadata. Network failures can leave coverage incomplete.
- [Local storage](cli/src/Core/Storage/LocalStore.php) uses SQLite. Protect the data directory and generated HTML and JSON reports as sensitive files.

Run `php vendor/bin/phpunit` from `cli/` after Composer installation. The [CLI tests](cli/tests/) exercise local workflows and scanner behavior.
