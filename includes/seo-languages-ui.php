<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Settings language maps expose data and approval, never an automatic content translator. */
final class Runevel_Languages_UI
{
    private const FLASH='navira_languages_ui_';
    public static function register():void
    {
        foreach(array('preview','approve','apply','rollback') as $action){Runevel_Site::register_client_action('admin_post_runevel_languages_'.$action,array(__CLASS__,'handle'));}
        add_action('admin_enqueue_scripts',array(__CLASS__,'assets'));
    }
    public static function assets():void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if(isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'settings'){
            wp_enqueue_script('runevel-languages-editor',RUNEVEL_URL.'assets/runevel-languages-editor.js',array(),RUNEVEL_VERSION,true);
        }
    }
    private static function caption(string $id):string
    {
        return '<span data-runevel-copy="'.esc_attr($id).'">'.esc_html(Runevel_Copy::text($id)).'</span>';
    }
    private static function object(string $value)
    {
        if(preg_match('/^(post|term):([1-9][0-9]{0,18}):([a-z0-9_-]{0,32})$/D',$value,$m)!==1){
            return Runevel_Languages_Model::error('missing',404);
        }
        $id=filter_var($m[2],FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
        if(!is_int($id)||($m[1]==='post')!==($m[3]==='')){return Runevel_Languages_Model::error('missing',404);}
        return array('kind'=>$m[1],'id'=>$id,'taxonomy'=>$m[3]);
    }
    private static function integer($value):?int
    {
        if(!is_string($value)||preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)!==1){return null;}
        $number=filter_var($value,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>0)));
        return is_int($number)?$number:null;
    }

    private static function input_url(string $value): ?string
    {
        if ($value === '') { return ''; }
        if (strlen($value) > 4096 || preg_match('/[\x00-\x20\x7f<>]/', $value)) { return null; }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', array('http', 'https'), true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) { return null; }
        return esc_url_raw($value, array('http', 'https')) === $value ? $value : null;
    }

    private static function post_string(string $key, int $limit): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only the nonce-verified form handler calls this typed reader.
        if (!isset($_POST[$key])) { return ''; }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each caller checks the field against its command, identifier, flag or URL contract before use.
        $value = is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : null;
        return is_string($value) && strlen($value) <= $limit && preg_match('//u', $value) === 1 ? $value : null;
    }

    private static function selected_object(): ?string
    {
        $selected = self::post_string('selected_object', 57);
        if ($selected === '' || $selected === null) { return $selected; }
        $object = self::object($selected);
        if (is_wp_error($object)) { return null; }
        if ($object['kind'] === 'post') {
            $post = get_post($object['id']);
            return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
                && is_post_type_viewable($post->post_type) && current_user_can('read_post', $post->ID) ? $selected : null;
        }
        $term = get_term($object['id'], $object['taxonomy']);
        $taxonomy = get_taxonomy($object['taxonomy']);
        return $term instanceof WP_Term && $taxonomy && $taxonomy->public ? $selected : null;
    }
    public static function handle():void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Select an allowlisted action before reading its nonce.
        $requested = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        $hook_action = Runevel_Site::legacy_client_action($requested);
        $action = str_starts_with($hook_action, 'navira_languages_') ? substr($hook_action, strlen('navira_languages_')) : '';
        if (!in_array($action, array('preview', 'approve', 'apply', 'rollback'), true)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_languages_' . $action)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $blog = self::integer(self::post_string('blog_id', 10));
        $version = self::integer(self::post_string('version', 10));
        $allowed = $blog === null ? Runevel_Languages_Model::error('site', 403) : Runevel_Languages_Model::authorize($blog);
        if (is_wp_error($allowed)) {
            wp_die(esc_html($allowed->get_error_message()), '', array('response' => 403));
            return;
        }
        $object = self::selected_object();
        $token = self::post_string('token', 48);
        $batch = self::post_string('batch_id', 48);
        $confirmed = self::post_string('confirmed', 1);
        $reciprocal = self::post_string('reciprocal', 1);
        $default = self::post_string('default_url', 4096);
        $default_url = $default === null ? null : self::input_url($default);
        if ($object === null || $token === null || $batch === null || !in_array($confirmed, array('', '1'), true)
            || !in_array($reciprocal, array('', '1'), true) || $default_url === null || $version === null
            || (in_array($action, array('approve', 'apply'), true) && preg_match('/^[a-f0-9]{48}$/D', $token) !== 1)
            || ($action === 'rollback' && preg_match('/^[a-f0-9]{48}$/D', $batch) !== 1)) {
            wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response'=>400));
            return;
        }
        $result=null;$preview_token='';
        if($action==='preview'){
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bounded list and each field are validated before the store reads them.
            $rows=array();$input=isset($_POST['rows']) && is_array($_POST['rows']) ? wp_unslash($_POST['rows']) : null;
            if(!is_array($input)||count($input)>32){$result=Runevel_Languages_Model::error('limit',400);}
            else{foreach($input as $row){
                if(!is_array($row)||array_diff(array_keys($row),array('object','locale','url'))
                    ||!is_string($row['object']??null)||strlen($row['object'])>57
                    ||!is_string($row['locale']??null)||strlen($row['locale'])>64
                    ||!is_string($row['url']??null)){$result=Runevel_Languages_Model::error('locale',400);break;}
                if($row['object']===''&&$row['locale']===''&&$row['url']===''){continue;}
                $target=self::object($row['object']);
                $locale=Runevel_Languages_Model::locale($row['locale']);
                $url=self::input_url($row['url']);
                if(is_wp_error($target)){$result=$target;break;}
                if(is_wp_error($locale)||$url===null||$url===''){$result=Runevel_Languages_Model::error('locale',400);break;}
                $rows[]=array_merge(array('blog_id'=>$blog),$target,array('locale'=>$locale,'url'=>$url));
            }}
            if($result===null){$result=Runevel_Languages_Store::preview($blog,$version,$rows,$default_url,$reciprocal==='1');}
            if(is_array($result)){$preview_token=$result['token'];}
        }elseif($action==='approve'){$result=Runevel_Languages_Store::approve($token,$confirmed==='1');$preview_token=$token;}
        elseif($action==='apply'){$result=Runevel_Languages_Store::apply($token);}
        else{$result=Runevel_Languages_Store::rollback($blog,$version,$batch,$confirmed==='1');}
        if (is_wp_error($result) && ($action !== 'preview'
            || in_array((int) ($result->get_error_data()['status'] ?? 0), array(401, 403), true))) {
            Runevel_Site::reject_request($result);
            return;
        }
        $flash=bin2hex(random_bytes(24));$message=is_wp_error($result)?$result->get_error_message()
            :Runevel_Copy::text($action==='rollback'?'seo.state.rolled_back':($action==='apply'?'common.saved':'seo.languages.reciprocal'));
        Runevel_Client_Options::set_transient(self::FLASH.$flash,array('actor_id'=>get_current_user_id(),'blog_id'=>get_current_blog_id(),
            'message'=>$message,'error'=>is_wp_error($result),'preview_token'=>$preview_token),600);
        wp_safe_redirect(add_query_arg(array('page'=>'runevel','view'=>'settings','runevel_languages_ui'=>$flash,
            'runevel_languages_object'=>$object),admin_url('admin.php')).'#runevel-languages');exit;
    }
    private static function form(string $action,int $version,string $selected):void
    {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="runevel-languages-form">'
            .'<input type="hidden" name="action" value="runevel_languages_'.esc_attr($action).'">'
            .'<input type="hidden" name="blog_id" value="'.(int)get_current_blog_id().'">'
            .'<input type="hidden" name="version" value="'.esc_attr((string) $version).'">'
            .'<input type="hidden" name="selected_object" value="'.esc_attr($selected).'">';
        wp_nonce_field('navira_languages_'.$action);
        echo '<p class="runevel-languages-loading" role="status" aria-live="polite" hidden>'.wp_kses_post(self::caption('common.loading')).'</p>';
    }
    private static function options(array $objects,string $selected):void
    {
        echo '<option value="">'.esc_html(Runevel_Copy::text('seo.languages.translation_missing')).'</option>';
        foreach($objects as $key=>$item){echo '<option value="'.esc_attr($key).'" data-url="'.esc_attr(str_replace('&', '&amp;', (string) ($item['url']))).'"'.selected($key,$selected,false).'>'
            .esc_html(str_replace('&', '&amp;', (string) ($item['title'].' · '.$key))).'</option>';}
    }
    private static function row(array $objects,array $row,int $index):void
    {
        $object=($row['kind']??'post').':'.($row['id']??0).':'.($row['taxonomy']??'');
        if(!isset($objects[$object])){$object='';}
        echo '<div class="runevel-languages-row"><label>'.wp_kses_post(self::caption('field.object_id'))
            .'<select name="rows['.esc_attr((string) $index).'][object]" data-language-object>';self::options($objects,$object);echo '</select></label>';
        echo '<label>'.wp_kses_post(self::caption('seo.languages.language_code')).'<input name="rows['.esc_attr((string) $index).'][locale]" type="text" maxlength="64" value="'.esc_attr($row['locale']??'').'"></label>';
        echo '<label>'.wp_kses_post(self::caption('seo.field.translation_url')).'<input name="rows['.esc_attr((string) $index).'][url]" data-language-url type="url" maxlength="4096" value="'.esc_attr(str_replace('&', '&amp;', (string) ($row['url']??''))).'"></label></div>';
    }
    public static function render():void
    {
        if(!current_user_can('runevel_read')){return;}
        $can=!is_wp_error(Runevel_Languages_Model::authorize(get_current_blog_id()));$record=Runevel_Languages_Store::read();
        echo '<section id="runevel-languages" class="runevel-languages-editor" data-runevel-screen="settings" data-runevel-slot="languages">'
            .'<h2>'.wp_kses_post(self::caption('seo.languages.content_language')).'</h2>';
        if($can){echo '<p>'.wp_kses_post(self::caption('seo.languages.language_help')).'</p>';}
        echo '<dl class="runevel-settings"><div><dt>'.wp_kses_post(self::caption('seo.languages.site_scope')).'</dt><dd><code>blog_id='.(int)get_current_blog_id().'</code> · '.esc_html((string)get_option('home')).'</dd></div>';
        $integration=Runevel_Languages_Model::integration();echo '<div><dt>'.wp_kses_post(self::caption('field.source')).'</dt><dd>';
        if($integration['name']==='manual'){echo wp_kses_post(self::caption('seo.integrations.not_configured'));}
        else{echo '<code>'.esc_html($integration['name'].' '.$integration['version']).'</code>';}
        echo '</dd></div></dl>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only opaque flash key: only a string matching 48 hex characters is read, and the stored actor/blog must match below.
        $raw_flash_key=Runevel_Site::client_field(wp_unslash($_GET),'navira_languages_ui');
        $flash_key=is_string($raw_flash_key)?$raw_flash_key:'';$flash=preg_match('/^[a-f0-9]{48}$/D',$flash_key)?Runevel_Client_Options::get_transient(self::FLASH.$flash_key):null;
        if(is_array($flash)&&($flash['actor_id']??null)===get_current_user_id()&&($flash['blog_id']??null)===get_current_blog_id()
            &&is_string($flash['message']??null)&&is_bool($flash['error']??null)&&is_string($flash['preview_token']??null)){
            echo '<p class="notice '.(!empty($flash['error'])?'notice-error':'notice-success').'" role="'.(!empty($flash['error'])?'alert':'status').'">'.esc_html($flash['message']).'</p>';
        }else{$flash=null;}
        if(is_wp_error($record)){echo '<p role="alert">'.esc_html($record->get_error_message()).'</p></section>';return;}
        echo '<h3>'.wp_kses_post(self::caption('seo.languages.translation_pair')).'</h3>';
        if(!$record['groups']){echo '<p>'.wp_kses_post(self::caption('seo.state.empty')).'</p>';}else{
            echo '<div class="runevel-languages-table-scroll" tabindex="0" aria-label="'.esc_attr(Runevel_Copy::text('seo.languages.translation_pair')).'"><table class="widefat striped"><thead><tr><th>'.wp_kses_post(self::caption('seo.languages.language_code')).'</th><th>'.wp_kses_post(self::caption('seo.field.canonical')).'</th></tr></thead><tbody>';
            foreach($record['groups'] as $group){foreach($group['rows'] as $row){echo '<tr><td>'.esc_html($row['locale']).'</td><td><a href="'.esc_url(str_replace('&', '&amp;', (string) ($row['url']))).'">'.esc_html(str_replace('&', '&amp;', (string) ($row['url']))).'</a></td></tr>';}
                if($group['x_default']!==''){echo '<tr><td><code>x-default</code></td><td>'.esc_html(str_replace('&', '&amp;', (string) ($group['x_default']))).'</td></tr>';}}
            echo '</tbody></table></div>';
        }
        if(!$can){echo '<p>'.wp_kses_post(self::caption('seo.state.readonly')).'</p></section>';return;}
        $objects=array();$types=get_post_types(array('public'=>true),'names');
        $objects_query=Runevel_Languages_Model::query_all_languages(array('post_type'=>array_values($types),'post_status'=>'publish','posts_per_page'=>100,'no_found_rows'=>true,'ignore_sticky_posts'=>true,'orderby'=>'ID','order'=>'ASC'));
        if(is_wp_error($objects_query)){echo '<p role="alert">'.esc_html($objects_query->get_error_message()).'</p></section>';return;}
        foreach($objects_query->posts as $post){
            if($post->post_password===''){$objects['post:'.$post->ID.':']=array('title'=>$post->post_title,'url'=>(string)get_permalink($post));}}
        $taxonomies=get_taxonomies(array('public'=>true),'names');$terms=$taxonomies?get_terms(array('taxonomy'=>array_values($taxonomies),'hide_empty'=>false,'number'=>100)):array();
        if(is_array($terms)){foreach($terms as $term){$url=get_term_link($term);if(!is_wp_error($url)){$objects['term:'.$term->term_id.':'.$term->taxonomy]=array('title'=>$term->name,'url'=>$url);}}}
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only selector must match a loaded public post/term ID; unknown or non-string input uses the existing first-object fallback.
        $raw_selected=Runevel_Site::client_field(wp_unslash($_GET),'navira_languages_object');
        $selected=is_string($raw_selected)?$raw_selected:'';if(!isset($objects[$selected])){$selected=(string)array_key_first($objects);}
        echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" class="runevel-languages-select"><input type="hidden" name="page" value="runevel"><input type="hidden" name="view" value="settings">'
            .'<label>'.wp_kses_post(self::caption('field.object_id')).'<select name="runevel_languages_object">';self::options($objects,$selected);echo '</select></label><button class="button">'.wp_kses_post(self::caption('seo.action.preview')).'</button></form>';
        $object=self::object($selected);$rows=array();$default_url=null;
        if(!is_wp_error($object)){$discovered=Runevel_Languages_Model::discover($object['kind'],$object['id'],$object['taxonomy']);
            if(is_wp_error($discovered)){echo '<p role="alert">'.esc_html($discovered->get_error_message()).'</p>';}
            else{$rows=$discovered;}}
        if(!is_wp_error($object)){$old=Runevel_Languages_Store::group($object['kind'],$object['id'],$object['taxonomy']);if($old){$rows=$old['rows'];$default_url=$old['x_default'];}}
        if(!$rows){echo '<p>'.wp_kses_post(self::caption('seo.languages.translation_missing')).'</p>';}
        if(!$rows&&!is_wp_error($object)){$rows=array(array_merge($object,array('url'=>$objects[$selected]['url'],'locale'=>'')));}
        while(count($rows)<2){$rows[]=array('locale'=>'','url'=>'');}
        self::form('preview',$record['version'],$selected);echo '<div data-language-rows>';
        foreach($rows as $index=>$row){self::row($objects,$row,$index);}echo '</div>';
        echo '<button type="button" class="button" data-language-add>'.wp_kses_post(self::caption('seo.languages.add_translation')).'</button>';
        echo '<label>'.wp_kses_post(self::caption('seo.field.default_url')).'<input name="default_url" type="url" maxlength="4096" value="'.esc_attr(str_replace('&', '&amp;', (string) ($default_url??($rows[0]['url']??'')))).'"></label><p>'.wp_kses_post(self::caption('seo.languages.default_help')).'</p>';
        echo '<label><input type="checkbox" name="reciprocal" value="1" required> '.wp_kses_post(self::caption('seo.languages.reciprocal')).'</label><button type="submit" class="button button-primary">'.wp_kses_post(self::caption('seo.action.preview')).'</button></form>';
        if($flash&&!empty($flash['preview_token'])){$preview=Runevel_Languages_Store::preview_view($flash['preview_token']);
            if(!is_wp_error($preview)){echo '<div class="runevel-languages-preview"><h3>'.wp_kses_post(self::caption('seo.languages.reciprocal')).'</h3><ul>';
                foreach($preview['group']['rows'] as $row){echo '<li>'.esc_html(str_replace('&', '&amp;', (string) ($row['locale'].' · '.$row['url']))).'</li>';}echo '</ul>';
                echo '<dl class="runevel-settings"><div><dt>'.wp_kses_post(self::caption('seo.field.default_url')).' <code>x-default</code></dt><dd>'
                    .esc_html($preview['group']['x_default']!==''?$preview['group']['x_default']:Runevel_Copy::text('seo.languages.translation_missing')).'</dd></div></dl>';
                $action=$preview['approved']?'apply':'approve';self::form($action,$record['version'],$selected);echo '<input type="hidden" name="token" value="'.esc_attr($flash['preview_token']).'">';
                if(!$preview['approved']){echo '<label><input type="checkbox" name="confirmed" value="1" required> '.wp_kses_post(self::caption('seo.confirm.apply')).'</label>';}
                echo '<button type="submit" class="button button-primary">'.wp_kses_post(self::caption($preview['approved']?'seo.action.apply':'seo.action.approve')).'</button></form></div>';}}
        $batch=end($record['history']);if(is_array($batch)&&($batch['state']??'')==='applied'){
            self::form('rollback',$record['version'],$selected);echo '<input type="hidden" name="batch_id" value="'.esc_attr($record['last_batch']).'">'
                .'<label><input type="checkbox" name="confirmed" value="1" required> '.wp_kses_post(self::caption('seo.confirm.rollback')).'</label><button class="button">'.wp_kses_post(self::caption('seo.action.rollback')).'</button></form>';}
        echo '</section>';
    }
}
