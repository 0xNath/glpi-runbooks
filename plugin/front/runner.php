<?php

/**
 * Native GLPI 11/12 Tabler Interactive Runbook Runner UI.
 *
 * Strict CSP compliant:
 * - Zero inline <script>, zero inline <style>, zero inline style= or on*= attributes.
 * - Uses native Tabler/Bootstrap classes (`card`, `btn`, `badge`, `table`, `ti ti-*`, `--tblr-*`).
 * - Preserves HITL approval token / allowlist enforcement before any n8n mutation.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Runbooks\Access;
use GlpiPlugin\Runbooks\Config;
use GlpiPlugin\Runbooks\RunbookLibrary;

if (is_file(__DIR__ . '/../../../inc/includes.php')) {
    require_once __DIR__ . '/../../../inc/includes.php';
}

if (class_exists(\Session::class)) {
    \Session::checkLoginUser();
}

if (!Access::canUse()) {
    if (class_exists(\Html::class) && method_exists(\Html::class, 'displayRightError')) {
        \Html::displayRightError();
    }
    http_response_code(403);
    exit;
}

$catalog = RunbookLibrary::catalog();
$selectedId = is_string($_GET['template'] ?? null) ? trim($_GET['template']) : RunbookLibrary::ID_DB_FAILOVER_MARIADB;
$template = RunbookLibrary::get($selectedId) ?? RunbookLibrary::all()[0];

$itemtype = is_string($_GET['itemtype'] ?? null) && in_array($_GET['itemtype'], \GlpiPlugin\Runbooks\Template::SUPPORTED_ITEMTYPES, true)
    ? $_GET['itemtype']
    : 'Ticket';
$itemsId = max(1, (int) ($_GET['items_id'] ?? 1));

$cfg = Config::all();
$allowlist = Config::allowedN8nEndpoints($cfg);
$canExecActions = Access::canExecuteActions();
$n8nEnabled = !empty($cfg['enable_n8n_actions']);

$csrfToken = '';
if (class_exists(\Session::class)
    && defined('GLPI_VERSION')
    && version_compare((string) GLPI_VERSION, '12.0.0', '<')
    && method_exists(\Session::class, 'getNewCSRFToken')
) {
    $csrfToken = (string) \Session::getNewCSRFToken();
}

$runnerBootstrap = json_encode([
    'template'        => $template->toArray(),
    'itemtype'        => $itemtype,
    'items_id'        => $itemsId,
    'user_id'         => Access::currentUserId(),
    'can_exec'        => $canExecActions,
    'n8n_enabled'     => $n8nEnabled,
    'allowlist'       => $allowlist,
    'ajax_url'        => '../ajax/step.php',
    'csrf_token'      => $csrfToken,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

$esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (class_exists(\Html::class)) {
    \Html::header('Runbooks Runner', $_SERVER['PHP_SELF'] ?? '', 'helpdesk', 'ticket');
}
?>
<link rel="stylesheet" href="../public/css/runbooks.css">

<div class="container-fluid rb-runner" id="rb-runner-app" data-rb-config="<?= $esc($runnerBootstrap) ?>">
    <div class="row g-3">
        <!-- Left column: Built-in Production Runbook Library -->
        <div class="col-12 col-lg-4 col-xl-3">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title">
                        <i class="ti ti-book-2 me-2" aria-hidden="true"></i>
                        Runbook Library
                    </h3>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($catalog as $entry) : ?>
                        <?php $isActive = $entry['id'] === $template->id; ?>
                        <a href="?template=<?= $esc(rawurlencode($entry['id'])) ?>&amp;itemtype=<?= $esc(rawurlencode($itemtype)) ?>&amp;items_id=<?= $esc((string) $itemsId) ?>"
                           class="list-group-item list-group-item-action <?= $isActive ? 'active' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="fw-semibold"><?= $esc($entry['name']) ?></span>
                                <span class="badge bg-azure-lt"><?= $esc((string) $entry['step_count']) ?></span>
                            </div>
                            <div class="text-secondary small mt-1"><?= $esc($entry['description']) ?></div>
                            <div class="mt-2 d-flex flex-wrap gap-1">
                                <?php if ($entry['conditional_count'] > 0) : ?>
                                    <span class="badge bg-purple-lt">
                                        <i class="ti ti-git-branch me-1" aria-hidden="true"></i>Conditional
                                    </span>
                                <?php endif; ?>
                                <?php if ($entry['rollback_count'] > 0) : ?>
                                    <span class="badge bg-orange-lt">
                                        <i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i>Rollback
                                    </span>
                                <?php endif; ?>
                                <?php if ($entry['action_count'] > 0) : ?>
                                    <span class="badge bg-cyan-lt">
                                        <i class="ti ti-bolt me-1" aria-hidden="true"></i>HITL n8n
                                    </span>
                                <?php endif; ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Right column: Interactive Runner -->
        <div class="col-12 col-lg-8 col-xl-9">
            <div class="card mb-3">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h3 class="card-title mb-1">
                            <i class="ti ti-checklist me-2" aria-hidden="true"></i>
                            <?= $esc($template->name) ?>
                        </h3>
                        <div class="text-secondary small">
                            <span><?= $esc($itemtype) ?> #<?= $esc((string) $itemsId) ?></span>
                            <span class="mx-2">|</span>
                            <code><?= $esc($template->id) ?></code>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge bg-azure-lt" id="rb-exec-status">running</span>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="rb-export-md">
                            <i class="ti ti-file-text me-1" aria-hidden="true"></i>Export Markdown
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="rb-export-json">
                            <i class="ti ti-braces me-1" aria-hidden="true"></i>Export JSON
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <p class="text-secondary mb-3"><?= $esc($template->description) ?></p>

                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="small fw-semibold">Execution Progress</span>
                        <span class="small text-secondary" id="rb-progress-label">0%</span>
                    </div>
                    <div class="progress progress-sm mb-3" role="progressbar" aria-label="Runbook progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="rb-progress-wrap">
                        <div class="progress-bar bg-primary rb-w-0" id="rb-progress-bar"></div>
                    </div>

                    <!-- Rollback Banner (hidden until rollback triggers) -->
                    <div class="alert alert-danger rb-hidden" role="alert" id="rb-rollback-banner">
                        <div class="d-flex align-items-center">
                            <i class="ti ti-alert-triangle me-2" aria-hidden="true"></i>
                            <div>
                                <h4 class="alert-title mb-1">Rollback Activated (Reverse Order)</h4>
                                <div class="text-secondary" id="rb-rollback-summary">
                                    A critical step failed. Execute the activated rollback steps below in reverse order.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Abort Banner (hidden until abort triggers) -->
                    <div class="alert alert-warning rb-hidden" role="alert" id="rb-abort-banner">
                        <div class="d-flex align-items-center">
                            <i class="ti ti-hand-stop me-2" aria-hidden="true"></i>
                            <div>
                                <h4 class="alert-title mb-1">Execution Aborted</h4>
                                <div class="text-secondary" id="rb-abort-summary">
                                    A step with on_failure=abort failed. Export the audit report for incident documentation.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Steps Checklist -->
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table rb-steps-table">
                            <thead>
                                <tr>
                                    <th class="rb-col-status">Status</th>
                                    <th>Step</th>
                                    <th class="rb-col-meta">Policy &amp; Branch</th>
                                    <th class="rb-col-actions">Controls</th>
                                </tr>
                            </thead>
                            <tbody id="rb-steps-tbody">
                                <?php foreach ($template->steps as $step) : ?>
                                    <?php $isAllowedEndpoint = $step->n8nEndpoint !== null && in_array($step->n8nEndpoint, $allowlist, true); ?>
                                    <tr class="rb-step-row <?= $step->isRollback ? 'rb-rollback-row rb-hidden' : '' ?>"
                                        data-step-id="<?= $esc($step->id) ?>"
                                        data-step-kind="<?= $esc($step->kind) ?>"
                                        data-is-rollback="<?= $step->isRollback ? '1' : '0' ?>"
                                        data-on-failure="<?= $esc($step->onFailure) ?>"
                                        data-when="<?= $esc($step->when ?? '') ?>">
                                        <td>
                                            <span class="badge bg-secondary-lt rb-step-badge" data-role="status-badge">pending</span>
                                        </td>
                                        <td>
                                            <div class="fw-semibold">
                                                <?php if ($step->isRollback) : ?>
                                                    <span class="badge bg-orange-lt me-1">ROLLBACK</span>
                                                <?php endif; ?>
                                                <?= $esc($step->title) ?>
                                            </div>
                                            <?php if ($step->description !== '') : ?>
                                                <div class="text-secondary small"><?= $esc($step->description) ?></div>
                                            <?php endif; ?>

                                            <?php if ($step->kind === \GlpiPlugin\Runbooks\Step::KIND_INPUT) : ?>
                                                <div class="mt-2">
                                                    <label class="form-label small mb-1" for="rb-input-<?= $esc($step->id) ?>">
                                                        <code><?= $esc((string) $step->variableKey) ?></code>
                                                        <?php if ($step->sensitive) : ?>
                                                            <span class="badge bg-yellow-lt ms-1">
                                                                <i class="ti ti-lock me-1" aria-hidden="true"></i>Masked in export
                                                            </span>
                                                        <?php endif; ?>
                                                    </label>
                                                    <div class="input-group input-group-sm">
                                                        <input id="rb-input-<?= $esc($step->id) ?>"
                                                               class="form-control rb-step-input"
                                                               type="<?= $step->sensitive ? 'password' : 'text' ?>"
                                                               autocomplete="off"
                                                               data-step-id="<?= $esc($step->id) ?>"
                                                               data-var-key="<?= $esc((string) $step->variableKey) ?>"
                                                               placeholder="Enter <?= $esc((string) $step->variableKey) ?>">
                                                        <button type="button"
                                                                class="btn btn-primary rb-btn-complete"
                                                                data-step-id="<?= $esc($step->id) ?>">
                                                            Save
                                                        </button>
                                                    </div>
                                                </div>
                                            <?php elseif ($step->kind === \GlpiPlugin\Runbooks\Step::KIND_ACTION) : ?>
                                                <div class="card card-sm mt-2 rb-hitl-card" data-role="hitl-card">
                                                    <div class="card-body py-2 px-3">
                                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 small">
                                                            <span>
                                                                <i class="ti ti-shield-lock me-1" aria-hidden="true"></i>
                                                                <strong>HITL n8n Action:</strong>
                                                                <code><?= $esc((string) $step->n8nEndpoint) ?></code>
                                                            </span>
                                                            <?php if ($isAllowedEndpoint && $n8nEnabled && $canExecActions) : ?>
                                                                <span class="badge bg-green-lt">Allowlisted</span>
                                                            <?php else : ?>
                                                                <span class="badge bg-red-lt">Blocked by policy/allowlist</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="mt-2 d-flex flex-wrap align-items-center gap-2">
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-warning rb-btn-hitl-prep"
                                                                    data-step-id="<?= $esc($step->id) ?>">
                                                                <i class="ti ti-key me-1" aria-hidden="true"></i>1. Request HITL Token
                                                            </button>
                                                            <button type="button"
                                                                    class="btn btn-sm btn-danger rb-btn-hitl-confirm"
                                                                    data-step-id="<?= $esc($step->id) ?>"
                                                                    disabled>
                                                                <i class="ti ti-player-play me-1" aria-hidden="true"></i>2. Confirm &amp; Execute
                                                            </button>
                                                            <span class="small text-secondary rb-hitl-hash" data-role="hitl-hash"></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-column gap-1">
                                                <span class="badge bg-blue-lt"><?= $esc($step->kind) ?></span>
                                                <?php if ($step->when !== null) : ?>
                                                    <span class="badge bg-purple-lt rb-branch-badge" title="<?= $esc($step->when) ?>">
                                                        <i class="ti ti-git-branch me-1" aria-hidden="true"></i><?= $esc($step->when) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <?php if (!$step->isRollback && $step->onFailure !== \GlpiPlugin\Runbooks\Step::ON_FAILURE_CONTINUE) : ?>
                                                    <span class="badge <?= $step->onFailure === \GlpiPlugin\Runbooks\Step::ON_FAILURE_ROLLBACK ? 'bg-orange-lt' : 'bg-red-lt' ?>">
                                                        on_failure: <?= $esc($step->onFailure) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="btn-list flex-nowrap">
                                                <?php if ($step->kind === \GlpiPlugin\Runbooks\Step::KIND_CHECK) : ?>
                                                    <button type="button"
                                                            class="btn btn-sm btn-success rb-btn-complete"
                                                            data-step-id="<?= $esc($step->id) ?>">
                                                        <i class="ti ti-check me-1" aria-hidden="true"></i>Done
                                                    </button>
                                                <?php endif; ?>
                                                <?php if (!$step->isRollback) : ?>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-danger rb-btn-fail"
                                                            data-step-id="<?= $esc($step->id) ?>">
                                                        <i class="ti ti-x me-1" aria-hidden="true"></i>Fail
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Export Output Preview Card -->
            <div class="card rb-hidden" id="rb-export-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4 class="card-title mb-0" id="rb-export-title">Audit Report</h4>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="rb-export-copy">
                        <i class="ti ti-copy me-1" aria-hidden="true"></i>Copy
                    </button>
                </div>
                <div class="card-body">
                    <pre class="rb-export-pre mb-0" id="rb-export-output"></pre>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="../public/js/runbooks.js" defer></script>
<?php
if (class_exists(\Html::class)) {
    \Html::footer();
}
