<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

final class Runevel_Drafts_UI
{
    public static function register(): void { add_action('admin_enqueue_scripts',array(__CLASS__,'assets')); }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'plans') {
            wp_enqueue_style('runevel-drafts',RUNEVEL_URL.'assets/runevel-drafts.css',array(),RUNEVEL_VERSION);
            wp_enqueue_script('runevel-drafts',RUNEVEL_URL.'assets/runevel-drafts-editor.js',array(),RUNEVEL_VERSION,true);
        }
    }
    public static function caption(string $key): string { return Runevel_Connections_UI::caption($key); }
    public static function slot(string $key): string
    {
        return str_starts_with($key,'seo.ai_drafts.')?substr($key,strlen('seo.ai_drafts.')):Runevel_Connections_UI::slot($key);
    }
    private static function attrs(string $key,?string $caption_key=null): string
    {
        $caption_key ??= $key;
        return ' data-runevel-slot="'.esc_attr(self::slot($key)).'" data-runevel-copy-aria-label="'.esc_attr($caption_key).'" aria-label="'.esc_attr(Runevel_Copy::text($caption_key)).'"';
    }
    public static function status(string $key,string $slot,string $role='status'): void
    {
        echo '<p role="'.esc_attr($role).'" data-runevel-slot="'.esc_attr($slot).'">'.wp_kses_post(self::caption($key)).'</p>';
    }
    private static function hidden(string $name,string|int $value): void { echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr((string)$value).'">'; }
    private static function start(string $command): void
    {
        echo '<form class="runevel-drafts-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        self::hidden('action','runevel_drafts');self::hidden('command',$command);self::hidden('blog_id',get_current_blog_id());
        wp_nonce_field('navira_drafts_'.$command);
    }
    private static function finish(string $key): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<div data-runevel-slot="'.esc_attr(self::slot($key).'-action').'"><button class="button button-primary" type="submit"'.self::attrs($key).'>'.wp_kses_post(self::caption($key)).'</button></div>';
        echo '<p role="status" data-runevel-slot="loading-status" hidden>'.wp_kses_post(self::caption('common.loading')).'</p></form>';
    }
    private static function field(string $name,string $key,string $value='',string $type='text',string $extra=''): void
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs() escapes every attribute; all private field extra arguments are literal control attributes.
        echo '<label data-runevel-slot="'.esc_attr(self::slot($key).'-field').'">'.wp_kses_post(self::caption($key)).'<input type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr(str_replace('&', '&amp;', (string) ($value))).'"'.self::attrs($key).' '.$extra.'></label>';
    }
    private static function check(string $name,string $key,bool $checked=false,?string $caption_key=null): void
    {
        $caption_key ??= $key;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<label class="runevel-drafts-choice" data-runevel-slot="'.esc_attr(self::slot($key).'-checkbox').'"><input type="checkbox" name="'.esc_attr($name).'" value="1"'.checked($checked,true,false).self::attrs($key,$caption_key).'>'.wp_kses_post(self::caption($caption_key)).'</label>';
    }
    private static function mode(string $name,string $value): void
    {
        echo '<label>'.wp_kses_post(self::caption('field.mode')).'<select name="'.esc_attr($name).'">';
        foreach (array('local','https') as $mode) { echo '<option value="'.esc_attr((string) $mode).'"'.selected($value,$mode,false).'>'.esc_html($mode).'</option>'; }
        echo '</select></label>';
    }
    private static function value(string $key,$value): void
    {
        $text=$value===null?Runevel_Copy::text('common.unknown'):(is_array($value)?implode("\n",$value):(string)$value);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<div><dt data-runevel-slot="'.esc_attr(self::slot($key).'-field').'">'.wp_kses_post(self::caption($key)).'</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) ($text)) === 1 ? ' class="runevel-literal-text"' : '') . self::attrs($key) . '>'.esc_html(str_replace('&', '&amp;', (string) ($text))).'</dd></div>';
    }
    private static function money(?int $minor,string $currency): ?string
    {
        if ($minor===null) { return null; }
        if ($currency==='') { return (string)$minor; }
        return Runevel_Format::money_minor($minor,$currency);
    }
    private static function amount(?int $minor,string $currency): string
    {
        if ($minor===null) { return ''; }
        $value=Runevel_Currency_Amount::from_minor($minor,$currency===''?'USD':$currency);
        return $value===null?'':$value->major_units();
    }
    private static function configuration(array $v): void
    {
        $c=$v['config'];
        echo '<details class="runevel-drafts-panel"'.($c===array()?' open':'').'><summary>'.wp_kses_post(self::caption('action.save_settings')).'</summary>';
        self::start('configure');self::hidden('version',$v['version']);
        self::mode('mode',$c['mode']??'local');
        echo '<label>'.wp_kses_post(self::caption('common.technical_details')).' <code>protocol</code>'.'<select name="protocol">';
        foreach (array('native_json','chat_completions','provider_chat_completions') as $protocol) { echo '<option value="'.esc_attr((string) $protocol).'"'.selected($c['protocol']??'native_json',$protocol,false).'>'.esc_html((string) $protocol).'</option>'; }echo '</select></label>';
        self::field('endpoint','seo.field.endpoint',$c['endpoint']??'','url','required maxlength="2048"');
        self::field('model','seo.field.model',$c['model']??'','text','required maxlength="191"');
        echo '<details'.(($c['protocol']??'')==='provider_chat_completions'?' open':'').'><summary>'.wp_kses_post(self::caption('seo.ai_drafts.provider_pricing')).'</summary><div class="runevel-drafts-fields">';
        echo '<label>'.wp_kses_post(self::caption('seo.ai_drafts.provider')).'<select name="provider">';
        $services = array('openai'=>'OpenAI','deepseek'=>'DeepSeek','yandex'=>'Yandex AI Studio','cloudru'=>'Cloud.ru');
        $market = Runevel_Market_Profile::current();
        $offered = match($market) { 'ALL'=>array_keys($services), 'RU'=>array('openai','yandex','cloudru'), 'CN'=>array('deepseek','openai'), default=>array('openai','deepseek') };
        if (isset($services[$c['provider'] ?? ''])) { $offered[] = $c['provider']; }
        foreach (array_unique($offered) as $id) { echo '<option value="'.esc_attr((string) $id).'"'.selected($c['provider']??$offered[0],$id,false).'>'.esc_html($services[$id]).'</option>'; }echo '</select></label>';
        $pricing=$c['pricing']??array();
        self::field('input_price','seo.ai_drafts.input_price',isset($pricing['input_micros_per_million'])?rtrim(rtrim(number_format($pricing['input_micros_per_million']/1000000,6,'.',''),'0'),'.'):'','number','min="0.000001" max="10000" step="0.000001"');
        if (in_array('deepseek',$offered,true)) {
            self::field('cached_input_price','seo.market.ai.cached_price',isset($pricing['cached_input_micros_per_million'])?rtrim(rtrim(number_format($pricing['cached_input_micros_per_million']/1000000,6,'.',''),'0'),'.'):'','number','min="0.000001" max="10000" step="0.000001"');
        }
        self::field('output_price','seo.ai_drafts.output_price',isset($pricing['output_micros_per_million'])?rtrim(rtrim(number_format($pricing['output_micros_per_million']/1000000,6,'.',''),'0'),'.'):'','number','min="0.000001" max="10000" step="0.000001"');
        self::field('max_input_tokens','seo.ai_drafts.input_limit',(string)($pricing['max_input_tokens']??6000),'number','min="2048" max="1000000" step="1"');
        self::field('max_output_tokens','seo.ai_drafts.output_limit',(string)($pricing['max_output_tokens']??4096),'number','min="1" max="131072" step="1"');
        echo '<p>'.wp_kses_post(self::caption('seo.ai_drafts.pricing_help')).'</p></div></details>';
        echo '<fieldset><legend>'.wp_kses_post(self::caption('seo.field.key')).'</legend>';
        self::field('key','seo.field.key','','password','autocomplete="new-password" maxlength="4096"');
        self::check('revoke_key','seo.integrations.revoke_confirm');echo '</fieldset><fieldset><legend>'.wp_kses_post(self::caption('seo.field.permissions')).' <code>vision</code></legend>';
        if (($c['protocol']??'')==='provider_chat_completions') { echo '<p>'.wp_kses_post(self::caption('seo.ai_drafts.no_vision')).'</p>'; }
        else { self::check('vision','action.confirm',!empty($c['vision'])); }echo '</fieldset>';
        echo '<fieldset><legend>'.wp_kses_post(self::caption('seo.connections.access_scope')).'</legend>';
        foreach (array('approved_facts'=>'seo.field.approved_facts','selected_content'=>'seo.field.content','evidence_refs'=>'seo.ai_drafts.evidence','constraints'=>'seo.ai_drafts.draft_requirements') as $field=>$key) {
            echo '<label class="runevel-drafts-choice"><input type="checkbox" name="allowed_fields[]" value="'.esc_attr((string) $field).'"'.checked(in_array($field,$c['allowed_fields']??array(),true),true,false).'>'.wp_kses_post(self::caption($key)).'</label>';
        }echo '</fieldset>';
        echo '<div class="runevel-drafts-grid">';
        self::field('budget_amount','seo.field.budget',self::amount($c['budget_minor']??0,$c['currency']??''),'number','min="0" max="1000000000" step="any" required');
        self::field('currency','seo.ai_drafts.currency',$c['currency']??'','text','maxlength="3" pattern="[A-Z]{3}"');
        echo '</div><p>'.wp_kses_post(self::caption('seo.ai_drafts.budget_help')).'</p><fieldset><legend>'.wp_kses_post(self::caption('seo.ai_drafts.cost')).'</legend>';
        self::field('cost_amount','seo.ai_drafts.cost',self::amount($c['cost_minor']??null,$c['currency']??''),'number','min="0" max="1000000000" step="any"');
        self::check('cost_confirmed','action.confirm',!empty($c['cost_confirmed']));echo '</fieldset>';
        echo '<details><summary>'.wp_kses_post(self::caption('common.technical_details')).'</summary><p>'.wp_kses_post(self::caption('field.unit')).' <code>currency_minor_unit: budget_minor / cost_minor / image_cost_minor</code></p></details>';
        self::reserves($v);
        echo '<details><summary>'.wp_kses_post(self::caption('seo.ai_drafts.image')).'</summary><div class="runevel-drafts-fields">';self::check('image_enabled','seo.ai_drafts.image',is_array($c['image']??null));
        $image=$c['image']??array();self::mode('image_mode',$image['mode']??'local');
        self::field('image_endpoint','seo.field.endpoint',$image['endpoint']??'','url','maxlength="2048"');
        self::field('image_model','seo.field.model',$image['model']??'','text','maxlength="191"');
        echo '<fieldset><legend>'.wp_kses_post(self::caption('seo.field.key')).'</legend>';
        self::field('image_key','seo.field.key','','password','autocomplete="new-password" maxlength="4096"');self::check('revoke_image_key','seo.integrations.revoke_confirm');echo '</fieldset>';
        echo '<fieldset><legend>'.wp_kses_post(self::caption('seo.ai_drafts.cost')).'</legend>';
        self::field('image_cost_amount','seo.ai_drafts.cost',self::amount($image['cost_minor']??0,$c['currency']??''),'number','min="0" max="1000000000" step="any"');
        self::check('image_cost_confirmed','action.confirm',!empty($image['cost_confirmed']));echo '</fieldset></div></details>';
        echo '<details><summary>'.wp_kses_post(self::caption('common.technical_details')).'</summary><pre>local: chat_completions → /v1/chat/completions
HTTPS: native_json → navira.model-request.v1
HTTPS: provider_chat_completions → /v1/chat/completions
max_cost_minor + currency + Idempotency-Key</pre></details>';self::finish('action.save_settings');echo '</details>';
    }
    private static function reserves(array $v): void
    {
        $profiles=$v['config']['fallbacks']??array();
        if (!Runevel_Market_Profile::russian_tools() && !$profiles) { return; }
        echo '<details><summary>'.wp_kses_post(self::caption('seo.ai_drafts.reserve')).'</summary><p>'.wp_kses_post(self::caption('seo.ai_drafts.reserve_help')).'</p>';
        $providers = array_column($profiles, 'provider');
        self::hidden('fallbacks_control','1');
        self::check('fallbacks_enabled','seo.ai_drafts.reserve_enabled', (bool) array_intersect($providers, array('yandex','cloudru')));
        self::hidden('fallback_gigachat_control','1');
        self::check('fallback_gigachat_enabled','seo.article.reserve_enable',in_array('gigachat',$providers,true));
        foreach (array('yandex'=>'Yandex AI Studio','cloudru'=>'Cloud.ru','gigachat'=>'GigaChat') as $provider=>$name) {
            $profile=array();foreach ($profiles as $saved) { if ($saved['provider']===$provider) { $profile=$saved;break; } }
            $prefix='fallback_'.$provider.'_';$pricing=$profile['pricing']??array();
            echo '<fieldset><legend>'.esc_html(str_replace('&', '&amp;', (string) ($name))).'</legend><div class="runevel-drafts-fields">';
            self::field($prefix.'model','seo.field.model',$profile['model']??'','text','maxlength="191"');
            if ($provider === 'gigachat') {
                echo '<label>' . esc_html(Runevel_Copy::text('seo.article.reserve_scope')) . '<select name="fallback_gigachat_scope">';
                foreach (Runevel_GigaChat::SCOPES as $scope) {
                    echo '<option value="' . esc_attr($scope) . '"' . selected($profile['oauth_scope'] ?? Runevel_GigaChat::SCOPES[0], $scope, false)
                        . '>' . esc_html($scope) . '</option>';
                }
                echo '</select></label>';
            }
            self::field($prefix.'budget_amount','seo.field.budget',self::amount($profile['budget_minor']??0,'RUB'),'number','min="0" step="0.01"');
            echo '<p>'.wp_kses_post(self::caption('seo.ai_drafts.currency')).' <code>RUB</code></p>';
            foreach (array('input'=>'seo.ai_drafts.input_price','output'=>'seo.ai_drafts.output_price') as $direction=>$label) {
                $price=$pricing[$direction.'_micros_per_million']??null;
                self::field($prefix.$direction.'_price',$label,$price===null?'':rtrim(rtrim(number_format($price/1000000,6,'.',''),'0'),'.'),'number','min="0.000001" max="10000" step="0.000001"');
            }
            self::field($prefix.'max_input_tokens','seo.ai_drafts.input_limit',(string)($pricing['max_input_tokens']??6000),'number','min="2048" max="1000000" step="1"');
            self::field($prefix.'max_output_tokens','seo.ai_drafts.output_limit',(string)($pricing['max_output_tokens']??4096),'number','min="1" max="131072" step="1"');
            self::check($prefix.'cost_confirmed','action.confirm',!empty($profile['cost_confirmed']));
            self::field($prefix.'key','seo.field.key','','password','autocomplete="new-password" maxlength="4096"');
            self::check('revoke_'.$prefix.'key','seo.integrations.revoke_confirm');
            echo '<p>'.wp_kses_post(self::caption(!empty($v['fallback_key_configured'][$provider])?'seo.ai_drafts.reserve_key_ready':'seo.ai_drafts.missing_key')).'</p></div></fieldset>';
        }
        echo '</details>';
    }
    private static function attempts(array $attempts): void
    {
        if ($attempts===array()) { return; }
        echo '<details><summary>'.wp_kses_post(self::caption('seo.ai_drafts.attempts')).'</summary>';
        foreach ($attempts as $attempt) {
            $provider=array('openai'=>'OpenAI','yandex'=>'Yandex AI Studio','cloudru'=>'Cloud.ru','deepseek'=>'DeepSeek')[$attempt['provider']]??$attempt['provider'];
            echo '<div class="runevel-drafts-panel"><h4>'.esc_html($provider).'</h4><dl class="runevel-drafts-values">';
            self::value('seo.field.model',$attempt['model']);
            $status=$attempt['error']['message_key']??match($attempt['state']) {'draft'=>'seo.ai_drafts.needs_review','sending'=>'common.processing',default=>'common.unknown'};
            self::value('field.status',Runevel_Copy::text($status));
            if (isset($attempt['reserved_minor'],$attempt['currency'])) {
                self::value('seo.ai_drafts.cost',self::money($attempt['reserved_minor'],$attempt['currency']));
                self::value('seo.ai_drafts.actual_cost',self::money($attempt['actual_cost_minor'],$attempt['currency']));
            }
            if (is_array($attempt['token_usage']??null)) {
                self::value('seo.ai_drafts.input_tokens',$attempt['token_usage']['input_tokens']);
                self::value('seo.ai_drafts.output_tokens',$attempt['token_usage']['output_tokens']);
            }
            echo '</dl></div>';
        }
        echo '</details>';
    }
    private static function generation(array $v): void
    {
        $managed=array_key_exists('client_account',$v);$account=$v['client_account']??null;
        if ($managed) {
            if (is_wp_error($account) || !is_array($account)) { return; }
            $enabled=array_filter($account['prices'],static fn($p)=>$p['available']);
            if ($enabled===array()) { return; }
            $c=array('allowed_fields'=>Runevel_Drafts_Model::USER_FIELDS,'image'=>null);
        } else { if ($v['config']===array()) { return; }$c=$v['config']; }
        echo '<p>'.wp_kses_post(self::caption(Runevel_Client_AI::operator_ui()?'seo.help.ai_drafts':'seo.client_ai.draft_help')).'</p>';
        $operations = array_diff($managed ? array_keys($enabled) : Runevel_Drafts_Read::OPERATIONS, Runevel_Drafts_Read::EDITORIAL_OPERATIONS);
        $variants = Runevel_Drafts_Read::LINK_VARIANTS;
        $related = Runevel_Drafts_Read::RELATED_ORDER;
        if (!in_array('approved_facts', $c['allowed_fields'], true)) {
            $operations = array_diff($operations, Runevel_Drafts_Read::LINK_FEATURES);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only controls for the existing draft form.
        $requested = isset($_GET['draft_task']) && is_string($_GET['draft_task']) ? sanitize_key(wp_unslash($_GET['draft_task'])) : '';
        $selected = in_array($requested, Runevel_Drafts_Read::LINK_FEATURES, true) && in_array($requested, $operations, true) ? $requested : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup; candidate_titles verifies the user's access to the source.
        $source_value = isset($_GET['related_source']) && is_string($_GET['related_source']) ? sanitize_text_field(wp_unslash($_GET['related_source'])) : '';
        $source_id = $selected === $related && is_string($source_value) && preg_match('/^[1-9][0-9]{0,9}$/D', $source_value) === 1
            ? (int) $source_value : 0;
        $source = $source_id > 0 ? Runevel_Drafts_Model::target($source_id) : null;
        $facts = array();
        if (is_array($source)) {
            $titles = Runevel_Related_Posts::candidate_titles($source_id);
            if ($titles !== array()) {
                $facts[] = sanitize_text_field($source['post_title']);
                foreach ($titles as $id => $title) {
                    $facts[] = '#' . $id . ' ' . $title;
                }
            }
        }
        echo '<details class="runevel-drafts-panel"' . ($selected !== '' ? ' open' : '') . '><summary>'.wp_kses_post(self::caption('seo.action.draft')).'</summary>';
        self::start('generate');self::hidden('config_version',$v['config_version']);self::hidden('request_id',bin2hex(random_bytes(16)));
        echo '<label>'.wp_kses_post(self::caption('field.page')).'<select name="post_id" required>';
        $posts = get_posts(array('post_type'=>array_values(get_post_types(array('public'=>true))),'post_status'=>'publish','has_password'=>false,'numberposts'=>100,'orderby'=>'ID','order'=>'DESC'));
        if (is_array($source) && !in_array($source_id, array_column($posts, 'ID'), true)) {
            $posts[] = get_post($source_id);
        }
        foreach ($posts as $post) {
            if ($post instanceof WP_Post && current_user_can('edit_post',$post->ID)) {
                echo '<option value="'.(int)$post->ID.'"'.selected($source_id,$post->ID,false).'>'
                    .esc_html(str_replace('&', '&amp;', (string) ($post->post_title.' ('.$post->ID.')'))).'</option>';
            }
        }
        echo '</select></label>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
        echo '<label data-runevel-slot="seo-field-operation-field">'.wp_kses_post(self::caption('seo.ai_drafts.prepare_kind')).'<select name="operation"'.self::attrs('seo.field.operation','seo.ai_drafts.prepare_kind').'>';
        foreach ($operations as $op) {
            $price=$managed?$enabled[$op]['amount']:null;
            echo '<option value="'.esc_attr((string) $op).'" data-runevel-slot="'.esc_attr((string) $op).'-option"'.selected($selected,$op,false).($managed?' data-runevel-max-charge="'.esc_attr($price['amount_minor']).'"':'').'>'.wp_kses_post(self::caption('seo.ai_drafts.'.$op));
            if ($managed) { echo ' · '.esc_html(Runevel_Client_AI::format_money($price)); }echo '</option>';
        }echo '</select></label>';
        if ($managed) { self::hidden('max_charge_minor',($enabled[$selected] ?? reset($enabled))['amount']['amount_minor']); }
        if (in_array($variants, $operations, true)) {
            echo '<p data-runevel-variant-help' . ($selected === '' ? ' hidden' : '') . '>'
                . wp_kses_post(self::caption('seo.ai_drafts.link_variants_input')) . '</p>';
        }
        if (in_array($related, $operations, true)) {
            echo '<p data-runevel-related-help' . ($selected !== $related ? ' hidden' : '') . '>'
                . wp_kses_post(self::caption('seo.ai_drafts.related_order_input')) . '</p>';
        }
        echo '<label>'.wp_kses_post(self::caption('seo.ai_drafts.draft_language')).'<select name="locale">';
        foreach (Runevel_Copy::locale_profiles() as $locale=>$profile) {
            if (!Runevel_Locale::content_language($locale)) { continue; }
            echo '<option value="'.esc_attr($locale).'"'.selected(Runevel_Copy::locale(),$locale,false).'>'.esc_html(Runevel_Copy::text($profile['label'])).'</option>';
        }
        echo '</select></label>';
        foreach (array('approved_facts'=>'seo.field.approved_facts','selected_content'=>'seo.field.content','evidence_refs'=>'seo.ai_drafts.evidence','constraints'=>'field.calculation_limits') as $field=>$key) {
            if (!in_array($field,$c['allowed_fields'],true)) { continue; }
            $caption_key=$field==='constraints'?'seo.ai_drafts.draft_requirements':$key;
            echo '<fieldset><legend data-runevel-slot="'.esc_attr(self::slot($key).'-field').'">'.wp_kses_post(self::caption($caption_key)).'</legend>';
            self::check('include_'.$field,'seo.connections.access_scope',false,'seo.ai_drafts.allow_field');
            $prefill = $field === 'approved_facts' ? implode("\n", array_filter($facts)) : '';
            $rows = $prefill === '' ? 3 : min(10,count($facts));
            echo '<textarea name="'.esc_attr($field).'" rows="'.esc_attr((string)$rows).'" maxlength="'.esc_attr($field === 'selected_content' ? '16384' : '32768').'"'
                .' data-runevel-slot="'.esc_attr(self::slot($key)).'" data-runevel-copy-aria-label="'.esc_attr($caption_key).'" aria-label="'.esc_attr(Runevel_Copy::text($caption_key)).'">'
                .esc_textarea($prefill).'</textarea></fieldset>';
        }
        if (!$managed) {
        echo '<div data-runevel-draft-vision hidden>';self::field('image_id','field.related_entity_id','','number','min="1" step="1"');echo '</div>';
        echo '<fieldset data-runevel-draft-image hidden><legend>'.wp_kses_post(self::caption('seo.ai_drafts.image')).'</legend>';self::check('image_confirm','action.confirm');echo '</fieldset>';
        self::check('send_confirm','seo.ai_drafts.send_confirm');
        echo '<div data-runevel-draft-text-service><dl class="runevel-drafts-values">';self::value('seo.field.model',$c['model']);self::value('seo.field.endpoint',$c['endpoint']);
        self::value('seo.ai_drafts.cost',self::money($c['cost_minor'],$c['currency']));self::value('seo.ai_drafts.currency',$c['currency']);echo '</dl></div>';
        echo '<div data-runevel-draft-image-service hidden>';
        if (!is_array($c['image'])) { self::status('seo.integrations.not_configured','image-service-status'); }
        else {
            echo '<dl class="runevel-drafts-values">';self::value('seo.field.model',$c['image']['model']);self::value('seo.field.endpoint',$c['image']['endpoint']);
            self::value('seo.ai_drafts.cost',self::money($c['image']['cost_minor'],$c['currency']));self::value('seo.ai_drafts.currency',$c['currency']);echo '</dl>';
        }
        echo '</div>';
        }
        if ($managed) { self::check('send_confirm','seo.client_ai.confirm_charge'); }
        self::finish('seo.action.draft');echo '</details>';
    }
    public static function preview_query(string $token): array
    {
        if (!class_exists('Runevel_Drafts_Apply', false) || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return array();
        }
        return array(
            'draft_preview' => $token,
            'draft_preview_nonce' => wp_create_nonce('navira_draft_preview_' . $token),
        );
    }

    private static function preview(): void
    {
        if (!class_exists('Runevel_Drafts_Apply', false)
            || Runevel_Site::request_method() !== 'GET' || !isset($_GET['draft_preview'])
            || !Runevel_Drafts_Store::authorize()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the exact token bytes before choosing its nonce action.
        $submitted_token = is_string($_GET['draft_preview']) ? wp_unslash($_GET['draft_preview']) : '';
        $token = sanitize_key($submitted_token);
        if ($token !== $submitted_token || preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
            return;
        }

        $nonce = isset($_GET['draft_preview_nonce']) && is_string($_GET['draft_preview_nonce'])
            ? sanitize_text_field(wp_unslash($_GET['draft_preview_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_draft_preview_' . $token)) {
            return;
        }

        $p=Runevel_Drafts_Apply::pending($token);
        if (is_wp_error($p)) { self::status('seo.ai_drafts.preview_unavailable','conflict-status','alert');return; }
        echo '<article class="runevel-drafts-panel"><h3>'.wp_kses_post(self::caption('seo.action.preview')).'</h3>';
        $lead = $p['operation'] === Runevel_Drafts_Read::LEAD_LINK;
        $scheduled = $lead && (Runevel_Lead_Repair_Schedule::status($p['id'])['state'] ?? null) === 'scheduled';
        if (!$scheduled) {
            $reviewed = $lead && $p['approved'];
            self::status($reviewed ? 'decision.approved' : 'seo.ai_drafts.needs_review',
                $reviewed ? 'approved-status' : 'needs_review-status');
        }
        if ($lead) {
            echo '<dl class="runevel-drafts-values">';
            self::value('seo.lead_path.repair_format', Runevel_Copy::text('seo.lead_path.repair_format_' . ($p['lead_format'] ?? 'link')));
            echo '</dl>';
        }
        if ($p['operation']==='image') { echo '<img class="runevel-draft-image" src="'.esc_attr($p['candidate']['draft']).'" alt="'.esc_attr(Runevel_Copy::text('seo.ai_drafts.image')).'">'; }
        else { echo '<div class="runevel-drafts-diff"><div><h4>'.wp_kses_post(self::caption('seo.field.before')).'</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.before')) . '">'.esc_textarea($p['before_text']).'</textarea></div><div><h4>'.wp_kses_post(self::caption('seo.field.after')).'</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.after')) . '">'.esc_textarea($p['after_text']).'</textarea></div></div>'; }
        Runevel_Impact_UI::preview_link($p['impact']);
        if (!$scheduled) {
            self::start($p['approved']?'apply':'approve');self::hidden('preview',$token);
            if (!$p['approved']) { self::check('reviewed','action.confirm'); }
            self::finish($p['approved']?'seo.action.apply':'seo.action.approve');
            if ($p['approved'] && $p['operation'] === Runevel_Drafts_Read::LEAD_LINK && Runevel_Lead_Repair_Schedule::permitted()) {
                self::start('schedule_link');
                self::hidden('preview', $token);
                echo '<label><span>' . esc_html(Runevel_Copy::text('seo.lead_path.schedule_date'))
                    . ' <small>' . esc_html(wp_timezone_string()) . '</small></span>'
                    . '<input type="datetime-local" name="apply_at" required></label>';
                self::finish('seo.lead_path.schedule_action');
            }
        }
        echo '</article>';
    }

    private static function scheduled_link(array $job): void
    {
        if ($job['state'] === 'applied') {
            $type = ($job['format'] ?? 'link') === 'button' ? 'repair_button_apply_' : 'repair_apply_';
            $key = $type . ($job['verification'] === 'link_present' ? 'verified' : 'check');
            self::status('seo.lead_path.' . $key, 'schedule-verification');
            return;
        }

        if ($job['state'] === 'stopped') {
            self::status('seo.lead_path.schedule_stopped', 'schedule-stopped');
            self::status($job['reason'], 'schedule-error', 'alert');
            return;
        }

        if ($job['state'] === 'cancelled') {
            self::status('seo.lead_path.schedule_cancelled', 'schedule-cancelled');
            return;
        }

        $time = wp_date(Runevel_Copy::locale() === 'ru_RU' ? 'd.m.Y H:i T' : 'Y-m-d H:i T', $job['at']);
        echo '<p class="runevel-state" data-runevel-slot="schedule-pending" role="status">'
            . esc_html(Runevel_Copy::text('seo.lead_path.schedule_scheduled')) . '<br><time datetime="'
            . esc_attr(gmdate('Y-m-d\TH:i:s\Z', $job['at'])) . '">' . esc_html($time) . '</time></p>';
        if (!current_user_can('runevel_apply')) { return; }
        self::start('cancel_link_schedule');
        self::hidden('request_id', $job['request']);
        self::hidden('schedule_key', $job['key']);
        self::finish('seo.lead_path.schedule_cancel_action');
    }

    private static function history(array $r): bool
    {
        $app=$r['application'];if (!is_array($app)) { return false; }
        if ($app['kind']==='image') {
            $draft=$app['reviewed_draft']??($r['response']['draft']??'');
            $bytes=str_starts_with($draft,'data:image/png;base64,')?base64_decode(substr($draft,strlen('data:image/png;base64,')),true):false;
            if (is_string($bytes) && hash('sha256',$bytes)===$app['after']['sha256']) {
                echo '<img class="runevel-draft-image" src="'.esc_attr($draft).'" alt="'.esc_attr(Runevel_Copy::text('seo.ai_drafts.image')).'">';
            }
            echo '<dl class="runevel-drafts-values">';self::value('field.object_id',$app['after']['attachment_id']);
            self::value('field.source',$app['after']['sha256']);echo '</dl>';return true;
        }
        if ($app['kind']==='metadata') {
            $change=$app['preview']['changes'][0];$before=$change['before_render'][$r['operation']];$after=$change['after_render'][$r['operation']];
        } elseif ($app['kind']==='image_alt') {
            $before=(string)($app['before_alt_rows'][0]['meta_value']??'');$after=$app['after'];
        } else { $before=$app['before']['post_content'];$after=$app['after']['post_content']; }
        echo '<div class="runevel-drafts-diff"><div><h4>'.wp_kses_post(self::caption('seo.field.before')).'</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.before')) . '">'.esc_textarea($before).'</textarea></div><div><h4>'.wp_kses_post(self::caption('seo.field.after')).'</h4><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.after')) . '">'.esc_textarea($after).'</textarea></div></div>';
        return true;
    }
    private static function related_draft(array $row, ?array $own): void
    {
        if ($own === null || $own['actor_id'] !== get_current_user_id() || !current_user_can('edit_post', $row['post_id'])) {
            return;
        }
        $titles = Runevel_Related_Posts::candidate_titles($row['post_id']);
        $ids = array_intersect(Runevel_Related_Posts::ordered_ids($row['response']['draft']), array_keys($titles));
        if ($ids === array()) {
            self::status('seo.error.version', 'related-target-status', 'alert');
            return;
        }
        echo '<ol>';
        foreach ($ids as $id) {
            echo '<li>' . esc_html($titles[$id]) . '</li>';
        }
        $edit = get_edit_post_link($row['post_id'], 'raw');
        echo '</ol>';
        if (is_string($edit) && $edit !== '') {
            echo '<p><a class="button" href="' . esc_url(add_query_arg('runevel_related_draft', $row['id'], $edit)) . '">'
                . esc_html(Runevel_Copy::text('seo.ai_drafts.related_order_open')) . '</a></p>';
        }
    }

    private static function rows(array $rows,bool $edit): void
    {
        foreach ($rows as $r) {
            echo '<article class="runevel-drafts-panel" id="runevel-draft-' . esc_attr($r['id']) . '"><h3>'.wp_kses_post(self::caption('seo.ai_drafts.'.$r['operation'])).'</h3>';
            if (array_key_exists('billing',$r)) {
                echo '<dl class="runevel-drafts-values">';self::value('field.object_id',$r['post_id']);
                if (is_array($r['billing'])) {
                    $bill=$r['billing'];$key=match($bill['state']) {'charged'=>'seo.client_ai.charged','released'=>'seo.client_ai.released',default=>'seo.client_ai.held'};
                    self::value($key,Runevel_Client_AI::format_money($bill['amount']));
                } else { self::value('seo.client_ai.charge',Runevel_Copy::text('seo.client_ai.no_charge_record')); }
                echo '</dl>';
            } else {
            self::attempts($r['attempts']??array());
            echo '<dl class="runevel-drafts-values">';self::value('field.object_id',$r['post_id']);self::value('seo.ai_drafts.cost',self::money($r['reserved_minor'],$r['currency']));
            if (!is_array($r['token_usage']??null)) { self::value('seo.ai_drafts.actual_cost',self::money($r['actual_cost_minor'],$r['currency'])); }
            self::value('seo.ai_drafts.currency',$r['currency']);echo '</dl>';
            if (is_array($r['token_usage']??null)) {
                echo '<dl class="runevel-drafts-values">';
                // Legacy provider-usage records used USD only for the exact OpenAI adapter.
                $provider=$r['token_usage']['provider']??(($r['token_usage']['currency']??'')==='USD'?'openai':'');
                if (in_array($provider,array('openai','yandex','cloudru','deepseek'),true)) {
                    self::value('seo.ai_drafts.result_model',$r['token_usage']['provider_model']??$r['token_usage']['configured_model']);
                }
                self::value('seo.ai_drafts.input_tokens',$r['token_usage']['input_tokens']);
                self::value('seo.ai_drafts.output_tokens',$r['token_usage']['output_tokens']);
                self::value('seo.ai_drafts.calculated_cost',Runevel_Format::number($r['token_usage']['cost_micros']/1000000,null,6).' '.$r['currency']);echo '</dl>';
            }
            }
            if ($r['error']!==null) { $key=$r['error']['message_key'];self::status($key,self::slot($key).'-error','alert'); }
            if ($r['state']==='sending') { self::status('common.processing','loading-status'); }
            if ($r['response']!==null) {
                $job = $r['operation'] === Runevel_Drafts_Read::LEAD_LINK && $edit
                    ? Runevel_Lead_Repair_Schedule::status($r['id']) : null;
                if ($job !== null && $r['state'] !== 'rolled_back') { self::scheduled_link($job); }
                if ($r['state']==='draft' && ($job['state'] ?? null) !== 'scheduled') { self::status('seo.ai_drafts.needs_review','needs_review-status'); }
                elseif ($r['state']==='applied' && ($job['state'] ?? null) !== 'applied') { self::status('decision.applied','applied-status'); }
                elseif ($r['state']==='rolled_back') { self::status('decision.rolled_back','rolled-back-status'); }
                elseif ($r['state']==='applying') { self::status('error.recovery_pending','recovery-status','alert'); }
                echo '<dl class="runevel-drafts-values">';self::value('seo.ai_drafts.evidence',$r['response']['evidence_refs']===array()?null:$r['response']['evidence_refs']);echo '</dl>';
                $own=$edit?Runevel_Drafts_Store::request($r['id']):null;
                if ($r['operation'] === Runevel_Drafts_Read::LEAD_LINK && $own !== null) {
                    echo '<dl class="runevel-drafts-values">';
                    self::value('seo.lead_path.repair_service', $own['target']['lead_link']['service_url']);
                    echo '</dl>';
                }
                if ($r['operation'] === Runevel_Drafts_Read::LINK_VARIANTS) {
                    echo '<textarea class="large-text" readonly rows="5" aria-label="' . esc_attr(Runevel_Copy::text('seo.ai_drafts.link_variants'))
                        . '">' . esc_textarea($r['response']['draft']) . '</textarea>';
                    if ($own !== null && $own['actor_id'] === get_current_user_id() && $r['state'] === 'draft'
                        && current_user_can('runevel_manage_settings') && current_user_can('edit_post', $r['post_id'])) {
                        $url = add_query_arg(array('page' => 'runevel', 'view' => 'links', 'autolink_draft' => $r['id']), admin_url('admin.php'));
                        echo '<p><a class="button" href="' . esc_url($url . '#auto-links-editor') . '">'
                            . esc_html(Runevel_Copy::text('seo.ai_drafts.link_variants_open')) . '</a></p>';
                    }
                } elseif ($r['operation'] === Runevel_Drafts_Read::RELATED_ORDER) {
                    self::related_draft($r, $own);
                } elseif ($edit && $own!==null && $own['actor_id']===get_current_user_id() && $r['state']==='draft'
                    && ($job['state'] ?? null) !== 'scheduled' && current_user_can('runevel_propose')) {
                    if (current_user_can('runevel_approve') && current_user_can('runevel_apply') && current_user_can('edit_post',$r['post_id'])) { echo '<p data-runevel-slot="draft_help-help">'.wp_kses_post(self::caption('seo.ai_drafts.draft_help')).'</p>'; }
                    self::start('preview');self::hidden('request_id',$r['id']);
                    if ($r['operation'] === Runevel_Drafts_Read::LEAD_LINK) {
                        echo '<label><span>' . esc_html(Runevel_Copy::text('seo.lead_path.repair_format'))
                            . '</span><select name="lead_format">';
                        foreach (Runevel_Lead_Repair::FORMATS as $format) {
                            echo '<option value="' . esc_attr($format) . '">'
                                . esc_html(Runevel_Copy::text('seo.lead_path.repair_format_' . $format)) . '</option>';
                        }
                        echo '</select></label>';
                    }
                    if ($r['operation']==='image') { echo '<img class="runevel-draft-image" src="'.esc_attr($r['response']['draft']).'" alt="'.esc_attr(Runevel_Copy::text('seo.ai_drafts.image')).'">';self::hidden('draft',$r['response']['draft']); }
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute helper escapes every dynamic value with esc_attr(); HTML captions are filtered separately.
                    else { echo '<label data-runevel-slot="draft-field">'.wp_kses_post(self::caption('seo.ai_drafts.draft')).'<textarea name="draft" rows="5" maxlength="32768"'.self::attrs('seo.ai_drafts.draft').'>'.esc_textarea($r['response']['draft']).'</textarea></label>'; }
                    self::finish('seo.action.preview');
                } elseif (($job['state'] ?? null) === 'scheduled') {
                    echo '<dl class="runevel-drafts-values">';
                    self::value('seo.lead_path.repair_format', Runevel_Copy::text('seo.lead_path.repair_format_' . $job['format']));
                    self::value('seo.field.after', $job['approved_phrase']);
                    echo '</dl>';
                } elseif (in_array($r['state'],array('applying','applied','rolled_back'),true) && self::history($r)) { /* Recorded approved effect, never the original model text. */ }
                elseif ($r['operation']==='image') { echo '<img class="runevel-draft-image" src="'.esc_attr($r['response']['draft']).'" alt="'.esc_attr(Runevel_Copy::text('seo.ai_drafts.image')).'">'; }
                else { echo '<dl class="runevel-drafts-values">';self::value('seo.ai_drafts.draft',$r['response']['draft']);echo '</dl>'; }
                if ($edit && $own!==null && $own['actor_id']===get_current_user_id() && $r['state']==='applied' && current_user_can('runevel_apply')) {
                    self::start('rollback');self::hidden('request_id',$r['id']);self::check('reviewed','action.rollback');self::finish('action.rollback');
                }
                if ($edit && $own!==null && $own['actor_id']===get_current_user_id() && $r['state']==='applying'
                    && current_user_can('runevel_apply') && preg_match('/^[a-f0-9]{48}$/D',$own['application']['approval_id']??'')) {
                    self::start('apply');self::hidden('preview',$own['application']['approval_id']);self::finish('action.refresh');
                }
            }
            echo '<details><summary>'.wp_kses_post(self::caption('common.technical_details')).'</summary><dl class="runevel-drafts-values">';
            self::value('field.status',$r['state']);self::value('field.source',$r['id']);echo '</dl></details></article>';
        }
    }
    public static function render(): void
    {
        echo '<section id="ai-drafts" class="runevel-drafts" data-runevel-section="ai-drafts"><h2>'.wp_kses_post(self::caption('seo.section.ai_drafts')).'</h2>';
        try { $v=Runevel_Drafts_Read::view(); }
        catch (Throwable $e) { self::status('error.read_unavailable','load-error-status','alert');echo '</section>';return; }
        $edit=class_exists('Runevel_Drafts_Store',false) && Runevel_Drafts_Store::authorize();
        if (($v['config']['protocol']??'')==='provider_chat_completions') {
            $providers=array('openai'=>'OpenAI','yandex'=>'Yandex AI Studio','cloudru'=>'Cloud.ru','deepseek'=>'DeepSeek');
            $name=$providers[$v['config']['provider']??'']??'';
            if ($name!=='') { echo '<dl class="runevel-drafts-values" data-runevel-primary-model>';self::value('seo.ai_drafts.api_model',$name.' · '.$v['config']['model']);echo '</dl>'; }
        }
        if (!$edit) { self::status(defined('RUNEVEL_EDITION') && RUNEVEL_EDITION==='pro' ? 'seo.state.readonly' : 'seo.release.not_in_edition','readonly-status'); }
        if ($edit) { Runevel_Drafts_Editor::flash();self::preview(); }
        if ($v['rows']===array()) { self::status('seo.ai_drafts.no_drafts','empty-status'); }
        if (array_key_exists('client_account',$v)) { self::client_account($v,$edit); }
        elseif ($edit && current_user_can('runevel_manage_settings')) { self::configuration($v); }
        if ($edit) { self::generation($v); }
        self::rows($v['rows'],$edit);echo '</section>';
    }
    private static function client_account(array $v,bool $edit): void
    {
        $can_connect=$edit && current_user_can('runevel_manage_settings');
        echo '<article class="runevel-drafts-panel"><h3>'.wp_kses_post(self::caption('seo.client_ai.account')).'</h3>';
        if ($edit) { echo '<p>'.wp_kses_post(self::caption('seo.client_ai.account_help')).'</p>'; }
        $account=$v['client_account'];
        if (is_wp_error($account)) {
            $key=$account->get_error_data()['message_key']??'error.read_unavailable';
            if (!$can_connect && $key==='seo.client_ai.not_connected') { $key='seo.client_ai.disconnected'; }
            self::status($key,'client-ai-account-status',$key==='seo.client_ai.disconnected'?'status':'alert');
        } else {
            echo '<dl class="runevel-drafts-values">';self::value('seo.client_ai.balance',Runevel_Client_AI::format_money($account['wallet']['balance']));echo '</dl>';
            if ($account['prices']===array()) { self::status('seo.client_ai.no_tariffs','client-ai-prices-status'); }
            elseif (!array_filter($account['prices'],static fn($p)=>$p['available'])) { self::status('seo.client_ai.insufficient','client-ai-prices-status'); }
            $topup = $can_connect && class_exists(Runevel_Drafts_Editor::class, false)
                && Runevel_Drafts_Editor::topup_panel(self::start(...), self::hidden(...));
            if (!$topup && !$account['payment_enabled']) {
                self::status('seo.client_ai.payments_unavailable','client-ai-payment-status');
            }
            foreach ($account['wallet']['purchases'] as $purchase) {
                echo '<dl class="runevel-drafts-values">';self::value('seo.client_ai.purchase',Runevel_Client_AI::format_money(array_intersect_key($purchase['amount'],array_flip(array('currency','amount_minor')))));
                self::value('seo.client_ai.rate_date',$purchase['amount']['rate_effective_date']);echo '</dl>';
            }
        }
        if ($can_connect) {
            $c=Runevel_Client_AI::connection_form();echo '<details><summary>'.wp_kses_post(self::caption('seo.client_ai.connect')).'</summary>';
            self::start('connect_account');self::hidden('version',$c['version']);
            self::field('tenant','seo.client_ai.account_id',$c['tenant']);
            self::field('account_token','seo.client_ai.account_token','','password','autocomplete="new-password" maxlength="128"');
            self::hidden('endpoint',$c['endpoint']);self::finish('seo.client_ai.connect');echo '</details>';
        }
        echo '</article>';
    }
}
