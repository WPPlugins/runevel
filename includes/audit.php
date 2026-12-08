<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class Runevel_Audit
{
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    private const LEDGER_FIELDS = array('id', 'request_key', 'action', 'object_key', 'actor_id', 'happened_at', 'payload', 'previous_digest', 'digest');

    /** Decode finite JSON data without turning an unreadable existing row into absence. */
    private static function decode_payload($raw): ?array
    {
        if (!is_string($raw)) { return null; }
        $payload = json_decode($raw, true);
        return is_array($payload) && self::finite_json_value($payload) ? $payload : null;
    }

    private static function finite_json_value($value, int $depth = 0): bool
    {
        if ($depth > 512) { return false; }
        if (is_array($value)) {
            foreach ($value as $child) {
                if (!self::finite_json_value($child, $depth + 1)) { return false; }
            }
            return true;
        }
        return $value === null || is_bool($value) || is_int($value) || is_string($value)
            || (is_float($value) && is_finite($value));
    }

    /** Keep supported decimal version strings, rejecting overflow before the cast. */
    private static function positive_integer($value): ?int
    {
        if (is_int($value)) { return $value > 0 ? $value : null; }
        if (!is_string($value) || !ctype_digit($value)) { return null; }
        $digits = ltrim($value, '0');
        $limit = (string) PHP_INT_MAX;
        if ($digits === '' || strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) { return null; }
        return (int) $digits;
    }

    /** The note producer binds its canonical URL to the physical event object key. */
    private static function note_readback(array $row): bool
    {
        $payload = $row['payload'];
        if (!is_string($payload['note'] ?? null) || trim($payload['note']) === ''
            || mb_strlen($payload['note'], 'UTF-8') > 2000 || !is_string($payload['url'] ?? null)) { return false; }
        $url = Runevel_Site::canonical_url($payload['url']);
        return $url !== '' && $url === $payload['url'] && $row['object_key'] === 'page:' . hash('sha256', $url);
    }

    /** Validate the exact public return fields consumed from group mutation receipts. */
    private static function group_readback(array $row): bool
    {
        $payload = $row['payload'];
        $result = $payload['result'] ?? null;
        if (!is_array($result) || !is_int($result['group_id'] ?? null) || $result['group_id'] < 1
            || !is_int($result['version'] ?? null) || $result['version'] < 1
            || $row['object_key'] !== 'group:' . $result['group_id']
            || !is_string($payload['request_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $payload['request_sha256']) !== 1) { return false; }
        if ($row['action'] === 'group_create') {
            return is_string($result['group_key'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $result['group_key']) === 1
                && is_int($result['member_count'] ?? null) && $result['member_count'] > 0;
        }
        return $row['action'] === 'primary_assign' && is_bool($result['unchanged'] ?? null)
            && is_string($result['primary_url'] ?? null) && $result['primary_url'] !== ''
            && Runevel_Site::canonical_url($result['primary_url']) === $result['primary_url'];
    }

    private static function execution_plan_id(string $action, array $payload): ?string
    {
        $value = match ($action) {
            'execution_approve' => $payload['plan']['plan_id'] ?? null,
            'execution_rollback' => $payload['request']['plan_id'] ?? null,
            'execution_apply', 'execution_conflict' => $payload['request']['plan']['plan_id'] ?? null,
            default => null,
        };
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1 ? $value : null;
    }

    /** Existing execution validators retain authority over the verified historical outcome. */
    private static function execution_context(array $row): ?array
    {
        $plan_id = self::execution_plan_id($row['action'], $row['payload']);
        if ($plan_id === null || $row['object_key'] !== 'execution:' . $plan_id || !class_exists('Runevel_Execution')) { return null; }
        $context = match ($row['action']) {
            'execution_approve' => Runevel_Execution::historical_approval_context($plan_id),
            'execution_apply' => Runevel_Execution::historical_applied_context($plan_id),
            'execution_conflict' => Runevel_Execution::historical_conflict_context($plan_id),
            'execution_rollback' => Runevel_Execution::historical_rolled_back_context($plan_id),
            default => null,
        };
        return is_array($context) && ($context['audit_id'] ?? null) === (int) $row['id']
            && is_string($context['digest'] ?? null) && hash_equals($context['digest'], $row['digest']) ? $context : null;
    }

    /** @return array<string,mixed>|null */
    public static function by_request(string $action, string $request_key): ?array
    {
        global $wpdb;
        if (preg_match('/^[a-f0-9]{64}$/', $request_key) !== 1) {
            return null;
        }
        $table = Runevel_Storage::table_names()['audit'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $row = $wpdb->get_row(
            $wpdb->prepare('SELECT id,request_key,action,object_key,actor_id,happened_at,payload,previous_digest,digest FROM %i WHERE action=%s AND request_key=%s ORDER BY id DESC LIMIT 1', $table, $action, $request_key),
            ARRAY_A
        );
        if (!is_array($row)) {
            return null;
        }
        $payload = self::decode_payload($row['payload'] ?? null);
        $row['payload'] = is_array($payload) ? $payload : array();
        return $row;
    }

    /** @return array<string,mixed>|null */
    public static function by_digest(string $action, string $digest): ?array
    {
        global $wpdb;
        if (preg_match('/^[a-z0-9_]{1,32}$/', $action) !== 1 || preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
            return null;
        }
        $table = Runevel_Storage::table_names()['audit'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $row = $wpdb->get_row(
            $wpdb->prepare('SELECT id,request_key,action,object_key,actor_id,happened_at,payload,previous_digest,digest FROM %i WHERE action=%s AND digest=%s ORDER BY id DESC LIMIT 1', $table, $action, $digest),
            ARRAY_A
        );
        if (!is_array($row)) {
            return null;
        }
        $payload = self::decode_payload($row['payload'] ?? null);
        $row['payload'] = is_array($payload) ? $payload : array();
        return $row;
    }

    /** @return array<string,mixed>|null */
    public static function latest(string $action, string $object_key): ?array
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['audit'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $row = $wpdb->get_row(
            $wpdb->prepare('SELECT id,request_key,action,object_key,actor_id,happened_at,payload,previous_digest,digest FROM %i WHERE action=%s AND object_key=%s ORDER BY id DESC LIMIT 1', $table, $action, $object_key),
            ARRAY_A
        );
        if (!is_array($row)) {
            return null;
        }
        $payload = self::decode_payload($row['payload'] ?? null);
        $row['payload'] = is_array($payload) ? $payload : array();
        return $row;
    }

    /** @param array<string,mixed> $request @return array<string,mixed>|WP_Error|null */
    public static function replay(string $action, string $request_key, array $request)
    {
        global $wpdb;
        $prior = self::by_request($action, $request_key);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if ($prior === null) {
            return null;
        }
        $stored = $prior['payload']['request'] ?? null;
        $result = $prior['payload']['result'] ?? null;
        if (!is_array($stored) || !is_array($result)
            || !hash_equals(Runevel_Data_Contract::canonical_json($stored), Runevel_Data_Contract::canonical_json($request))) {
            return new WP_Error('navira_request_conflict', Runevel_Copy::text('error.version'), array('status' => 409));
        }
        $result['unchanged'] = true;
        if (array_key_exists('native_writes', $result)) {
            $result['native_writes'] = 0;
        }
        if (array_key_exists('network_dispatches', $result)) {
            $result['network_dispatches'] = 0;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public static function verify_chain(): array
    {
        return self::read_snapshot(static fn(string $table): array => self::verify_rows(
            Runevel_Database::read_rows($table, self::LEDGER_FIELDS, unique_key: 'id')
        )) ?? self::unavailable_integrity();
    }

    private static function unavailable_integrity(): array
    {
        return array('status' => 'UNAVAILABLE', 'checked' => 0, 'first_invalid_id' => null, 'current_digest' => null);
    }

    /** Keep the chain and the displayed audit rows on a single owned read snapshot. */
    private static function read_snapshot(callable $read): ?array
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['audit'];
        $connection = Runevel_Database::connection_identity();
        if ($connection === null || !Runevel_Database::begin_snapshot()) { return null; }
        try {
            if (!Runevel_Database::transactional_table($table)) { return null; }
            $result = $read($table);
            return $connection === Runevel_Database::connection_identity() ? $result : null;
        } catch (RuntimeException $error) {
            return null;
        } finally {
            if ($connection === Runevel_Database::connection_identity()) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- End only the owned read snapshot on the connection that opened it.
                $wpdb->query('ROLLBACK');
            }
        }
    }

    /** Verify ordered ledger rows incrementally, or a previously captured export. */
    private static function verify_rows(iterable $rows): array
    {
        $previous = self::GENESIS;
        $checked = 0;
        foreach ($rows as $row) {
            $payload = self::decode_payload($row['payload'] ?? null);
            $valid = is_array($payload) && hash_equals($previous, (string) $row['previous_digest']);
            if ($valid) {
                $expected = hash('sha256', Runevel_Data_Contract::canonical_json(array(
                    'action' => (string) $row['action'],
                    'actor_id' => (int) $row['actor_id'],
                    'happened_at' => (string) $row['happened_at'],
                    'object_key' => (string) $row['object_key'],
                    'payload' => $payload,
                    'previous_digest' => (string) $row['previous_digest'],
                    'request_key' => (string) $row['request_key'],
                )));
                $valid = hash_equals($expected, (string) $row['digest']);
            }
            if (!$valid) {
                return array('status' => 'TAMPERED', 'checked' => $checked, 'first_invalid_id' => (int) $row['id'], 'current_digest' => $previous);
            }
            $previous = (string) $row['digest'];
            ++$checked;
        }
        return array('status' => 'PASS', 'checked' => $checked, 'first_invalid_id' => null, 'current_digest' => $previous);
    }

    /** @return array<string,mixed> */
    public static function page(?int $page = 1): array
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['audit'];
        if ($page === null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Capture all exportable events once so that concurrent appends cannot shift row offsets or change the verified chain. */
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id,request_key,action,object_key,actor_id,happened_at,payload,previous_digest,digest FROM %i ORDER BY id DESC',
                $table
            ), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                return array('rows' => array(), 'page' => 1, 'pages' => 1, 'total' => 0, 'unavailable' => true);
            }
            $integrity = self::verify_rows(array_reverse($rows));
            foreach ($rows as &$row) {
                $row['payload'] = self::decode_payload($row['payload'] ?? null) ?? array();
            }
            unset($row);
            return array('rows' => $rows, 'page' => 1, 'pages' => 1, 'total' => count($rows), 'integrity' => $integrity);
        }
        $page = max(1, $page);
        $per_page = 50;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $total_value = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($wpdb->last_error !== '' || (!is_string($total_value) && !is_int($total_value))
            || !ctype_digit((string) $total_value)) {
            return array('rows' => array(), 'page' => $page, 'pages' => 1, 'total' => 0, 'unavailable' => true);
        }
        $total = (int) $total_value;
        $pages = max(1, intdiv($total, $per_page) + ($total % $per_page === 0 ? 0 : 1));
        if ($page > $pages) {
            return array('rows' => array(), 'page' => $page, 'pages' => $pages, 'total' => $total);
        }
        $offset = ($page - 1) * $per_page;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id,request_key,action,object_key,actor_id,happened_at,payload,previous_digest,digest FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
            $table,
            $per_page,
            $offset
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return array('rows' => array(), 'page' => $page, 'pages' => $pages, 'total' => $total, 'unavailable' => true);
        }
        foreach ($rows as &$row) {
            $payload = self::decode_payload($row['payload'] ?? null);
            $row['payload'] = is_array($payload) ? $payload : array();
        }
        unset($row);
        return array('rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total);
    }

    /** @return array<string,mixed> */
    public static function buyer_page(?int $page = 1): array
    {
        $page = $page !== null ? max(1, $page) : null;
        return self::read_snapshot(static fn(string $table): array => self::buyer_snapshot($table, $page))
            ?? array('rows' => array(), 'page' => $page ?? 1, 'pages' => 1, 'total' => 0,
                'integrity' => self::unavailable_integrity(), 'recovery_pending' => false);
    }

    private static function buyer_snapshot(string $table, ?int $page): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Page count must describe the same owned snapshot as the verified ledger.
        $total_value = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($wpdb->last_error !== '' || (!is_string($total_value) && !is_int($total_value))
            || !ctype_digit((string) $total_value)) { throw new RuntimeException('audit_count'); }
        $total = (int) $total_value;
        $per_page = 50;
        $pages = $page === null ? 1 : max(1, intdiv($total, $per_page) + ($total % $per_page === 0 ? 0 : 1));
        $integrity = self::verify_rows(Runevel_Database::read_rows($table, self::LEDGER_FIELDS, unique_key: 'id'));
        $visible = array();
        if ($page === null) {
            $visible = Runevel_Database::read_rows($table, self::LEDGER_FIELDS, unique_key: 'id');
        } elseif ($page <= $pages && $total > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only the visible boundaries from the same verified snapshot.
            $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
                $table, $per_page, ($page - 1) * $per_page));
            if ($wpdb->last_error !== '' || !$ids) { throw new RuntimeException('audit_page'); }
            $range = Runevel_Database::is_sqlite() ? ' WHERE id BETWEEN CAST(%s AS SIGNED) AND CAST(%s AS SIGNED)'
                : ' WHERE id BETWEEN CAST(%s AS DECIMAL(65,0)) AND CAST(%s AS DECIMAL(65,0))';
            $visible = Runevel_Database::read_rows($table, self::LEDGER_FIELDS, $range,
                array((string) end($ids), (string) $ids[0]), 'id');
        }
        $recovery_pending = false;
        $rows = array();
        foreach ($visible as $row) {
            $payload = self::decode_payload($row['payload'] ?? null) ?? array();
            $row['payload'] = $payload;
            $event = (string) $row['action'];
            $event_map = Runevel_Copy::map('audit_events');
            $event_known = isset($event_map[$event]);
            $kind = (string) (explode(':', (string) $row['object_key'], 2)[0] ?? '');
            $object_kind = array('page-plan' => 'page_plan', 'page-plan-execution' => 'execution')[$kind] ?? $kind;
            $object_map = Runevel_Copy::map('audit_objects');
            $object_known = isset($object_map[$object_kind]);
            $note_readback = $event === 'community_note' && self::note_readback($row);
            $wizard_step = $payload['step'] ?? null;
            $wizard_readback = $event === 'wizard_update' && is_string($wizard_step)
                && $wizard_step !== 'done' && Runevel_Wizard::is_step($wizard_step)
                && $row['object_key'] === 'wizard:' . $wizard_step
                && is_int($payload['settings']['schema_version'] ?? null)
                && ($payload['settings']['schema_version'] > 0)
                && ($payload['settings']['default_mode'] ?? '') === 'observe_only';
            $result_message = $integrity['status'] === 'PASS' && ($note_readback || $wizard_readback)
                ? 'common.saved' : 'common.unknown';
            if (in_array($event, array('execution_approve', 'execution_apply', 'execution_conflict', 'execution_rollback'), true)
                && class_exists('Runevel_Execution')) {
                $plan_id = self::execution_plan_id($event, $payload);
                if ($plan_id !== null && $row['object_key'] === 'execution:' . $plan_id) {
                    $recovery_pending = $recovery_pending
                        || Runevel_Execution::recovery_pending_context($plan_id, 'comparison_update') !== null;
                    $context = self::execution_context($row);
                    if ($integrity['status'] === 'PASS' && $context !== null) {
                        $result_message = array('execution_approve' => 'decision.approved',
                            'execution_apply' => 'decision.applied', 'execution_conflict' => 'decision.conflict',
                            'execution_rollback' => 'decision.rolled_back')[$event];
                    }
                }
            }
            $rows[] = array(
                'date' => (string) $row['happened_at'],
                'actor' => self::buyer_actor((int) $row['actor_id']),
                'action' => self::buyer_action((string) $row['action']),
                'object' => self::buyer_object((string) $row['object_key']),
                'action_message' => $event_known ? $event_map[$event] : 'history.event.unknown',
                'action_slot' => $event_known ? 'event-' . sanitize_key($event) : 'history-event',
                'object_message' => $object_known ? $object_map[$object_kind] : 'history.object.unknown',
                'object_slot' => $object_known ? 'object-' . sanitize_key($object_kind) : 'history-object',
                'result' => Runevel_Copy::text($result_message),
                'result_message' => $result_message,
                'version' => self::buyer_version((string) $row['action'], $payload, (string) $row['object_key']),
                'reason' => self::buyer_reason($payload),
                'technical_codes' => array(
                    'event' => substr(sanitize_key((string) $row['action']), 0, 32),
                    'object' => substr(sanitize_key(explode(':', (string) $row['object_key'], 2)[0]), 0, 64),
                ),
            );
        }
        return array(
            'rows' => array_reverse($rows),
            'page' => $page ?? 1,
            'pages' => $pages,
            'total' => $total,
            'integrity' => $integrity,
            'recovery_pending' => $recovery_pending,
        );
    }

    /** @return array<int,array{date:string,action:string,page:string,result:string}>|null */
    public static function overview_page(): ?array
    {
        $history = self::page(1);
        if (!empty($history['unavailable'])) { return null; }
        $rows = array();
        foreach (array_slice($history['rows'], 0, 5) as $row) {
            $payload = (array) $row['payload'];
            $event = (string) $row['action'];
            $target_id = 0;
            $page = false;
            $result_id = 'common.unknown';
            if ($event === 'registry_scan') {
                $valid_scan = Runevel_Registry::valid_scan_state($payload)
                    && (string) $row['object_key'] === 'registry:' . $payload['scan_id'];
                $result_id = !$valid_scan ? 'common.unknown'
                    : ($payload['complete'] === true ? 'success.scan_done' : 'common.processing');
            } elseif ($event === 'community_note' && self::note_readback($row)) {
                $page = $payload['url'];
                $result_id = 'common.saved';
            } elseif (in_array($event, array('group_create', 'primary_assign'), true) && self::group_readback($row)) {
                $result_id = 'common.saved';
                if ($event === 'primary_assign') { $target_id = (int) url_to_postid($payload['result']['primary_url']); }
            } elseif (in_array($event, array('execution_apply', 'execution_rollback', 'execution_conflict'), true)) {
                $context = self::execution_context($row);
                if ($context !== null) {
                    $result_id = array('execution_apply' => 'success.applied',
                        'execution_rollback' => 'success.rolled_back', 'execution_conflict' => 'common.conflict')[$event];
                    $candidate = $context['target_id'] ?? null;
                    $target_id = is_int($candidate) && $candidate > 0 ? $candidate : 0;
                }
            }
            if ($target_id > 0) {
                $post = get_post($target_id);
                $page = $post instanceof WP_Post && $post->post_status === 'publish' && current_user_can('read_post', $target_id)
                    ? get_permalink($post) : false;
            }
            $date = Runevel_Format::date_time(str_replace(' ', 'T', (string) $row['happened_at']) . 'Z', Runevel_Format::display_timezone());
            $rows[] = array(
                'date' => $date['table_date'] === Runevel_Copy::text('common.unknown')
                    ? $date['table_date'] : $date['table_date'] . ' ' . $date['time'] . ' ' . $date['timezone'],
                'action' => self::buyer_action((string) $row['action']),
                'page' => is_string($page) && $page !== '' ? $page : Runevel_Copy::text('common.unknown'),
                'result' => Runevel_Copy::text($result_id),
            );
        }
        return $rows;
    }

    /** @return array<string,mixed>|WP_Error */
    public static function buyer_export(): array|WP_Error
    {
        $history = self::buyer_page(null);
        $chain = $history['integrity'];
        if ($chain['status'] === 'UNAVAILABLE') { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        $metadata_history = class_exists('Runevel_SEO_Metadata') ? Runevel_SEO_Metadata::history_export() : array('rows' => array(), 'invalid_rows' => 0);
        if (($metadata_history['read_available'] ?? true) === false) { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        return array(
            'integrity' => array(
                'status' => (string) $chain['status'],
                'events_checked' => (int) $chain['checked'],
            ),
            'events' => $history['rows'],
            'metadata_history' => $metadata_history,
        );
    }

    private static function buyer_actor(int $actor_id): string
    {
        $actor = get_userdata($actor_id);
        return $actor instanceof WP_User && trim((string) $actor->display_name) !== ''
            ? (string) $actor->display_name
            : Runevel_Copy::text('common.unknown');
    }

    private static function buyer_action(string $action): string
    {
        $message_id = Runevel_Copy::map('audit_events')[$action] ?? 'history.event.unknown';
        return Runevel_Copy::text($message_id);
    }

    private static function buyer_object(string $object_key): string
    {
        $parts = explode(':', $object_key, 2);
        $kind = (string) ($parts[0] ?? '');
        $identifier = sanitize_text_field((string) ($parts[1] ?? ''));
        $map_key = array('page-plan' => 'page_plan', 'page-plan-execution' => 'execution')[$kind] ?? $kind;
        $message_id = Runevel_Copy::map('audit_objects')[$map_key] ?? 'history.object.unknown';
        $label = Runevel_Copy::text($message_id);
        if ($identifier === '') {
            return $label;
        }
        if (preg_match('/^[a-f0-9]{64}$/', $identifier) === 1) {
            $identifier = substr($identifier, 0, 12);
        } elseif (preg_match('/^[0-9]{1,18}$/', $identifier) !== 1) {
            $identifier = substr(hash('sha256', $object_key), 0, 12);
        }
        return $label . ' №' . $identifier;
    }

    /** @param array<string,mixed> $payload */
    private static function buyer_version(string $action, array $payload, string $object_key): string
    {
        $candidates = array(
            $payload['plan']['approval_version'] ?? null,
            $payload['version']['approval_version'] ?? null,
            $payload['request']['plan']['approval_version'] ?? null,
            $payload['request']['expected_version'] ?? null,
            $payload['result']['version'] ?? null,
        );
        if ($action === 'execution_rollback') {
            $plan_id = self::execution_plan_id($action, $payload);
            $apply = $plan_id !== null && $object_key === 'execution:' . $plan_id
                ? self::by_request('execution_apply', $plan_id) : null;
            if ($plan_id !== null && $object_key === 'execution:' . $plan_id) {
                global $wpdb;
                if ($wpdb->last_error !== '') { return Runevel_Copy::text('common.unknown'); }
            }
            if (is_array($apply)) {
                array_unshift($candidates, $apply['payload']['request']['plan']['approval_version'] ?? null);
            }
        }
        foreach ($candidates as $candidate) {
            $version = self::positive_integer($candidate);
            if ($version !== null) { return Runevel_Copy::text('field.version') . ' ' . $version; }
        }
        return Runevel_Copy::text('common.unknown');
    }

    /** @param array<string,mixed> $payload */
    private static function buyer_reason(array $payload): string
    {
        // Only an explicitly public customer reason is eligible for buyer delivery.
        $public = $payload['public_reason'] ?? null;
        if (is_string($public) && trim($public) !== '') {
            return self::redact_buyer_text($public);
        }
        // Preserve unclassified historical text in the immutable private record.
        $private = $payload['request']['reason'] ?? $payload['reason'] ?? '';
        return is_string($private) && trim($private) !== ''
            ? '[' . Runevel_Copy::text('common.technical_details') . ']'
            : Runevel_Copy::text('common.unknown');
    }

    private static function redact_buyer_text(string $value): string
    {
        $value = trim(wp_strip_all_tags($value));
        if ($value === '') {
            return Runevel_Copy::text('common.none');
        }
        // A technical reason is private as a whole; ordinary customer text is retained.
        $patterns = array(
            '/\bsk-[A-Za-z0-9_-]{12,}\b/u',
            '/\bBearer\s+[A-Za-z0-9._~+\/=:-]{8,}\b/iu',
            '/\b(?:token|secret|password|api[_ -]?key|nonce)\b\s*[:=]\s*[^\s,;]+/iu',
            '/\b[A-Za-z0-9_.-]+(?:[\/\\\\][A-Za-z0-9_.-]+)*\.(?:php|py|ps1|sh|cmd|bat|sql|yml|yaml)\b/iu',
            '/\b[A-Za-z]:[\/\\\\][^\s,;]+/u',
        );
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return '[' . Runevel_Copy::text('common.technical_details') . ']';
            }
        }
        return $value;
    }

    /** @param array<string,mixed> $payload @return array<string,mixed>|WP_Error */
    public static function append(string $action, string $object_key, array $payload, int $actor_id, string $request_key = '')
    {
        global $wpdb;
        $table = Runevel_Storage::table_names()['audit'];
        if (preg_match('/^[a-z0-9_]{1,32}$/', $action) !== 1 || $object_key === '' || strlen($object_key) > 128) {
            return new WP_Error('navira_audit_input', Runevel_Copy::text('error.unknown'));
        }
        if ($request_key === '') {
            $request_key = hash('sha256', $action . "\0" . $object_key . "\0" . wp_generate_uuid4());
        }
        if (preg_match('/^[a-f0-9]{64}$/', $request_key) !== 1) {
            return new WP_Error('navira_audit_request', Runevel_Copy::text('error.unknown'));
        }
        if (!Runevel_Storage::in_transaction()) {
            return Runevel_Storage::transaction(static fn() => self::append($action, $object_key, $payload, $actor_id, $request_key));
        }
        $lock_name = 'navira_audit_' . substr(hash('sha256', $table), 0, 32);
        if (!Runevel_Storage::acquire_transaction_lock($lock_name, 5)) {
            return new WP_Error('navira_audit_lock', Runevel_Copy::text('error.job_busy'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $existing = $wpdb->get_row($wpdb->prepare(
            'SELECT id,object_key,actor_id,payload,digest FROM %i WHERE action=%s AND request_key=%s ORDER BY id DESC LIMIT 1',
            $table,
            $action,
            $request_key
        ), ARRAY_A);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        if (is_array($existing)) {
            $stored_payload = self::decode_payload($existing['payload'] ?? null);
            if ((string) $existing['object_key'] === $object_key && (int) $existing['actor_id'] === $actor_id && is_array($stored_payload)
                && hash_equals(Runevel_Data_Contract::canonical_json($stored_payload), Runevel_Data_Contract::canonical_json($payload))) {
                return array('id' => (int) $existing['id'], 'request_key' => $request_key, 'digest' => (string) $existing['digest'], 'payload' => $stored_payload, 'unchanged' => true);
            }
            return new WP_Error('navira_request_conflict', Runevel_Copy::text('error.version'), array('status' => 409));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $previous_row = $wpdb->get_row($wpdb->prepare('SELECT digest FROM %i ORDER BY id DESC LIMIT 1 FOR UPDATE', $table), ARRAY_A);
        if ($wpdb->last_error !== '') { return new WP_Error('navira_audit_read', Runevel_Copy::text('error.read_unavailable'), array('status' => 503)); }
        $previous = $previous_row === null ? self::GENESIS : ($previous_row['digest'] ?? null);
        if (!is_string($previous) || preg_match('/^[a-f0-9]{64}$/D', $previous) !== 1) {
            return new WP_Error('navira_audit_chain', Runevel_Copy::text('error.read_unavailable'), array('status' => 409));
        }
        $happened_at = current_time('mysql', true);
        $payload_json = Runevel_Data_Contract::canonical_json($payload);
        $digest = hash('sha256', Runevel_Data_Contract::canonical_json(array(
            'action' => $action,
            'actor_id' => $actor_id,
            'happened_at' => $happened_at,
            'object_key' => $object_key,
            'payload' => $payload,
            'previous_digest' => $previous,
            'request_key' => $request_key,
        )));
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit idempotence, hash-chain integrity and append serialization require current owned rows on the live connection; caching can conceal revisions/tampering and core entity APIs do not represent the audit ledger. */ $inserted = $wpdb->insert(
            $table,
            array(
                'request_key' => $request_key,
                'action' => $action,
                'object_key' => $object_key,
                'actor_id' => $actor_id,
                'happened_at' => $happened_at,
                'payload' => $payload_json,
                'previous_digest' => $previous,
                'digest' => $digest,
            ),
            array('%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s')
        );
        if ($inserted !== 1) {
            return new WP_Error('navira_audit_storage', Runevel_Copy::text('error.unknown'));
        }
        return array('id' => (int) $wpdb->insert_id, 'request_key' => $request_key, 'digest' => $digest, 'payload' => $payload, 'unchanged' => false);
    }

}
