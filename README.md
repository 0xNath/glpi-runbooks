# glpi-runbooks

[![CI](https://github.com/0xNath/glpi-runbooks/actions/workflows/ci.yml/badge.svg)](https://github.com/0xNath/glpi-runbooks/actions/workflows/ci.yml)
[![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-2f6feb)](plugin/setup.php)
[![PHP >= 8.2](https://img.shields.io/badge/PHP-%E2%89%A58.2-777bb4)](plugin/)
[![License: GPL-3.0-or-later](https://img.shields.io/github/license/0xNath/glpi-runbooks)](LICENSE)

Interactive operational checklists and HITL-gated executable n8n runbooks for **GLPI 11 and 12**.

| | |
|---|---|
| ![Interactive runbook checklist with live glpi-realtime sync and HITL-gated n8n step](docs/img/interactive-checklist.png) | ![n8n action execution result and chronological per-item audit trail](docs/img/hitl-audit.png) |

## Key Features

- **Reusable Runbook Templates** (`Template`, `Step`):
  - Attach automatically by ITIL category or manually on **Ticket**, **Change**, and **Problem**.
  - Supports three step kinds: `check` (checklist item), `input` (structured variable capture),
    and `action` (allowlisted n8n webhook).
- **Per-Item Execution State & Audit Trail** (`Execution`):
  - Tracks step checkoffs, collected structured variables, completion percentage, required
    step completion, and a full chronological audit trail (who completed/unchecked/executed
    each step and when).
- **Approval-Gated n8n Executable Steps** (`ActionExecutor`):
  - Requires dedicated GLPI profile right `plugin_runbooks_exec`, admin endpoint allowlist,
    and explicit Human-in-the-Loop confirmation bound to the exact item, step, and payload hash.
  - Signs outgoing webhook requests with HMAC-SHA256 (`X-Runbooks-Signature-256`) and
    optional Bearer token; strictly fail-open.
- **Optional Ecosystem Integrations (Fail-Open)**:
  - **`glpi-realtime` sync** (`RealtimeSync`): publishes step updates to Valkey (`rb:state:*`,
    `rb:ev`) so two technicians on the same ticket see checked steps live.
  - **`glpi-hive` suggestion hook** (`HiveBridge`): recommends entity-authorized runbook
    templates matching a ticket's ITIL category and keywords.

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
for t in plugin/tests/*_test.php; do
  php "$t"
done
```

## License

GPL-3.0-or-later — see [LICENSE](LICENSE).
