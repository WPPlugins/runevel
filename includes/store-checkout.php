<?php
declare(strict_types=1);
if(!defined('ABSPATH'))exit;

/** Public purchase navigation only; merchant and activation credentials never enter this module. */
final class Runevel_Store_Checkout_Entry
{
    private const LIVE_ORIGIN='https://runevel.ru';
    private const CATALOG_CACHE='runevel_public_store_catalog_v2';

    public static function register(): void
    {
        add_action('navira_pro_store_surface', [self::class, 'language_form'], 3);
        Runevel_Site::register_client_action('admin_post_runevel_store_language', [self::class, 'save_language']);
        add_action('navira_pro_store_surface',[self::class,'render']);
        Runevel_Site::register_client_action('admin_post_runevel_store_checkout',[self::class,'handle']);
    }
    private static function text(string $id): string
    {
        return Runevel_Copy::store_text('checkout',$id);
    }
    public static function language_form(): void
    {
        if (!current_user_can('manage_options')) { return; }
        $locale = Runevel_Copy::store_locale();
        echo '<form id="runevel-store-language" method="post" lang="' . esc_attr(str_replace('_', '-', $locale))
            . '" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('runevel_store_language_' . get_current_blog_id());
        echo '<input type="hidden" name="action" value="runevel_store_language"><label for="runevel-store-locale">'
            . esc_html(self::text('STORE_LANGUAGE')) . '</label> <select id="runevel-store-locale" name="store_locale">';
        foreach (Runevel_Locale::CONTENT_LANGUAGES as $code => $name) {
            echo '<option lang="' . esc_attr(str_replace('_', '-', $code)) . '" value="' . esc_attr($code) . '"'
                . selected($code, $locale, false) . '>' . esc_html($name) . '</option>';
        }
        echo '</select> <button class="button" type="submit">' . esc_html(self::text('SAVE_LANGUAGE')) . '</button></form>';
    }

