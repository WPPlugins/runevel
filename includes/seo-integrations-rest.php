<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Site-local credentials and immutable previews; no transport can grant a capability. */
final class Runevel_Integrations_REST
{
    public const TOKENS = 'navira_rest_tokens_v1';
    public const PLANS = 'navira_rest_plans_v1';

    public static function register(): void
    {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_filter('rest_pre_dispatch', array(__CLASS__, 'strict_body'), 5, 3);
    }
    public static function error(string $key, int $status = 403): WP_Error
    {
        $message_key = $key === 'unavailable' ? 'error.read_unavailable' : 'seo.integrations.' . $key;
        return new WP_Error('navira_integration_' . $key, Runevel_Copy::text($message_key),
            array('status' => $status, 'message_key' => $message_key));
    }
    public static function strict_body($result, $server, WP_REST_Request $request)
    {
        $route = $request->get_route();
        if (!str_starts_with($route, '/runevel/v1/') && !str_starts_with($route, '/navira/v1/')) { return $result; }
        if ($request->get_method() === 'GET') {
            $query = $request->get_query_params();
            if (array_key_exists('rest_route', $query)
                && (!is_string($query['rest_route']) || untrailingslashit($query['rest_route']) !== untrailingslashit($request->get_route()))) {
                return self::error('forbidden');
            }
            if (array_key_exists('blog_id', $query)
                && self::bounded($query['blog_id'], 1, PHP_INT_MAX) !== get_current_blog_id()) {
                return self::error('forbidden');
            }
        }
        if ($request->get_method() !== 'POST') { return $result; }
        // The CRM receiver owns its form body limit and authenticates the portal separately.
        if (class_exists('Runevel_CRM_Evidence', false) && $route === '/runevel/v1' . Runevel_CRM_Evidence::ROUTE
            && ($request->get_content_type()['value'] ?? null) === 'application/x-www-form-urlencoded') {
            return $result;
        }
        $body = $request->get_body();
        if (strlen($body) > 131072 || preg_match('~^application/json(?:\s*;|$)~i', (string)$request->get_header('content-type')) !== 1) {
            return self::error('forbidden');
        }
        try { Runevel_Strict_Json::decode($body); } catch (Throwable $e) { return self::error('forbidden'); }
        return $result;
    }

