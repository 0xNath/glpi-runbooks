# Architecture

`glpi-runbooks` is a pure-PHP GLPI 11 & 12 plugin (`plugin/`, key `runbooks`, namespace
`GlpiPlugin\Runbooks`) providing structured operational checklists and approval-gated n8n
automation steps on `Ticket`, `Change`, and `Problem` items.

## Components

- **`plugin/setup.php` & `plugin/hook.php`**: plugin metadata, PSR-4 autoloader,
  `Hooks::SECURED_CONFIGS` (`n8n_bearer_token`, `n8n_hmac_secret`, `valkey_password`),
  `Hooks::CONFIG_PAGE`, and fail-open `ITEM_ADD` hooks on `Ticket`, `Change`, and `Problem`.
- **`src/Step.php` & `src/Template.php`**: immutable runbook definitions supporting
  `check`, `input` (structured variable capture), and `action` (n8n webhook) steps, with
  automatic matching by `itilcategories_id` and `itemtype`.
- **`src/Execution.php`**: per-item execution state tracking completed steps, captured
  variables, completion percentage, required completion status, and a chronological audit
  trail (`step_id`, `action`, `user_id`, `timestamp`, `detail`).
- **`src/ActionExecutor.php` & `src/Access.php`**: enforces `plugin_runbooks_exec` right,
  admin endpoint allowlist, and bound SHA-256 HITL confirmation hash before signing and
  posting webhook payloads to n8n.
- **`src/RealtimeSync.php`**: optional fail-open Valkey publisher (`rb:state:{itemtype}:{id}`
  and channel `rb:ev`) for live multi-technician checklist synchronization.
- **`src/HiveBridge.php`**: optional entity-scoped runbook recommendation helper consumed
  by `glpi-hive` or ticket UI widgets.
