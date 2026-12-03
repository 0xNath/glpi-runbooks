# glpi-runbooks: notes for coding agents

Interactive checklists and executable n8n runbooks plugin for GLPI 11 and 12
(`plugin/`, PHP 8.2+, key `runbooks`, namespace `GlpiPlugin\Runbooks`).

**`CLAUDE.md` is the project's rulebook.** Every rule in it applies to any coding agent
working here.

## The essentials (details in CLAUDE.md)

- Answer the maintainer in **French**; code, comments, docs, and commit messages in
  **English**.
- Never push directly to `master` after initial bootstrap: work on a branch, open a PR,
  and push via `git -c credential.helper= -c credential.helper='!gh auth git-credential' push -u origin <branch>`.
- Never without the maintainer: tags and releases, secrets, repository settings, force
  pushes, deploying with `sudo`.
- **Security invariants (non-negotiable)**:
  - **Fail-open `setup.php`**: nothing may throw before the `try` wrapper; declare
    `Hooks::SECURED_CONFIGS` before class loading.
  - **n8n `action` steps**: MUST require the dedicated GLPI profile right
    `plugin_runbooks_exec`, admin endpoint allowlist membership, explicit Human-in-the-Loop
    confirmation bound to `sha256(itemtype|items_id|step_id|canonical_json(payload))`,
    and signed webhook headers (`X-Runbooks-Signature-256`).
  - **Fail-open integrations**: `glpi-realtime` Valkey sync and `glpi-hive` suggestions
    must degrade gracefully when unavailable.
- Verify by running `php -l` and all `plugin/tests/*_test.php` and report actual output.
