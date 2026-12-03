# Roadmap

- **M1 — Core Domain & Security** *(implemented)*: `Template`, `Step`, `Execution`,
  `Access`, `ActionExecutor` (allowlist + HITL + HMAC), `RealtimeSync`, `HiveBridge`,
  admin config UI, AJAX endpoint, and unit tests.
- **M2 — GLPI Database Tables & Ticket Tab UI**: `glpi_plugin_runbooks_templates`,
  `glpi_plugin_runbooks_executions`, automatic `ITEM_ADD` attachment, and interactive
  Twig ticket tab UI.
- **M3 — Live Multi-Technician Sync & `glpi-hive` Integration**: browser subscriber for
  `rb:ev` via `glpi-realtime` and one-click "Attach suggested runbook" from `glpi-hive`.
- **M4 — GLPI 11 & 12 E2E Matrix & Packaging**: disposable GLPI 11 & 12 functional tests,
  PHPStan level max in CI, and release packaging.
