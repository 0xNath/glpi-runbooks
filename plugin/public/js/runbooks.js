/**
 * glpi-runbooks Interactive Runner Client (strict CSP safe).
 *
 * - Zero eval(), zero inline styles (uses .rb-w-* and .rb-hidden CSS classes).
 * - Evaluates deterministic `when` branch preconditions live in the UI.
 * - Enforces 2-step HITL confirmation token before calling n8n action endpoints.
 * - Activates rollback steps in reverse order when an `on_failure=rollback` step fails.
 * - Exports secret-masked Markdown & JSON audit reports in 1 click.
 */

(function () {
    'use strict';

    var SENSITIVE_KEY_RE = /(secret|token|password|passwd|apikey|api_key|private_key|credential|auth_key)/i;

    function initRunner() {
        var root = document.getElementById('rb-runner-app');
        if (!root) {
            return;
        }
        var rawCfg = root.getAttribute('data-rb-config');
        if (!rawCfg) {
            return;
        }

        var cfg;
        try {
            cfg = JSON.parse(rawCfg);
        } catch (_err) {
            return;
        }

        var template = cfg.template || { steps: [] };
        var steps = Array.isArray(template.steps) ? template.steps : [];
        var stepById = {};
        steps.forEach(function (s) {
            stepById[s.id] = s;
        });

        var state = {
            status: 'running',
            inputs: {},
            stepStatuses: {},
            completedOrder: [],
            activatedRollbacks: [],
            pendingHashes: {},
            auditLog: [],
            rollbackTrace: []
        };

        steps.forEach(function (s) {
            state.stepStatuses[s.id] = 'pending';
        });

        function nowIso() {
            return new Date().toISOString().replace(/\.\d{3}Z$/, 'Z');
        }

        function isSensitiveStep(step) {
            if (!step) {
                return false;
            }
            if (step.sensitive) {
                return true;
            }
            return typeof step.variable_key === 'string' && SENSITIVE_KEY_RE.test(step.variable_key);
        }

        function resolvePath(path) {
            var segs = path.split('.');
            var rootKey = segs[0];
            if (rootKey === 'inputs' && segs.length === 2) {
                return Object.prototype.hasOwnProperty.call(state.inputs, segs[1]) ? state.inputs[segs[1]] : null;
            }
            if (rootKey === 'steps' && segs.length === 3) {
                var sid = segs[1];
                if (segs[2] === 'status') {
                    return state.stepStatuses[sid] || 'pending';
                }
                return null;
            }
            if (rootKey === 'execution' && segs.length === 2 && segs[1] === 'status') {
                return state.status;
            }
            return null;
        }

        function parseScalar(raw) {
            var t = raw.trim();
            if ((t.charAt(0) === '"' && t.charAt(t.length - 1) === '"') ||
                (t.charAt(0) === "'" && t.charAt(t.length - 1) === "'")) {
                return t.slice(1, -1);
            }
            if (t === 'true') {
                return true;
            }
            if (t === 'false') {
                return false;
            }
            if (t === 'null') {
                return null;
            }
            if (/^-?\d+(\.\d+)?$/.test(t)) {
                return Number(t);
            }
            return t;
        }

        function evaluateWhen(expr) {
            if (!expr || !expr.trim()) {
                return true;
            }
            var orClauses = expr.split('||');
            for (var i = 0; i < orClauses.length; i++) {
                var andTerms = orClauses[i].split('&&');
                var allTrue = true;
                for (var j = 0; j < andTerms.length; j++) {
                    var term = andTerms[j].trim();
                    var negate = false;
                    if (term.charAt(0) === '!') {
                        negate = true;
                        term = term.slice(1).trim();
                    }
                    var m = term.match(/^([a-zA-Z_][a-zA-Z0-9_.-]*)\s+(==|!=|contains)\s+(.+)$/);
                    var res = false;
                    if (m) {
                        var lhs = resolvePath(m[1]);
                        var op = m[2];
                        var rhs = parseScalar(m[3]);
                        if (op === '==') {
                            res = String(lhs) === String(rhs);
                        } else if (op === '!=') {
                            res = String(lhs) !== String(rhs);
                        } else if (op === 'contains') {
                            res = typeof lhs === 'string' && typeof rhs === 'string' && lhs.indexOf(rhs) !== -1;
                        }
                    } else {
                        var v = resolvePath(term);
                        res = Boolean(v) && String(v).toLowerCase() !== 'false' && String(v) !== '0' && String(v).toLowerCase() !== 'no';
                    }
                    if (negate) {
                        res = !res;
                    }
                    if (!res) {
                        allTrue = false;
                    }
                }
                if (allTrue) {
                    return true;
                }
            }
            return false;
        }

        function computeRollbackPlan(failedStepId) {
            var seq = state.completedOrder.slice();
            if (seq.indexOf(failedStepId) === -1) {
                seq.push(failedStepId);
            }
            var candidates = [];
            steps.forEach(function (s) {
                if (!s.is_rollback) {
                    return;
                }
                var rank = -1;
                if (s.rollback_for) {
                    rank = seq.indexOf(s.rollback_for);
                    if (rank === -1) {
                        return;
                    }
                }
                candidates.push({ id: s.id, rank: rank, position: Number(s.position || 0) });
            });
            candidates.sort(function (a, b) {
                if (a.rank !== b.rank) {
                    return b.rank - a.rank;
                }
                return b.position - a.position;
            });
            return candidates.map(function (c) { return c.id; });
        }

        function refreshUI() {
            var nonRollbackTotal = 0;
            var nonRollbackDone = 0;

            steps.forEach(function (s) {
                var row = root.querySelector('.rb-step-row[data-step-id="' + s.id + '"]');
                if (!row) {
                    return;
                }
                var badge = row.querySelector('[data-role="status-badge"]');
                var st = state.stepStatuses[s.id] || 'pending';

                if (!s.is_rollback) {
                    if (st !== 'completed' && st !== 'failed' && s.when) {
                        st = evaluateWhen(s.when) ? 'pending' : 'skipped';
                        state.stepStatuses[s.id] = st;
                    }
                    if (st !== 'skipped') {
                        nonRollbackTotal++;
                        if (st === 'completed') {
                            nonRollbackDone++;
                        }
                    }
                } else {
                    var isActivated = state.activatedRollbacks.indexOf(s.id) !== -1;
                    row.classList.toggle('rb-hidden', !isActivated);
                    row.classList.toggle('rb-rollback-active', isActivated && st !== 'rolled_back');
                }

                row.classList.toggle('rb-is-skipped', st === 'skipped');
                row.classList.toggle('rb-is-failed', st === 'failed');
                row.classList.toggle('rb-is-completed', st === 'completed' || st === 'rolled_back');

                if (badge) {
                    badge.textContent = st;
                    badge.className = 'badge rb-step-badge ' + (
                        st === 'completed' || st === 'rolled_back' ? 'bg-green-lt' :
                        st === 'failed' ? 'bg-red-lt' :
                        st === 'skipped' ? 'bg-purple-lt' :
                        'bg-secondary-lt'
                    );
                }
            });

            var pct = nonRollbackTotal === 0 ? 100 : Math.round((nonRollbackDone / nonRollbackTotal) * 100);
            var bucket = Math.min(100, Math.max(0, Math.round(pct / 5) * 5));

            var bar = document.getElementById('rb-progress-bar');
            var wrap = document.getElementById('rb-progress-wrap');
            var label = document.getElementById('rb-progress-label');
            if (bar) {
                bar.className = 'progress-bar bg-primary rb-w-' + bucket;
            }
            if (wrap) {
                wrap.setAttribute('aria-valuenow', String(pct));
            }
            if (label) {
                label.textContent = pct + '%';
            }

            var statusEl = document.getElementById('rb-exec-status');
            if (statusEl) {
                statusEl.textContent = state.status;
                statusEl.className = 'badge ' + (
                    state.status === 'completed' ? 'bg-green-lt' :
                    state.status === 'rolling_back' || state.status === 'rolled_back' ? 'bg-orange-lt' :
                    state.status === 'aborted' ? 'bg-red-lt' :
                    'bg-azure-lt'
                );
            }

            var rbBanner = document.getElementById('rb-rollback-banner');
            if (rbBanner) {
                rbBanner.classList.toggle('rb-hidden', state.status !== 'rolling_back' && state.status !== 'rolled_back');
            }
            var abortBanner = document.getElementById('rb-abort-banner');
            if (abortBanner) {
                abortBanner.classList.toggle('rb-hidden', state.status !== 'aborted');
            }
        }

        function postStepAjax(params) {
            var body = new URLSearchParams();
            Object.keys(params).forEach(function (k) {
                body.append(k, String(params[k]));
            });
            if (cfg.csrf_token) {
                body.append('_glpi_csrf_token', cfg.csrf_token);
            }
            return fetch(cfg.ajax_url || '../ajax/step.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                credentials: 'same-origin',
                body: body.toString()
            }).then(function (resp) {
                return resp.json().catch(function () {
                    return { ok: false, error: 'Invalid JSON response' };
                });
            }).catch(function () {
                return { ok: false, error: 'Network error (fail-open)' };
            });
        }

        function completeStep(stepId) {
            var step = stepById[stepId];
            if (!step) {
                return;
            }
            var val = null;
            if (step.kind === 'input') {
                var inputEl = document.getElementById('rb-input-' + stepId);
                val = inputEl ? inputEl.value.trim() : '';
                if (step.required && !val) {
                    return;
                }
                if (step.variable_key) {
                    state.inputs[step.variable_key] = val;
                }
            }

            if (step.is_rollback) {
                state.stepStatuses[stepId] = 'rolled_back';
                state.rollbackTrace.push({
                    step_id: stepId,
                    rollback_for: step.rollback_for || null,
                    status: 'rolled_back',
                    user_id: cfg.user_id || 0,
                    timestamp: nowIso(),
                    detail: step.title
                });
                state.auditLog.push({
                    step_id: stepId,
                    action: 'rollback_step_completed',
                    user_id: cfg.user_id || 0,
                    timestamp: nowIso(),
                    detail: step.title
                });
                var allRbDone = state.activatedRollbacks.every(function (rbId) {
                    return state.stepStatuses[rbId] === 'rolled_back';
                });
                if (allRbDone && state.activatedRollbacks.length > 0) {
                    state.status = 'rolled_back';
                }
            } else {
                state.stepStatuses[stepId] = 'completed';
                if (state.completedOrder.indexOf(stepId) === -1) {
                    state.completedOrder.push(stepId);
                }
                state.auditLog.push({
                    step_id: stepId,
                    action: 'completed',
                    user_id: cfg.user_id || 0,
                    timestamp: nowIso(),
                    detail: step.kind === 'input' ? ('collected ' + (step.variable_key || 'value')) : step.title
                });
            }

            postStepAjax({
                mode: 'step',
                step_id: stepId,
                itemtype: cfg.itemtype || 'Ticket',
                items_id: cfg.items_id || 1
            });

            refreshUI();
        }

        function failStep(stepId) {
            var step = stepById[stepId];
            if (!step || step.is_rollback) {
                return;
            }
            state.stepStatuses[stepId] = 'failed';
            state.auditLog.push({
                step_id: stepId,
                action: 'failed',
                user_id: cfg.user_id || 0,
                timestamp: nowIso(),
                detail: 'marked failed by operator'
            });

            if (step.on_failure === 'abort') {
                state.status = 'aborted';
                state.auditLog.push({
                    step_id: stepId,
                    action: 'execution_aborted',
                    user_id: cfg.user_id || 0,
                    timestamp: nowIso(),
                    detail: 'aborted per on_failure=abort'
                });
            } else if (step.on_failure === 'rollback') {
                var plan = computeRollbackPlan(stepId);
                state.activatedRollbacks = plan;
                state.status = plan.length > 0 ? 'rolling_back' : 'aborted';
                var summary = document.getElementById('rb-rollback-summary');
                if (summary) {
                    summary.textContent = 'Activated rollback sequence: ' + plan.join(' -> ');
                }
                state.auditLog.push({
                    step_id: stepId,
                    action: 'rollback_triggered',
                    user_id: cfg.user_id || 0,
                    timestamp: nowIso(),
                    detail: 'rollback sequence: ' + plan.join(' -> ')
                });
            }

            refreshUI();
        }

        function requestHitlToken(stepId) {
            var row = root.querySelector('.rb-step-row[data-step-id="' + stepId + '"]');
            var hashEl = row ? row.querySelector('[data-role="hitl-hash"]') : null;
            var confirmBtn = row ? row.querySelector('.rb-btn-hitl-confirm') : null;

            postStepAjax({
                mode: 'action',
                template_id: template.id || '',
                step_id: stepId,
                itemtype: cfg.itemtype || 'Ticket',
                items_id: cfg.items_id || 1,
                variables_json: JSON.stringify(state.inputs),
                confirmed: '0'
            }).then(function (data) {
                if (data && data.confirmation_hash) {
                    state.pendingHashes[stepId] = data.confirmation_hash;
                    if (hashEl) {
                        hashEl.textContent = 'HITL token: ' + String(data.confirmation_hash).slice(0, 16) + '...';
                    }
                    if (confirmBtn) {
                        confirmBtn.disabled = false;
                    }
                    state.auditLog.push({
                        step_id: stepId,
                        action: 'pending_confirmation',
                        user_id: cfg.user_id || 0,
                        timestamp: nowIso(),
                        detail: 'HITL token issued'
                    });
                } else if (hashEl) {
                    hashEl.textContent = (data && (data.message || data.error)) || 'HITL request denied';
                }
            });
        }

        function confirmHitlAction(stepId) {
            var token = state.pendingHashes[stepId];
            if (!token) {
                return;
            }
            var row = root.querySelector('.rb-step-row[data-step-id="' + stepId + '"]');
            var hashEl = row ? row.querySelector('[data-role="hitl-hash"]') : null;

            postStepAjax({
                mode: 'action',
                template_id: template.id || '',
                step_id: stepId,
                itemtype: cfg.itemtype || 'Ticket',
                items_id: cfg.items_id || 1,
                variables_json: JSON.stringify(state.inputs),
                confirmed: '1',
                confirmation_hash: token
            }).then(function (data) {
                if (data && data.status === 'executed') {
                    completeStep(stepId);
                    if (hashEl) {
                        hashEl.textContent = 'Executed (HTTP ' + (data.http_status || 200) + ')';
                    }
                } else if (hashEl) {
                    hashEl.textContent = (data && (data.message || data.error)) || 'Action failed';
                }
            });
        }

        function buildMaskedInputs() {
            var masked = {};
            steps.forEach(function (s) {
                if (s.kind !== 'input' || !s.variable_key) {
                    return;
                }
                if (Object.prototype.hasOwnProperty.call(state.inputs, s.variable_key)) {
                    masked[s.variable_key] = isSensitiveStep(s) ? '[REDACTED]' : state.inputs[s.variable_key];
                }
            });
            return masked;
        }

        function exportReport(format) {
            var maskedInputs = buildMaskedInputs();
            var payload = {
                schema_version: '0.2.0',
                generated_at: nowIso(),
                template_id: template.id || '',
                template_name: template.name || '',
                itemtype: cfg.itemtype || 'Ticket',
                items_id: cfg.items_id || 1,
                status: state.status,
                inputs: maskedInputs,
                step_statuses: state.stepStatuses,
                activated_rollbacks: state.activatedRollbacks,
                rollback_trace: state.rollbackTrace,
                audit_log: state.auditLog
            };

            var text;
            if (format === 'json') {
                text = JSON.stringify(payload, null, 2);
            } else {
                var lines = [
                    '# Runbook Execution Audit Report',
                    '',
                    '- **Runbook:** ' + payload.template_name + ' (`' + payload.template_id + '`)',
                    '- **GLPI Item:** ' + payload.itemtype + ' #' + payload.items_id,
                    '- **Status:** `' + payload.status + '`',
                    '- **Generated At:** `' + payload.generated_at + '`',
                    '',
                    '## Structured Inputs',
                    ''
                ];
                var inputKeys = Object.keys(maskedInputs);
                if (inputKeys.length === 0) {
                    lines.push('_No structured inputs collected._');
                } else {
                    lines.push('| Variable | Value |', '| --- | --- |');
                    inputKeys.forEach(function (k) {
                        lines.push('| `' + k + '` | `' + maskedInputs[k] + '` |');
                    });
                }
                lines.push('', '## Steps', '', '| Step | Status |', '| --- | --- |');
                steps.forEach(function (s) {
                    lines.push('| `' + s.id + '` ' + s.title + ' | `' + (state.stepStatuses[s.id] || 'pending') + '` |');
                });
                lines.push('', '## Audit Log', '');
                if (state.auditLog.length === 0) {
                    lines.push('_No audit events recorded._');
                } else {
                    state.auditLog.forEach(function (ev) {
                        lines.push('- `' + ev.timestamp + '` [`' + ev.action + '`] `' + ev.step_id + '` — ' + ev.detail);
                    });
                }
                text = lines.join('\n') + '\n';
            }

            var card = document.getElementById('rb-export-card');
            var title = document.getElementById('rb-export-title');
            var output = document.getElementById('rb-export-output');
            if (title) {
                title.textContent = format === 'json' ? 'Audit Report (JSON)' : 'Audit Report (Markdown)';
            }
            if (output) {
                output.textContent = text;
            }
            if (card) {
                card.classList.remove('rb-hidden');
            }
        }

        root.addEventListener('click', function (ev) {
            var target = ev.target;
            if (!(target instanceof Element)) {
                return;
            }
            var btn = target.closest('button');
            if (!btn) {
                return;
            }
            var stepId = btn.getAttribute('data-step-id');
            if (btn.classList.contains('rb-btn-complete') && stepId) {
                completeStep(stepId);
            } else if (btn.classList.contains('rb-btn-fail') && stepId) {
                failStep(stepId);
            } else if (btn.classList.contains('rb-btn-hitl-prep') && stepId) {
                requestHitlToken(stepId);
            } else if (btn.classList.contains('rb-btn-hitl-confirm') && stepId) {
                confirmHitlAction(stepId);
            } else if (btn.id === 'rb-export-md') {
                exportReport('markdown');
            } else if (btn.id === 'rb-export-json') {
                exportReport('json');
            } else if (btn.id === 'rb-export-copy') {
                var out = document.getElementById('rb-export-output');
                if (out && navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(out.textContent || '');
                }
            }
        });

        refreshUI();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initRunner);
    } else {
        initRunner();
    }
})();
