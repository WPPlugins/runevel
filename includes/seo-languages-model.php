<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Content languages are explicit data; they never use the administrator's UI locale. */
final class Runevel_Languages_Model
{
    private static ?array $subtags = null;

    public static function error(string $code, int $status = 409): WP_Error
    {
        $copy = array('locale'=>'seo.languages.invalid_locale', 'reciprocal'=>'seo.languages.one_way',
            'unavailable'=>'seo.languages.unavailable', 'query'=>'error.read_unavailable', 'site'=>'seo.languages.foreign_site',
            'missing'=>'seo.languages.translation_missing', 'forbidden'=>'error.forbidden', 'approval'=>'error.apply_unconfirmed');
        return new WP_Error('navira_languages_' . $code,
            Runevel_Copy::text($copy[$code] ?? 'seo.state.conflict'), array('status'=>$status));
    }


    /** Reject malformed installed registry data before matching any locale. */
    private static function valid_subtags(mixed $data): bool
    {
        if (!$data instanceof stdClass || ($data->schema ?? null) !== 'navira.language-subtags.v1') { return false; }
        foreach (array('language', 'script', 'region') as $key) {
            if (!is_array($data->{$key} ?? null) || !array_is_list($data->{$key}) || $data->{$key} === array()) { return false; }
            foreach ($data->{$key} as $value) {
                if (!is_string($value) || $value === '') { return false; }
            }
        }
        if (!($data->preferred ?? null) instanceof stdClass || !($data->variant ?? null) instanceof stdClass) { return false; }
        foreach (get_object_vars($data->preferred) as $key => $value) {
            if (!is_string($key) || !is_string($value) || !preg_match('/^[a-z]{2,3}$/D', $value)) { return false; }
        }
        foreach (get_object_vars($data->variant) as $prefixes) {
            if (!is_array($prefixes) || !array_is_list($prefixes)) { return false; }
            foreach ($prefixes as $prefix) {
                if (!is_string($prefix) || $prefix === '') { return false; }
            }
        }
        return true;
    }

    /** Registered language/script/region/variant subtags; no guessed countries or private extensions. */
    public static function locale(string $input)
    {
        if (self::$subtags === null) {
            $raw = @file_get_contents(RUNEVEL_DIR . 'assets/language-subtags.json');
            $data = is_string($raw) ? json_decode($raw) : null;
            if (!self::valid_subtags($data)) { return self::error('locale',400); }
            self::$subtags = json_decode($raw, true);
        }
        $parts = explode('-', str_replace('_','-', $input));
        $language = strtolower((string)array_shift($parts));
        if (!preg_match('/^[a-z]{2,3}$/D',$language) || !in_array($language,self::$subtags['language'],true)) { return self::error('locale',400); }
        $out = array(self::$subtags['preferred'][$language] ?? $language);
        if ($parts && preg_match('/^[a-z]{4}$/iD',$parts[0])) {
            $script = strtolower(array_shift($parts));
            if (!in_array($script,self::$subtags['script'],true)) { return self::error('locale',400); }
            $out[] = ucfirst($script);
        }
        if ($parts && preg_match('/^(?:[a-z]{2}|[0-9]{3})$/iD',$parts[0])) {
            $region = strtolower(array_shift($parts));
            if (!in_array($region,self::$subtags['region'],true)) { return self::error('locale',400); }
            $out[] = strtoupper($region);
        }
        $seen = array();
        foreach ($parts as $variant) {
            $variant = strtolower($variant);
            if (!preg_match('/^(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3})$/D',$variant)
                || !array_key_exists($variant,self::$subtags['variant']) || isset($seen[$variant])) { return self::error('locale',400); }
            $prefixes = self::$subtags['variant'][$variant]; $prefix = strtolower(implode('-',$out));
            if ($prefixes && !array_filter($prefixes, static fn($p)=>$prefix===strtolower($p)||str_starts_with($prefix,strtolower($p).'-'))) { return self::error('locale',400); }
            $seen[$variant]=true; $out[]=$variant;
        }
        return implode('-',$out);
    }

    public static function integration(): array
    {
        if (defined('POLYLANG_VERSION')) {
            return array('name'=>'Polylang','version'=>(string)POLYLANG_VERSION,
                'available'=>function_exists('pll_get_post_translations') && function_exists('pll_get_post_language'));
        }
        if (defined('ICL_SITEPRESS_VERSION')) {
            return array('name'=>'WPML','version'=>(string)ICL_SITEPRESS_VERSION,
                'available'=>has_filter('wpml_element_trid')!==false && has_filter('wpml_get_element_translations')!==false);
        }
        return array('name'=>'manual','version'=>null,'available'=>true);
    }

