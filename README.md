# glpi-runbooks

[![CI](https://github.com/0xNath/glpi-runbooks/actions/workflows/ci.yml/badge.svg)](https://github.com/0xNath/glpi-runbooks/actions/workflows/ci.yml)
[![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-2f6feb)](plugin/setup.php)
[![PHP >= 8.2](https://img.shields.io/badge/PHP-%E2%89%A58.2-777bb4)](plugin/)
[![License: GPL-3.0-or-later](https://img.shields.io/github/license/0xNath/glpi-runbooks)](LICENSE)

Interactive operational checklists, conditional branching, automatic reverse-order rollbacks, and HITL-gated executable n8n runbooks for **GLPI 11 and 12**.

## Screenshots (GLPI 12)

| Interactive Runbook Runner (`front/runner.php`) | Plugin Configuration (`front/config.php`) |
|---|---|
| ![GLPI 12 Interactive Tabler Runbook Runner loaded with MariaDB Primary Failover](docs/img/runner.png) | ![GLPI 12 Runbooks plugin configuration](docs/img/config.png) |

## Key Features

- **Built-In Production Runbook Library** (`RunbookLibrary`):
  - Ships 5 validated, structured ITIL/SRE operational runbooks ready to clone & execute:
    1. `db_failover_mariadb` — MariaDB / Galera Primary Failover (pre-flight checks, read-only lock, replica promotion, VIP/DNS check, reverse-order rollback).
    2. `ad_account_lockout` — Active Directory / Entra Account Lockout Triage (bad-password source check, conditional `glpi-vault` reset, HITL unlock).
    3. `tls_cert_rotation` — TLS Certificate Emergency Rotation (expiry verification, backup bundle, deploy, reload & probe, rollback on probe failure).
    4. `ransomware_containment` — Ransomware Endpoint Isolation (HITL EDR isolation, session revocation, forensic snapshot, conditional `glpi-warroom` SEV1 trigger, `glpi-siem-bridge` legal-hold log).
    5. `network_switch_flap` — Core Switch Port Flap Diagnostics (LLDP/port error check, STP status, failover path validation, conditional port shut with rollback).
- **Conditional Step Branching & Rollback Engine** (`BranchEvaluator`, `ExecutionEngine`):
  - Deterministic, zero-`eval()` step preconditions (`when`, e.g. `inputs.severity == "sev1"`, `steps.preflight.status == "failed"`).
  - Explicit `on_failure` policies (`continue` | `abort` | `rollback`) that automatically activate designated rollback steps in reverse execution order when a critical step fails.
- **Execution Audit Report Exporter** (`ExecutionExporter`):
  - Exports completed, aborted, or rolled-back runs to Markdown and JSON with automatic secret-field masking (`[REDACTED]`), HITL approvals, skipped branches, rollback trace, and full audit log — ready to attach to GLPI Tickets/Changes or `glpi-warroom` post-mortems.
- **Native GLPI 11/12 Tabler Interactive Runner UI** (`front/runner.php`, `public/css/runbooks.css`, `public/js/runbooks.js`):
  - Step-by-step Tabler checklist runner with strict CSP compliance (`script-src 'self'`, `style-src 'self'`, zero inline scripts/styles/handlers), live progress bar, structured input forms, conditional branch badges, 2-step HITL n8n confirmation card, rollback banner, and 1-click Markdown/JSON audit export.
- **Approval-Gated n8n Executable Steps** (`ActionExecutor`):
  - Requires dedicated GLPI profile right `plugin_runbooks_exec`, admin endpoint allowlist, and explicit Human-in-the-Loop confirmation bound to the exact item, step, and payload hash.
  - Signs outgoing webhook requests with HMAC-SHA256 (`X-Runbooks-Signature-256`) and optional Bearer token; strictly fail-open.
- **Optional Ecosystem Integrations (Fail-Open)**:
  - **`glpi-realtime` sync** (`RealtimeSync`): publishes step updates to Valkey (`rb:state:*`, `rb:ev`) so two technicians on the same ticket see checked steps live.
  - **`glpi-hive` suggestion hook** (`HiveBridge`): recommends entity-authorized runbook templates matching a ticket's ITIL category and keywords.

## Documentation

- [Architecture](docs/architecture.md)
- [Security & Trust Model](docs/security.md)
- [Integrations & Credentials Guide](docs/integrations.md)
- [Roadmap](docs/roadmap.md)

## Development Quickstart

```bash
for f in plugin/setup.php plugin/hook.php plugin/front/*.php plugin/ajax/*.php plugin/src/*.php plugin/tests/*.php; do
  php -l "$f"
done
node --check plugin/public/js/runbooks.js
for t in plugin/tests/*_test.php; do
  php "$t"
done
```

## License

GPL-3.0-or-later — see [LICENSE](LICENSE).
