<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Own source-transfer interface. All mutations remain explicit, actor-bound and nonce-protected. */
final class Runevel_SEO_Import_UI
{
    private const STATE = 'navira_seo_import_ui_';
    private const ACTIONS = array('dry_run','preview','apply','rollback','cancel');

    public static function register(): void
    {
        foreach (self::ACTIONS as $action) { Runevel_Site::register_client_action('admin_post_runevel_seo_import_' . $action, array(__CLASS__,'handle')); }
    }

    private static function text(string $id): string { return Runevel_Copy::text($id); }
    private static function slot(string $id): string
    {
        foreach (array('seo.seo_import.'=>'', 'seo.field.'=>'seo-field-', 'seo.action.'=>'seo-action-', 'seo.confirm.'=>'seo-confirm-') as $prefix=>$replacement) {
            if (str_starts_with($id,$prefix)) { return $replacement.substr($id,strlen($prefix)); }
        }
        return str_replace('.','-',$id);
    }
    private static function caption(string $id): string
    {
        return '<span data-runevel-copy="'.esc_attr($id).'">'.esc_html(self::text($id)).'</span>';
    }
    private static function control_attrs(string $id, string $suffix = ''): string
    {
        return ' data-runevel-slot="'.esc_attr(self::slot($id).$suffix).'" data-runevel-copy-aria-label="'.esc_attr($id).'" aria-label="'.esc_attr(self::text($id)).'"';
    }
    private static function status(string $id, string $role, string $suffix = '-status'): void
    {
        echo '<p role="'.esc_attr($role).'" data-runevel-slot="'.esc_attr(self::slot($id).$suffix).'">'.wp_kses_post(self::caption($id)).'</p>';
    }
    private static function error_id(WP_Error $error, string $operation): string
    {
        $data=$error->get_error_data(); $field=is_array($data)?($data['field']??''):'';
        if ($field==='approval') { return 'error.approval_required'; }
        if ($field==='no_fields') { return 'seo.seo_import.no_fields'; }
        if (($data['status']??null)===403) { return 'error.forbidden'; }
        if ($field==='preview') { return $operation==='apply'?'seo.error.version':'error.preview_unavailable'; }
        if ($field==='ownership') { return 'seo.reason.owner'; }
        if ($field==='ownership_changed') { return 'seo.reason.owner_changed'; }
        if (in_array($field,array('target_changed','source_changed','replay_changed'),true)) {
            return $operation==='rollback'?'seo.reason.rollback_conflict':'seo.state.conflict';
        }
        if (in_array($field,array('source_unavailable','source_table','source_read'),true)) { return 'error.read_unavailable'; }
        if (in_array($field,array('transaction','commit','write','batch','rollback_write'),true)) {
            return $operation==='rollback'?'error.rollback':'error.apply_unconfirmed';
        }
        return 'seo.error.validation';
    }
    private static function scalar(array $input, string $key): string { return is_string($input[$key] ?? null) ? $input[$key] : ''; }
    private static function route(string $token = ''): string
    {
        return add_query_arg(array('page'=>'runevel','view'=>'sources','runevel_import'=>$token),admin_url('admin.php')) . '#seo-import';
    }

    private static function remember(array $value): string
    {
        $token = bin2hex(random_bytes(24));
        $value['actor'] = get_current_user_id(); $value['blog'] = get_current_blog_id();
        if (!Runevel_Client_Options::set_transient(self::STATE . $token, $value, 10 * MINUTE_IN_SECONDS)) {
            wp_die(esc_html(self::text('error.file')), '', array('response'=>409));
        }
        return $token;
    }

