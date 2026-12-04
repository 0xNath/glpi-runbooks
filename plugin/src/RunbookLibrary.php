<?php

/**
 * Built-in production ITIL/SRE operational runbook library for glpi-runbooks.
 *
 * Ships 5 validated, structured templates ready to clone & execute:
 *  1. `db_failover_mariadb`    - MariaDB / Galera Primary Failover
 *  2. `ad_account_lockout`     - Active Directory / Entra Account Lockout Triage
 *  3. `tls_cert_rotation`      - TLS Certificate Emergency Rotation
 *  4. `ransomware_containment` - Ransomware Endpoint Isolation
 *  5. `network_switch_flap`    - Core Switch Port Flap Diagnostics
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class RunbookLibrary
{
    public const ID_DB_FAILOVER_MARIADB = 'db_failover_mariadb';
    public const ID_AD_ACCOUNT_LOCKOUT = 'ad_account_lockout';
    public const ID_TLS_CERT_ROTATION = 'tls_cert_rotation';
    public const ID_RANSOMWARE_CONTAINMENT = 'ransomware_containment';
    public const ID_NETWORK_SWITCH_FLAP = 'network_switch_flap';

    /** @var list<string> */
    public const BUILTIN_IDS = [
        self::ID_DB_FAILOVER_MARIADB,
        self::ID_AD_ACCOUNT_LOCKOUT,
        self::ID_TLS_CERT_ROTATION,
        self::ID_RANSOMWARE_CONTAINMENT,
        self::ID_NETWORK_SWITCH_FLAP,
    ];

    /**
     * Return all 5 validated built-in production runbook templates.
     *
     * @return list<Template>
     */
    public static function all(): array
    {
        return [
            self::dbFailoverMariadb(),
            self::adAccountLockout(),
            self::tlsCertRotation(),
            self::ransomwareContainment(),
            self::networkSwitchFlap(),
        ];
    }

    /**
     * Return a single built-in template by ID, or null if unknown.
     */
    public static function get(string $id): ?Template
    {
        return match ($id) {
            self::ID_DB_FAILOVER_MARIADB    => self::dbFailoverMariadb(),
            self::ID_AD_ACCOUNT_LOCKOUT     => self::adAccountLockout(),
            self::ID_TLS_CERT_ROTATION      => self::tlsCertRotation(),
            self::ID_RANSOMWARE_CONTAINMENT => self::ransomwareContainment(),
            self::ID_NETWORK_SWITCH_FLAP    => self::networkSwitchFlap(),
            default                         => null,
        };
    }

    /**
     * Clone a built-in runbook template with a new ID, target entity, and optional name.
     */
    public static function cloneTemplate(
        string $sourceId,
        string $newId,
        int $entitiesId = 0,
        ?string $newName = null
    ): Template {
        $source = self::get($sourceId);
        if ($source === null) {
            throw new \InvalidArgumentException('Unknown built-in runbook: ' . $sourceId);
        }
        $data = $source->toArray();
        $data['id'] = trim($newId);
        $data['entities_id'] = max(0, $entitiesId);
        if ($newName !== null && trim($newName) !== '') {
            $data['name'] = trim($newName);
        }
        return Template::fromArray($data);
    }

    /**
     * Return a lightweight catalog summary for UI listing.
     *
     * @return list<array{
     *     id: string,
     *     name: string,
     *     description: string,
     *     step_count: int,
     *     rollback_count: int,
     *     conditional_count: int,
     *     action_count: int,
     *     itemtypes: list<string>,
     *     keywords: list<string>
     * }>
     */
    public static function catalog(): array
    {
        $items = [];
        foreach (self::all() as $tpl) {
            $rollbackCount = 0;
            $conditionalCount = 0;
            $actionCount = 0;
            foreach ($tpl->steps as $step) {
                if ($step->isRollback) {
                    $rollbackCount++;
                }
                if ($step->when !== null) {
                    $conditionalCount++;
                }
                if ($step->kind === Step::KIND_ACTION) {
                    $actionCount++;
                }
            }
            $items[] = [
                'id'                => $tpl->id,
                'name'              => $tpl->name,
                'description'       => $tpl->description,
                'step_count'        => count($tpl->steps),
                'rollback_count'    => $rollbackCount,
                'conditional_count' => $conditionalCount,
                'action_count'      => $actionCount,
                'itemtypes'         => $tpl->itemtypes,
                'keywords'          => $tpl->keywords,
            ];
        }
        return $items;
    }

    private static function dbFailoverMariadb(): Template
    {
        return new Template(
            id: self::ID_DB_FAILOVER_MARIADB,
            name: 'MariaDB / Galera Primary Failover',
            description: 'Controlled primary failover for MariaDB / Galera clusters with pre-flight lag verification, read-only lock, replica promotion, VIP/DNS validation, and reverse-order rollback.',
            entitiesId: 0,
            itilCategories: [],
            itemtypes: ['Change', 'Ticket', 'Problem'],
            steps: [
                new Step(
                    id: 'preflight',
                    position: 1,
                    title: 'Pre-flight cluster health & replication lag check',
                    description: 'Verify Galera wsrep_cluster_status=Primary or async replica Seconds_Behind_Master == 0 and confirm recent backup snapshot.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'target_replica',
                    position: 2,
                    title: 'Specify target replica FQDN',
                    description: 'Enter the FQDN of the healthy MariaDB replica to promote as new primary.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'target_replica'
                ),
                new Step(
                    id: 'maintenance_token',
                    position: 3,
                    title: 'Provide maintenance window approval token',
                    description: 'Temporary change-window token (automatically masked in audit exports).',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'maintenance_token',
                    sensitive: true
                ),
                new Step(
                    id: 'read_only_lock',
                    position: 4,
                    title: 'Lock current primary read-only (SUPER_READ_ONLY=ON)',
                    description: 'HITL n8n action: set SUPER_READ_ONLY=ON on current primary and drain active write transactions.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/mariadb-set-readonly',
                    actionSchema: ['requires_inputs' => ['target_replica']],
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'promote_replica',
                    position: 5,
                    title: 'Promote target replica to primary',
                    description: 'HITL n8n action: stop slave/replica SQL thread, reset read-only mode, and promote target replica.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/mariadb-promote-replica',
                    actionSchema: ['requires_inputs' => ['target_replica']],
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'vip_dns_check',
                    position: 6,
                    title: 'Verify VIP / DNS cutover & write probe',
                    description: 'Confirm ProxySQL/VIP/DNS points to promoted primary and application synthetic write probe succeeds.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'rb_demote_replica',
                    position: 100,
                    title: 'Rollback: demote promoted replica back to read-only',
                    description: 'Re-enable SUPER_READ_ONLY=ON on the target replica so split-brain writes cannot occur.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/mariadb-demote-replica',
                    isRollback: true,
                    rollbackFor: 'promote_replica'
                ),
                new Step(
                    id: 'rb_unlock_primary',
                    position: 101,
                    title: 'Rollback: restore write mode on original primary',
                    description: 'Clear SUPER_READ_ONLY on original primary and verify application traffic resumes.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/mariadb-unlock-primary',
                    isRollback: true,
                    rollbackFor: 'read_only_lock'
                ),
            ],
            keywords: ['mariadb', 'galera', 'database', 'failover', 'replication', 'primary', 'mysql']
        );
    }

    private static function adAccountLockout(): Template
    {
        return new Template(
            id: self::ID_AD_ACCOUNT_LOCKOUT,
            name: 'Active Directory / Entra Account Lockout Triage',
            description: 'Triage repeated AD/Entra account lockouts: identify bad-password source, conditionally rotate credentials via glpi-vault, and execute HITL unlock.',
            entitiesId: 0,
            itilCategories: [],
            itemtypes: ['Ticket'],
            steps: [
                new Step(
                    id: 'target_username',
                    position: 1,
                    title: 'Enter locked-out UPN or sAMAccountName',
                    description: 'Account identifier verified against GLPI requester identity.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'target_username'
                ),
                new Step(
                    id: 'bad_pwd_source',
                    position: 2,
                    title: 'Record bad-password caller source (Event 4740 / Entra Sign-in)',
                    description: 'Identify workstation, mobile client, or scheduled task generating bad-password attempts.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'lockout_source'
                ),
                new Step(
                    id: 'needs_pwd_reset',
                    position: 3,
                    title: 'Credential reset required? (yes / no)',
                    description: 'Enter "yes" if password compromise or forgotten password requires a glpi-vault temporary reset.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'needs_password_reset'
                ),
                new Step(
                    id: 'vault_cred_reset',
                    position: 4,
                    title: 'Rotate credential via glpi-vault',
                    description: 'HITL n8n action: generate one-time reset credential stored in glpi-vault with TTL.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/glpi-vault-cred-reset',
                    actionSchema: ['requires_inputs' => ['target_username']],
                    when: 'inputs.needs_password_reset == "yes"',
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'unlock_account',
                    position: 5,
                    title: 'Unlock Active Directory / Entra account (HITL)',
                    description: 'HITL n8n action: clear lockout flag on PDC Emulator / Entra ID.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/ad-unlock-account',
                    actionSchema: ['requires_inputs' => ['target_username', 'lockout_source']],
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'verify_sign_in',
                    position: 6,
                    title: 'Confirm user sign-in & clear stale cached credentials',
                    description: 'Verify successful authentication and confirm no further Event 4740 lockouts occur.',
                    kind: Step::KIND_CHECK,
                    required: true
                ),
            ],
            keywords: ['ad', 'active-directory', 'entra', 'lockout', 'account', 'password', 'vault']
        );
    }

    private static function tlsCertRotation(): Template
    {
        return new Template(
            id: self::ID_TLS_CERT_ROTATION,
            name: 'TLS Certificate Emergency Rotation',
            description: 'Emergency TLS certificate replacement with expiry verification, bundle backup, deployment, live TLS handshake probe, and automatic rollback on probe failure.',
            entitiesId: 0,
            itilCategories: [],
            itemtypes: ['Change', 'Ticket'],
            steps: [
                new Step(
                    id: 'target_fqdn',
                    position: 1,
                    title: 'Enter target service FQDN',
                    description: 'Public or internal HTTPS endpoint whose TLS certificate is being rotated.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'target_fqdn'
                ),
                new Step(
                    id: 'verify_expiry',
                    position: 2,
                    title: 'Verify current certificate chain, SANs & expiry',
                    description: 'Confirm current leaf/intermediate chain, subjectAltName coverage, and exact expiry timestamp.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'backup_bundle',
                    position: 3,
                    title: 'Back up existing TLS certificate & key bundle',
                    description: 'HITL n8n action: archive active PEM bundle and key metadata before replacement.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/tls-backup-bundle',
                    actionSchema: ['requires_inputs' => ['target_fqdn']],
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'deploy_cert',
                    position: 4,
                    title: 'Deploy new TLS certificate bundle',
                    description: 'HITL n8n action: install validated fullchain.pem + private key with 0600 permissions.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/tls-deploy-cert',
                    actionSchema: ['requires_inputs' => ['target_fqdn']],
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'reload_and_probe',
                    position: 5,
                    title: 'Reload reverse proxy & run TLS handshake probe',
                    description: 'HITL n8n action: graceful reload (nginx/haproxy) and verify TLS 1.3 handshake, OCSP, and HTTP 200.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/tls-reload-probe',
                    actionSchema: ['requires_inputs' => ['target_fqdn']],
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'rb_restore_bundle',
                    position: 100,
                    title: 'Rollback: restore backed-up TLS bundle & reload proxy',
                    description: 'Restore previous certificate bundle from backup archive and reload reverse proxy.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/tls-restore-bundle',
                    isRollback: true,
                    rollbackFor: 'deploy_cert'
                ),
            ],
            keywords: ['tls', 'ssl', 'certificate', 'expiry', 'rotation', 'https', 'x509']
        );
    }

    private static function ransomwareContainment(): Template
    {
        return new Template(
            id: self::ID_RANSOMWARE_CONTAINMENT,
            name: 'Ransomware Endpoint Isolation',
            description: 'Rapid ransomware containment: HITL host network isolation, IdP/Kerberos session revocation, forensic memory snapshot, conditional glpi-warroom SEV1 bridge, and glpi-siem-bridge legal-hold log.',
            entitiesId: 0,
            itilCategories: [],
            itemtypes: ['Ticket', 'Problem'],
            steps: [
                new Step(
                    id: 'severity',
                    position: 1,
                    title: 'Confirm incident severity (sev1 / sev2)',
                    description: 'SEV1 automatically enables the glpi-warroom crisis bridge step.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'severity'
                ),
                new Step(
                    id: 'endpoint_host',
                    position: 2,
                    title: 'Enter compromised endpoint hostname or IP',
                    description: 'Exact asset identifier from EDR alert or GLPI Computer inventory.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'endpoint_host'
                ),
                new Step(
                    id: 'isolate_host',
                    position: 3,
                    title: 'Isolate endpoint network via EDR (HITL)',
                    description: 'HITL n8n action: quarantine host network interface while keeping EDR management channel open.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/edr-isolate-host',
                    actionSchema: ['requires_inputs' => ['endpoint_host', 'severity']],
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'revoke_sessions',
                    position: 4,
                    title: 'Revoke active IdP, OAuth & Kerberos sessions',
                    description: 'HITL n8n action: invalidate refresh tokens and force re-authentication for affected accounts.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/idp-revoke-sessions',
                    actionSchema: ['requires_inputs' => ['endpoint_host']],
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
                new Step(
                    id: 'forensic_snapshot',
                    position: 5,
                    title: 'Capture volatile memory & disk forensic snapshot',
                    description: 'HITL n8n action: trigger read-only memory dump and VM/volume snapshot before remediation.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/forensic-memory-snapshot',
                    actionSchema: ['requires_inputs' => ['endpoint_host']],
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
                new Step(
                    id: 'warroom_sev1',
                    position: 6,
                    title: 'Trigger glpi-warroom SEV1 crisis bridge',
                    description: 'HITL n8n action: open glpi-warroom SEV1 bridge and page on-call incident commander.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/glpi-warroom-trigger',
                    actionSchema: ['requires_inputs' => ['endpoint_host', 'severity']],
                    when: 'inputs.severity == "sev1"',
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
                new Step(
                    id: 'siem_legal_hold',
                    position: 7,
                    title: 'Record legal-hold evidence marker in glpi-siem-bridge',
                    description: 'HITL n8n action: lock SIEM retention bucket and attach immutable timeline hash.',
                    kind: Step::KIND_ACTION,
                    required: true,
                    n8nEndpoint: 'https://n8n.internal/webhook/glpi-siem-legal-hold',
                    actionSchema: ['requires_inputs' => ['endpoint_host', 'severity']],
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
            ],
            keywords: ['ransomware', 'malware', 'edr', 'isolation', 'sev1', 'warroom', 'siem', 'forensic']
        );
    }

    private static function networkSwitchFlap(): Template
    {
        return new Template(
            id: self::ID_NETWORK_SWITCH_FLAP,
            name: 'Core Switch Port Flap Diagnostics',
            description: 'Diagnose core switch link flapping: inspect LLDP neighbors and optical/CRC counters, verify STP topology stability, validate redundant failover path, and optionally isolate flapping port with rollback.',
            entitiesId: 0,
            itilCategories: [],
            itemtypes: ['Ticket', 'Problem'],
            steps: [
                new Step(
                    id: 'switch_host',
                    position: 1,
                    title: 'Enter core switch hostname or management IP',
                    description: 'Target core/distribution switch exhibiting link flaps.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'switch_host'
                ),
                new Step(
                    id: 'port_name',
                    position: 2,
                    title: 'Enter flapping interface name (e.g. Eth1/48)',
                    description: 'Physical or port-channel member interface experiencing state transitions.',
                    kind: Step::KIND_INPUT,
                    required: true,
                    variableKey: 'port_name'
                ),
                new Step(
                    id: 'lldp_port_errors',
                    position: 3,
                    title: 'Inspect LLDP neighbors, transceiver DOM & CRC error counters',
                    description: 'Check Rx/Tx optical power, CRC/input errors, and peer device LLDP chassis ID.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
                new Step(
                    id: 'stp_status',
                    position: 4,
                    title: 'Check Spanning Tree (STP/RSTP) status & TCN counters',
                    description: 'Verify root bridge stability and confirm no unintended topology change storm.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_CONTINUE
                ),
                new Step(
                    id: 'failover_path_check',
                    position: 5,
                    title: 'Validate redundant uplink / ECMP failover path',
                    description: 'Confirm secondary LACP member or BGP/OSPF ECMP path can absorb full traffic load.',
                    kind: Step::KIND_CHECK,
                    required: true,
                    onFailure: Step::ON_FAILURE_ABORT
                ),
                new Step(
                    id: 'shut_flapping_port',
                    position: 6,
                    title: 'Administratively shut flapping port (HITL)',
                    description: 'HITL n8n action: shut flapping interface only after failover path is verified.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/net-shut-flapping-port',
                    actionSchema: ['requires_inputs' => ['switch_host', 'port_name']],
                    when: 'steps.failover_path_check.status == "completed"',
                    onFailure: Step::ON_FAILURE_ROLLBACK
                ),
                new Step(
                    id: 'rb_unshut_port',
                    position: 100,
                    title: 'Rollback: re-enable switch port (no shutdown)',
                    description: 'Restore administrative up state if traffic degraded after port shutdown.',
                    kind: Step::KIND_ACTION,
                    required: false,
                    n8nEndpoint: 'https://n8n.internal/webhook/net-no-shut-port',
                    isRollback: true,
                    rollbackFor: 'shut_flapping_port'
                ),
            ],
            keywords: ['network', 'switch', 'port', 'flap', 'lldp', 'stp', 'lacp', 'ecmp']
        );
    }
}
