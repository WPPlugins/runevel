<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Software dependencies of an existing writer, never a ranking forecast or a second writer. */
final class Runevel_Impact
{
    public const SCHEMA = 'navira.seo-impact.v1';

    private static function add_sitemap_dependency(array &$dependencies, string $reason, string $effect): void
    {
        $sitemaps = wp_sitemaps_get_server();
        if (!$sitemaps || !$sitemaps->sitemaps_enabled()) {
            return;
        }

        $url = get_sitemap_url('index');
        if (!$url) {
            return;
        }

        $id = 'sitemap:blog:' . get_current_blog_id();
        $dependencies[$id] = array('id' => $id, 'url' => $url, 'reason' => $reason, 'effect' => $effect);
    }

    public static function view_key(): string { return 'navira_impact_view_' . get_current_blog_id(); }
    public static function remember(array $impact, array $backend, ?int $actor = null)
    {
        if (($impact['schema'] ?? '') !== self::SCHEMA || ($impact['blog_id'] ?? null) !== get_current_blog_id()) { return self::error('missing_dependency'); }
        // The frozen preview already contains this graph. Persist it once;
        // duplicate serialization makes the SQL write proportional to two graphs.
        if (is_array($backend['preview'] ?? null) && array_key_exists('impact', $backend['preview'])) {
            if ($backend['preview']['impact'] !== $impact) { return self::error('stale'); }
            unset($backend['preview']['impact']);
            $backend['preview_impact_ref'] = self::SCHEMA;
        }
        $row = array('schema' => 'navira.impact-view.v1', 'blog_id' => get_current_blog_id(),
            'actor_id' => $actor ?? get_current_user_id(), 'impact' => $impact, 'backend' => $backend,
            'state' => 'preview', 'receipt' => null);
        return self::store_view($row);
    }

