# Security & Trust Model

1. **GLPI is the sole authority on identity and rights**:
   - `plugin_runbooks` controls checklist visibility and step checkoffs (central interface only).
   - `plugin_runbooks_exec` is a separate dedicated right required to trigger n8n `action` steps.
2. **Strict allowlist & HITL confirmation for n8n actions**:
   - Every executable step's `n8nEndpoint` MUST appear in the administrator-managed URL
     allowlist (`Config::allowedN8nEndpoints()`).
   - Execution requires explicit Human-in-the-Loop confirmation bound via `hash_equals()`
     to `sha256(itemtype|items_id|step_id|canonical_json(payload))`.
   - Outgoing webhooks are signed with HMAC-SHA256 (`X-Runbooks-Signature-256: sha256=<hex>`)
     and optional Bearer authentication.
3. **Encrypted secrets**:
   - `n8n_bearer_token`, `n8n_hmac_secret`, and `valkey_password` are declared in
     `Hooks::SECURED_CONFIGS` so GLPI encrypts them with `GLPIKey` and rotates them on
     `glpi:security:changekey`. They are never echoed back in `front/config.php`.
4. **Full audit trail & fail-open availability**:
   - Every checkoff, uncheck, denial, pending confirmation, execution, or failure is
     recorded in `Execution::auditLog()`.
   - Any Valkey or n8n failure degrades cleanly without blocking GLPI ticket workflows.