    private static function state_payload(array $value): bool
    {
        if (!in_array($value['event'] ?? null, array('dry_run', 'preview', 'error', 'applied', 'unchanged', 'rolled_back'), true)
            || (isset($value['message_id']) && !is_string($value['message_id']))) { return false; }
        if (isset($value['data']) || isset($value['diff'])) {
            if (!Runevel_SEO_Import_Store::valid_diff($value['diff'] ?? null)
                || ($value['data'] ?? null) !== $value['diff']['source']) { return false; }
        } elseif (in_array($value['event'], array('dry_run', 'preview'), true)) { return false; }
        if (isset($value['preview'])) {
            if (!Runevel_SEO_Import_Store::valid_preview($value['preview'])
                || $value['preview']['blog_id'] !== get_current_blog_id()
                || $value['preview']['actor_id'] !== get_current_user_id()
                || $value['preview']['data'] !== ($value['data'] ?? null)
                || $value['preview']['diff'] !== ($value['diff'] ?? null)) { return false; }
        } elseif ($value['event'] === 'preview') { return false; }
        return true;
    }

    private static function state(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/D',$token)) { return null; }
        $value = Runevel_Client_Options::get_transient(self::STATE . $token);
        return is_array($value) && ($value['actor'] ?? null) === get_current_user_id()
            && ($value['blog'] ?? null) === get_current_blog_id() && self::state_payload($value) ? $value : null;
    }