    public static function save_language(): void
    {
        if (Runevel_Site::request_method() !== 'POST') { wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 405)); }
        if (!current_user_can('manage_options')) { wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 403)); }
        check_admin_referer('runevel_store_language_' . get_current_blog_id());
        $code = isset($_POST['store_locale']) && is_string($_POST['store_locale']) ? sanitize_text_field(wp_unslash($_POST['store_locale'])) : '';
        if (!Runevel_Locale::content_language($code)) { wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 422)); }
        update_user_option(get_current_user_id(), 'runevel_store_locale', $code);
        wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'view' => 'settings'), admin_url('admin.php')) . '#runevel-store-language', 303);
        exit;
    }

    private static function fixtureOrigin(): ?string
    {
        if(!defined('RUNEVEL_STORE_TEST_ORIGIN')||!is_string(RUNEVEL_STORE_TEST_ORIGIN))return null;
        $origin=untrailingslashit(RUNEVEL_STORE_TEST_ORIGIN);$host=wp_parse_url(home_url('/'),PHP_URL_HOST);
        return $origin==='http://127.0.0.1:18856'&&is_string($host)&&(preg_match('/^127\./D',$host)||in_array($host,['localhost','::1'],true))?$origin:null;
    }
    /** Public catalog numbers may be integers or decimal strings, never coerced scalars. */
    private static function positive_integer($value): ?int
    {
        if(is_int($value))return $value>0?$value:null;
        if(!is_string($value)||strlen($value)>32||preg_match('/^[0-9]+$/D',$value)!==1)return null;
        $number=filter_var(ltrim($value,'0')?:'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>PHP_INT_MAX]]);
        return is_int($number)?$number:null;
    }
    private static function plan($value): ?array
    {
        if($value instanceof stdClass)$value=get_object_vars($value);
        if(!is_array($value))return null;
        $id=self::positive_integer($value['id']??null);
        $amount=self::positive_integer($value['amount_minor']??null);
        $sites=self::positive_integer($value['sites_limit']??null);
        if($id===null||$amount===null||!in_array($sites,[1,10],true)
            ||($value['currency']??null)!=='RUB'||!in_array($value['period']??null,['P1M','P1Y'],true))return null;
        return ['id'=>$id,'amount_minor'=>$amount,'currency'=>'RUB','period'=>$value['period'],'sites_limit'=>$sites];
    }
    private static function cached_context($value): ?array
    {
        if(!is_array($value)||array_diff(array_keys($value),['mode','origin','state','plans'])
            ||($value['mode']??null)!=='LIVE'||($value['origin']??null)!==self::LIVE_ORIGIN
            ||!in_array($value['state']??null,['ready','closed','unavailable'],true)
            ||!is_array($value['plans']??null)||!array_is_list($value['plans'])
            ||(($value['state']==='ready')!==($value['plans']!==[])))return null;
        foreach($value['plans']as$plan)if(!is_array($plan)||self::plan($plan)!==$plan)return null;
        return $value;
    }
    private static function context(): array
    {
        $fixture=self::fixtureOrigin();if($fixture!==null)return ['mode'=>'TEST','origin'=>$fixture,'state'=>'test','plans'=>[]];
        $cached=self::cached_context(get_transient(self::CATALOG_CACHE));if($cached!==null)return $cached;
        $base=['mode'=>'LIVE','origin'=>self::LIVE_ORIGIN,'state'=>'unavailable','plans'=>[]];
        $args=['timeout'=>3,'redirection'=>0,'limit_response_size'=>65536,'sslverify'=>true,
            'user-agent'=>'Runevel/'.RUNEVEL_VERSION,'headers'=>['Accept'=>'application/json']];
        $response=wp_remote_get(self::LIVE_ORIGIN.'/wp-json/runevel-store/v1/plans?mode=LIVE',$args);
        if(!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===404){
            $raw=wp_remote_retrieve_body($response);
            try{$missing=is_string($raw)&&strlen($raw)<=65536?Runevel_Strict_Json::decode_object($raw,8):null;}
            catch(JsonException|InvalidArgumentException $e){$missing=null;}
            if($missing instanceof stdClass&&($missing->code??null)==='rest_no_route'){
                $response=wp_remote_get(self::LIVE_ORIGIN.'/wp-json/navira-store/v1/plans?mode=LIVE',$args);
            }
        }
        if(!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===200){
            $raw=wp_remote_retrieve_body($response);
            try{$body=is_string($raw)&&strlen($raw)<=65536?Runevel_Strict_Json::decode_object($raw,8):null;}
            catch(JsonException|InvalidArgumentException $e){$body=null;}
            if($body instanceof stdClass&&($body->mode??null)==='LIVE'&&is_array($body->plans??null)&&array_is_list($body->plans)){
                if(($body->production_price_approved??null)!==true)$base['state']='closed';
                else{
                    foreach($body->plans as$value){
                        if(!$value instanceof stdClass)continue;
                        $plan=self::plan($value);if($plan!==null)$base['plans'][]=$plan;
                    }
                    if($base['plans'])$base['state']='ready';
                }
            }
        }
        set_transient(self::CATALOG_CACHE,$base,60);return $base;
    }
    private static function intent_rows(int $user, string $key): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This network-shared purchase intent is read under its per-user lock to preserve its idempotency key and raw metadata.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT umeta_id,meta_value FROM %i WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id',
            $wpdb->usermeta, $user, $key), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) { throw new RuntimeException('Intent unavailable'); }
        return $rows;
    }

    private static function intent_name(int $user, string $lock): string
    {
        global $wpdb;
        $legacy = '_navira_store_purchase_intent_v1';
        $current = '_runevel_store_purchase_intent_v1';
        $before = self::intent_rows($user, $legacy);
        if ($before === array()) { return $current; }
        if (self::intent_rows($user, $current) !== array()) { throw new RuntimeException('Intent namespace collision'); }
        $count = Runevel_Database::is_sqlite()
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Move the exact intent keys for one locked user while retaining row IDs and the pending purchase identifier.
            ? $wpdb->update($wpdb->usermeta, array('meta_key'=>$current), array('user_id'=>$user,'meta_key'=>$legacy),
                array('%s'), array('%d','%s'))
            : $wpdb->query($wpdb->prepare('UPDATE %i SET meta_key=%s WHERE user_id=%d AND meta_key=%s AND IS_USED_LOCK(%s)=CONNECTION_ID()',
                $wpdb->usermeta, $current, $user, $legacy, $lock));
        if ($count !== count($before) || self::intent_rows($user, $current) !== $before
            || self::intent_rows($user, $legacy) !== array()) { throw new RuntimeException('Intent unavailable'); }
        return $current;
    }

    private static function intent(?array $choice=null): array
    {
        global $wpdb;$user=get_current_user_id();$lock='nv_client_cart_'.substr(hash('sha256',$wpdb->usermeta.'|'.$user),0,28);
        if((string)Runevel_Database::get_lock($lock, 5)!=='1')throw new RuntimeException('Intent unavailable');
        try{
            // Authentication can cache all user metadata before this lock is acquired.
            $name=self::intent_name($user,$lock);
            wp_cache_delete($user,'user_meta');
            $intent=get_user_meta($user,$name,true);
            if(!is_array($intent)||!preg_match('/^[A-Za-z0-9_-]{8,128}$/D',(string)($intent['key']??'')))$intent=['key'=>wp_generate_uuid4(),'tier'=>'personal','period'=>'P1M','submitted'=>false];
            if($choice!==null){
                $quote=$choice['quoted_version_id']??0;
                if(!empty($intent['submitted'])&&(($intent['tier']??null)!==$choice['tier']||($intent['period']??null)!==$choice['period']||($intent['quoted_version_id']??null)!==$quote))$intent['key']=wp_generate_uuid4();
                $intent['tier']=$choice['tier'];$intent['period']=$choice['period'];$intent['quoted_version_id']=$quote;$intent['submitted']=true;
            }
            update_user_meta($user,$name,$intent);return $intent;
        }finally{Runevel_Database::release_lock($lock);}
    }
    private static function selected(array $context,string $tier,string $period): ?array
    {
        $matches=array_values(array_filter($context['plans'],static fn($p)=>$p['sites_limit']===($tier==='agency'?10:1)&&$p['period']===$period));return count($matches)===1?$matches[0]:null;
    }
    private static function money(int $minor): string
    {
        $locale = Runevel_Copy::store_locale();
        $amount = Runevel_Currency_Amount::from_minor($minor, 'RUB');
        if ($amount === null) { return ''; }
        if ($locale === 'ru_RU') { return $amount->format(',', "\u{202F}", true, '₽'); }
        if ($locale === 'fr_FR') { return $amount->format(',', "\u{202F}", true); }
        if (in_array($locale, array('de_DE', 'es_ES'), true)) { return $amount->format(',', '.', true); }
        if ($locale === 'pt_BR') { return $amount->format(',', '.', false); }
        return $amount->format('.', ',', false);
    }
    private static function storefront_locale(): string
    {
        $locale = Runevel_Copy::store_locale();
        return $locale === 'en_IN' ? 'en_GB' : $locale;
    }

    public static function render(): void
    {
        if(!current_user_can('manage_options'))return;
        $selected=Runevel_Shared_Bootstrap::selected();$community=is_array($selected)&&$selected['edition']==='community';
        // Rendering settings only reads the local quote cache. The authorised
        // checkout POST is the entry point for requesting a live catalogue.
        $fixture=self::fixtureOrigin();
        $context=['mode'=>$fixture!==null?'TEST':'LIVE','origin'=>$fixture??self::LIVE_ORIGIN,
            'state'=>$fixture!==null&&!$community?'test':'navigation','plans'=>[]];
        if($fixture===null){
            $context=self::cached_context(get_transient(self::CATALOG_CACHE))??$context;
        }
        $intent=self::intent();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query only selects a displayed preset from the closed tier list; actual choice/checkout requires the authorized nonced POST. Initial server-created intent is independent of query values.
        $tier=(Runevel_Site::client_query('navira_tier') !== null)&&is_string(Runevel_Site::client_query('navira_tier'))?sanitize_key(wp_unslash(Runevel_Site::client_query('navira_tier'))):$intent['tier'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The displayed period is restricted to P1M/P1Y immediately below; actual choice/checkout requires the authorized nonced POST, not this GET preset.
        $period=(Runevel_Site::client_query('navira_period') !== null)&&is_string(Runevel_Site::client_query('navira_period'))?wp_unslash(Runevel_Site::client_query('navira_period')):$intent['period'];
        if(!in_array($tier,['personal','agency'],true))$tier='personal';if(!in_array($period,['P1M','P1Y'],true))$period='P1M';
        $plan=self::selected($context,$tier,$period);$enabled=$community||in_array($context['state'],['navigation','test'],true)||($context['state']==='ready'&&$plan!==null);
        $linked=!$community&&class_exists('Runevel_Store_Licence',false)&&Runevel_Store_Licence::visible();$title=$linked?'runevel-store-licence-title':'runevel-store-title';
        echo '<section id="runevel-store-entry" lang="'.esc_attr(str_replace('_','-',Runevel_Copy::store_locale())).'" class="runevel-card" aria-labelledby="'.esc_attr($title).'">';if(!$linked)echo '<h2 id="runevel-store-title">'.esc_html(self::text($community?'ACTIVATION_BUY':'ACTIVATION_TITLE')).'</h2>';echo '<p>'.esc_html(self::text('COMMON_STATUS')).': '.esc_html($context['mode']).'</p>';if(!$community)echo '<h3>'.esc_html(self::text('ACTIVATION_BUY')).'</h3>';
        if(!$enabled){echo '<p>'.esc_html(self::text($context['state']==='closed'?'ACTIVATION_CLOSED':'ACTIVATION_UNAVAILABLE')).'</p>';if($context['state']==='closed')echo '<p>'.esc_html(self::text('ACTIVATION_CLOSED_BODY')).'</p>';}
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="runevel-store-entry-form">';wp_nonce_field('navira_store_checkout');
        echo '<input type="hidden" name="action" value="runevel_store_checkout"><input type="hidden" name="quoted_version_id" value="'.esc_attr($plan?(string)$plan['id']:'0').'">';
        echo '<p><label for="runevel-store-tier">'.esc_html(self::text('ACTIVATION_PLAN')).'</label> <select id="runevel-store-tier" name="tier">';foreach(['personal'=>'ACTIVATION_PERSONAL','agency'=>'ACTIVATION_AGENCY'] as $v=>$id)echo '<option value="'.esc_attr($v).'" '.selected($tier,$v,false).'>'.esc_html(self::text($id)).'</option>';echo '</select></p>';
        echo '<p><label for="runevel-store-period">'.esc_html(self::text('ACTIVATION_PERIOD')).'</label> <select id="runevel-store-period" name="period">';foreach(['P1M'=>'ACTIVATION_MONTH','P1Y'=>'ACTIVATION_YEAR'] as $v=>$id)echo '<option value="'.esc_attr($v).'" '.selected($period,$v,false).'>'.esc_html(self::text($id)).'</option>';echo '</select></p>';
        if($plan!==null)echo '<p>'.esc_html(str_replace('{price}',self::money($plan['amount_minor']),self::text('ACTIVATION_PRICE'))).'</p>';
        $account = $context['origin'] . '/account/';
        $storefront_locale = self::storefront_locale();
        if ($storefront_locale !== 'ru_RU') {
            $account = add_query_arg('rv_lang', $storefront_locale, $account);
        }
        echo '<p><button class="button button-primary" type="submit" '.disabled(!$enabled,true,false).'>'
            .esc_html(self::text('ACTIVATION_CONTINUE')).'</button></p></form><p>'.esc_html(self::text('PLAN_RETAINED_USE'))
            .'</p><a href="'.esc_url($account).'">'.esc_html(self::text('ACTIVATION_MANAGE')).'</a></section>';
    }
    public static function handle(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the request method to the exact required literal before reading fields or contacting the catalogue.
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 405));
            return;
        }
        if (!current_user_can('manage_options')) {
            wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_store_checkout')) {
            wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 403));
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submitted tier must match the exact allowlist below.
        $tier = isset($_POST['tier']) && is_string($_POST['tier']) ? wp_unslash($_POST['tier']) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submitted period must match the exact allowlist below.
        $period = isset($_POST['period']) && is_string($_POST['period']) ? wp_unslash($_POST['period']) : '';
        if (!in_array($tier, array('personal', 'agency'), true) || !in_array($period, array('P1M', 'P1Y'), true)) {
            wp_die(esc_html(self::text('ERROR_GENERIC')), '', array('response' => 400));
            return;
        }
        $context=self::context();$plan=self::selected($context,$tier,$period);
        if($context['state']!=='test'&&($context['state']!=='ready'||$plan===null)){
            $message=$context['state']==='closed'?'ACTIVATION_CLOSED':'ACTIVATION_UNAVAILABLE';
            wp_die(esc_html(self::text($message)),'',['response'=>409]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The quote ID is only compared as bounded decimal digits.
        $quoted_id = isset($_POST['quoted_version_id']) && is_string($_POST['quoted_version_id']) ? wp_unslash($_POST['quoted_version_id']) : '';
        if($context['mode']==='LIVE'&&(strlen($quoted_id)>20||!ctype_digit($quoted_id)||ltrim($quoted_id,'0')!==(string)$plan['id'])){wp_safe_redirect(add_query_arg(['page'=>'runevel','view'=>'settings','runevel_tier'=>$tier,'runevel_period'=>$period],admin_url('admin.php')).'#runevel-store-entry',303);exit;}
        $intent=self::intent(['tier'=>$tier,'period'=>$period,'quoted_version_id'=>$plan!==null?$plan['id']:0]);
        $query=['entry'=>'plugin','tier'=>$tier,'period'=>$period,'request_key'=>$intent['key'],'rv_lang'=>self::storefront_locale()];
        if($plan!==null)$query['plan_version_id']=$plan['id'];
        // This is the fixed public merchant origin or the explicitly bounded local TEST fixture; no caller URL is accepted.
        $location=add_query_arg($query,$context['origin'].'/checkout/');
        $redirectHost=wp_parse_url($context['origin'],PHP_URL_HOST);
        $allowHost=static fn(array $hosts):array=>array_values(array_unique(array_merge($hosts,[$redirectHost])));
        add_filter('allowed_redirect_hosts',$allowHost);
        try{wp_safe_redirect($location,303);}finally{remove_filter('allowed_redirect_hosts',$allowHost);}
        exit;
    }
}
