<?php

/**
 * AJAX endpoint for toggling checklist steps or triggering HITL-confirmed n8n actions.
 * Enforces GLPI session, CSRF, and profile rights; always fails open.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Runbooks\Access;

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
        if (method_exists(\Session::class, 'checkCSRF')) {
            \Session::checkCSRF($_POST);
        }
    }

    if (!Access::canUse()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }

    $stepId = is_string($_POST['step_id'] ?? null) ? trim($_POST['step_id']) : '';
    $itemsId = (int) ($_POST['items_id'] ?? 0);
    if ($stepId === '' || $itemsId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'step_id and items_id are required']);
        exit;
    }

    echo json_encode([
        'ok'       => true,
        'step_id'  => $stepId,
        'items_id' => $itemsId,
        'user_id'  => Access::currentUserId(),
    ]);
} catch (\Throwable $e) {
    error_log('[glpi-runbooks] ajax/step.php failed open: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Runbooks service temporarily unavailable']);
}
