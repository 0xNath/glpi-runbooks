# Integrations & Credentials Guide

## 1. n8n Executable Steps (Optional)
- **Prerequisite**: An n8n instance exposing dedicated Webhook trigger URLs over HTTPS.
- **Configuration** (`Setup > Plugins > Runbooks`):
  - Enable `enable_n8n_actions`.
  - Add each exact allowed webhook URL (one per line) to the administrator allowlist.
  - Configure `n8n_bearer_token` (sent as `Authorization: Bearer <token>`) and/or
    `n8n_hmac_secret` (sent as `X-Runbooks-Signature-256: sha256=<hex>`).
- **Secrets storage**: Encrypted at rest by GLPI via `Hooks::SECURED_CONFIGS`.
- **Rights**: Grant `plugin_runbooks_exec` only to authorized technician profiles.

## 2. `glpi-realtime` Live Sync (Optional)
- **Prerequisite**: Valkey reachable via Unix socket or TCP with a dedicated restricted
  ACL user (e.g. `rt-runbooks`) limited to `~rb:*` keys and `&rb:ev` channel (never
  `rt:s:*` or `rt:g:*`).
- **Behavior**: Fail-open; if Valkey is unreachable or disabled, checklist steps still
  work normally without live push.

## 3. `glpi-hive` Suggestion Hook (Optional)
- **Prerequisite**: None (local PHP call, zero token, zero network egress).
- `HiveBridge::suggestTemplates()` filters strictly by the caller's GLPI `entities_id`
  (plus global entity `0`) and ranks templates by ITIL category and keyword overlap.
