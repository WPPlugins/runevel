<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Read the actual frozen writer preview; controls delegate to that same writer. */
final class Runevel_Impact_UI
{
    public static function register(): void
    {
        Runevel_Site::register_client_action('admin_post_runevel_impact', array(__CLASS__, 'handle'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'plans') {
            wp_enqueue_style('runevel-impact', RUNEVEL_URL . 'assets/runevel-impact.css', array(), RUNEVEL_VERSION);
            wp_enqueue_script('runevel-impact', RUNEVEL_URL . 'assets/runevel-impact.js', array(), RUNEVEL_VERSION, true);
        }
    }
    private static function copy(string $key): string { return '<span data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key)) . '</span>'; }
    private static function status(string $key, string $slot, string $role = 'status'): void
    { echo '<p role="' . esc_attr($role) . '" data-runevel-slot="' . esc_attr($slot) . '">' . wp_kses_post(self::copy($key)) . '</p>'; }
    private static function hidden(string $key, string|int $value): void
    { echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">'; }
    private static function row()
    {
        $row = Runevel_Client_Options::get_transient(Runevel_Impact::view_key());
        if ($row === false) { return null; }
        if (!is_array($row) || ($row['schema'] ?? '') !== 'navira.impact-view.v1'
            || ($row['blog_id'] ?? null) !== get_current_blog_id() || !is_array($row['impact'] ?? null)
            || !is_array($row['backend'] ?? null) || !in_array($row['state'] ?? '', array('preview', 'approved', 'applied', 'rolled_back', 'cancelled'), true)) {
            return Runevel_Impact::error('read');
        }
        $graph = $row['impact']; $backend = $row['backend'];
        $operations = array('metadata','redirect','links','schema','robots','owner','media','navigation','languages','organization','import','drafts');
        if (($graph['schema'] ?? '') !== Runevel_Impact::SCHEMA || ($graph['blog_id'] ?? null) !== get_current_blog_id()
            || !in_array($backend['operation'] ?? null, $operations, true) || ($graph['operation'] ?? null) !== $backend['operation']
            || !is_int($row['actor_id'] ?? null)) { return Runevel_Impact::error('read'); }
        foreach (array('membership','edges','affected','dependencies','versions','rollback_scope','excluded') as $key) {
            if (!is_array($graph[$key] ?? null)) { return Runevel_Impact::error('read'); }
        }
        foreach ($graph['affected'] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['url'] ?? null)
                || !is_string($item['reason'] ?? null) || !array_key_exists('before',$item) || !array_key_exists('after',$item) || !is_array($item['diff'] ?? null)) { return Runevel_Impact::error('read'); }
            foreach ($item['diff'] as $values) {
                if (!is_array($values) || !array_key_exists('before',$values) || !array_key_exists('after',$values)) { return Runevel_Impact::error('read'); }
            }
        }
        foreach (array('dependencies','excluded') as $list) {
            foreach ($graph[$list] as $item) {
                if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['url'] ?? null)
                    || !is_string($item['reason'] ?? null) || ($list === 'dependencies' && !is_string($item['effect'] ?? null))) { return Runevel_Impact::error('read'); }
            }
        }
        foreach ($graph['rollback_scope'] as $id) { if (!is_string($id)) { return Runevel_Impact::error('read'); } }
        if (isset($graph['versions']['objects'])) {
            if (!is_array($graph['versions']['objects'])) { return Runevel_Impact::error('read'); }
            foreach ($graph['versions']['objects'] as $id => $object) {
                if (!is_string($id) || !is_array($object) || !is_array($object['records'] ?? null)) { return Runevel_Impact::error('read'); }
                foreach ($object['records'] as $scope => $record) {
                    if (!is_string($scope) || !is_array($record) || !is_int($record['version'] ?? null)) { return Runevel_Impact::error('read'); }
                }
            }
        }
        foreach (array('configuration_version','owner_map_version') as $version) {
            if (!array_key_exists($version,$graph) || ($graph[$version] !== null && !is_string($graph[$version]))) { return Runevel_Impact::error('read'); }
        }
        if ($backend['operation'] === 'metadata' && !is_array($row['receipt'] ?? null)) {
            global $wpdb; $table = Runevel_SEO_Metadata::tables()['batches'];
            $preview = $backend['preview'] ?? null;
            if (!is_array($preview)) { return Runevel_Impact::error('read'); }
            // Older cached rows contain the graph inline; new rows reference
            // the identical root graph without serializing a second copy.
            if (array_key_exists('preview_impact_ref', $backend)) {
                if ($backend['preview_impact_ref'] !== Runevel_Impact::SCHEMA
                    || array_key_exists('impact', $preview)) { return Runevel_Impact::error('read'); }
                $preview['impact'] = $graph;
            }
            unset($preview['token']);
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The actor/blog-bound impact view reconciles its receipt with current owned backend batch state; cached apply/rollback state could misrepresent the preview. */ $batch = $wpdb->get_row($wpdb->prepare('SELECT batch_id,state FROM %i WHERE blog_id=%d AND actor_id=%d AND BINARY payload=BINARY %s ORDER BY created_at DESC LIMIT 1', $table, get_current_blog_id(), $row['actor_id'], wp_json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), ARRAY_A);
            if ($wpdb->last_error !== '') { return Runevel_Impact::error('read'); }
            if (is_array($batch)) { $row['receipt'] = array('batch_id' => $batch['batch_id']); $row['state'] = $batch['state']; }
        }
        if (in_array($backend['operation'],array('schema','robots','owner','media','languages','organization','import'),true)) {
            $token=$backend['token']??null;$expected=$backend['preview']??null;
            if (!is_string($token) || preg_match('/^[a-f0-9]{48}$/D',$token)!==1 || $row['actor_id']<1 || !is_array($expected)) { return Runevel_Impact::error('read'); }
            $state=null;
            if ($backend['operation']==='media') {
                $actual=Runevel_Media_Store::read();if(is_wp_error($actual)){return $actual;}
                foreach($actual['history'] as $batch){
                    if($batch['approval_id']===$token && $batch['actor_id']===$row['actor_id']){
                        $state=array('state'=>$batch['state'],'receipt'=>array('batch_id'=>$batch['id'],'version'=>$batch['after_version']));break;
                    }
                }
            } elseif ($backend['operation']==='import') {
                $state=Runevel_SEO_Import_Store::impact_state($token,$row['actor_id']);
            } else { $state=Runevel_Impact::applied_state($row); }
            if(is_wp_error($state)){return $state;}
            if(is_array($state) && $backend['operation']==='schema'){
                if(($state['receipt']['post_id']??null)!==($expected['post_id']??null)){return Runevel_Impact::error('read');}
                $state=Runevel_Schema_Store::impact_state($state['receipt']['post_id'],$state['receipt']['batch_id'],$row['actor_id']);
            }elseif(is_array($state) && in_array($backend['operation'],array('languages','organization'),true)){
                $record=$backend['operation']==='languages'?Runevel_Languages_Store::read():Runevel_Organization_Store::read();
                if(is_wp_error($record)){return $record;}$matched=false;
                foreach($record['history'] as $batch){
                    if($batch['id']===$state['receipt']['batch_id'] && $batch['actor_id']===$row['actor_id']){
                        if($record['version']<$state['receipt']['version'] || ($batch['state']==='rolled_back'&&$record['version']===$state['receipt']['version'])){return Runevel_Impact::error('read');}
                        $state['state']=$batch['state'];$matched=true;break;
                    }
                }
                if(!$matched){return Runevel_Impact::error('read');}
            }
            if(is_wp_error($state)){return $state;}
            if(is_array($state)){
                $row['state']=$state['state'];$row['receipt']=$state['receipt'];
            } else {
                $prefixes=array('schema'=>'navira_schema_preview_','robots'=>'navira_seo_virtual_preview_','owner'=>'navira_seo_owner_',
                    'media'=>'navira_media_preview_','languages'=>'navira_languages_preview_','organization'=>'navira_organization_preview_','import'=>'navira_seo_import_preview_');
                $pending=Runevel_Client_Options::get_transient($prefixes[$backend['operation']].$token);
                if(!is_array($pending) || ($pending['actor_id']??$pending['actor']??null)!==$row['actor_id']
                    || ($pending['blog_id']??$pending['blog']??null)!==get_current_blog_id()){return Runevel_Impact::error('read');}
                foreach(array('schema','origin','home','post_id','source_revision','before_version','expected_version','map_version','group_version') as $field){
                    if(array_key_exists($field,$expected) && (!array_key_exists($field,$pending)||$expected[$field]!==$pending[$field])){return Runevel_Impact::error('read');}
                }
                $approvable=in_array($backend['operation'],array('schema','media','languages','organization'),true);
                if($approvable && !is_bool($pending['approved']??null)){return Runevel_Impact::error('read');}
                $row['state']=$approvable && $pending['approved']?'approved':'preview';
                if(is_array($state) && $row['state']!==$state['state']){return Runevel_Impact::error('read');}
                $row['receipt']=null;
            }
        }
        if ($backend['operation'] === 'navigation') {
            $token = $backend['token'] ?? null;
            if (!is_string($token) || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1 || $row['actor_id'] < 1) { return Runevel_Impact::error('read'); }
            $actual = Runevel_Navigation_Store::read();
            if (is_wp_error($actual)) { return $actual; }
            $matched = false;
            foreach ($actual['history'] as $batch) {
                if ($batch['approval_id'] === $token && $batch['actor_id'] === $row['actor_id']) {
                    $row['state'] = $batch['state'];
                    $row['receipt'] = array('batch_id' => $batch['id'], 'version' => $batch['after_version']);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                // Read-only status for every permitted reader; command authorization remains in the native writer.
                $pending = Runevel_Client_Options::get_transient('navira_navigation_preview_' . $token);
                if ($pending !== false) {
                    if (!is_array($pending) || ($pending['schema'] ?? '') !== 'navira.navigation-preview.v1'
                        || ($pending['blog_id'] ?? null) !== get_current_blog_id() || ($pending['actor_id'] ?? null) !== $row['actor_id']
                        || ($pending['origin'] ?? null) !== $actual['origin'] || !is_bool($pending['approved'] ?? null)) { return Runevel_Impact::error('read'); }
                    $row['state'] = $pending['approved'] ? 'approved' : 'preview';
                } elseif (in_array($row['state'], array('applied', 'rolled_back'), true)) { return Runevel_Impact::error('read'); }
            }
        }
        if ($backend['operation'] === 'drafts') {
            // The shared view may outlive an edition change. Leave the original preview available to Pro.
            if (!class_exists('Runevel_Drafts_Store', false) || !class_exists('Runevel_Drafts_Apply', false)) { return null; }
            $request = Runevel_Drafts_Store::request($backend['id']);
            if (!is_array($request) || $request['actor_id'] !== $row['actor_id']) { return Runevel_Impact::error('read'); }
            if ($request['state'] === 'draft') {
                $pending = Runevel_Drafts_Apply::pending($backend['token']);
                if (is_wp_error($pending)) { return $pending; }
                $row['state'] = $pending['approved'] ? 'approved' : 'preview';
            } elseif (in_array($request['state'], array('applied','rolled_back'), true)
                && ($request['application']['approval_id'] ?? null) === $backend['token']) { $row['state'] = $request['state']; }
            else { return Runevel_Impact::error('read'); }
        }
        if ($backend['operation'] === 'links' && class_exists('Runevel_Link_Sets', false)) {
            try { $actual = Runevel_Link_Sets::read($backend['id']); }
            catch (Runevel_Links_Read_Exception $error) { return Runevel_Impact::error('read'); }
            if (!is_array($actual) || !in_array($actual['state'], array('preview','approved','applied','rolled_back','cancelled'), true)) { return Runevel_Impact::error('read'); }
            $row['state'] = $actual['state']; $row['backend']['version'] = $actual['version'];
        }
        if (is_array($row['receipt'] ?? null)) {
            $operation = $row['backend']['operation'];
            if ($operation === 'metadata') {
                global $wpdb; $table = Runevel_SEO_Metadata::tables()['batches'];
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The actor/blog-bound impact view reconciles its receipt with current owned backend batch state; cached apply/rollback state could misrepresent the preview. */ $state = $wpdb->get_var($wpdb->prepare('SELECT state FROM %i WHERE blog_id=%d AND batch_id=%s', $table, get_current_blog_id(), $row['receipt']['batch_id']));
                if ($wpdb->last_error !== '' || !in_array($state, array('applied', 'rolled_back'), true)) { return Runevel_Impact::error('read'); }
                $row['state'] = $state;
            } elseif ($operation === 'links') {
                if (!class_exists('Runevel_Link_Sets', false)) { return $row; }
                try { $actual = Runevel_Link_Sets::read($row['backend']['id']); }
                catch (Runevel_Links_Read_Exception $error) { return Runevel_Impact::error('read'); }
                if (!is_array($actual)) { return Runevel_Impact::error('read'); }
                $row['state'] = $actual['state']; $row['backend']['version'] = $actual['version'];
            } elseif ($operation === 'redirect') {
                $actual = Runevel_Redirect_Store::read();
                if (is_wp_error($actual)) { return $actual; }
                $matched = array_values(array_filter($actual['history'], static fn($h) => $h['id'] === $row['receipt']['batch_id']));
                if (!$matched) { return Runevel_Impact::error('read'); }
                $row['state'] = $matched[0]['state'];
            }
        }
        return $row;
    }
    private static function start(string $command, ?array $row = null): void
    {
        echo '<form class="runevel-impact-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::hidden('action', 'runevel_impact'); self::hidden('command', $command); self::hidden('blog_id', get_current_blog_id());
        wp_nonce_field('navira_impact_' . $command);
        if ($row !== null) { self::hidden('impact_sha256', Runevel_Impact::digest($row['impact'])); self::hidden('state', $row['state']); }
    }
    private static function finish(string $key): void
    {
        $slot = 'seo-action-' . substr($key, strlen('seo.action.'));
        echo '<div data-runevel-slot="' . esc_attr($slot . '-action') . '"><button type="submit" class="button button-primary" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '">' . wp_kses_post(self::copy($key)) . '</button></div>';
        echo '<p role="status" data-runevel-slot="loading-status" hidden>' . wp_kses_post(self::copy('common.loading')) . '</p></form>';
    }
    private static function json($value): string { return (string) wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_AMP); }
    public static function preview_link(array $graph): void
    {
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=runevel&view=plans#impact')) . '">'
            . wp_kses_post(self::copy('seo.impact.affected_urls')) . ' · ' . wp_kses_post(self::copy('seo.impact.dependencies'))
            . ' · ' . wp_kses_post(self::copy('seo.impact.versions')) . ' · ' . wp_kses_post(self::copy('seo.impact.rollback_scope')) . '</a></p>';
    }
    private static function can(string $command, ?array $row = null): bool
    {
        if ($row !== null && !in_array($row['backend']['operation'], array('metadata','redirect','links'), true)) { return false; }
        if ($row !== null && $row['backend']['operation'] === 'redirect' && !current_user_can('runevel_manage_settings')) { return false; }
        $caps = array('preview' => 'runevel_plan', 'approve' => 'runevel_approve', 'apply' => 'runevel_apply', 'rollback' => 'runevel_rollback', 'cancel' => 'runevel_plan');
        return isset($caps[$command]) && (current_user_can($caps[$command]) || current_user_can('runevel_manage_settings'));
    }
    private static function detail(string $key, string $slot, $value): void
    {
        echo '<details class="runevel-impact-detail"><summary data-runevel-slot="' . esc_attr($slot . '-field') . '">' . wp_kses_post(self::copy($key)) . '</summary><p>' . wp_kses_post(self::copy('common.technical_details')) . '</p><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '">' . esc_textarea(self::json($value)) . '</textarea></details>';
    }
    private static function operation_label(string $operation): string
    {
        return array('metadata'=>'seo.section.metadata','redirect'=>'seo.section.redirects','links'=>'seo.section.link_graph',
            'schema'=>'seo.section.structured_data','robots'=>'seo.section.crawl_policy','owner'=>'seo.section.ownership',
            'media'=>'seo.section.media','navigation'=>'seo.section.navigation','languages'=>'seo.section.languages',
            'organization'=>'seo.section.organization','import'=>'seo.section.seo_migration','drafts'=>'seo.section.ai_drafts')[$operation];
    }
    private static function object_label(string $id): string
    {
        if (preg_match('/^post:([0-9]+)$/D', $id, $match)) {
            return wp_kses_post(self::copy('seo.scope.post')) . ': ' . esc_html(get_the_title((int) $match[1]));
        }
        $type = explode(':', $id, 2)[0];
        if ($type === 'generated_image') { return wp_kses_post(self::copy('seo.ai_drafts.image')) . ' · ' . wp_kses_post(self::copy('decision.draft')); }
        if (in_array($type, array('metadata','redirect','links','schema','robots','owner','media','navigation','languages','organization','import','drafts'), true)) {
            return wp_kses_post(self::copy(self::operation_label($type)));
        }
        return wp_kses_post(self::copy('field.object')) . ': <code>' . esc_html($id) . '</code>';
    }
    private static function reason(string $reason): string
    {
        if ($reason === 'metadata_precedence') { return wp_kses_post(self::copy('seo.metadata.inheritance_help')); }
        if ($reason === 'unchanged') { return wp_kses_post(self::copy('seo.impact.no_changes')); }
        $labels = array('metadata_changed'=>'seo.section.metadata','content_changed'=>'seo.field.content',
            'approved_link_insertion'=>'seo.field.insertion','link_destination'=>'seo.field.target_url',
            'route_rule_changed'=>'seo.section.redirects','configuration_changed'=>'seo.field.plan');
        if (isset($labels[$reason])) { return wp_kses_post(self::copy('seo.impact.change')) . ': ' . wp_kses_post(self::copy($labels[$reason])); }
        $operation = str_ends_with($reason, '_changed') ? substr($reason, 0, -8) : '';
        if (in_array($operation, array('schema','robots','owner','media','navigation','languages','organization','import','drafts'), true)) {
            return wp_kses_post(self::copy('seo.impact.change')) . ': ' . wp_kses_post(self::copy(self::operation_label($operation)));
        }
        return wp_kses_post(self::copy('common.technical_details')) . ': <code>' . esc_html($reason) . '</code>';
    }
    private static function items(string $key, string $slot, array $items): void
    {
        echo '<section class="runevel-impact-list"><h3 data-runevel-slot="' . esc_attr($slot . '-field') . '">' . wp_kses_post(self::copy($key)) . '</h3><ul data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '">';
        foreach ($items as $item) {
            $id = is_string($item) ? $item : $item['id'];
            $group = explode(':', $id, 2)[0];
            $labels = array('head'=>'seo.section.metadata','schema'=>'seo.section.structured_data','sitemap'=>'seo.section.sitemaps',
                'links'=>'seo.section.link_graph','measurement'=>'seo.section.measurement_integrity',
                'redirect'=>'seo.section.redirects','link-target'=>'seo.field.target_url');
            echo '<li><strong>' . ($slot === 'dependencies' && isset($labels[$group]) ? wp_kses_post(self::copy($labels[$group])) : wp_kses_post(self::object_label($id))) . '</strong>';
            if (is_array($item) && !empty($item['url'])) { echo '<div><a href="' . esc_url(str_replace('&', '&amp;', (string) ($item['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($item['url']))) . '</a></div>'; }
            if (is_array($item) && isset($item['reason'])) { echo '<p>' . wp_kses_post(self::copy('field.reason')) . ': ' . wp_kses_post(self::reason($item['reason'])) . '</p>'; }
            if (is_array($item) && isset($item['effect'])) {
                echo '<p>' . wp_kses_post(self::copy('seo.field.operation')) . ': ' . wp_kses_post(self::copy($item['effect'] === 'unchanged_guard' ? 'seo.impact.no_changes' : 'seo.action.preview')) . '</p>';
            }
            echo '</li>';
        }
        if (!$items) { echo '<li>0</li>'; }
        echo '</ul></section>';
        self::detail('common.technical_details', $slot . '-technical', $items);
    }
    private static function versions(array $graph): void
    {
        echo '<section class="runevel-impact-list"><h3 data-runevel-slot="versions-field">' . wp_kses_post(self::copy('seo.impact.versions')) . '</h3><ul data-runevel-slot="versions" data-runevel-copy-aria-label="seo.impact.versions" aria-label="' . esc_attr(Runevel_Copy::text('seo.impact.versions')) . '">';
        $versions = $graph['versions'];
        foreach (($versions['objects'] ?? array()) as $id => $object) {
            echo '<li><strong>' . wp_kses_post(self::object_label($id)) . '</strong><ul>';
            foreach (($object['records'] ?? array()) as $scope => $record) {
                echo '<li>' . wp_kses_post(self::copy('seo.scope.identifier')) . ': <code>' . esc_html($scope) . '</code> · ' . wp_kses_post(self::copy('seo.field.version')) . ': ' . esc_html((string) $record['version']) . '</li>';
            }
            echo '</ul></li>';
        }
        if (!isset($versions['objects'])) {
            foreach ($versions as $scope => $version) {
                if (is_array($version) && isset($version['records']) && is_array($version['records'])) {
                    echo '<li><strong>' . wp_kses_post(self::object_label((string) $scope)) . '</strong><ul>';
                    foreach ($version['records'] as $record_scope => $record) {
                        echo '<li>' . wp_kses_post(self::copy('seo.scope.identifier')) . ': <code>' . esc_html((string) $record_scope) . '</code> · ' . wp_kses_post(self::copy('seo.field.version')) . ': ' . esc_html((string) $record['version']) . '</li>';
                    }
                    echo '</ul></li>';
                    continue;
                }
                echo '<li>' . wp_kses_post(self::copy('seo.scope.identifier')) . ': <code>' . esc_html((string) $scope) . '</code> · ' . wp_kses_post(self::copy('seo.field.version')) . ': ';
                echo is_scalar($version) ? '<code>' . esc_html((string) $version) . '</code>' : wp_kses_post(self::value($version));
                echo '</li>';
            }
        }
        if (isset($versions['writer'])) { echo '<li>' . wp_kses_post(self::copy('seo.field.version')) . wp_kses_post(self::value($versions['writer'])) . '</li>'; }
        echo '</ul></section>';
        self::detail('common.technical_details', 'versions-technical', array('versions'=>$versions,
            'configuration_version'=>$graph['configuration_version'],'owner_map_version'=>$graph['owner_map_version']));
    }
    private static function value($value): string
    { return $value === null ? wp_kses_post(self::copy('common.none')) : '<textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('common.technical_details')) . '">' . esc_textarea(is_string($value) ? ($value === '' ? '""' : $value) : self::json($value)) . '</textarea>'; }
    private static function diff(array $diff): void
    {
        $labels = array_merge(Runevel_Copy::map('computed_metadata'), array('title_template'=>'seo.field.title_template',
            'description_template'=>'seo.field.description_template','indexing'=>'seo.section.crawl_policy','route'=>'seo.section.redirects',
            'schema'=>'seo.section.structured_data','robots'=>'seo.section.crawl_policy','owner'=>'seo.section.ownership',
            'media'=>'seo.section.media','navigation'=>'seo.section.navigation','languages'=>'seo.section.languages',
            'organization'=>'seo.section.organization','import'=>'seo.section.seo_migration','drafts'=>'seo.section.ai_drafts'));
        echo '<div class="runevel-impact-diff">';
        foreach ($diff as $field => $values) {
            echo '<div class="runevel-impact-change"><h4>' . (isset($labels[$field]) ? wp_kses_post(self::copy($labels[$field])) : wp_kses_post(self::copy('common.technical_details')) . ' <code>' . esc_html($field) . '</code>') . '</h4><div class="runevel-impact-pair"><div><strong>' . wp_kses_post(self::copy('seo.field.before')) . '</strong>' . wp_kses_post(self::value($values['before'])) . '</div><div><strong>' . wp_kses_post(self::copy('seo.field.after')) . '</strong>' . wp_kses_post(self::value($values['after'])) . '</div></div></div>';
        }
        echo '</div>';
    }
    private static function field_validation_message(): string
    {
        $params = array('field' => Runevel_Copy::text('seo.impact.change'));
        return '<span data-runevel-copy="seo.reason.field" data-runevel-copy-params="'
            . esc_attr((string) wp_json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_AMP)) . '">'
            . esc_html(Runevel_Copy::text('seo.reason.field', $params)) . '</span>';
    }
    public static function render(): void
    {
        if (!current_user_can('runevel_read') && !current_user_can('manage_options')) { return; }
        $notice = Runevel_Client_Options::get_transient('navira_impact_notice_' . get_current_blog_id() . '_' . get_current_user_id());
        if (!is_array($notice) || !is_string($notice['key'] ?? null) || !is_string($notice['slot'] ?? null)
            || (isset($notice['field']) && !is_string($notice['field']))
            || (isset($notice['input']) && !is_array($notice['input']))) { $notice = null; }
        $validation = is_array($notice) && ($notice['key'] ?? '') === 'seo.reason.field'
            && ($notice['field'] ?? '') === 'title_template' && is_array($notice['input'] ?? null);
        $input = $validation ? $notice['input'] : array();
        $retained = static fn(string $name): string => is_string($input[$name] ?? null) ? $input[$name] : '';
        echo '<section id="impact" class="runevel-section runevel-impact" data-runevel-section="impact"'
            . ($validation ? ' data-runevel-state="validation_error"' : '') . '><h2>' . wp_kses_post(self::copy('seo.section.impact_preview')) . '</h2>';
        if ($validation) {
            echo '<div class="runevel-impact-validation-summary" data-runevel-slot="validation-error-status" role="alert"><p>'
                . wp_kses_post(self::field_validation_message()) . '</p><a href="#runevel-impact-title-template">'
                . wp_kses_post(self::copy('seo.impact.change')) . '</a></div>';
        } elseif (is_array($notice)) { self::status($notice['key'], $notice['slot'], 'alert'); }
        $write = self::can('preview');
        if ($write) {
            echo '<p>' . wp_kses_post(self::copy('seo.help.impact_preview')) . '</p>';
            self::start('preview');
            echo '<label>' . wp_kses_post(self::copy('seo.scope.label')) . '<select name="kind">';
            foreach (Runevel_Copy::map('seo_scope') as $kind => $key) { echo '<option value="' . esc_attr($kind) . '"'
                . ($validation ? selected($kind, $retained('kind'), false) : '') . '>' . esc_html(Runevel_Copy::text($key)) . '</option>'; }
            echo '</select></label><label>' . wp_kses_post(self::copy('seo.scope.identifier')) . '<input type="text" name="id" required'
                . ($validation ? ' value="' . esc_attr($retained('id')) . '"' : '') . '></label><p>' . wp_kses_post(self::copy('seo.scope.identifier_help')) . '</p>';
            echo '<label data-runevel-slot="change-field">' . wp_kses_post(self::copy('seo.impact.change')) . '<input type="text" name="title_template" required data-runevel-slot="change" data-runevel-copy-aria-label="seo.impact.change" aria-label="' . esc_attr(Runevel_Copy::text('seo.impact.change')) . '"'
                . ($validation ? ' id="runevel-impact-title-template" value="' . esc_attr(sanitize_text_field($retained('title_template')))
                    . '" aria-invalid="true" aria-describedby="runevel-impact-title-template-error"' : '') . '>'
                . ($validation ? '<span id="runevel-impact-title-template-error" class="runevel-impact-field-error">'
                    . wp_kses_post(self::field_validation_message()) . '</span>' : '') . '</label>';
            self::finish('seo.action.preview');
        }
        $row = self::row();
        if (is_wp_error($row)) { self::status('error.read_unavailable', 'load-error-status', 'alert'); echo '</section>'; return; }
        if ($row === null) { self::status('seo.state.empty', 'empty-status'); echo '</section>'; return; }
        if (!$write) { echo '<p>' . wp_kses_post(self::copy('seo.help.impact_preview')) . '</p>'; }
        $graph = $row['impact'];
        $graph_error = null;
        $graph_confirmed = false;
        if (in_array($row['state'], array('preview', 'approved'), true)
            && $row['actor_id'] === get_current_user_id() && $write) {
            $checked = self::validate($row);
            $graph_confirmed = !is_wp_error($checked);
            if (is_wp_error($checked)) {
                $graph_error = $checked;
                $data = $checked->get_error_data(); $key = is_array($data) ? ($data['message_key'] ?? 'seo.state.conflict') : 'seo.state.conflict';
                self::status($key, $key === 'seo.impact.missing_dependency' ? 'missing_dependency-error' : 'stale-error', 'alert');
            }
        }
        if ($graph_confirmed && !$graph['affected']) { self::status('seo.impact.no_changes', 'no_changes-status'); }
        echo '<p data-runevel-slot="seo-field-plan-field">' . wp_kses_post(self::copy('seo.field.plan')) . ': ' . wp_kses_post(self::copy(self::operation_label($graph['operation']))) . '</p>';
        if ($row['state'] === 'applied') { self::status('common.saved', 'common-saved-status'); }
        elseif ($row['state'] === 'rolled_back') { self::status('seo.state.rolled_back', 'seo-state-rolled_back-status'); }
        else { self::status(array('preview' => 'decision.proposed', 'approved' => 'decision.approved', 'cancelled' => 'seo.action.cancel')[$row['state']], 'plan-state-status'); }
        echo '<div data-runevel-slot="affected_urls-field"><h3>' . wp_kses_post(self::copy('seo.impact.affected_urls')) . '</h3><div class="runevel-impact-rows" data-runevel-slot="affected_urls" data-runevel-copy-aria-label="seo.impact.affected_urls" aria-label="' . esc_attr(Runevel_Copy::text('seo.impact.affected_urls')) . '">';
        foreach ($graph['affected'] as $item) {
            echo '<article class="runevel-impact-row"><h4>' . wp_kses_post(self::object_label($item['id'])) . '</h4><p>';
            if (str_starts_with($item['id'], 'generated_image:')) { echo wp_kses_post(self::copy('field.source_page')) . ': '; }
            echo !empty($item['url_pattern']) ? wp_kses_post(self::copy('seo.field.pattern')) . ': <code>' . esc_html(str_replace('&', '&amp;', (string) ($item['url']))) . '</code>'
                : '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($item['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($item['url']))) . '</a>';
            echo '</p><p>' . wp_kses_post(self::copy('field.reason')) . ': ' . wp_kses_post(self::reason($item['reason'])) . '</p>';
            if (str_starts_with($item['id'], 'generated_image:')) { echo '<p>' . wp_kses_post(self::copy('common.technical_details')) . ': <code>' . esc_html($item['after']['publication']) . '</code></p>'; }
            self::diff($item['diff']);
            self::detail('seo.field.before', 'seo-field-before', $item['before']); self::detail('seo.field.after', 'seo-field-after', $item['after']);
            self::detail('seo.impact.change', 'change', $item['diff']); echo '</article>';
        }
        echo '</div></div>';
        self::items('seo.impact.dependencies', 'dependencies', $graph['dependencies']);
        self::versions($graph);
        self::items('seo.impact.rollback_scope', 'rollback_scope', $graph['rollback_scope']);
        self::items('seo.impact.excluded', 'excluded', $graph['excluded']);
        $own = $row['actor_id'] === get_current_user_id();
        if ($own && (current_user_can('runevel_apply') || current_user_can('runevel_manage_settings'))
            && $row['backend']['operation'] === 'drafts') {
            $controls_url=admin_url('admin.php?page=runevel&view=plans#ai-drafts');
            if (in_array($row['state'], array('preview', 'approved'), true)) {
                $controls_url = add_query_arg(Runevel_Drafts_UI::preview_query($row['backend']['token']), $controls_url);
            }
            echo '<p role="status" data-runevel-slot="draft-controls-status">' . wp_kses_post(self::copy('seo.impact.draft_controls'))
                . ' <a href="' . esc_url($controls_url) . '">'
                . wp_kses_post(self::copy('seo.section.ai_drafts')) . '</a></p>';
        } elseif ($own && current_user_can('runevel_manage_settings')
            && in_array($row['backend']['operation'],array('schema','robots','owner','media','navigation','languages','organization','import'),true)) {
            $operation=$row['backend']['operation'];
            $routes=array('schema'=>array('pages','runevel-schema'),'robots'=>array('settings','runevel-index-policy'),
                'owner'=>array('settings','runevel-seo-owner'),'media'=>array('pages','media'),'navigation'=>array('pages','runevel-navigation'),
                'languages'=>array('settings','runevel-languages'),'organization'=>array('settings','organization'),'import'=>array('sources','seo-import'));
            [$view,$fragment]=$routes[$operation];$args=array('page'=>'runevel','view'=>$view);
            if($operation==='schema' && is_int($row['backend']['preview']['post_id']??null)){$args['runevel_schema_post']=$row['backend']['preview']['post_id'];}
            echo '<p role="status" data-runevel-slot="native-controls-status">'.wp_kses_post(self::copy('seo.impact.native_controls'))
                .' <a href="'.esc_url(add_query_arg($args,admin_url('admin.php')).'#'.$fragment).'">'
                .wp_kses_post(self::copy(self::operation_label($operation))).'</a></p>';
        } elseif (!$own || (!current_user_can('runevel_apply') && !current_user_can('runevel_manage_settings'))
            || !in_array($row['backend']['operation'], array('metadata','redirect','links'), true)
            || ($row['backend']['operation'] === 'links' && !class_exists('Runevel_Link_Sets', false))) {
            self::status('seo.state.readonly', 'readonly-status');
        } elseif ($graph['affected']) {
            $command = array('preview' => 'approve', 'approved' => 'apply', 'applied' => 'rollback')[$row['state']] ?? null;
            if ($command !== null && $graph_error === null) {
                if (!self::can($command, $row)) { self::status('seo.state.readonly', 'readonly-status'); }
                else {
                self::start($command, $row);
                $key = $command === 'approve' ? 'seo.impact.selection_confirm' : 'seo.confirm.' . $command;
                $slot = $command === 'approve' ? 'selection_confirm' : 'seo-confirm-' . $command . '-aria';
                echo '<label class="runevel-impact-choice" data-runevel-slot="' . esc_attr($command === 'approve' ? 'selection_confirm-checkbox' : 'seo-confirm-' . $command . '-dialog') . '"><input type="checkbox" name="reviewed" value="1" required data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key) . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '">' . wp_kses_post(self::copy($key)) . '</label>';
                self::finish('seo.action.' . $command);
                }
            }
            if (in_array($row['state'], array('preview', 'approved'), true) && self::can('cancel', $row)) { self::start('cancel', $row); self::finish('seo.action.cancel'); }
        }
        echo '</section>';
    }
    private static function validate(array $row)
    {
        $backend = $row['backend'];
        if ($backend['operation'] === 'metadata') {
            $preview = $backend['preview']; $preview['impact'] = $row['impact'];
            $pending = Runevel_SEO_Metadata::pending_preview($backend['token']);
            if (is_wp_error($pending)) { return $pending; }
            if ($pending['changes'] !== $preview['changes']) { return Runevel_Impact::error('stale'); }
            return Runevel_Impact::validate_metadata($preview);
        }
        if ($backend['operation'] === 'redirect') {
            $pending = Runevel_Redirect_Store::pending_preview($backend['token']);
            return is_wp_error($pending) ? $pending : Runevel_Impact::compare($row['impact'], $pending['impact']);
        }
        if ($backend['operation'] === 'drafts') {
            $pending = Runevel_Drafts_Apply::pending($backend['token']);
            return is_wp_error($pending) ? $pending : Runevel_Impact::compare($row['impact'], $pending['impact']);
        }
        if ($backend['operation'] !== 'links') {
            $readers = array('schema'=>array('Runevel_Schema_Store','pending_preview'), 'robots'=>array('Runevel_SEO_Indexing','pending_virtual'),
                'owner'=>array('Runevel_SEO_Owner','pending_preview'), 'media'=>array('Runevel_Media_Store','pending'),
                'navigation'=>array('Runevel_Navigation_Store','pending_preview'), 'languages'=>array('Runevel_Languages_Store','preview_view'),
                'organization'=>array('Runevel_Organization_Store','preview_view'), 'import'=>array('Runevel_SEO_Import_Store','read_preview'));
            $reader = $readers[$backend['operation']] ?? null;
            if ($reader === null || !is_callable($reader)) { return Runevel_Impact::error('stale'); }
            $pending = call_user_func($reader, $backend['token']);
            if (is_wp_error($pending)) { return $pending; }
            $ready = Runevel_Impact::validate_existing($backend['operation'], $pending);
            return is_wp_error($ready) ? $ready : Runevel_Impact::compare($row['impact'], $pending['impact'] ?? null);
        }
        if (!class_exists('Runevel_Link_Sets', false)) { return Runevel_Impact::error('stale'); }
        try { $pending = Runevel_Link_Sets::read($backend['id']); }
        catch (Runevel_Links_Read_Exception $error) { return Runevel_Impact::error('read'); }
        if (!is_array($pending)) { return Runevel_Impact::error('stale'); }
        $ready = Runevel_Link_Sets::validate_preview($pending);
        return is_wp_error($ready) ? $ready : Runevel_Impact::compare($row['impact'], $pending['payload']['impact'] ?? null);
    }
    public static function handle(): void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This closed command selector identifies the nonce action only.
        $command = isset($_POST['command']) && is_string($_POST['command']) ? sanitize_key(wp_unslash($_POST['command'])) : '';
        if (!self::can($command)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_impact_' . $command)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The site ID must match its exact canonical decimal representation.
        $blog = isset($_POST['blog_id']) && is_string($_POST['blog_id']) ? wp_unslash($_POST['blog_id']) : '';
        if ($blog !== (string) get_current_blog_id()) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $input = array();
        foreach (array('kind', 'id', 'title_template', 'impact_sha256', 'state', 'reviewed') as $field) {
            if (!isset($_POST[$field])) { continue; }
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve literal fields for their typed metadata and impact contracts in execute().
            $value = is_string($_POST[$field]) ? wp_unslash($_POST[$field]) : null;
            if ($value === null || strlen($value) > 4096 || preg_match('//u', $value) !== 1) {
                wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
                return;
            }
            $input[$field] = $value;
        }
        global $wpdb;
        $lock = 'navira-impact:' . hash('sha256', $wpdb->prefix . ':' . get_current_blog_id());
        if ((string) Runevel_Database::get_lock(substr($lock, 0, 64), 0) !== '1') {
            wp_die(esc_html(Runevel_Copy::text('seo.state.conflict')), '', array('response' => 409));
        }
        try { self::execute($command, $input); }
        finally { Runevel_Database::release_lock(substr($lock, 0, 64)); }
        wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'view' => 'plans'), admin_url('admin.php')) . '#impact'); exit;
    }
    /** @param array<string,string> $input Unslashed, bounded UTF-8 fields captured after authorization. */
    private static function execute(string $command, array $input): void
    {
        $result = null;
        if ($command === 'preview') {
            $kind = sanitize_key($input['kind'] ?? '');
            $id = $input['id'] ?? '';
            $before = Runevel_SEO_Metadata::read($kind, $id);
            $result = is_wp_error($before) ? $before : Runevel_SEO_Metadata::preview_batch(array(array('kind' => $kind, 'id' => $id,
                'expected_version' => $before['version'], 'fields' => array('title_template' => ($input['title_template'] ?? '')))));
        } else {
            $row = self::row();
            $expected = array('approve' => 'preview', 'apply' => 'approved', 'rollback' => 'applied', 'cancel' => (string) ($input['state'] ?? ''));
            if (!is_array($row) || !self::can($command,$row) || $row['actor_id'] !== get_current_user_id() || $row['state'] !== $expected[$command]
                || !hash_equals(Runevel_Impact::digest($row['impact']), (string) ($input['impact_sha256'] ?? ''))
                || ($command !== 'cancel' && ($input['reviewed'] ?? '') !== '1') || ($command === 'cancel' && !in_array($row['state'], array('preview', 'approved'), true))) {
                $result = Runevel_Impact::error('stale');
            } else {
                $result = in_array($command, array('approve', 'apply'), true) ? self::validate($row) : true;
                if (!is_wp_error($result)) {
                    $backend = $row['backend']; $operation = $backend['operation'];
                    if ($operation === 'metadata') {
                        $result = match ($command) { 'apply' => Runevel_SEO_Metadata::confirm_batch($backend['token']), 'rollback' => Runevel_SEO_Metadata::rollback_batch($row['receipt']['batch_id']), default => true };
                        if ($command === 'cancel') { Runevel_Client_Options::delete_transient('navira_seo_metadata_' . $backend['token']); }
                    } elseif ($operation === 'redirect') {
                        $result = match ($command) { 'approve' => Runevel_Redirect_Store::approve($backend['token'], true), 'apply' => Runevel_Redirect_Store::confirm($backend['token']), 'rollback' => Runevel_Redirect_Store::rollback($row['receipt']['version'], $row['receipt']['batch_id']), 'cancel' => Runevel_Redirect_Store::cancel_preview($backend['token']), default => true };
                    } else {
                        $result = Runevel_Link_Sets::transition($backend['id'], $backend['selection_digest'], $command, $backend['version'], wp_create_nonce('navira_links_set_' . $command . '_' . $backend['id']));
                    }
                    if (!is_wp_error($result)) {
                        $row['state'] = array('approve' => 'approved', 'apply' => 'applied', 'rollback' => 'rolled_back', 'cancel' => 'cancelled')[$command];
                        if (is_array($result)) { $row['receipt'] = $result; if ($operation === 'links') { $row['backend']['version'] = $result['version']; } }
                        if (!Runevel_Client_Options::set_transient(Runevel_Impact::view_key(), $row, 10 * MINUTE_IN_SECONDS)) { $result = Runevel_Impact::error('read'); }
                    }
                }
            }
        }
        $notice_key = null;
        if (is_wp_error($result)) {
            if ($command !== 'preview'
                || in_array((int) ($result->get_error_data()['status'] ?? 0), array(401, 403), true)) {
                Runevel_Site::reject_request($result);
                return;
            }
            $data = $result->get_error_data();
            $notice_key = is_array($data) ? ($data['message_key'] ?? null) : null;
            $notice_key ??= 'seo.state.conflict';
            $notice = array('key' => $notice_key,
                'slot' => $notice_key === 'seo.impact.missing_dependency' ? 'missing_dependency-error' : ($notice_key === 'seo.impact.stale' ? 'stale-error' : 'seo-state-conflict-status'));
            $field_error = $command === 'preview' && is_array($data) && ($data['status'] ?? null) === 400
                && ($result->get_error_code() === 'navira_seo_metadata_variable'
                    || ($result->get_error_code() === 'navira_seo_metadata_field' && ($data['field'] ?? '') === 'title_template'));
            if ($field_error) {
                $notice['key'] = 'seo.reason.field'; $notice['slot'] = 'validation-error-status'; $notice['field'] = 'title_template';
                $notice['input'] = array(
                    'kind' => sanitize_key(wp_unslash((string) ($input['kind'] ?? ''))),
                    'id' => wp_unslash((string) ($input['id'] ?? '')),
                    'title_template' => sanitize_text_field(wp_unslash((string) ($input['title_template'] ?? ''))),
                );
            }
            Runevel_Client_Options::set_transient('navira_impact_notice_' . get_current_blog_id() . '_' . get_current_user_id(), $notice, 10 * MINUTE_IN_SECONDS);
        } else { Runevel_Client_Options::delete_transient('navira_impact_notice_' . get_current_blog_id() . '_' . get_current_user_id()); }
    }
}
