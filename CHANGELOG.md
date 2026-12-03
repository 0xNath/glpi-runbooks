# Changelog

All notable changes to `glpi-runbooks` are documented in this file.

## [Unreleased]

### Added
- Initial GLPI 11 & 12 plugin scaffold (`plugin/`, key `runbooks`, namespace `GlpiPlugin\Runbooks`, PHP >= 8.2, `GPL-3.0-or-later`, fail-open `setup.php` with `Hooks::SECURED_CONFIGS` and `Hooks::CONFIG_PAGE`).
- Reusable interactive runbook templates (`src/Template.php`, `src/Step.php`) supporting `check`, `input`, and `action` steps, ITIL category auto-matching, and Ticket/Change/Problem attachment.
- Per-item execution state (`src/Execution.php`): step checkoffs, structured variable capture, completion percentage, required step checks, and full chronological audit trail.
- Approval-gated n8n `action` step executor (`src/ActionExecutor.php`, `src/Access.php`): enforces `plugin_runbooks_exec` profile right, admin URL allowlist, bound SHA-256 HITL confirmation hash, HMAC-SHA256 (`X-Runbooks-Signature-256`) + Bearer webhook auth, and fail-open error handling.
- Optional ecosystem integrations: `src/RealtimeSync.php` (Valkey `rb:state:*` / `rb:ev` live step sync) and `src/HiveBridge.php` (entity-scoped runbook suggestion hook for `glpi-hive`).
- Configuration page (`front/config.php`), AJAX step endpoint (`ajax/step.php`), documentation (`docs/{architecture,security,integrations,roadmap}.md`), CI workflow, and PHP unit test suites (`plugin/tests/*_test.php`).