    private static function source(array $input, mixed $file)
    {
        if (self::scalar($input,'mode') === 'native') {
            $text = self::scalar($input,'objects');
            if (strlen($text)>4096) { return Runevel_SEO_Import_Model::error('selection'); }
            $ids = array();
            foreach (preg_split('/[\s,;]+/',trim($text),-1,PREG_SPLIT_NO_EMPTY) as $entry) {
                if (!preg_match('/^(post|term):([1-9][0-9]*)$/D',$entry,$match)) { return Runevel_SEO_Import_Model::error('object'); }
                $ids[] = array('kind'=>$match[1],'id'=>$match[2]);
            }
            return Runevel_SEO_Import_Model::native_export(self::scalar($input,'vendor'),$ids);
        }
        if (!is_array($file) || ($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > Runevel_SEO_Import_Model::MAX_BYTES) {
            return Runevel_SEO_Import_Model::error('file');
        }
        $bytes = file_get_contents($file['tmp_name']);
        return is_string($bytes) ? Runevel_SEO_Import_Model::parse($bytes,self::scalar($input,'format'),
            self::scalar($input,'vendor'),self::scalar($input,'source_version')) : Runevel_SEO_Import_Model::error('file');
    }

    public static function handle(): void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
            return;
        }
        if (!current_user_can('runevel_manage_settings')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only an allowlisted action may select the nonce action.
        $requested = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        $action = Runevel_Site::legacy_client_action($requested);
        $operation = str_starts_with($action, 'navira_seo_import_') ? substr($action, strlen('navira_seo_import_')) : '';
        if (!in_array($operation, self::ACTIONS, true)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, $action)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $input = wp_unslash($_POST);
        foreach ($input as $key => $field_value) {
            if ($key === 'selected') {
                if (!is_array($field_value)) { wp_die(esc_html(self::text('seo.error.validation')), '', array('response'=>400)); }
                continue;
            }
            if (!is_string($field_value)) { wp_die(esc_html(self::text('seo.error.validation')), '', array('response'=>400)); }
        }
        $value = array('event'=>'error'); $error = null; $previous = null;
        if ($operation === 'dry_run') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- source() validates the PHP upload descriptor error, temporary path, is_uploaded_file() and byte limit before reading; this metadata array must not be sanitized as user text.
            $data = self::source($input, $_FILES['import_file'] ?? null);
            $diff = is_wp_error($data) ? $data : Runevel_SEO_Import_Model::dry_run($data);
            if (is_wp_error($diff)) { $error = $diff; }
            else { $value = array('event'=>'dry_run','data'=>$data,'diff'=>$diff); }
        } elseif ($operation === 'cancel') {
            $state = self::scalar($input, 'import_state');
            if (self::state($state) === null) {
                Runevel_Site::reject_request(Runevel_SEO_Import_Model::error('preview', 409));
                return;
            }
            Runevel_Client_Options::delete_transient(self::STATE . $state);
            wp_safe_redirect(self::route()); exit;
        } elseif ($operation === 'rollback') {
            $result = self::scalar($input,'confirmed') === '1'
                ? Runevel_SEO_Import_Store::rollback(self::scalar($input,'batch_id')) : Runevel_SEO_Import_Model::error('approval',403);
            if (is_wp_error($result)) { $error=$result; }
            else { $value = array('event'=>'rolled_back'); }
        } else {
            $previous = self::state(self::scalar($input,'import_state'));
            if ($previous === null) {
                Runevel_Site::reject_request(Runevel_SEO_Import_Model::error('preview', 409));
                return;
            }
            elseif ($operation === 'preview') {
                $selected = $input['selected'] ?? array(); $selection = array();
                if (!is_array($selected)) { $error=Runevel_SEO_Import_Model::error('selection'); }
                elseif (!$selected) { $error=Runevel_SEO_Import_Model::error('no_fields'); }
                else {
                    foreach ($selected as $index) {
                        if (!is_string($index) || !preg_match('/^(?:0|[1-9][0-9]*)$/D',$index)) { $error=Runevel_SEO_Import_Model::error('selection'); break; }
                        $selection[]=(int)$index;
                    }
                    if ($error === null) {
                        $preview=Runevel_SEO_Import_Store::preview($previous['data'],$selection);
                        if (is_wp_error($preview)) { $error=$preview; }
                        else { $value=array('event'=>'preview','data'=>$previous['data'],'diff'=>$preview['diff'],'preview'=>$preview); }
                    }
                }
            } else {
                $result = self::scalar($input,'confirmed') === '1' && isset($previous['preview']['token'])
                    ? Runevel_SEO_Import_Store::confirm($previous['preview']['token']) : Runevel_SEO_Import_Model::error('approval',403);
                if (is_wp_error($result)) { $error=$result; }
                else { $value=array('event'=>$result['state']); }
            }
        }
        if ($error !== null) {
            if (!in_array($operation, array('dry_run', 'preview'), true)
                || in_array((int) ($error->get_error_data()['status'] ?? 0), array(401, 403), true)) {
                Runevel_Site::reject_request($error);
                return;
            }
            $value=is_array($previous) ? array_intersect_key($previous,array('data'=>true,'diff'=>true)) : array();
            $value['event']='error'; $value['message_id']=self::error_id($error,$operation);
        }
        wp_safe_redirect(self::route(self::remember($value))); exit;
    }

    private static function form(string $action, string $token = ''): void
    {
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'" class="runevel-form runevel-seo-import-form">';
        echo '<input type="hidden" name="action" value="runevel_seo_import_'.esc_attr($action).'">';
        wp_nonce_field('navira_seo_import_'.$action);
        if ($token !== '') { echo '<input type="hidden" name="import_state" value="'.esc_attr($token).'">'; }
    }

    private static function submit(string $id, bool $primary = false): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<p data-runevel-slot="'.esc_attr(self::slot($id).'-action').'"><button class="button '.($primary?'button-primary':'').'"'.self::control_attrs($id).'>'.wp_kses_post(self::caption($id)).'</button></p></form>';
    }

    private static function label(string $id, string $for): void
    {
        echo '<label for="'.esc_attr($for).'" data-runevel-slot="'.esc_attr(self::slot($id).'-field').'">'.wp_kses_post(self::caption($id)).'</label>';
    }

    private static function vendors(string $id, bool $generic): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<select name="vendor" id="'.esc_attr($id).'"'.self::control_attrs('seo.field.source_plugin').'>';
        foreach (array_merge($generic?array('generic'=>'CSV / JSON'):array(),Runevel_SEO_Import_Model::vendor_names()) as $key=>$name) {
            echo '<option value="'.esc_attr($key).'">'.esc_html($name).'</option>';
        }
        echo '</select>';
    }

    private static function value($value, bool $literal = false): void
    {
        if (!$literal && ($value === null || $value === array())) { echo '<span data-runevel-copy="seo.option.inherit">'.esc_html(self::text('seo.option.inherit')).'</span>'; return; }
        if (is_string($value) || is_int($value) || is_float($value)) { echo '<span class="runevel-import-value">'.esc_html(str_replace('&', '&amp;', (string) (is_float($value) ? (string) wp_json_encode($value, JSON_PRESERVE_ZERO_FRACTION) : (string) $value))).'</span>'; return; }
        echo '<details><summary data-runevel-copy="common.technical_details">'.esc_html(self::text('common.technical_details')).'</summary><textarea class="runevel-import-value runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('common.technical_details')) . '">'.esc_textarea((string) wp_json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_AMP)).'</textarea></details>';
    }

    private static function fields(array $mapped, $fields): void
    {
        if ($mapped['domain'] === 'inherit' || !$fields) { self::value(null); return; }
        if (!is_array($fields) || !in_array($mapped['domain'],array('metadata','navigation'),true)) { self::value($fields); return; }
        $labels=array('title_template'=>'seo.field.title_template','description_template'=>'seo.field.description_template',
            'canonical'=>'seo.field.canonical','social_title_template'=>'seo.field.social_title','social_description_template'=>'seo.field.social_description',
            'social_image_id'=>'seo.field.social_image','social_image_alt'=>'seo.field.alt','indexing'=>'seo.field.robots',
            'primary_term'=>'seo.field.primary_term','primary_taxonomy'=>'seo.field.type');
        echo '<dl class="runevel-import-fields">';
        foreach (array_intersect_key($fields,$mapped['fields']) as $key=>$value) {
            $id=$labels[$key]??'common.technical_details';
            echo '<dt data-runevel-copy="'.esc_attr($id).'">'.esc_html(self::text($id)).'</dt><dd>';self::value($value);echo '</dd>';
        }
        echo '</dl>';
    }

    private static function proposed(array $row): void
    {
        $mapped=$row['target_value'];
        if ($mapped === null) { echo '<span data-runevel-copy="seo.seo_import.unmapped">'.esc_html(self::text('seo.seo_import.unmapped')).'</span>'; return; }
        self::fields($mapped,$mapped['fields']);
    }

    private static function cell(string $id): void
    {
        echo '<td><span class="runevel-import-mobile-caption" data-runevel-slot="'.esc_attr(self::slot($id).'-mobile-caption').'">'.wp_kses_post(self::caption($id)).'</span>';
    }

    public static function render(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only state selection requires manage-settings and state() validates the 48-hex token plus current actor/blog before any state is displayed.
        $can=current_user_can('runevel_manage_settings'); $raw_token=Runevel_Site::client_field(wp_unslash($_GET),'navira_import');
        $token=is_string($raw_token)?$raw_token:'';
        $state=$can?self::state($token):null;
        echo '<section class="runevel-section" id="seo-import" data-runevel-screen="sources/seo-import" data-runevel-section="seo-import">';
        echo '<h3 data-runevel-copy="seo.section.seo_migration">'.esc_html(self::text('seo.section.seo_migration')).'</h3>';
        if ($can) {
            echo '<p data-runevel-copy="seo.help.seo_migration">'.esc_html(self::text('seo.help.seo_migration')).'</p>';
            echo '<p data-runevel-slot="dry_run_note-help">'.wp_kses_post(self::caption('seo.seo_import.dry_run_note')).'</p>';
        }
        echo '<details class="runevel-import-format-help"><summary data-runevel-copy="common.technical_details">'.esc_html(self::text('common.technical_details')).'</summary>';
        echo '<p><code>UTF-8 · JSON / CSV · ≤ 1 ' . esc_html(Runevel_Copy::text('unit.megabyte')) . ' · ≤ 100 (object_kind, object_id)</code></p>';
        echo '<p><code>object_kind,object_id,source_field,source_value_json</code></p>';
        self::value(array('schema'=>'navira.seo-import.v1','vendor'=>'generic','source_version'=>Runevel_SEO_Import_Model::GENERIC_SOURCE_VERSION,
            'objects'=>array(array('kind'=>'post','id'=>'123','fields'=>array('title'=>'{title}'))),'options'=>(object)array()));
        echo '</details>';
        if (!$can) { echo '<p data-runevel-slot="readonly-status">'.wp_kses_post(self::caption('seo.state.readonly')).'</p></section>'; return; }
        if ($state !== null) {
            $event=$state['event'];
            $message=match($event){'applied'=>'common.saved','unchanged'=>'seo.impact.no_changes','rolled_back'=>'seo.state.rolled_back',default=>null};
            if ($message !== null) { self::status($message,'status'); }
            if ($event==='error') {
                // Legacy transient text is not reused across locales; require a new preview.
                self::status($state['message_id']??'error.preview_unavailable','alert');
            }
        }
        if (isset($state['diff'])) {
            $diff=$state['diff'];
            $selecting=!isset($state['preview']);
            echo '<dl><dt data-runevel-slot="seo-field-source_plugin-field">'.wp_kses_post(self::caption('seo.field.source_plugin')).'</dt><dd><code>'.esc_html(str_replace('&', '&amp;', (string) ($diff['source']['vendor']))).'</code></dd>';
            echo '<dt data-runevel-slot="source_version-field">'.wp_kses_post(self::caption('seo.seo_import.source_version')).'</dt><dd><code>'.esc_html(str_replace('&', '&amp;', (string) ($diff['source']['source_version']))).'</code></dd></dl>';
            if ($diff['source']['vendor']!=='generic' && !$diff['compatibility_certified']) { self::status('seo.seo_import.version_unknown','note','-error'); }
            if ($selecting) { self::form('preview',$token); }
            else { echo '<p data-runevel-copy="common.selected" data-runevel-params="'.esc_attr(wp_json_encode(array('count'=>count($state['preview']['selection'])))).'">'.esc_html(Runevel_Copy::text('common.selected',array('count'=>count($state['preview']['selection'])))).'</p>'; }
            echo '<div class="runevel-table-wrap"><table class="widefat striped runevel-import-table"><thead><tr>';
            foreach (array('seo.seo_import.source_object','seo.field.source_field','seo.seo_import.source_value','seo.field.before','seo.seo_import.target_value','seo.seo_import.mapping_state') as $id) {
                echo '<th scope="col" data-runevel-slot="'.esc_attr(self::slot($id).'-table-heading').'">'.wp_kses_post(self::caption($id)).'</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($diff['rows'] as $index=>$row) {
                echo '<tr>'; self::cell('seo.seo_import.source_object');
                if ($selecting && $row['state']==='understood') {
                    echo '<label><input type="checkbox" name="selected[]" value="'.esc_attr((string)$index).'"> <code>'.esc_html($row['kind'].':'.$row['id']).'</code></label>';
                } else {
                    if (!$selecting) { echo '<input type="checkbox" disabled'.(in_array($index,$state['preview']['selection'],true)?' checked':'').' aria-label="'.esc_attr(self::text('seo.graph.selected_set')).'"> '; }
                    echo '<code>'.esc_html($row['kind'].':'.$row['id']).'</code>';
                }
                echo '</td>';self::cell('seo.field.source_field');echo '<code>'.esc_html(str_replace('&', '&amp;', (string) ($row['source_field']))).'</code></td>';self::cell('seo.seo_import.source_value');self::value($row['source_value'], true);
                echo '</td>';self::cell('seo.field.before');if ($row['target_value']!==null) { self::fields($row['target_value'],$row['current_target_value']); } else { self::value($row['current_target_value']); } echo '</td>';self::cell('seo.seo_import.target_value');self::proposed($row);
                $id='seo.seo_import.'.match($row['state']){'understood'=>'known','conflict'=>'conflict',default=>'unmapped'};
                echo '</td>';self::cell('seo.seo_import.mapping_state');echo '<span data-runevel-slot="'.esc_attr(self::slot($id).'-option').'">'.wp_kses_post(self::caption($id)).'</span>';
                $reason=($row['reason']??'')==='manual_override'?'seo.seo_import.manual_conflict':(str_contains($row['reason']??'','unknown_macro')?'seo.seo_import.unknown_macro':null);
                if($reason!==null){self::status($reason,'note','-error');}
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
            if($selecting){
                echo '<p><a href="'.esc_url(add_query_arg(array('page'=>'runevel','view'=>'settings'),admin_url('admin.php')).'#runevel-seo-owner').'" data-runevel-copy="seo.navigation_editor.open_ownership">'.esc_html(self::text('seo.navigation_editor.open_ownership')).'</a></p>';
                self::submit('seo.action.preview',true);
            } elseif(isset($state['preview'])) {
                self::form('apply',$token);
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                echo '<p><label data-runevel-slot="seo-confirm-apply-dialog"><input type="checkbox" name="confirmed" value="1" required'.self::control_attrs('seo.confirm.apply','-aria').'> '.wp_kses_post(self::caption('seo.confirm.apply')).'</label></p>';
                self::submit('seo.action.apply',true);
            }
            self::form('cancel',$token);self::submit('seo.action.cancel');
        } else {
            self::form('dry_run');echo '<input type="hidden" name="mode" value="file">';
            echo '<div class="runevel-file-control">';self::label('seo.field.import_file','runevel-import-file');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<label for="runevel-import-file" class="button runevel-file-picker"><span data-runevel-copy="action.choose_file">'.esc_html(self::text('action.choose_file')).'</span><input type="file" id="runevel-import-file" name="import_file" accept=".json,.csv" aria-describedby="runevel-import-file-name" required'.self::control_attrs('seo.field.import_file').'></label>';
            echo '<span id="runevel-import-file-name" class="runevel-file-name" data-runevel-copy="common.none" role="status" aria-live="polite">'.esc_html(self::text('common.none')).'</span></div>';
            echo '<p>';self::label('field.file_format','runevel-import-format');echo '<select name="format" id="runevel-import-format"><option value="json">JSON</option><option value="csv_comma">CSV (,)</option><option value="csv_semicolon">CSV (;)</option></select></p>';
            echo '<p>';self::label('seo.field.source_plugin','runevel-import-file-vendor');self::vendors('runevel-import-file-vendor',true);echo '</p>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<p>';self::label('seo.seo_import.source_version','runevel-import-version');echo '<input type="text" id="runevel-import-version" name="source_version" value="'.esc_attr(Runevel_SEO_Import_Model::GENERIC_SOURCE_VERSION).'" maxlength="64" required'.self::control_attrs('seo.seo_import.source_version').'></p>';
            self::submit('seo.seo_import.dry_run',true);
            self::form('dry_run');echo '<input type="hidden" name="mode" value="native">';
            echo '<p>';self::label('seo.field.source_plugin','runevel-import-native-vendor');self::vendors('runevel-import-native-vendor',false);echo '</p>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<p>';self::label('seo.seo_import.source_object','runevel-import-objects');echo '<textarea id="runevel-import-objects" name="objects" rows="3" maxlength="4096" placeholder="post:123, term:456" required'.self::control_attrs('seo.seo_import.source_object').'></textarea></p>';
            self::submit('seo.seo_import.dry_run');
        }
        $history = Runevel_SEO_Import_Store::history();
        if (is_wp_error($history)) {
            echo '<p class="runevel-state" role="alert" data-runevel-copy="error.read_unavailable">'.esc_html(self::text('error.read_unavailable')).'</p></section>';
            return;
        }
        foreach ($history as $batch) {
            if ($batch['state']!=='applied') { continue; }
            self::form('rollback');echo '<input type="hidden" name="batch_id" value="'.esc_attr($batch['id']).'">';
            $date=Runevel_Format::date_time($batch['created_at'],Runevel_Format::display_timezone());
            echo '<p>'.wp_kses_post(self::caption('field.date')).': <time datetime="'.esc_attr($batch['created_at']).'">'
                .esc_html($date['table_date'].', '.$date['time'].' '.$date['timezone']).'</time></p>';
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
            echo '<p><label data-runevel-slot="seo-confirm-rollback-dialog"><input type="checkbox" name="confirmed" value="1" required'.self::control_attrs('seo.confirm.rollback','-aria').'> '.wp_kses_post(self::caption('seo.confirm.rollback')).'</label></p>';
            self::submit('seo.action.rollback');
        }
        echo '</section>';
    }
}
