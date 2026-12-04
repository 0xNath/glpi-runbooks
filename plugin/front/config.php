<?php

/**
 * Administrator configuration page for glpi-runbooks (`Hooks::CONFIG_PAGE`).
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Runbooks\Config;

if (is_file(__DIR__ . '/../../../inc/includes.php')) {
    require_once __DIR__ . '/../../../inc/includes.php';
}

\Session::checkRight('config', \UPDATE);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['update'])) {
    if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<')) && method_exists(\Session::class, 'checkCSRF')) {
        \Session::checkCSRF($_POST);
    }
    Config::save($_POST);
    \Session::addMessageAfterRedirect('Runbooks configuration updated.', false, \INFO);
    \Html::back();
}

$cfg = Config::all();
$allowlistLines = implode("\n", Config::allowedN8nEndpoints($cfg));
$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

\Html::header('Runbooks Configuration', $_SERVER['PHP_SELF'] ?? '', 'config', 'plugins');
?>
<div class="container-fluid">
    <form method="post" action="<?= $esc($_SERVER['PHP_SELF'] ?? '') ?>">
        <div class="card">
            <div class="card-header"><h3>glpi-runbooks Configuration</h3></div>
            <div class="card-body">
                <div class="form-check mb-3">
                    <input type="hidden" name="enable_n8n_actions" value="0">
                    <input id="rb_n8n" class="form-check-input" type="checkbox" name="enable_n8n_actions" value="1" <?= !empty($cfg['enable_n8n_actions']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="rb_n8n">Enable allowlisted n8n action steps (HITL confirmation required)</label>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="rb_allowlist">Allowed n8n Webhook URLs (one per line)</label>
                    <textarea id="rb_allowlist" class="form-control" name="n8n_allowlist_lines" rows="4"><?= $esc($allowlistLines) ?></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="rb_bearer">n8n Bearer Token (leave empty to keep current)</label>
                    <input id="rb_bearer" class="form-control" type="password" name="n8n_bearer_token" value="" autocomplete="new-password">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="rb_hmac">n8n HMAC-SHA256 Secret (leave empty to keep current)</label>
                    <input id="rb_hmac" class="form-control" type="password" name="n8n_hmac_secret" value="" autocomplete="new-password">
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="enable_realtime_sync" value="0">
                    <input id="rb_rt" class="form-check-input" type="checkbox" name="enable_realtime_sync" value="1" <?= !empty($cfg['enable_realtime_sync']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="rb_rt">Enable live step synchronization via Valkey / glpi-realtime</label>
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="enable_hive_suggest" value="0">
                    <input id="rb_hive" class="form-check-input" type="checkbox" name="enable_hive_suggest" value="1" <?= !empty($cfg['enable_hive_suggest']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="rb_hive">Enable glpi-hive runbook suggestion hook</label>
                </div>
            </div>
            <div class="card-footer">
                <?php if (defined('GLPI_VERSION') && version_compare((string) GLPI_VERSION, '12.0.0', '<') && method_exists(\Session::class, 'getNewCSRFToken')) : ?>
                    <input type="hidden" name="_glpi_csrf_token" value="<?= $esc(\Session::getNewCSRFToken()) ?>">
                <?php endif; ?>
                <button type="submit" name="update" value="1" class="btn btn-primary">Save</button>
            </div>
        </div>
    </form>
</div>
<?php
\Html::footer();
