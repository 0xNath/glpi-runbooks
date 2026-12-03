# glpi-runbooks: notes for Claude Code

Interactive checklists and executable n8n runbooks plugin for GLPI 11 and 12
(`plugin/`, PHP 8.2+, plugin key `runbooks`, namespace `GlpiPlugin\Runbooks`).

See [README.md](README.md), [docs/architecture.md](docs/architecture.md),
[docs/security.md](docs/security.md), [docs/integrations.md](docs/integrations.md),
and [docs/roadmap.md](docs/roadmap.md).

## Working rules

- Answer the maintainer in **French**; code, comments, docs, and commit messages in
  **English**.
- Never write system configuration (`/etc`, systemd units, vhosts). No `sudo`.
- Pin GitHub Actions to full commit SHAs with the version in a comment.

## Security & architectural invariants

1. **Fail-open everywhere**: `plugin/setup.php` wraps runtime hook registration in
   `try { ... } catch (\Throwable)` after registering `Hooks::SECURED_CONFIGS`.
2. **GLPI is the sole authority on rights**: `plugin_runbooks` gates checklist usage;
   `plugin_runbooks_exec` gates n8n `action` step execution.
3. **Allowlisted, HITL-confirmed n8n actions**: `ActionExecutor` verifies
   `plugin_runbooks_exec`, admin allowlist, and a bound SHA-256 confirmation hash before
   signing (`X-Runbooks-Signature-256`) and sending any webhook request.
4. **Full audit trail**: every checkoff, uncheck, variable capture, and action execution
   (or denial/failure) is recorded in `Execution::auditLog()`.
5. **Optional ecosystem integrations (fail-open)**: `RealtimeSync` (Valkey `rb:ev` /
   `rb:state:*`) and `HiveBridge` (entity-scoped template suggestion).

## Verify, do not assume

```bash
for f in plugin/setup.php plugin/hook.php plugin/front/*.php plugin/ajax/*.php plugin/src/*.php plugin/tests/*.php; do php -l "$f"; done
for t in plugin/tests/*_test.php; do php "$t"; done
```