    public static function parameters(WP_REST_Request $request): array
    {
        if ($request->get_method() !== 'POST') {
            $query = $request->get_query_params();
            unset($query['rest_route']);
            return $query;
        }
        try { return Runevel_Strict_Json::decode($request->get_body()); } catch (Throwable $e) { return array(); }
    }
    /** Permission checks are pure: Core may call them again while sending headers. */
    public static function authorize(WP_REST_Request $request, string $capability, string $scope, bool $human = false)
    {
        $actor = self::authenticated_actor($request, $capability, $scope, $human);
        return is_wp_error($actor) ? $actor : true;
    }
    private static function dispatch(WP_REST_Request $request, string $capability, string $scope, callable $callback, bool $human = false)
    {
        $actor = self::authenticated_actor($request, $capability, $scope, $human);
        return is_wp_error($actor) ? $actor : $callback($actor);
    }
    /** Only the credential shape produced by issue() may carry delegated rights. */
    private static function valid_scopes($scopes): bool
    {
        if (!is_array($scopes) || $scopes === array() || count($scopes) > 3
            || array_filter($scopes, 'is_string') !== $scopes) { return false; }
        return count(array_unique($scopes)) === count($scopes)
            && array_diff($scopes, array('read', 'preview', 'write')) === array();
    }
    private static function valid_token_row($row): bool
    {
        return is_array($row)
            && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id']) === 1
            && is_string($row['name'] ?? null) && strlen($row['name']) >= 1 && strlen($row['name']) <= 120
            && is_int($row['blog_id'] ?? null) && $row['blog_id'] > 0
            && is_string($row['site'] ?? null) && $row['site'] !== ''
            && is_int($row['actor_id'] ?? null) && $row['actor_id'] > 0
            && is_bool($row['revoked'] ?? null) && self::valid_scopes($row['scopes'] ?? null);
    }
    /** Verify delegated content rights without changing the WordPress user. */
    private static function authenticated_actor(WP_REST_Request $request, string $capability, string $scope, bool $human = false)
    {
        $p = self::parameters($request); $blog = $p['blog_id'] ?? null;
        if (!(is_int($blog) || ($request->get_method() === 'GET' && is_string($blog) && preg_match('/^[1-9][0-9]{0,9}$/D', $blog)))
            || (int)$blog !== get_current_blog_id()) { return self::error('forbidden'); }
        $actor = get_current_user_id();
        $authorization = (string)$request->get_header('authorization');
        if ($authorization !== '') {
            if ($human || (string)$request->get_header('cookie') !== '' || preg_match('/^Bearer ([A-Za-z0-9_-]{32,256})$/D', $authorization, $match) !== 1) {
                return self::error('forbidden');
            }
            $digest = hash('sha256', $match[1]); $record = self::read_store(self::TOKENS);
            if (is_wp_error($record)) { return $record; }
            $tokens = $record['value'];
            if (!is_array($tokens)) { return self::error('forbidden'); }
            $row = $tokens[$digest] ?? null;
            if (!self::valid_token_row($row) || $row['revoked'] !== false || ($row['blog_id'] ?? 0) !== get_current_blog_id()
                || ($row['site'] ?? '') !== home_url('/') || !in_array($scope, $row['scopes'] ?? array(), true)
                || !is_user_member_of_blog($row['actor_id'], get_current_blog_id())) { return self::error('forbidden'); }
            $actor = $row['actor_id'];
        } else {
            if (!is_user_logged_in()) { return self::error('csrf'); }
            $nonce = sanitize_text_field($request->get_header('x-wp-nonce') ?? '');
            if (!wp_verify_nonce($nonce, 'wp_rest')) { return self::error('csrf'); }
        }
        if (!is_user_member_of_blog($actor, get_current_blog_id()) || !user_can($actor, $capability)) {
            return self::error('forbidden');
        }
        return $actor;
    }
    public static function locked(string $lane, callable $action)
    {
        global $wpdb; $lock = 'navira_rest_' . substr(hash('sha256', $wpdb->prefix . ':' . $lane), 0, 40);
        if ((int)Runevel_Database::get_lock($lock, 0) !== 1) { return self::error('conflict', 409); }
        try { return $action(); } finally { Runevel_Database::release_lock($lock); }
    }
    private static function valid_plan($row, $id): bool
    {
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !is_array($row)
            || ($row['id'] ?? null) !== $id || !is_int($row['blog_id'] ?? null) || $row['blog_id'] < 1
            || !is_string($row['site'] ?? null) || $row['site'] === ''
            || !is_int($row['actor_id'] ?? null) || $row['actor_id'] < 1
            || !is_int($row['revision'] ?? null) || $row['revision'] < 1
            || !in_array($row['state'] ?? null, array('preview', 'approved', 'applied', 'rolled_back'), true)) { return false; }
        // Other-site rows remain opaque and cannot pass the existing blog/site authorization checks.
        if ($row['blog_id'] !== get_current_blog_id() || $row['site'] !== home_url('/')) { return true; }
        $preview = $row['preview'] ?? null;
        if (!Runevel_SEO_Metadata::valid_preview($preview) || !is_string($preview['token'] ?? null)
            || preg_match('/^[a-f0-9]{48}$/D', $preview['token']) !== 1) { return false; }
        if ($row['state'] !== 'preview' && (!is_int($row['approved_actor'] ?? null) || $row['approved_actor'] < 1)) { return false; }
        if (in_array($row['state'], array('applied', 'rolled_back'), true)
            && (!is_string($row['batch_id'] ?? null) || preg_match('/^[a-f0-9]{48}$/D', $row['batch_id']) !== 1)) { return false; }
        foreach ($preview['changes'] as $change) {
            foreach (array('before_render', 'after_render') as $field) {
                if (array_key_exists('social_image_id', $change[$field])
                    && (!is_int($change[$field]['social_image_id']) || $change[$field]['social_image_id'] < 0)) { return false; }
                if (array_key_exists('watermark_enabled', $change[$field]) && !is_bool($change[$field]['watermark_enabled'])) { return false; }
            }
        }
        return true;
    }
    /** Identify the unfinished global drafts produced before source revisions were written. */
    private static function legacy_global_plan($row, $id): bool
    {
        if (!is_array($row) || ($row['state'] ?? null) !== 'preview'
            || ($row['blog_id'] ?? null) !== get_current_blog_id() || ($row['site'] ?? null) !== home_url('/')
            || !is_array($row['preview']['changes'] ?? null)) {
            return false;
        }
        $has_blank_revision = false;
        foreach ($row['preview']['changes'] as $index => $change) {
            if (!is_array($change) || ($change['source_revision'] ?? null) !== '') { continue; }
            $kind = $change['kind'] ?? null;
            $scope = $change['id'] ?? null;
            if (!is_string($scope) || !(
                ($kind === 'site' && $scope === '0')
                || ($kind === 'archive' && in_array($scope, array('home', 'author', 'date'), true))
                || (in_array($kind, array('post_type', 'taxonomy'), true) && preg_match('/^[a-z0-9_-]{1,32}$/D', $scope) === 1)
            )) { return false; }
            // This copy is used only for shape checks and is never returned or saved.
            $row['preview']['changes'][$index]['source_revision'] = str_repeat('0', 64);
            $has_blank_revision = true;
        }
        return $has_blank_revision && self::valid_plan($row, $id);
    }

    private static function plan_window_open(array $row): bool
    {
        if (!in_array($row['state'], array('preview', 'approved'), true)) { return false; }
        return is_array(Runevel_Client_Options::get_transient('navira_seo_metadata_' . $row['preview']['token']));
    }

    private static function pending_plan_count(array $record): int
    {
        $count = 0;
        $blog = get_current_blog_id();
        $site = home_url('/');
        foreach ($record['value'] as $id => $row) {
            if ($row['blog_id'] === $blog && $row['site'] === $site
                && !isset($record['legacy_plan_ids'][$id]) && self::plan_window_open($row)) {
                ++$count;
            }
        }
        return $count;
    }

    private static function read_store(string $option): array|WP_Error
    {
        if (!in_array($option, array(self::TOKENS, self::PLANS), true)) { return self::error('unavailable', 503); }
        try {
            $record = Runevel_Client_Options::read_record($option, array());
            if (!is_array($record['value'])) { return self::error('unavailable', 503); }
            if ($option === self::PLANS) {
                $record['legacy_plan_ids'] = array();
                foreach ($record['value'] as $id => $row) {
                    if (self::valid_plan($row, $id)) { continue; }
                    if (!self::legacy_global_plan($row, $id)) { return self::error('unavailable', 503); }
                    $record['legacy_plan_ids'][$id] = true;
                }
            }
        } catch (Throwable $error) { return self::error('unavailable', 503); }
        $record['option'] = $option;
        return $record;
    }
    private static function save_store(array $record, array $rows): array|WP_Error
    {
        global $wpdb;
        if ($record['blog_id'] !== get_current_blog_id() || $record['table'] !== $wpdb->options) { return self::error('conflict', 409); }
        $raw = maybe_serialize($rows);
        // An absent option uses INSERT IGNORE, so a competing row is never replaced by an upsert.
        if ($record['raw'] === null) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The site-local credential/plan snapshot must be inserted only while absent; Core option upserts cannot enforce this CAS contract. */
            $changed = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')", $wpdb->options, $record['name'], $raw));
        } else {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Update only the exact physical bytes read under the existing site-local lane lock; cached option values cannot establish this CAS predicate. */
            $changed = $wpdb->query($wpdb->prepare("UPDATE %i SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s", $wpdb->options, $raw, $record['name'], $record['raw']));
        }
        $failed = $wpdb->last_error !== '';
        foreach (array($record['name'], 'alloptions', 'notoptions') as $cache) { wp_cache_delete($cache, 'options'); }
        if ($failed) { return self::error('unavailable', 503); }
        if ($changed !== 1) { return self::error('conflict', 409); }
        $actual = self::read_store($record['option']);
        if (is_wp_error($actual)) { return $actual; }
        return $actual['name'] === $record['name'] && $actual['raw'] === $raw && $actual['value'] === $rows
            ? $actual : self::error('conflict', 409);
    }
    public static function issue(string $name, string $secret, array $scopes)
    {
        $name = sanitize_text_field($name);
        if (!current_user_can('runevel_manage_settings') || strlen($name) < 1 || strlen($name) > 120
            || preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret) !== 1 || !self::valid_scopes($scopes)) { return self::error('forbidden'); }
        $caps = array('read' => 'runevel_read', 'preview' => 'runevel_plan', 'write' => 'runevel_apply');
        foreach ($scopes as $scope) { if (!is_string($scope) || !isset($caps[$scope]) || !current_user_can($caps[$scope])) { return self::error('forbidden'); } }
        return self::locked('tokens', static function () use ($name, $secret, $scopes) {
            $record = self::read_store(self::TOKENS); if (is_wp_error($record)) { return $record; }
            $rows = $record['value']; $digest = hash('sha256', $secret);
            $blog = get_current_blog_id();
            $site = home_url('/');
            $active = array_filter($rows, static fn($row) => self::valid_token_row($row) && !$row['revoked']
                && $row['blog_id'] === $blog && $row['site'] === $site);
            if (isset($rows[$digest]) || count($active) >= 100) { return self::error('conflict', 409); }
            $id = bin2hex(random_bytes(16)); $rows[$digest] = array('id' => $id, 'name' => $name, 'blog_id' => get_current_blog_id(),
                'site' => home_url('/'), 'actor_id' => get_current_user_id(), 'scopes' => $scopes, 'revoked' => false);
            $record = self::save_store($record, $rows); if (is_wp_error($record)) { return $record; }
            return array('id' => $id, 'state' => 'configured');
        });
    }
    public static function token_rows(): array|WP_Error
    {
        if (!current_user_can('runevel_manage_settings')) { return array(); }
        $record = self::read_store(self::TOKENS); if (is_wp_error($record)) { return $record; }
        $rows = $record['value'];
        $out = array(); foreach ($rows as $row) {
            if (self::valid_token_row($row) && ($row['blog_id'] ?? 0) === get_current_blog_id() && ($row['site'] ?? '') === home_url('/')) {
                $out[] = array_intersect_key($row, array_flip(array('id', 'name', 'site', 'scopes', 'revoked')));
            }
        } return $out;
    }
    public static function revoke(string $id)
    {
        if (!current_user_can('runevel_manage_settings') || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) { return self::error('forbidden'); }
        return self::locked('tokens', static function () use ($id) {
            $record = self::read_store(self::TOKENS); if (is_wp_error($record)) { return $record; }
            $rows = $record['value'];
            foreach ($rows as &$row) {
                if (self::valid_token_row($row) && $row['id'] === $id && ($row['blog_id'] ?? 0) === get_current_blog_id()) {
                    if ($row['revoked'] !== false) { return self::error('conflict', 409); }
                    $row['revoked'] = true; unset($row);
                    $record = self::save_store($record, $rows); if (is_wp_error($record)) { return $record; }
                    return array('state' => 'revoked');
                }
            } unset($row); return self::error('forbidden');
        });
    }
    public static function routes(): void
    {
        foreach (array('/entities' => 'entities', '/observations' => 'observations', '/export' => 'export') as $path => $method) {
            Runevel_Site::register_api_route($path, array('methods' => 'GET', 'permission_callback' => static fn($r) => self::authorize($r, $method === 'export' ? 'runevel_export' : 'runevel_read', 'read'),
                'callback' => static fn($r) => self::dispatch($r, $method === 'export' ? 'runevel_export' : 'runevel_read', 'read', static fn(int $actor) => self::{$method}($r, $actor))));
        }
        Runevel_Site::register_api_route('/plans/preview', array('methods' => 'POST', 'permission_callback' => static fn($r) => self::authorize($r, 'runevel_plan', 'preview'), 'callback' => static fn($r) => self::dispatch($r, 'runevel_plan', 'preview', static fn(int $actor) => self::preview($r, $actor))));
        foreach (array('approve', 'apply', 'rollback') as $operation) {
            Runevel_Site::register_api_route('/plans/(?P<id>[a-f0-9]{32})/' . $operation, array('methods' => 'POST',
                'permission_callback' => static fn($r) => self::authorize($r, 'runevel_apply', 'write', $operation === 'approve'),
                'callback' => static fn($r) => self::dispatch($r, 'runevel_apply', 'write', static fn(int $actor) => self::transition($r, $operation, $actor), $operation === 'approve')));
        }
        Runevel_Site::register_api_route('/public/seo', array('methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array(__CLASS__, 'public_seo')));
    }
    public static function entities(WP_REST_Request $request, ?int $actor = null)
    {
        global $wpdb;
        $p = self::parameters($request);
        if (array_diff(array_keys($p), array('blog_id', 'entity_type', 'entity_id', 'page', 'per_page'))) { return self::error('forbidden'); }
        $type = $p['entity_type'] ?? 'post';
        if (!is_string($type)) { return self::error('forbidden'); }
        $types = Runevel_Entity_Model::native_types();
        if ($type !== 'post' && !isset($types[$type])) { return self::error('forbidden'); }
        $page = self::bounded($p['page'] ?? 1, 1, 10000); $limit = self::bounded($p['per_page'] ?? 20, 1, 100);
        if ($page === null || $limit === null) { return self::error('forbidden'); }
        if (str_starts_with($type, 'term:')) { return self::terms($p, substr($type, 5), $page, $limit, $actor); }
        if ($type !== 'post' && !str_starts_with($type, 'post:')) { return self::error('forbidden'); }
        $post_types = $type === 'post' ? get_post_types(array('public' => true)) : array(substr($type, 5));
        $query = array('post_type' => get_post_types(array('public' => true)), 'post_status' => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => $limit, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids');
        $query['post_type'] = $post_types; $query['post_status'][] = 'inherit';
        if (isset($p['entity_id'])) { $id = self::bounded($p['entity_id'], 1, PHP_INT_MAX); if ($id === null) { return self::error('forbidden'); } $query['post__in'] = array($id); }
        $ids = get_posts($query); if ($wpdb->last_error !== '') { return self::error('unavailable', 503); }
        $rows = array(); foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post instanceof WP_Post || $post->post_password !== '' || (!($post->post_status === 'publish') && !user_can($actor ?? get_current_user_id(), 'edit_post', $id))) { continue; }
            $metadata = Runevel_SEO_Metadata::read('post', (string)$id, $actor); if (is_wp_error($metadata)) { return $metadata; }
            $rows[] = array('entity_type' => 'post:' . $post->post_type, 'entity_id' => (string)$id, 'post_type' => $post->post_type, 'status' => $post->post_status,
                'title' => $post->post_title, 'url' => Runevel_SEO_Metadata::permalink($post, $actor), 'version' => $metadata['version'], 'seo' => $metadata['payload']);
        }
        return new WP_REST_Response(array('blog_id' => get_current_blog_id(), 'page' => $page, 'entities' => $rows), 200, array('Cache-Control' => 'private, no-store'));
    }
    private static function terms(array $p, string $taxonomy, int $page, int $limit, ?int $actor = null)
    {
        global $wpdb;
        $query = array('taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => $limit, 'offset' => ($page - 1) * $limit, 'orderby' => 'term_id', 'order' => 'ASC');
        if (isset($p['entity_id'])) { $id = self::bounded($p['entity_id'], 1, PHP_INT_MAX); if ($id === null) { return self::error('forbidden'); } $query['include'] = array($id); }
        $terms = get_terms($query); if (is_wp_error($terms) || $wpdb->last_error !== '') { return self::error('unavailable', 503); }
        $rows = array(); foreach ($terms as $term) {
            $metadata = Runevel_SEO_Metadata::read('term', (string)$term->term_id, $actor); if (is_wp_error($metadata)) { return $metadata; }
            $url = get_term_link($term); if (is_wp_error($url)) { return self::error('unavailable', 503); }
            $rows[] = array('entity_type' => 'term:' . $taxonomy, 'entity_id' => (string)$term->term_id, 'taxonomy' => $taxonomy,
                'title' => $term->name, 'url' => $url, 'version' => $metadata['version'], 'seo' => $metadata['payload']);
        }
        return new WP_REST_Response(array('blog_id' => get_current_blog_id(), 'page' => $page, 'entities' => $rows), 200, array('Cache-Control' => 'private, no-store'));
    }
    private static function bounded($value, int $min, int $max): ?int
    {
        if (is_int($value)) { return $value >= $min && $value <= $max ? $value : null; }
        if (!is_string($value) || strlen($value) > strlen((string) PHP_INT_MAX)
            || preg_match('/^[0-9]+$/D', $value) !== 1) { return null; }
        $canonical = ltrim($value, '0');
        $n = (int) $value;
        if ($canonical !== '' && (string) $n !== $canonical) { return null; }
        return $n >= $min && $n <= $max ? $n : null;
    }
    public static function observations(WP_REST_Request $request, ?int $actor = null)
    {
        global $wpdb; $p = self::parameters($request);
        if (array_diff(array_keys($p), array('blog_id'))) { return self::error('forbidden'); }
        $table = Runevel_Storage::table_names()['index_observations'];
        // No provider payload, headers, credentials, private drafts or model response is exported.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Site-local observations and actor/blog-bound immutable-preview receipts must be reconciled with current owned backend state; cached status could misrepresent apply or rollback. */ $rows = $wpdb->get_results($wpdb->prepare("SELECT id,observed_at,provider,kind,status FROM %i WHERE kind NOT IN ('ai_draft_request','ai_request') ORDER BY id DESC LIMIT 100", $table), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') { return self::error('unavailable', 503); }
        return new WP_REST_Response(array('blog_id' => get_current_blog_id(), 'observations' => $rows), 200, array('Cache-Control' => 'private, no-store'));
    }
    public static function export(WP_REST_Request $request, ?int $actor = null)
    {
        $entities = self::entities($request, $actor); $observations_request = new WP_REST_Request('GET'); $observations_request->set_query_params(array('blog_id' => get_current_blog_id()));
        $observations = self::observations($observations_request, $actor);
        if (is_wp_error($entities)) { return $entities; }
        if (is_wp_error($observations)) { return $observations; }
        return new WP_REST_Response(array('blog_id' => get_current_blog_id(), 'entities' => $entities->get_data()['entities'],
            'observations' => $observations->get_data()['observations']), 200, array('Cache-Control' => 'private, no-store'));
    }
    private static function projected_plan(array $row): array
    {
        return array('id' => $row['id'], 'blog_id' => $row['blog_id'], 'revision' => $row['revision'], 'state' => $row['state'],
            'changes' => $row['preview']['changes'], 'impact' => $row['preview']['impact'] ?? null);
    }
    public static function preview(WP_REST_Request $request, ?int $actor = null)
    {
        $p = self::parameters($request);
        if (array_diff(array_keys($p), array('blog_id', 'changes')) || !is_array($p['changes'] ?? null)) { return self::error('forbidden'); }
        return self::locked('plans', static function () use ($p, $actor) {
            $record = self::read_store(self::PLANS); if (is_wp_error($record)) { return $record; }
            if (self::pending_plan_count($record) >= 100) { return self::error('conflict', 409); }
            $preview = Runevel_SEO_Metadata::preview_batch($p['changes'], $actor);
            if (is_wp_error($preview)) { return $preview; }
            $rows = $record['value'];
            $id = bin2hex(random_bytes(16)); $rows[$id] = array('id' => $id, 'blog_id' => get_current_blog_id(), 'site' => home_url('/'),
                'actor_id' => $actor ?? get_current_user_id(), 'state' => 'preview', 'revision' => 1, 'preview' => $preview);
            $record = self::save_store($record, $rows); if (is_wp_error($record)) { return $record; }
            return new WP_REST_Response(self::projected_plan($rows[$id]), 200, array('Cache-Control' => 'private, no-store'));
        });
    }
    public static function plan_rows(): array|WP_Error
    {
        if (!current_user_can('runevel_apply')) { return array(); }
        $record = self::read_store(self::PLANS); if (is_wp_error($record)) { return $record; }
        return array_values(array_filter($record['value'], static fn($row, $id) => !isset($record['legacy_plan_ids'][$id])
            && $row['blog_id'] === get_current_blog_id() && $row['site'] === home_url('/'), ARRAY_FILTER_USE_BOTH));
    }
    private static function reconcile(array $row): array|WP_Error
    {
        global $wpdb;
        $table = Runevel_SEO_Metadata::tables()['batches'];
        if ($row['state'] === 'approved') {
            $preview = $row['preview']; unset($preview['token']);
            $encoded = wp_json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Site-local observations and actor/blog-bound immutable-preview receipts must be reconciled with current owned backend state; cached status could misrepresent apply or rollback. */ $batch = $wpdb->get_row($wpdb->prepare('SELECT batch_id,state FROM %i WHERE blog_id=%d AND actor_id=%d AND payload=%s ORDER BY created_at DESC LIMIT 1',
                $table, get_current_blog_id(), $row['approved_actor'], $encoded), ARRAY_A);
            if ($wpdb->last_error !== '') { return self::error('unavailable', 503); }
            if (is_array($batch) && in_array($batch['state'], array('applied', 'rolled_back'), true)) {
                $row['batch_id'] = $batch['batch_id']; $row['state'] = $batch['state']; $row['revision']++;
            }
        } elseif ($row['state'] === 'applied') {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Site-local observations and actor/blog-bound immutable-preview receipts must be reconciled with current owned backend state; cached status could misrepresent apply or rollback. */ $state = $wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE blog_id=%d AND batch_id=%s', $table, get_current_blog_id(), $row['batch_id']));
            if ($wpdb->last_error !== '') { return self::error('unavailable', 503); }
            if ($state === 'rolled_back') { $row['state'] = $state; $row['revision']++; }
        }
        return $row;
    }
    public static function transition(WP_REST_Request $request, string $operation, ?int $actor = null)
    {
        $actor_id = $actor ?? get_current_user_id();
        $id = (string)$request['id']; $p = self::parameters($request);
        if (array_diff(array_keys($p), array('blog_id', 'revision', 'reviewed')) || !is_int($p['revision'] ?? null)
            || ($operation === 'approve' && ($p['reviewed'] ?? false) !== true)) { return self::error('forbidden'); }
        return self::locked('plans', static function () use ($id, $p, $operation, $actor, $actor_id) {
            $record = self::read_store(self::PLANS); if (is_wp_error($record)) { return $record; }
            $rows = $record['value']; $row = $rows[$id] ?? null;
            if (!is_array($row) || $row['blog_id'] !== get_current_blog_id() || $row['site'] !== home_url('/')) { return self::error('forbidden'); }
            if (isset($record['legacy_plan_ids'][$id]) || $row['revision'] === PHP_INT_MAX) { return self::error('conflict', 409); }
            $reconciled = self::reconcile($row);
            if (is_wp_error($reconciled)) { return $reconciled; }
            if ($reconciled !== $row) {
                $rows[$id] = $reconciled;
                $record = self::save_store($record, $rows); if (is_wp_error($record)) { return $record; }
                $row = $reconciled;
            }
            if ($row['revision'] !== $p['revision']) { return self::error('conflict', 409); }
            $expected = array('approve' => 'preview', 'apply' => 'approved', 'rollback' => 'applied');
            if ($row['state'] !== $expected[$operation]) { return self::error('conflict', 409); }
            if ($operation === 'approve') {
                if (!self::plan_window_open($row) && self::pending_plan_count($record) >= 100) { return self::error('conflict', 409); }
                $impact_ready = Runevel_Impact::validate_metadata($row['preview'], false, $actor);
                if (is_wp_error($impact_ready)) { return $impact_ready; }
                $changes = array(); foreach ($row['preview']['changes'] as $change) {
                    $changes[] = array('kind' => $change['kind'], 'id' => $change['id'], 'expected_version' => $change['expected_version'], 'fields' => $change['after']);
                }
                $fresh = Runevel_SEO_Metadata::preview_batch($changes, $actor);
                if (is_wp_error($fresh)) { return $fresh; }
                if ($fresh['owner_map_version'] !== $row['preview']['owner_map_version'] || $fresh['changes'] !== $row['preview']['changes']
                    || is_wp_error(Runevel_Impact::compare($row['preview']['impact'], $fresh['impact']))) {
                    Runevel_Client_Options::delete_transient('navira_seo_metadata_' . $fresh['token']); return self::error('conflict', 409);
                }
                Runevel_Client_Options::delete_transient('navira_seo_metadata_' . $row['preview']['token']);
                $row['preview'] = $fresh; $row['approved_actor'] = $actor_id; $row['state'] = 'approved';
            } else {
                if (($row['approved_actor'] ?? 0) !== $actor_id) { return self::error('forbidden'); }
                $actual = $operation === 'apply' ? Runevel_SEO_Metadata::confirm_batch($row['preview']['token'], $actor) : Runevel_SEO_Metadata::rollback_batch($row['batch_id'], $actor);
                if (is_wp_error($actual)) { return $actual; }
                $row['batch_id'] = $actual['batch_id']; $row['state'] = $actual['state'];
            }
            $row['revision']++; $rows[$id] = $row;
            $record = self::save_store($record, $rows); if (is_wp_error($record)) { return $record; }
            return new WP_REST_Response(self::projected_plan($row), 200, array('Cache-Control' => 'private, no-store'));
        });
    }
    public static function public_seo(WP_REST_Request $request)
    {
        global $wpdb;
        $p = self::parameters($request);
        if (array_diff(array_keys($p), array('blog_id', 'page', 'per_page')) || (isset($p['blog_id']) && self::bounded($p['blog_id'], 1, PHP_INT_MAX) !== get_current_blog_id())) { return self::error('forbidden'); }
        $page = self::bounded($p['page'] ?? 1, 1, 10000); $limit = self::bounded($p['per_page'] ?? 20, 1, 100);
        if ($page === null || $limit === null) { return self::error('forbidden'); }
        $owner = Runevel_SEO_Owner::view(); if (is_wp_error($owner)) { return self::error('conflict', 409); }
        $fields = array('title' => array('title'), 'description' => array('description'), 'canonical' => array('canonical'),
            'social' => array('social_title', 'social_description', 'social_image_url', 'social_image_alt'));
        // Public output must retain the site's visibility filters and current query state.
        try {
            $ids = get_posts(array('post_type' => get_post_types(array('public' => true)), 'post_status' => 'publish',
                'posts_per_page' => $limit, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids',
                'suppress_filters' => false, 'cache_results' => false));
        } catch (Throwable $error) { return self::error('unavailable', 503); }
        if (!is_array($ids) || $wpdb->last_error !== '') { return self::error('unavailable', 503); }
        $rows = array(); foreach ($ids as $id) {
            $post = get_post($id); if (!$post instanceof WP_Post || $post->post_status !== 'publish'
                || $post->post_password !== '' || !is_post_type_viewable($post->post_type)) { continue; }
            $resolved = Runevel_SEO_Metadata::resolve('post', (string) $id, include_preview: false, public_request: true);
            if (is_wp_error($resolved)) { return $resolved; }
            $seo = array(); foreach ($fields as $group => $names) { if (($owner['groups'][$group]['mode'] ?? '') === 'active') {
                foreach ($names as $name) { $seo[$name] = $resolved[$name]; }
            } }
            if (($owner['groups']['robots']['mode'] ?? '') === 'active') { $seo['indexing'] = Runevel_SEO_Indexing::policy_for('post', (string)$id); }
            if ($seo) { $rows[] = array('url' => get_permalink($id), 'seo' => $seo); }
        }
        return new WP_REST_Response(array('blog_id' => get_current_blog_id(), 'page' => $page, 'entities' => $rows), 200, array('Cache-Control' => 'no-store'));
    }
}
