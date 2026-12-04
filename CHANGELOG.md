# Changelog

All notable changes to `glpi-runbooks` are documented in this file.

## [0.2.0] - 2026-12-04

### Added
- **Built-In Production Runbook Library** (`src/RunbookLibrary.php`): 5 validated ITIL/SRE templates ready to clone & execute (`db_failover_mariadb`, `ad_account_lockout`, `tls_cert_rotation`, `ransomware_containment`, `network_switch_flap`).
- **Conditional Step Branching & Rollback Engine** (`src/BranchEvaluator.php`, `src/ExecutionEngine.php`, extended `src/Step.php`): deterministic, zero-`eval()` `when` preconditions and `on_failure` policies (`continue` | `abort` | `rollback`) that activate designated rollback steps in reverse execution order on critical failure.
- **Execution Audit Report Exporter** (`src/ExecutionExporter.php`): exports runs to Markdown and JSON with automatic secret-field masking (`[REDACTED]`), HITL approvals, skipped branches, rollback trace, and chronological audit log.
- **Native GLPI 11/12 Tabler Interactive Runner UI** (`front/runner.php`, `public/css/runbooks.css`, `public/js/runbooks.js`): strict-CSP Tabler checklist runner with live progress bar, structured input forms, conditional branch badges, 2-step HITL n8n confirmation card, rollback banner, and 1-click Markdown/JSON audit export.
- Unit test suites (`plugin/tests/runbook_library_test.php`, `plugin/tests/branch_and_rollback_test.php`, `plugin/tests/execution_exporter_test.php`).

### Fixed
- Guarded deprecated `Session::checkCSRF()` calls on GLPI 12 in `ajax/step.php` alongside `front/config.php` and added `mode=action` HITL execution dispatch.

## [0.1.0] - 2026-12-03

### Added
- Initial GLPI 11 & 12 plugin scaffold (`plugin/`, key `runbooks`, namespace `GlpiPlugin\Runbooks`, PHP >= 8.2, `GPL-3.0-or-later`, fail-open `setup.php` with `Hooks::SECURED_CONFIGS` and `Hooks::CONFIG_PAGE`).
- Reusable interactive runbook templates (`src/Template.php`, `src/Step.php`) supporting `check`, `input`, and `action` steps, ITIL category auto-matching, and Ticket/Change/Problem attachment.
- Per-item execution state (`src/Execution.php`): step checkoffs, structured variable capture, completion percentage, required step checks, and full chronological audit trail.
- Approval-gated n8n `action` step executor (`src/ActionExecutor.php`, `src/Access.php`): enforces `plugin_runbooks_exec` profile right, admin URL allowlist, bound SHA-256 HITL confirmation hash, HMAC-SHA256 (`X-Runbooks-Signature-256`) + Bearer webhook auth, and fail-open error handling.
- Optional ecosystem integrations: `src/RealtimeSync.php` (Valkey `rb:state:*` / `rb:ev` live step sync) and `src/HiveBridge.php` (entity-scoped runbook suggestion hook for `glpi-hive`).
- Configuration page (`front/config.php`), AJAX step endpoint (`ajax/step.php`), documentation (`docs/{architecture,security,integrations,roadmap}.md`), CI workflow, and PHP unit test suites (`plugin/tests/*_test.php`).
