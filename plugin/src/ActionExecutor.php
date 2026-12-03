<?php

/**
 * Approval-gated, allowlisted n8n action step executor for glpi-runbooks.
 *
 * Security invariants:
 * - Only executes steps with `kind === 'action'`.
 * - Caller MUST hold the dedicated GLPI profile right `plugin_runbooks_exec`.
 * - Target endpoint MUST be listed in the admin n8n allowlist.
 * - Requires explicit Human-in-the-Loop confirmation bound to
 *   `sha256(itemtype|items_id|step_id|canonical_json(payload))`.
 * - Signs outgoing JSON payloads with HMAC-SHA256 (`X-Runbooks-Signature-256`) and
 *   optional Bearer token; strictly fail-open on transport/network error.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class ActionExecutor
{
    /** @var (callable(string, string, array<string, string>, int): array{status: int, body: string})|null */
    private $httpPostFn;

    /**
     * @param (callable(string, string, array<string, string>, int): array{status: int, body: string})|null $httpPostFn
     */
    public function __construct(?callable $httpPostFn = null)
    {
        $this->httpPostFn = $httpPostFn;
    }

    /**
     * Compute a deterministic HITL confirmation hash binding the exact item, step, and payload.
     *
     * @param array<string, mixed> $payload
     */
    public static function confirmationHash(
        string $itemtype,
        int $itemsId,
        string $stepId,
        array $payload
    ): string {
        $sorted = self::ksortRecursive($payload);
        $canonical = json_encode($sorted, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return hash('sha256', sprintf('%s|%d|%s|%s', $itemtype, $itemsId, $stepId, $canonical));
    }

    /**
     * Compute the `X-Runbooks-Signature-256` header value (`sha256=<hex>`).
     */
    public static function signPayload(string $rawBody, string $hmacSecret): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $hmacSecret);
    }

    /**
     * Execute an `action` step on an `Execution`, enforcing rights, allowlist, and HITL confirmation.
     * Always fails open: never throws unhandled exceptions.
     *
     * @param array<string, mixed> $variables
     * @param array<string, mixed>|null $session
     * @param array<string, mixed>|null $configOverride
     * @return array{status: string, message: string, confirmation_hash?: string, http_status?: int, response_body?: string}
     */
    public function execute(
        Template $template,
        Execution $execution,
        string $stepId,
        array $variables,
        bool $confirmed = false,
        ?string $confirmationHash = null,
        ?array $session = null,
        ?array $configOverride = null
    ): array {
        try {
            $step = $template->findStep($stepId);
            if ($step === null || $step->kind !== Step::KIND_ACTION || $step->n8nEndpoint === null) {
                return ['status' => 'denied', 'message' => 'Step is not an executable action step'];
            }

            $userId = Access::currentUserId($session);
            if (!Access::canExecuteActions($session)) {
                $execution->recordAudit($stepId, 'action_denied', $userId, 'missing plugin_runbooks_exec right');
                return ['status' => 'denied', 'message' => 'Missing plugin_runbooks_exec profile right'];
            }

            $cfg = $configOverride ?? Config::all();
            if (empty($cfg['enable_n8n_actions'])) {
                $execution->recordAudit($stepId, 'action_denied', $userId, 'n8n actions disabled');
                return ['status' => 'denied', 'message' => 'n8n action execution is disabled'];
            }

            $allowlist = Config::allowedN8nEndpoints($cfg);
            if (!in_array($step->n8nEndpoint, $allowlist, true)) {
                $execution->recordAudit($stepId, 'action_denied', $userId, 'endpoint not in admin allowlist');
                return ['status' => 'denied', 'message' => 'Endpoint is not in the administrator allowlist'];
            }

            $payload = [
                'itemtype'    => $execution->itemtype,
                'items_id'    => $execution->itemsId,
                'template_id' => $template->id,
                'step_id'     => $step->id,
                'user_id'     => $userId,
                'variables'   => $variables,
            ];
            $expectedHash = self::confirmationHash($execution->itemtype, $execution->itemsId, $step->id, $payload);

            if (!$confirmed || $confirmationHash === null || !hash_equals($expectedHash, $confirmationHash)) {
                $execution->recordAudit($stepId, 'pending_confirmation', $userId, 'HITL confirmation required');
                return [
                    'status'            => 'pending_confirmation',
                    'message'           => 'Explicit Human-in-the-Loop confirmation is required before running this n8n action.',
                    'confirmation_hash' => $expectedHash,
                ];
            }

            $rawBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers = ['Content-Type' => 'application/json'];

            $bearer = is_string($cfg['n8n_bearer_token'] ?? null) ? $cfg['n8n_bearer_token'] : '';
            if ($bearer !== '') {
                $headers['Authorization'] = 'Bearer ' . $bearer;
            }
            $secret = is_string($cfg['n8n_hmac_secret'] ?? null) ? $cfg['n8n_hmac_secret'] : '';
            if ($secret !== '') {
                $headers['X-Runbooks-Signature-256'] = self::signPayload($rawBody, $secret);
            }

            $timeoutMs = max(500, min(30000, (int) ($cfg['n8n_timeout_ms'] ?? 5000)));
            $post = $this->httpPostFn ?? [self::class, 'defaultHttpPost'];
            $resp = $post($step->n8nEndpoint, $rawBody, $headers, $timeoutMs);

            $httpStatus = (int) ($resp['status'] ?? 0);
            $respBody = (string) ($resp['body'] ?? '');

            if ($httpStatus >= 200 && $httpStatus < 300) {
                $execution->completeStep($template, $stepId, $userId, 'n8n HTTP ' . $httpStatus);
                $execution->recordAudit($stepId, 'action_executed', $userId, 'n8n HTTP ' . $httpStatus);
                return [
                    'status'        => 'executed',
                    'message'       => 'Action executed successfully.',
                    'http_status'   => $httpStatus,
                    'response_body' => $respBody,
                ];
            }

            $execution->recordAudit($stepId, 'action_failed', $userId, 'n8n HTTP ' . $httpStatus);
            return [
                'status'        => 'failed',
                'message'       => 'n8n webhook returned HTTP ' . $httpStatus . ' (fail-open).',
                'http_status'   => $httpStatus,
                'response_body' => $respBody,
            ];
        } catch (\Throwable $e) {
            error_log('[glpi-runbooks] ActionExecutor::execute failed open: ' . $e->getMessage());
            return [
                'status'  => 'failed',
                'message' => 'Action execution failed open: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function defaultHttpPost(string $url, string $body, array $headers, int $timeoutMs): array
    {
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headerLines),
                'content'       => $body,
                'timeout'       => max(0.5, $timeoutMs / 1000.0),
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])) {
            if (preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return [
            'status' => $status,
            'body'   => is_string($result) ? substr($result, 0, 65536) : '',
        ];
    }

    /**
     * @param array<mixed> $arr
     * @return array<mixed>
     */
    private static function ksortRecursive(array $arr): array
    {
        $isList = array_is_list($arr);
        if (!$isList) {
            ksort($arr);
        }
        foreach ($arr as $k => $v) {
            if (is_array($v)) {
                $arr[$k] = self::ksortRecursive($v);
            }
        }
        return $arr;
    }
}
