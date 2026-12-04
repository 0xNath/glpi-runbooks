<?php

/**
 * AJAX endpoint for toggling checklist steps or triggering HITL-confirmed n8n actions.
 * Enforces GLPI session, guarded GLPI 11/12 CSRF, and profile rights; always fails open.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Runbooks\Access;
use GlpiPlugin\Runbooks\ActionExecutor;
use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\RunbookLibrary;
use GlpiPlugin\Runbooks\Template;

header('Content-Type: application/json; charset=UTF-8');

try {
    if (is_file(__DIR__ . '/../../../inc/includes.php')) {
        require_once __DIR__ . '/../../../inc/includes.php';
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
        exit;
    }

    if (class_exists(\Session::class)) {
        \Session::checkLoginUser();
        if ((!defined('GLPI_VERSION') || version_compare((string) GLPI_VERSION, '12.0.0', '<'))
            && method_exists(\Session::class, 'checkCSRF')
        ) {
            \Session::checkCSRF($_POST);
        }
    }

    if (!Access::canUse()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }

    $mode = is_string($_POST['mode'] ?? null) ? trim($_POST['mode']) : 'step';
    $stepId = is_string($_POST['step_id'] ?? null) ? trim($_POST['step_id']) : '';
    $itemsId = (int) ($_POST['items_id'] ?? 0);
    $itemtype = is_string($_POST['itemtype'] ?? null) && in_array($_POST['itemtype'], Template::SUPPORTED_ITEMTYPES, true)
        ? $_POST['itemtype']
        : 'Ticket';

    if ($stepId === '' || $itemsId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'step_id and items_id are required']);
        exit;
    }

    if ($mode === 'action') {
        $templateId = is_string($_POST['template_id'] ?? null) ? trim($_POST['template_id']) : '';
        $template = RunbookLibrary::get($templateId);
        if ($template === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Unknown runbook template']);
            exit;
        }

        $variables = [];
        if (is_string($_POST['variables_json'] ?? null) && trim($_POST['variables_json']) !== '') {
            $decoded = json_decode($_POST['variables_json'], true);
            if (is_array($decoded)) {
                $variables = $decoded;
            }
        }

        $confirmed = !empty($_POST['confirmed']) && (string) $_POST['confirmed'] === '1';
        $confirmationHash = is_string($_POST['confirmation_hash'] ?? null) && trim($_POST['confirmation_hash']) !== ''
            ? trim($_POST['confirmation_hash'])
            : null;

        $execution = new Execution(
            id: sprintf('exec-%s-%d', strtolower($itemtype), $itemsId),
            templateId: $template->id,
            itemtype: $itemtype,
            itemsId: $itemsId
        );

        $executor = new ActionExecutor();
        $result = $executor->execute(
            template: $template,
            execution: $execution,
            stepId: $stepId,
            variables: $variables,
            confirmed: $confirmed,
            confirmationHash: $confirmationHash
        );

        $ok = in_array($result['status'], ['executed', 'pending_confirmation'], true);
        echo json_encode(array_merge(['ok' => $ok], $result));
        exit;
    }

    echo json_encode([
        'ok'       => true,
        'step_id'  => $stepId,
        'itemtype' => $itemtype,
        'items_id' => $itemsId,
        'user_id'  => Access::currentUserId(),
    ]);
} catch (\Throwable $e) {
    error_log('[glpi-runbooks] ajax/step.php failed open: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Runbooks service temporarily unavailable']);
}
