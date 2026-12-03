<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\Step;
use GlpiPlugin\Runbooks\Template;

$template = new Template(
    id: 'tpl-deploy',
    name: 'Service Restart',
    steps: [
        new Step('s1', 1, 'Verify alerts'),
        new Step('s2', 2, 'Record target host', '', Step::KIND_INPUT, true, 'host'),
        new Step('s3', 3, 'Optional note', '', Step::KIND_CHECK, false),
    ]
);

$tests = [
    'Execution tracks checkoffs, variables, completion %, and audit trail' => static function () use ($template): void {
        $exec = new Execution('exec-1', $template->id, 'Ticket', 42, 1);
        assertSame(0.0, $exec->completionPercent($template));
        assertSame(false, $exec->isComplete($template));

        $exec->completeStep($template, 's1', 7, null, '2026-12-03T23:00:00Z');
        $exec->completeStep($template, 's2', 9, 'web-01', '2026-12-03T23:01:00Z');

        assertSame(66.7, $exec->completionPercent($template));
        assertSame(true, $exec->isComplete($template), 'optional s3 is not required');
        assertSame(['host' => 'web-01'], $exec->collectedVariables($template));
        assertSame(2, count($exec->auditLog()));
        assertSame(9, $exec->auditLog()[1]['user_id']);

        $exec->uncheckStep('s1', 7, '2026-12-03T23:02:00Z');
        assertSame(false, $exec->isComplete($template));
        assertSame('unchecked', $exec->auditLog()[2]['action']);
    },

    'Execution rejects empty value for required input step' => static function () use ($template): void {
        $exec = new Execution('exec-2', $template->id, 'Change', 10, 1);
        $threw = false;
        try {
            $exec->completeStep($template, 's2', 7, '   ');
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        assertTrue($threw, 'required input step must reject empty value');
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} execution tests passed.\n";