    /** Query every content language while retaining other plugins' visibility and SQL filters. */
    public static function query_all_languages(array $arguments): WP_Query|WP_Error
    {
        global $wpdb;
        $arguments['suppress_filters'] = false;
        // Core can cache a failed SELECT as an empty result. These bounded
        // reads must observe database failures and recover on the next request.
        $arguments['cache_results'] = false;
        $integration = self::integration();
        if (!$integration['available']) { return self::error('query',503); }
        if ($integration['name'] === 'Polylang') { $arguments['lang'] = ''; }
        $wpml = $integration['name'] === 'WPML';
        // WPML 5 accepts an explicit query language outside admin, where a
        // global switch to 'all' is rejected. Keep the surrounding scope intact.
        if ($wpml && version_compare($integration['version'], '5.0', '>=')) {
            $arguments['lang'] = 'all';
            $wpml = false;
        }
        $restore = null;
        if ($wpml) {
            if (has_action('wpml_switch_language') === false) { return self::error('query',503); }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented WPML query-language API; this reads the surrounding scope before opening our own.
            $previous = apply_filters('wpml_current_language', null);
            if (!is_string($previous) || $previous === '' || strlen($previous) > 64) { return self::error('query',503); }
            $restore = $previous;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML documents 'all' for an all-language query. Every opened scope is restored below.
            do_action('wpml_switch_language', 'all');
        }
        try {
            $query = new WP_Query($arguments);
            return $wpdb->last_error === '' ? $query : self::error('query',503);
        } catch (Throwable $error) {
            return self::error('query',503);
        } finally {
            if ($wpml) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML 5 uses a nested scope closed by null; WPML 4 restores the saved language name.
                do_action('wpml_switch_language', $restore);
            }
        }
    }

    public static function target(string $kind, int $id, string $taxonomy = '')
    {
        $integration = self::integration();
        if ($integration['name'] !== 'WPML') { return self::target_current_language($kind, $id, $taxonomy); }
        if ($id < 1 || ! $integration['available'] || has_action('wpml_switch_language') === false
            || has_filter('wpml_element_language_code') === false) { return self::error('unavailable'); }
        $element_id = $id;
        $element_type = 'post_' . get_post_type($id);
        if ($kind === 'term' && preg_match('/^[a-z0-9_-]{1,32}$/D', $taxonomy)) {
            global $wpdb;
            // Native get_term can translate its ID before revealing the taxonomy ID.
            // Read the exact mapping before entering that term's language scope.
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact current taxonomy identity is required before native WPML ID adjustment; no projection can establish it. */
            $element_id = (int) $wpdb->get_var($wpdb->prepare('SELECT term_taxonomy_id FROM %i WHERE term_id=%d AND taxonomy=%s', $wpdb->term_taxonomy, $id, $taxonomy));
            if ($wpdb->last_error !== '') { return self::error('query', 503); }
            $element_type = 'tax_' . $taxonomy;
        } elseif ($kind !== 'post' || $taxonomy !== '') { return self::error('missing', 404); }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML identity API uses taxonomy IDs for terms.
        $language = apply_filters('wpml_element_language_code', null, array('element_id' => $element_id, 'element_type' => $element_type));
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Preserve the language scope belonging to the caller.
        $previous = apply_filters('wpml_current_language', null);
        if (!is_string($language) || $language === '' || strlen($language) > 64
            || !is_string($previous) || $previous === '') { return self::error('unavailable'); }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native permalink and metadata filters must see this object's own language.
        do_action('wpml_switch_language', $language);
        try {
            return self::target_current_language($kind, $id, $taxonomy);
        } finally {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML 5 closes one nested scope; legacy WPML 4 restores the saved language.
            do_action('wpml_switch_language', version_compare($integration['version'], '5.0', '>=') ? null : $previous);
        }
    }

    private static function target_current_language(string $kind, int $id, string $taxonomy)
    {
        if ($id < 1) { return self::error('missing',404); }
        if ($kind === 'post' && $taxonomy === '') {
            $source = Runevel_Schema_Store::source_snapshot($id);
            if (is_wp_error($source) || !Runevel_SEO_Indexing::sitemap_post_eligible($source['post'])) { return self::error('unavailable'); }
            return array('object'=>$source['post'],'url'=>(string)get_permalink($source['post']));
        }
        if ($kind === 'term' && preg_match('/^[a-z0-9_-]{1,32}$/D',$taxonomy)) {
            $term = get_term($id,$taxonomy); $tax = get_taxonomy($taxonomy);
            if (!$term instanceof WP_Term || !$tax || !$tax->public
                || Runevel_SEO_Indexing::policy_for('term',(string)$id)['index']==='noindex') { return self::error('unavailable'); }
            $url = get_term_link($term);
            if (is_wp_error($url)) { return self::error('unavailable'); }
            $metadata = Runevel_SEO_Metadata::resolve('term', (string) $id, include_preview: false, public_request: true);
            if (is_wp_error($metadata) || untrailingslashit((string)($metadata['canonical']??''))!==untrailingslashit($url)) { return self::error('unavailable'); }
            return array('object'=>$term,'url'=>$url);
        }
        return self::error('missing',404);
    }

    /** Official installed-version APIs only; never write a plugin's translations. */
    private static function plugin_pair(string $kind, int $id, string $taxonomy)
    {
        $integration=self::integration();
        if (!$integration['available']) { return self::error('missing'); }
        if ($integration['name']==='manual') { return null; }
        if ($integration['name']==='Polylang') {
            $function=$kind==='post'?'pll_get_post_translations':'pll_get_term_translations';
            $locale_function=$kind==='post'?'pll_get_post_language':'pll_get_term_language';
            if (!function_exists($function)||!function_exists($locale_function)) { return self::error('missing'); }
            $ids=$function($id); $out=array();
            foreach (is_array($ids)?$ids:array() as $slug=>$translation_id) {
                $locale=self::locale((string)$locale_function((int)$translation_id,'locale'));
                if (is_wp_error($locale)||isset($out[$locale])) { return self::error('locale',400); }
                $out[$locale]=(int)$translation_id;
            }
        } else {
            $type='post_' . get_post_type($id);
            if ($kind==='term') {
                $term=get_term($id,$taxonomy); if (!$term instanceof WP_Term) { return self::error('missing'); }
                $id=(int)$term->term_taxonomy_id; $type='tax_'.$taxonomy;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented WPML external filter: https://wpml.org/wpml-hook/wpml_element_trid/ . Renaming it would break the integration.
            $trid=apply_filters('wpml_element_trid',null,$id,$type);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented WPML external filter: https://wpml.org/wpml-hook/wpml_get_element_translations/ .
            $translations=apply_filters('wpml_get_element_translations',null,$trid,$type); $out=array();
            foreach (is_array($translations)?$translations:array() as $translation) {
                if (!is_object($translation)||empty($translation->language_code)||empty($translation->element_id)) { return self::error('reciprocal'); }
                $locale=self::locale((string)$translation->language_code); $target_id=(int)$translation->element_id;
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The translation pair uses exact current taxonomy IDs and source/environment snapshots to detect stale approval; cached projections cannot establish that revision. */ if ($kind==='term') { global $wpdb; $target_id=(int)$wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id=%d AND taxonomy=%s",$target_id,$taxonomy)); }
                if (is_wp_error($locale)||isset($out[$locale])) { return self::error('locale',400); }
                $out[$locale]=$target_id;
            }
        }
        ksort($out); return $out;
    }

    public static function discover(string $kind, int $id, string $taxonomy = '')
    {
        $pair=self::plugin_pair($kind,$id,$taxonomy);
        if (is_wp_error($pair)) { return $pair; }
        if ($pair===null) { return array(); }
        $rows=array();
        foreach ($pair as $locale=>$target_id) {
            $target=self::target($kind,$target_id,$taxonomy);
            if (is_wp_error($target)) { return $target; }
            $url=$target['url'];
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this permalink filter name: https://wpml.org/wpml-hook/wpml_permalink/ .
            if (self::integration()['name']==='WPML') { $url=(string)apply_filters('wpml_permalink',$url,$locale,false); }
            $rows[]=array('blog_id'=>get_current_blog_id(),'kind'=>$kind,'id'=>$target_id,'taxonomy'=>$taxonomy,'locale'=>$locale,'url'=>$url);
        }
        return $rows;
    }

    public static function authorize(int $blog_id, array $rows = array())
    {
        if ($blog_id!==get_current_blog_id()) { return self::error('site',403); }
        if (get_current_user_id()<1 || (is_multisite()&&!is_user_member_of_blog(get_current_user_id(),$blog_id))
            || !current_user_can('runevel_manage_settings')) { return self::error('forbidden',403); }
        foreach ($rows as $row) {
            if (($row['blog_id']??null)!==$blog_id) { return self::error('site',403); }
            if (($row['kind']??'')==='post' && !current_user_can('edit_post',(int)($row['id']??0))) { return self::error('forbidden',403); }
            if (($row['kind']??'')==='term') {
                $tax=get_taxonomy((string)($row['taxonomy']??''));
                if (!$tax||!current_user_can($tax->cap->edit_terms)) { return self::error('forbidden',403); }
            }
        }
        return true;
    }

    /** A real anonymous GET: redirects, missing/self-mismatched canonical and noindex all reject. */
    private static function observe(string $url, array $rows)
    {
        $response=wp_safe_remote_get($url,array('timeout'=>5,'redirection'=>0,'cookies'=>array(),
            'headers'=>array('Cache-Control'=>'no-cache'),'limit_response_size'=>4194305,'sslverify'=>true));
        if (is_wp_error($response)||(int)wp_remote_retrieve_response_code($response)!==200) { return self::error('unavailable'); }
        $body=(string)wp_remote_retrieve_body($response);
        if (strlen($body)>4194304 || stripos($body,'</head>')===false
            || stripos((string)wp_remote_retrieve_header($response,'content-type'),'text/html')!==0
            || preg_match('/(?:^|[\s,:])(?:noindex|none)(?:$|[\s,])/i',implode(',',(array)wp_remote_retrieve_header($response,'x-robots-tag')))) { return self::error('unavailable'); }
        $parser=new WP_HTML_Tag_Processor($body); $canonicals=array();
        while ($parser->next_tag()) {
            $tag=$parser->get_tag();
            if ($tag==='LINK' && in_array('canonical',preg_split('/\s+/',strtolower((string)$parser->get_attribute('rel'))),true)) { $canonicals[]=(string)$parser->get_attribute('href'); }
            if ($tag==='LINK' && $parser->get_attribute('hreflang')!==null) {
                $language=(string)$parser->get_attribute('hreflang');$href=(string)$parser->get_attribute('href');$matched=false;
                $actual_locale=$language==='x-default'?'x-default':self::locale($language);
                if(is_wp_error($actual_locale)){return self::error('unavailable');}
                foreach($rows as $row){
                    if(!is_array($row)||($row['url']??null)!==$href||!is_string($row['locale']??null)){continue;}
                    $expected=self::locale($row['locale']);if(is_wp_error($expected)){continue;}
                    if($actual_locale==='x-default'||$actual_locale===$expected){$matched=true;break;}
                    $integration=self::integration();
                    if($integration['name']==='Polylang'){
                        $function=($row['kind']??'')==='post'?'pll_get_post_language':'pll_get_term_language';
                        if(function_exists($function)&&$language===(string)$function((int)($row['id']??0),'slug')
                            &&$actual_locale===explode('-',$expected)[0]){$matched=true;break;}
                    }elseif($integration['name']==='WPML'&&!str_contains($expected,'-')&&explode('-',$actual_locale)[0]===$expected){$matched=true;break;}
                }
                if(!$matched){return self::error('unavailable');}
            }
            if ($tag==='META' && in_array(strtolower((string)$parser->get_attribute('name')),array('robots','googlebot'),true)
                && preg_match('/(?:^|[\s,])(?:noindex|none)(?:$|[\s,])/i',(string)$parser->get_attribute('content'))) { return self::error('unavailable'); }
        }
        return count($canonicals)===1&&untrailingslashit($canonicals[0])===untrailingslashit($url)
            ? array('status'=>200,'canonical'=>$canonicals[0],'indexable'=>true) : self::error('unavailable');
    }

    public static function validate(array $rows, string $default_url, bool $reciprocal, bool $http = true)
    {
        if (!array_is_list($rows)||count($rows)<2||count($rows)>32||!$reciprocal) { return self::error('reciprocal'); }
        $seen_ids=array();$normalized=array();$sources=array();$integration=self::integration();$expected_pair=null;
        foreach ($rows as $row) {
            $keys=array('blog_id','kind','id','taxonomy','locale','url');
            if (!is_array($row)||count($row)!==count($keys)||array_diff(array_keys($row),$keys)
                || ($row['blog_id']??null)!==get_current_blog_id()||!is_int($row['id']??null)||!is_string($row['locale']??null)
                || !is_string($row['url']??null)||!is_string($row['taxonomy']??null)||!is_string($row['kind']??null)) { return self::error('site',403); }
            $locale=self::locale($row['locale']); if (is_wp_error($locale)) { return $locale; }
            $key=$row['kind'].':'.$row['id'].':'.$row['taxonomy'];
            if (isset($seen_ids[$key])||isset($normalized[$locale])) { return self::error('reciprocal'); }
            $target=self::target($row['kind'],$row['id'],$row['taxonomy']); if (is_wp_error($target)) { return $target; }
            $pair=self::plugin_pair($row['kind'],$row['id'],$row['taxonomy']); if (is_wp_error($pair)) { return $pair; }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML owns this permalink filter name: https://wpml.org/wpml-hook/wpml_permalink/ .
            $url=$target['url']; if ($integration['name']==='WPML') { $url=(string)apply_filters('wpml_permalink',$url,$locale,false); }
            $parts=wp_parse_url($row['url']);
            if (!is_array($parts)||!in_array($parts['scheme']??'',array('http','https'),true)||empty($parts['host'])
                || isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||preg_match('/[\x00-\x20\x7f<>]/',$row['url'])
                || $row['url']!==$url) { return self::error('unavailable'); }
            if ($pair!==null) {
                if (($pair[$locale]??null)!==$row['id'] || ($expected_pair!==null&&$expected_pair!==$pair)) { return self::error('reciprocal'); }
                $expected_pair=$pair;
            }
            if ($http && is_wp_error($actual=self::observe($url,$rows))) { return $actual; }
            $seen_ids[$key]=true;$row['locale']=$locale;$normalized[$locale]=$row;
            $sources[$key]=self::source($row); if (is_wp_error($sources[$key])) { return $sources[$key]; }
        }
        ksort($normalized);ksort($sources);
        if ($expected_pair!==null) {
            $actual_pair=array();foreach ($normalized as $locale=>$row){$actual_pair[$locale]=$row['id'];}
            if ($actual_pair!==$expected_pair) { return self::error('reciprocal'); }
        }
        if ($default_url!==''&&!in_array($default_url,array_column($normalized,'url'),true)) { return self::error('unavailable'); }
        $environment=array();global $wpdb;
        foreach (array('home','siteurl','permalink_structure','rewrite_rules','active_plugins','stylesheet','template','blog_public') as $name) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The translation pair uses exact current taxonomy IDs and source/environment snapshots to detect stale approval; cached projections cannot establish that revision. */ $environment[$name]=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$name));
            if ($wpdb->last_error!=='') { return self::error('query', 503); }
        }
        $environment['network_plugins']=is_multisite()?get_site_option('active_sitewide_plugins',array()):array();
        return array('rows'=>array_values($normalized),'x_default'=>$default_url,'integration'=>$integration,
            'source_sha256'=>hash('sha256',wp_json_encode(array($sources,$environment,$expected_pair,$integration))));
    }

    private static function source(array $row)
    {
        global $wpdb;$id=$row['id'];$kind=$row['kind'];
        $queries=$kind==='post'?array($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d",$id),
            $wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id",$id),
            $wpdb->prepare("SELECT r.*,t.* FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON r.term_taxonomy_id=t.term_taxonomy_id WHERE r.object_id=%d ORDER BY r.term_taxonomy_id",$id))
            :array($wpdb->prepare("SELECT * FROM {$wpdb->terms} WHERE term_id=%d",$id),
            $wpdb->prepare("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id=%d AND taxonomy=%s",$id,$row['taxonomy']),
            $wpdb->prepare("SELECT * FROM {$wpdb->termmeta} WHERE term_id=%d ORDER BY meta_id",$id));
        $queries[]=$wpdb->prepare('SELECT * FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s',Runevel_SEO_Metadata::tables()['records'],get_current_blog_id(),$kind,(string)$id);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Every query in this private list is produced by prepare() immediately above; no external SQL is accepted.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The translation pair uses exact current taxonomy IDs and source/environment snapshots to detect stale approval; cached projections cannot establish that revision. */ $out=array();foreach($queries as $query){$v=$wpdb->get_results($query,ARRAY_A);if($wpdb->last_error!==''||!is_array($v)){return self::error('source');}
            // Aggregate taxonomy counts include unrelated objects; the pair identity remains in its relationships and description.
            foreach($v as &$source_row){if(isset($source_row['term_taxonomy_id'],$source_row['taxonomy'])){unset($source_row['count']);}}unset($source_row);
            $out[]=$v;}
        return $out;
    }
}