    /** Replace our disposable view without loading/comparing its previous large graph. */
    private static function store_view(array $row)
    {
        $key = self::view_key();
        $expiration = 10 * MINUTE_IN_SECONDS;
        if (wp_using_ext_object_cache()) {
            return Runevel_Client_Options::set_transient($key, $row, $expiration) ? true : self::error('read');
        }
        global $wpdb;
        $key = Runevel_Client_Options::transient_name($key);
        $value_key = '_transient_' . $key;
        $timeout_key = '_transient_timeout_' . $key;
        $serialized = maybe_serialize($row);
        // update_option reads and serializes the old value too. This view is
        // last-writer-wins; the native writer's frozen approval/CAS is separate.
        $wpdb->flush();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This bounded expiring approval view uses a last-writer-wins upsert without reading and serializing the old value; affected option caches are invalidated below. */ $written = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'off'),(%s,%s,'off') "
            . "ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'",
            $value_key, $serialized, $timeout_key, (string) (time() + $expiration)
        ));
        if ($written === false) { return self::error('read'); }
        foreach (array($value_key, $timeout_key) as $option) { wp_cache_delete($option, 'options'); }
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions)) {
            unset($notoptions[$value_key], $notoptions[$timeout_key]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
        $wpdb->flush();
        return true;
    }


    private static function outcome_key(string $operation, string $token, int $actor, string $state): string
    {
        return 'runevel_impact_outcome_' . hash('sha256',(string)wp_json_encode(array(get_current_blog_id(),$operation,$token,$actor,$state)));
    }

    /** Link an actual committed apply to its native frozen preview; never alter the writer result. */
    public static function record_applied(string $operation, string $token, array $impact, array $receipt): void
    {
        global $wpdb;$saved_error=$wpdb->last_error;
        try {
            $actor=get_current_user_id();
            if($actor<1 || !in_array($operation,array('schema','robots','owner','languages','organization'),true)
                || preg_match('/^[a-f0-9]{48}$/D',$token)!==1 || ($impact['schema']??'')!==self::SCHEMA
                || ($impact['blog_id']??null)!==get_current_blog_id() || ($impact['operation']??null)!==$operation){return;}
            $value=array('schema'=>'runevel.impact-applied.v1','blog_id'=>get_current_blog_id(),'actor_id'=>$actor,
                'operation'=>$operation,'token_sha256'=>hash('sha256',$token),
                'graph_sha256'=>hash('sha256',Runevel_Data_Contract::canonical_json($impact)),
                'receipt'=>array_intersect_key($receipt,array_flip(array('version','batch_id','post_id'))));
            Runevel_Client_Options::set_transient(self::outcome_key($operation,$token,$actor,'applied'),$value,10*MINUTE_IN_SECONDS);
        }catch(Throwable $error){
            // Missing presentation metadata is reported by the reader; committed native data stays authoritative.
        }finally{$wpdb->last_error=$saved_error;}
    }

    /** This is an apply identity, not the current persistent batch state. */
    public static function applied_state(array $row)
    {
        try{
            $op=$row['backend']['operation']??null;$token=$row['backend']['token']??null;$actor=$row['actor_id']??null;
            if(($row['blog_id']??null)!==get_current_blog_id() || !in_array($op,array('schema','robots','owner','languages','organization'),true)
                || !is_string($token) || preg_match('/^[a-f0-9]{48}$/D',$token)!==1 || !is_int($actor) || $actor<1 || !is_array($row['impact']??null)){return self::error('read');}
            $v=Runevel_Client_Options::get_transient(self::outcome_key($op,$token,$actor,'applied'));if($v===false){return null;}
            if(!is_array($v) || ($v['schema']??'')!=='runevel.impact-applied.v1' || ($v['blog_id']??null)!==get_current_blog_id()
                || ($v['actor_id']??null)!==$actor || ($v['operation']??null)!==$op || ($v['token_sha256']??null)!==hash('sha256',$token)
                || ($v['graph_sha256']??null)!==hash('sha256',Runevel_Data_Contract::canonical_json($row['impact']))
                || !is_array($v['receipt']??null) || array_diff(array_keys($v['receipt']),array('version','batch_id','post_id'))){return self::error('read');}
            $r=$v['receipt'];
            if(!is_int($r['version']??null) || $r['version']<1
                || (in_array($op,array('schema','languages','organization'),true) && (!is_string($r['batch_id']??null) || preg_match('/^[a-f0-9]{48}$/D',$r['batch_id'])!==1))
                || ($op==='schema' && (!is_int($r['post_id']??null) || $r['post_id']<1))){return self::error('read');}
            return array('state'=>'applied','receipt'=>$r);
        }catch(Throwable $error){return self::error('read');}
    }

    public static function error(string $reason): WP_Error
    {
        $key = $reason === 'missing_dependency' ? 'seo.impact.missing_dependency' : 'seo.impact.stale';
        return new WP_Error('navira_impact_' . $reason, Runevel_Copy::text($key),
            array('status' => 409, 'message_key' => $key));
    }

    public static function digest($value): string
    {
        return hash('sha256', (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function post_members(string $type, bool $lock)
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish' AND post_password='' ORDER BY ID"
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            . ($lock ? ' FOR UPDATE' : ''), $type));
        if ($wpdb->last_error !== '' || !is_array($rows)) { return self::error('read'); }
        $ids = array();
        foreach ($rows as $row) {
            $id = (string) $row;
            clean_post_cache((int) $id);
            $ids['post:' . $id] = array('post', $id);
        }
        return $ids;
    }

    private static function release_post(string $kind, string $id): void
    {
        if ($kind === 'post') { wp_cache_delete((int) $id, 'posts'); }
    }

    private static function members(string $kind, string $id, bool $lock)
    {
        if ($kind === 'post_type') {
            $members = self::post_members($id, $lock);
            if (is_wp_error($members)) { return $members; }
            $type = get_post_type_object($id);
            if ($type && $type->public && $type->has_archive) { $members['post_type:' . $id] = array('post_type', $id); }
            return $members;
        }
        if ($kind === 'taxonomy') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $terms = $wpdb->get_col($wpdb->prepare("SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE tt.taxonomy=%s ORDER BY t.term_id" . ($lock ? ' FOR UPDATE' : ''), $id));
            if ($wpdb->last_error !== '' || !is_array($terms)) { return self::error('read'); }
            clean_term_cache(array_map('intval', $terms), $id);
            $result = array();
            foreach ($terms as $term) { $result['term:' . $term] = array('term', (string) $term); }
            return $result;
        }
        if ($kind === 'site') {
            $result = array('site:0' => array('site', '0'));
            foreach (get_post_types(array('public' => true), 'names') as $type) {
                if ($type === 'attachment') { continue; }
                $posts = self::members('post_type', $type, $lock);
                if (is_wp_error($posts)) { return $posts; }
                $result += $posts;
            }
            foreach (get_taxonomies(array('public' => true), 'names') as $taxonomy) {
                $terms = self::members('taxonomy', $taxonomy, $lock);
                if (is_wp_error($terms)) { return $terms; }
                $result += $terms;
            }
            foreach (array('home', 'author', 'date') as $archive) { $result['archive:' . $archive] = array('archive', $archive); }
            return $result;
        }
        if ($kind === 'post') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d" . ($lock ? ' FOR UPDATE' : ''), (int) $id), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($row)) { return self::error('read'); }
            clean_post_cache((int) $id);
            wp_cache_set((int) $id, new WP_Post((object) $row), 'posts');
        }
        if ($kind === 'term') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $row = $wpdb->get_row($wpdb->prepare("SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE t.term_id=%d" . ($lock ? ' FOR UPDATE' : ''), (int) $id), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($row)) { return self::error('read'); }
            clean_term_cache((int) $id);
        }
        return array($kind . ':' . $id => array($kind, $id));
    }

    private static function configuration(bool $lock)
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $rows = $wpdb->get_results("SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN ('home','siteurl','permalink_structure','blog_public','blogname','show_on_front','page_on_front','page_for_posts') ORDER BY option_name" . ($lock ? ' FOR UPDATE' : ''), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { return self::error('read'); }
        $values = array();
        wp_cache_delete('alloptions', 'options');
        foreach ($rows as $row) { $values[$row['option_name']] = $row['option_value']; wp_cache_delete($row['option_name'], 'options'); }
        return $values;
    }

    private static function scope_url(string $kind, string $id, string $url): string
    {
        if ($kind !== 'archive' || !in_array($id, array('author','date'), true)) { return $url; }
        global $wp_rewrite;
        $structure = $id === 'author' ? $wp_rewrite->get_author_permastruct() : $wp_rewrite->get_date_permastruct();
        return is_string($structure) && $structure !== '' ? home_url('/' . ltrim($structure,'/'))
            : home_url($id === 'author' ? '/?author={author_id}' : '/?year={year}&monthnum={month}&day={day}');
    }

    private static function versions(string $kind, string $id, array $context, bool $lock, ?int $actor = null)
    {
        global $wpdb;
        $keys = array(array($kind, $id));
        if (is_array($context['fallback'])) { $keys[] = $context['fallback']; }
        if ($kind !== 'site') { $keys[] = array('site', '0'); }
        $records = array();
        $table = Runevel_SEO_Metadata::tables()['records'];
        foreach ($keys as [$k, $i]) {
            if ($lock) {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Version/lock snapshots bind impact to the current owned metadata rows on this transaction connection; cached versions cannot establish that invariant. */ $wpdb->get_row($wpdb->prepare(
                    'SELECT version,payload FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',
                    $table, get_current_blog_id(), $k, $i), ARRAY_A);
                if ($wpdb->last_error !== '') { return self::error('read'); }
            }
            $record = Runevel_SEO_Metadata::read($k, $i, $actor);
            if (is_wp_error($record) || $wpdb->last_error !== '') { return self::error('read'); }
            $records[$k . ':' . $i] = array('version' => $record['version'], 'payload_sha256' => self::digest($record['payload']));
        }
        $source = $kind === 'post' ? get_post((int) $id) : ($kind === 'term' ? get_term((int) $id) : null);
        return array('source_revision' => $context['source_revision'], 'source_row_sha256' => self::digest($source), 'url' => self::scope_url($kind,$id,$context['url']), 'records' => $records);
    }

    /** Entire graph membership is rebuilt from indexed native scope predicates, not the submitted selection. */
    public static function metadata(array $changes, bool $lock = false, ?int $actor = null)
    {
        global $wpdb;
        $configuration = self::configuration($lock);
        if (is_wp_error($configuration)) { return $configuration; }
        if ($lock) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if ($wpdb->last_error !== '') { return self::error('read'); }
        }
        $members = $edges = $overrides = $rollback = array();
        foreach ($changes as $change) {
            $key = $change['kind'] . ':' . $change['id'];
            $overrides[$key] = $change['after'];
            $rollback[] = $key;
            $ids = self::members($change['kind'], $change['id'], $lock);
            if (is_wp_error($ids)) { return $ids; }
            foreach ($ids as $typed => $value) {
                $members[$typed] = $value;
                $edges[$key . '->' . $typed] = array('from' => $key, 'to' => $typed);
            }
        }
        ksort($members, SORT_STRING); ksort($edges, SORT_STRING); ksort($overrides, SORT_STRING); sort($rollback, SORT_STRING);
        $owner = Runevel_SEO_Owner::read();
        if (is_wp_error($owner)) { return $owner; }
        $versions = $affected = $excluded = array();
        foreach ($members as $typed => [$kind, $id]) {
            $context = Runevel_SEO_Metadata::context($kind, $id, $actor);
            if (is_wp_error($context)) { return $context; }
            $guard = self::versions($kind, $id, $context, $lock, $actor);
            if (is_wp_error($guard)) { return $guard; }
            $versions[$typed] = $guard;
            $before = Runevel_SEO_Metadata::resolve($kind, $id, null, array(), $actor);
            $after = Runevel_SEO_Metadata::resolve($kind, $id, null, $overrides, $actor);
            if (is_wp_error($before) || is_wp_error($after)) { return is_wp_error($before) ? $before : $after; }
            $before = Runevel_SEO_Metadata::output_values($before);
            $after = Runevel_SEO_Metadata::output_values($after);
            $before['indexing'] = Runevel_SEO_Indexing::policy_for($kind, $id, array(), $actor);
            $after['indexing'] = Runevel_SEO_Indexing::policy_for($kind, $id, $overrides, $actor);
            self::release_post($kind, $id);
            $diff = array();
            foreach ($after as $field => $value) {
                if ($value !== ($before[$field] ?? null)) { $diff[$field] = array('before' => $before[$field] ?? null, 'after' => $value); }
            }
            // These stored fields are consumed by native indexing/schema writers rather than resolve().
            if (isset($overrides[$typed])) {
                $old = Runevel_SEO_Metadata::read($kind, $id, $actor);
                if (is_wp_error($old)) { return $old; }
                foreach ($overrides[$typed] as $field => $value) {
                    if ($value !== ($old['payload'][$field] ?? null) && !isset($diff[$field])) {
                        $diff[$field] = array('before' => $old['payload'][$field] ?? null, 'after' => $value);
                    }
                }
            }
            if (!$diff) { $excluded[] = array('id' => $typed, 'url' => $context['url'], 'reason' => 'unchanged'); continue; }
            $affected[] = array('id' => $typed, 'url' => self::scope_url($kind,$id,$context['url']), 'reason' => 'metadata_precedence', 'before' => $before, 'after' => $after, 'diff' => $diff,
                'url_pattern' => $kind === 'archive' && in_array($id, array('author', 'date'), true));
        }
        $dependencies = array();
        foreach ($affected as $row) {
            foreach (array('head', 'schema', 'links', 'publication', 'measurement') as $output) {
                $key = $output . ':' . $row['id'];
                $dependencies[$key] = array('id' => $key, 'url' => $row['url'], 'reason' => 'metadata_changed',
                    'effect' => in_array($output, array('head', 'schema'), true) ? 'recalculate' : 'recheck');
            }
        }
        if ($affected) { self::add_sitemap_dependency($dependencies, 'metadata_changed', 'refresh_affected_entries'); }
        ksort($dependencies, SORT_STRING);
        return array('schema' => self::SCHEMA, 'blog_id' => get_current_blog_id(), 'operation' => 'metadata',
            'membership' => array_keys($members), 'edges' => array_values($edges), 'affected' => $affected,
            'dependencies' => array_values($dependencies), 'versions' => $versions,
            'configuration_version' => self::digest($configuration),
            'owner_map_version' => self::digest($owner['_raw'] ?? ''), 'rollback_scope' => $rollback,
            'excluded' => $excluded, 'ranking_forecast' => null);
    }

    public static function compare($expected, $fresh)
    {
        if (is_wp_error($fresh)) { return $fresh; }
        if (!is_array($expected) || ($expected['schema'] ?? '') !== self::SCHEMA
            || ($expected['blog_id'] ?? null) !== get_current_blog_id()) { return self::error('missing_dependency'); }
        foreach (array('membership', 'edges', 'affected', 'dependencies', 'rollback_scope') as $key) {
            if (!isset($expected[$key]) || !is_array($expected[$key])) { return self::error('missing_dependency'); }
        }
        if ($expected['membership'] !== $fresh['membership'] || $expected['edges'] !== $fresh['edges']
            || array_column($expected['affected'], 'id') !== array_column($fresh['affected'], 'id')
            || array_column($expected['dependencies'], 'id') !== array_column($fresh['dependencies'], 'id')) {
            return self::error('missing_dependency');
        }
        // SQL payloads sort object keys; compare values without depending on insertion order.
        // Release each canonical string before building the other one.
        $expected_digest = hash('sha256', Runevel_Data_Contract::canonical_json($expected));
        $fresh_digest = hash('sha256', Runevel_Data_Contract::canonical_json($fresh));
        return hash_equals($expected_digest, $fresh_digest) ? true : self::error('stale');
    }

    public static function validate_metadata(array $preview, bool $lock = false, ?int $actor = null)
    {
        return self::compare($preview['impact'] ?? null, self::metadata($preview['changes'], $lock, $actor));
    }

    /** Read unchanged dependencies without applying a canonical publication gate. */
    private static function unchanged_metadata(array $targets, bool $lock)
    {
        $base = self::metadata(array(), $lock);
        if (is_wp_error($base)) { return $base; }
        $members = array();
        foreach ($targets as [$kind, $id]) {
            $ids = self::members($kind, $id, $lock);
            if (is_wp_error($ids)) { return $ids; }
            $members += $ids;
        }
        ksort($members, SORT_STRING);
        foreach ($members as $typed => [$kind, $id]) {
            $context = Runevel_SEO_Metadata::context($kind, $id);
            if (is_wp_error($context)) { return $context; }
            $guard = self::versions($kind, $id, $context, $lock);
            if (is_wp_error($guard)) { return $guard; }
            $base['versions'][$typed] = $guard;
            self::release_post($kind, $id);
        }
        $base['membership'] = array_keys($members);
        return $base;
    }

    /** Project an existing writer's native candidate, retaining that writer's own CAS and approval. */
    public static function existing(string $operation, array $preview, bool $lock = false)
    {
        $rows = $targets = array(); $writer_versions = array();
        $add = static function (string $kind, string $id, $before, $after, ?string $url = null) use (&$rows, &$targets): void {
            $typed = $kind . ':' . $id;
            $rows[$typed] = array('id' => $typed, 'url' => $url, 'before' => $before, 'after' => $after);
            if (in_array($kind, array('post','term','site','post_type','taxonomy','archive'), true)) { $targets[$typed] = array($kind, $id); }
        };
        if ($operation === 'schema') {
            $add('post', (string) $preview['post_id'], array('graph' => $preview['before_graph'], 'editor_fields' => $preview['before_editor_fields'], 'editor_labels' => $preview['before_editor_labels']),
                array('graph' => $preview['after_graph'], 'editor_fields' => $preview['after_editor_fields'], 'editor_labels' => $preview['after_editor_labels']));
            $writer_versions['schema'] = $preview['expected_version'];
        } elseif ($operation === 'robots') {
            $before_policy=$preview['before'];$after_policy=$preview['after'];unset($before_policy['version'],$after_policy['version']);
            $add('robots', 'blog:' . get_current_blog_id(), array('policy'=>$before_policy,'output'=>$preview['rendered_before']), array('policy'=>$after_policy,'output'=>$preview['rendered_after']), home_url('/robots.txt'));
            $targets['site:0'] = array('site', '0'); $writer_versions['robots'] = $preview['before']['version'];
        } elseif ($operation === 'owner') {
            $add('owner', $preview['group'], $preview['diff']['before'], $preview['diff']['after'], home_url('/'));
            $targets['site:0'] = array('site', '0'); $writer_versions['owner'] = $preview['map_version'];
        } elseif ($operation === 'media') {
            foreach ($preview['requests'] as $request) {
                $id = (string) $request['attachment_id']; $before = array();
                foreach ($request['fields'] as $field => $value) { $before[$field] = $preview['candidate']['images'][(int) $id][$field]; }
                $add('post', $id, $before, $request['fields'], (string) get_attachment_link((int) $id));
                $usages = Runevel_Media_Model::usages((int) $id, $lock);
                if (is_wp_error($usages)) { return $usages; }
                foreach ($usages as $usage) {
                    $post = get_post($usage['post_id']); $type = $post instanceof WP_Post ? get_post_type_object($post->post_type) : null;
                    if (!$post instanceof WP_Post || !$type || !$type->public || $post->post_status !== 'publish' || $post->post_password !== '') { continue; }
                    $pid = (string) $post->ID; $typed = 'post:' . $pid;
                    if (!isset($rows[$typed])) {
                        $add('post', $pid, array('image_references'=>array()), array('image_references'=>array()), (string) get_permalink($post));
                        $rows[$typed]['rollback_owned'] = false;
                    }
                    $reference = array('attachment_id'=>(int) $id, 'kind'=>$usage['kind'] ?? 'inline');
                    $rows[$typed]['before']['image_references'][$id . ':' . $reference['kind']] = $reference + array('fields'=>$before);
                    $rows[$typed]['after']['image_references'][$id . ':' . $reference['kind']] = $reference + array('fields'=>$request['fields']);
                }
            }
            foreach ($preview['candidate']['posts'] as $id => $post) {
                $add('post', (string) $id, array('post_content' => $post['post_content']), array('post_content' => $preview['candidate']['after_posts'][$id]['post_content']));
            }
            $writer_versions['media'] = $preview['expected_version'];
        } elseif ($operation === 'navigation') {
            foreach ($preview['dependencies']['typed_ids'] as $resource) {
                if (!is_array($resource) || !in_array($resource['kind'] ?? null, array('post','term'), true)
                    || !is_int($resource['id'] ?? null) || $resource['id'] < 1
                    || !is_string($resource['taxonomy'] ?? null)
                    || ($resource['kind'] === 'post' && $resource['taxonomy'] !== '')
                    || ($resource['kind'] === 'term' && preg_match('/^[a-z0-9_-]{1,32}$/D', $resource['taxonomy']) !== 1)) {
                    return self::error('missing_dependency');
                }
                $kind = $resource['kind']; $id = (string) $resource['id'];
                $targets[$kind . ':' . $id] = array($kind, $id);
            }
            foreach ($preview['actual']['requests'] ?? array() as $index => $pair) {
                $before_response = $pair['before']; $after_response = $pair['after'];
                // A signed QA projection identifies the candidate, not a change in public SEO output.
                unset($before_response['projection_sha256'], $after_response['projection_sha256']);
                $add('navigation', (string) $index, $before_response, $after_response, $pair['url']);
                $rows['navigation:' . $index]['rollback_owned'] = false;
            }
            $scope_url = home_url('/');
            if ($preview['scope'] === 'breadcrumb') {
                $scope_url = (string) get_permalink($preview['input']['post_id']);
                $components = $preview['actual']['components'];
                $add('post', (string) $preview['input']['post_id'], $components['before'], $components['after'], $scope_url);
                $rows['post:' . $preview['input']['post_id']]['rollback_owned'] = false;
            } elseif ($preview['scope'] === 'attachment') {
                $scope_url = (string) get_attachment_link($preview['input']['attachment_id']);
            }
            $add('navigation', $preview['scope'], $preview['before_config'], $preview['after_config'], $scope_url);
            // Global feed policies cover a route predicate; its native observation is not a sample-page universe.
            if (in_array($preview['scope'], array('feed_before','feed_after','head_cleanup'), true)) { $targets['site:0'] = array('site', '0'); }
            $writer_versions['navigation'] = $preview['expected_version'];
        } elseif ($operation === 'languages') {
            $before = Runevel_Languages_Store::read();
            if (is_wp_error($before)) { return $before; }
            if ($before['_raw'] !== ($preview['before_raw'] ?? null) || $before['version'] !== ($preview['before_version'] ?? null)
                || !Runevel_Languages_Store::valid_groups($preview['after_groups'] ?? null)) { return self::error('stale'); }
            $old = $before['groups'];
            $after = $preview['after_groups'];
            $group_ids = array_unique(array_merge(array_keys($old), array_keys($after)));
            foreach ($group_ids as $group_id) {
                $old_group = $old[$group_id] ?? null; $new_group = $after[$group_id] ?? null;
                if ($old_group === $new_group) { continue; }
                foreach (array_merge($old_group['rows'] ?? array(), $new_group['rows'] ?? array()) as $row) {
                    $blog = (int) ($row['blog_id'] ?? get_current_blog_id());
                    $add('language', $blog . ':' . $row['kind'] . ':' . $row['id'], $old_group, $new_group, $row['url']);
                    if ($blog === get_current_blog_id()) { $targets[$row['kind'] . ':' . $row['id']] = array($row['kind'], (string) $row['id']); }
                }
            }
            $writer_versions['languages'] = $preview['before_version'];
        } elseif ($operation === 'organization') {
            $before = Runevel_Organization_Store::read();
            if (is_wp_error($before)) { return $before; }
            if ($before['_raw'] !== ($preview['before_raw'] ?? null) || $before['version'] !== ($preview['before_version'] ?? null)
                || !Runevel_Organization_Store::valid_entities($preview['after_entities'] ?? null)) { return self::error('stale'); }
            $old = $before['entities'];
            $add('organization', 'blog:' . get_current_blog_id(), $old, $preview['after_entities'], home_url('/'));
            global $wpdb;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The approval view requires current dependency membership and source/owner bytes, optionally locked; caches are explicitly invalidated for these observations. */ $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_password='' AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID"
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL structure uses trusted table names and a closed literal lock suffix; variable data operands are bound by prepare().
                . ($lock ? ' FOR UPDATE' : ''), '%' . $wpdb->esc_like('[runevel_contacts') . '%', '%' . $wpdb->esc_like('[navira_contacts') . '%', '%' . $wpdb->esc_like('[runevel_author') . '%', '%' . $wpdb->esc_like('[navira_author') . '%'));
            if ($wpdb->last_error !== '' || !is_array($ids)) { return self::error('read'); }
            foreach ($ids as $id) {
                clean_post_cache((int) $id);
                if (Runevel_Organization_Model::public_post((int) $id) === null) { continue; }
                $add('post', (string) $id, Runevel_Organization_Public::impact_actual((int) $id, $old),
                    Runevel_Organization_Public::impact_actual((int) $id, $preview['after_entities']));
                $rows['post:' . $id]['rollback_owned'] = false;
            }
            $writer_versions['organization'] = $preview['before_version'];
        } elseif ($operation === 'drafts') {
            $id = (string) $preview['target']['post_id'];
            $targets['post:' . $id] = array('post', $id);
            if ($preview['draft_operation'] === 'image') {
                $bytes = base64_decode(substr($preview['candidate']['draft'], strlen('data:image/png;base64,')), true);
                if (!is_string($bytes)) { return self::error('missing_dependency'); }
                $add('generated_image', $preview['id'], null, array('mime'=>'image/png', 'sha256'=>hash('sha256',$bytes),
                    'parent_post_id'=>(int) $id, 'publication'=>'media_library_only'), (string) get_permalink((int) $id));
            } else {
                $add('post', $id, array('post_content'=>$preview['before_text']), array('post_content'=>$preview['after_text']));
            }
            $writer_versions['drafts_configuration'] = $preview['config_version'];
            $writer_versions['drafts_input'] = $preview['input_sha256'];
        } elseif ($operation === 'import') {
            $changes = array();
            if (!is_array($preview['resources'] ?? null) || !array_is_list($preview['resources'])) { return self::error('missing_dependency'); }
            foreach ($preview['resources'] as $resource) {
                if (!is_array($resource)) { return self::error('missing_dependency'); }
                $values = Runevel_SEO_Import_Store::impact_resource($resource, $lock);
                if ($values === null) { return self::error('missing_dependency'); }
                $resource = $values['resource']; $after = $values['after'];
                if ($resource['type'] === 'metadata') {
                    unset($after['schema_version']);
                    $changes[] = array('kind' => $resource['kind'], 'id' => $resource['id'], 'after' => $after);
                } elseif ($resource['type'] === 'postmeta') {
                    $add('post', $resource['id'], $values['before']['graph'], $after['graph']);
                } else {
                    $add('configuration', $resource['key'], $values['before'], $after, home_url('/'));
                    $targets['site:0'] = array('site', '0');
                }
            }
            $writer_versions['import_source'] = $preview['diff']['source_sha256'];
            if ($changes) {
                $metadata = self::metadata($changes, $lock); if (is_wp_error($metadata)) { return $metadata; }
                foreach ($metadata['affected'] as $item) {
                    if (isset($rows[$item['id']])) {
                        $schema = $rows[$item['id']];
                        $item['before']['schema'] = $schema['before']; $item['after']['schema'] = $schema['after'];
                        $item['diff']['schema'] = array('before' => $schema['before'], 'after' => $schema['after']);
                    }
                    $rows[$item['id']] = $item;
                }
                foreach ($metadata['membership'] as $typed) { [$kind,$id] = explode(':', $typed, 2); $targets[$typed] = array($kind,$id); }
            }
        } else { return self::error('missing_dependency'); }
        $base = self::unchanged_metadata($targets, $lock); if (is_wp_error($base)) { return $base; }
        $global = null;
        if ($operation === 'owner') {
            $global = array('before'=>array('group'=>$preview['group'],'mode'=>$preview['current_mode']), 'after'=>array('group'=>$preview['group'],'mode'=>$preview['target_mode']));
        } elseif ($operation === 'robots' && $before_policy !== $after_policy) {
            $global = array('before'=>$before_policy,'after'=>$after_policy);
        } elseif ($operation === 'navigation' && isset($targets['site:0'])) {
            $global = array('before'=>$preview['before_config'][$preview['scope']], 'after'=>$preview['after_config'][$preview['scope']]);
        }
        if ($global !== null && $global['before'] !== $global['after']) {
            foreach ($base['versions'] as $typed=>$source) {
                [$kind,$id]=explode(':',$typed,2);
                $rows[$typed]=array('id'=>$typed,'url'=>$source['url'],'before'=>$global['before'],'after'=>$global['after'],
                    'rollback_owned'=>false,'url_pattern'=>$kind==='archive'&&in_array($id,array('author','date'),true));
            }
        }
        $affected = $excluded = $dependencies = $edges = $rollback = array();
        ksort($rows, SORT_STRING);
        foreach ($rows as $typed => $row) {
            if ($row['url'] === null) {
                [$kind,$id] = $targets[$typed]; $context = Runevel_SEO_Metadata::context($kind,$id);
                if (is_wp_error($context)) { return $context; } $row['url'] = $context['url'];
            }
            if ($row['before'] === $row['after']) { $excluded[] = array('id' => $typed, 'url' => $row['url'], 'reason' => 'unchanged'); continue; }
            $row['reason'] = $operation . '_changed';
            $row['diff'] ??= array($operation => array('before' => $row['before'], 'after' => $row['after']));
            $affected[] = $row;
            if (($row['rollback_owned'] ?? true) === true) { $rollback[] = $typed; }
        }
        if ($affected) {
            $scope = $base['versions'];
            foreach ($rows as $typed => $row) { $scope[$typed] ??= array('url' => $row['url']); }
            foreach ($scope as $typed => $source) {
                foreach (array('head','schema','links','publication','measurement') as $group) {
                    $key = $group . ':' . $typed;
                    $dependencies[$key] = array('id' => $key, 'url' => $source['url'], 'reason' => $operation . '_changed', 'effect' => 'recheck');
                    $root = $operation . ':blog:' . get_current_blog_id();
                    $edges[$root . '->' . $key] = array('from' => $root, 'to' => $key);
                }
            }
            self::add_sitemap_dependency($dependencies, $operation . '_changed', 'recheck');
        }
        ksort($dependencies, SORT_STRING); ksort($edges, SORT_STRING); sort($rollback, SORT_STRING);
        if ($operation === 'languages' && $affected) { $rollback = array('languages:blog:' . get_current_blog_id()); }
        $membership = array_values(array_unique(array_merge($base['membership'], array_keys($rows), array($operation . ':blog:' . get_current_blog_id())))); sort($membership, SORT_STRING);
        return array('schema' => self::SCHEMA, 'blog_id' => get_current_blog_id(), 'operation' => $operation,
            'membership' => $membership, 'edges' => array_values($edges), 'affected' => $affected, 'dependencies' => array_values($dependencies),
            'versions' => array('objects' => $base['versions'], 'writer' => $writer_versions),
            'configuration_version' => $base['configuration_version'], 'owner_map_version' => $base['owner_map_version'],
            'rollback_scope' => $rollback, 'excluded' => $excluded, 'ranking_forecast' => null);
    }

    public static function validate_existing(string $operation, array $preview, bool $lock = false)
    { return self::compare($preview['impact'] ?? null, self::existing($operation, $preview, $lock)); }

    public static function draft(array $preview, bool $lock = false)
    {
        if ($preview['metadata'] !== null) {
            $graph = self::metadata($preview['metadata']['changes'], $lock);
        } elseif ($preview['draft_operation'] === 'image_alt') {
            $image = Runevel_Media_Model::image($preview['draft_image_id']);
            $record = Runevel_Media_Store::read();
            if (is_wp_error($image) || is_wp_error($record)) { return is_wp_error($image) ? $image : $record; }
            $id = $preview['draft_image_id']; $pid = $preview['target']['post_id'];
            $post = array('post_content'=>$preview['target']['post_content']);
            $graph = self::existing('media', array('expected_version'=>$record['version'],
                'requests'=>array(array('attachment_id'=>$id,'fields'=>array('alt'=>$preview['after_text']))),
                'candidate'=>array('images'=>array($id=>$image),'posts'=>array($pid=>$post),'after_posts'=>array($pid=>$post))), $lock);
        } else { $graph = self::existing('drafts', $preview, $lock); }
        if (is_wp_error($graph)) { return $graph; }
        $graph['operation'] = 'drafts';
        $graph['versions']['drafts_configuration'] = $preview['config_version'];
        $graph['versions']['drafts_input'] = $preview['input_sha256'];
        return $graph;
    }

    public static function validate_draft(array $preview, bool $lock = false)
    { return self::compare($preview['impact'] ?? null, self::draft($preview, $lock)); }

    /** Redirect rules describe the entire route predicate; traces are explicitly observations, not its universe. */
    public static function redirect(array $before, array $after, array $traces, int $version, string $owner): array
    {
        $old = $new = array();
        foreach ($before['rules'] as $rule) { $old[$rule['id']] = $rule; }
        foreach ($after['rules'] as $rule) { $new[$rule['id']] = $rule; }
        $ids = array_values(array_unique(array_merge(array_keys($old), array_keys($new)))); sort($ids, SORT_STRING);
        $trash = array('before' => array(), 'after' => array());
        foreach (array('before' => $before, 'after' => $after) as $side => $config) {
            foreach ($config['trash'] ?? array() as $entry) {
                $trash[$side][$entry['rule']['id']][] = $entry;
            }
        }
        $affected = $dependencies = $edges = $rollback = array();
        foreach ($ids as $id) {
            if (($old[$id] ?? null) === ($new[$id] ?? null)) { continue; }
            $rule = $new[$id] ?? $old[$id]; $typed = 'redirect:' . $id;
            $url = home_url($rule['source']);
            $diff = array('route' => array('before' => $old[$id] ?? null, 'after' => $new[$id] ?? null));
            $old_trash = $trash['before'][$id] ?? array();
            $new_trash = $trash['after'][$id] ?? array();
            if ($old_trash !== $new_trash) {
                $diff['trash'] = array('before' => $old_trash, 'after' => $new_trash);
            }
            $affected[] = array('id' => $typed, 'url' => $url, 'reason' => 'route_rule_changed',
                'before' => $old[$id] ?? null, 'after' => $new[$id] ?? null,
                'diff' => $diff,
                'url_pattern' => $rule['mode'] !== 'exact', 'observed_traces' => array_values(array_filter($traces,
                    static function (array $trace) use ($rule): bool {
                        $path = (string) wp_parse_url($trace['url'], PHP_URL_PATH);
                        if (isset($rule['condition']) || isset($rule['request_conditions'])) {
                            $canonical_path = Runevel_Redirect_Model::path($path);
                            $query = (string) wp_parse_url($trace['url'], PHP_URL_QUERY);
                            return is_string($canonical_path) && Runevel_Redirect_Model::source_matches($rule, $canonical_path, $query);
                        }
                        return (isset($trace['at']) || isset($trace['signed_in']) || isset($rule['starts_at']) || isset($rule['ends_at']))
                            ? Runevel_Redirect_Model::source_captures($rule, $path) !== null
                            : Runevel_Redirect_Model::match(array($rule), $path) !== null;
                    })));
            $rollback[] = $typed;
            foreach (array('redirect', 'head', 'schema', 'links', 'publication', 'measurement') as $group) {
                $key = $group . ':' . $typed;
                $dependencies[$key] = array('id' => $key, 'url' => $url, 'reason' => 'route_rule_changed', 'effect' => 'recheck');
                $edges[] = array('from' => $typed, 'to' => $key);
            }
        }
        if ($before !== $after && !$affected) {
            $affected[] = array('id' => 'redirect:configuration', 'url' => home_url('/'), 'reason' => 'configuration_changed',
                'before' => $before, 'after' => $after, 'diff' => array('configuration' => array('before' => $before, 'after' => $after)));
            $rollback[] = 'redirect:configuration';
        }
        if ($affected) { self::add_sitemap_dependency($dependencies, 'route_rule_changed', 'recheck'); }
        ksort($dependencies, SORT_STRING);
        return array('schema' => self::SCHEMA, 'blog_id' => get_current_blog_id(), 'operation' => 'redirect',
            'membership' => array_column($affected, 'id'), 'edges' => $edges, 'affected' => $affected,
            'dependencies' => array_values($dependencies), 'versions' => array('redirect_configuration' => $version),
            'configuration_version' => self::digest($before), 'owner_map_version' => self::digest($owner),
            'rollback_scope' => $rollback, 'excluded' => array(), 'ranking_forecast' => null);
    }

    public static function links(array $projection, array $items): array
    {
        $affected = $dependencies = $edges = array();
        foreach ($projection['sources'] as $id => $source) {
            $typed = 'post:' . $id; $url = (string) get_permalink((int) $id);
            if ($source['before']['post_content'] === $source['after_content']) { continue; }
            $affected[] = array('id' => $typed, 'url' => $url, 'reason' => 'approved_link_insertion',
                'before' => array('post_content' => $source['before']['post_content']), 'after' => array('post_content' => $source['after_content']),
                'diff' => array('post_content' => array('before' => $source['before']['post_content'], 'after' => $source['after_content'])));
            foreach (array('head', 'links', 'schema', 'publication', 'measurement') as $group) {
                $key = $group . ':' . $typed;
                $dependencies[$key] = array('id' => $key, 'url' => $url, 'reason' => 'content_changed', 'effect' => 'recheck');
                $edges[] = array('from' => $typed, 'to' => $key);
            }
        }
        foreach ($items as $item) {
            $key = 'link-target:' . $item['target_object_id'];
            $dependencies[$key] = array('id' => $key, 'url' => $item['target_url'], 'reason' => 'link_destination', 'effect' => 'unchanged_guard');
            $edges[] = array('from' => 'post:' . $item['source_object_id'], 'to' => $key);
        }
        if ($affected) { self::add_sitemap_dependency($dependencies, 'content_changed', 'refresh_affected_entries'); }
        ksort($dependencies, SORT_STRING);
        $membership = array_map(static fn($id) => 'post:' . $id, array_keys($projection['guards'])); sort($membership, SORT_STRING);
        return array('schema' => self::SCHEMA, 'blog_id' => get_current_blog_id(), 'operation' => 'links',
            'membership' => $membership, 'edges' => $edges, 'affected' => $affected,
            'dependencies' => array_values($dependencies), 'versions' => $projection['guards'],
            'configuration_version' => self::digest($projection['boundary']), 'owner_map_version' => null,
            'rollback_scope' => array_column($affected, 'id'), 'excluded' => array(), 'ranking_forecast' => null);
    }
}
