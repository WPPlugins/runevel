<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Known plugin handover is explicit; unknown whole-document writers always win over our pending output. */
final class Runevel_Languages_Output
{
    public static function register():void
    {
        add_filter('navira_sitemap_object_language',array(__CLASS__,'content_language'),20,3);
        add_filter('pll_rel_hreflang_attributes',array(__CLASS__,'polylang_handover'),PHP_INT_MAX);
        add_filter('wpml_hreflangs_html',array(__CLASS__,'wpml_handover'),PHP_INT_MAX);
    }

    public static function content_language(string $default,string $kind,int $id):string
    {
        $assigned = self::assigned_language($kind, $id);
        if ($assigned !== null) { return $assigned; }
        $locale=Runevel_Languages_Model::locale((string)get_option('WPLANG','ru_RU'));
        return is_string($locale)?strtolower($locale):$default;
    }

    public static function assigned_language(string $kind, int $id): ?string
    {
        $taxonomy='';if($kind==='term'){$term=get_term($id);if($term instanceof WP_Term){$taxonomy=$term->taxonomy;}}
        $group=Runevel_Languages_Store::group($kind,$id,$taxonomy);
        if($group){foreach($group['rows'] as $row){if($row['kind']===$kind&&$row['id']===$id){return strtolower($row['locale']);}}}
        $integration=Runevel_Languages_Model::integration();
        if($integration['name']==='Polylang'&&$integration['available']){
            $function=$kind==='term'?'pll_get_term_language':'pll_get_post_language';
            $locale=function_exists($function)?$function($id,'locale'):false;
            $valid=is_string($locale)?Runevel_Languages_Model::locale($locale):null;
            if(is_string($valid)){return strtolower($valid);}
        }elseif($integration['name']==='WPML'&&$integration['available']){
            $element_id=$id;$type='post_'.get_post_type($id);
            if($kind==='term'){$term=get_term($id,$taxonomy);$element_id=$term instanceof WP_Term?(int)$term->term_taxonomy_id:0;$type='tax_'.$taxonomy;}
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented WPML external filter: https://wpml.org/wpml-hook/wpml_element_language_details/ .
            $details=apply_filters('wpml_element_language_details',null,array('element_id'=>$element_id,'element_type'=>$type));
            $locale=is_object($details)?Runevel_Languages_Model::locale((string)($details->language_code??'')):null;
            if(is_string($locale)){return strtolower($locale);}
        }
        return null;
    }

    public static function current_group():?array
    {
        if(!Runevel_SEO_Indexing::owner_active('canonical')||is_404()||is_feed()||is_admin()){return null;}
        $kind='';$id=0;$taxonomy='';
        if(is_singular()){$kind='post';$id=(int)get_queried_object_id();}
        elseif(is_category()||is_tag()||is_tax()){$term=get_queried_object();if($term instanceof WP_Term){$kind='term';$id=(int)$term->term_id;$taxonomy=$term->taxonomy;}}
        if($id<1){return null;}$group=Runevel_Languages_Store::group($kind,$id,$taxonomy);
        if(!$group){return null;}
        foreach($group['rows'] as $row){if($row['kind']===$kind&&$row['id']===$id
            &&untrailingslashit($row['url'])===untrailingslashit(Runevel_SEO_Indexing::request_url())){return $group;}}
        return null;
    }

    /** A stale managed map still owns its objects; it must not revive a second writer. */
    private static function claimed_integration(string $name):bool
    {
        if(!Runevel_SEO_Indexing::owner_active('canonical')||is_404()||is_feed()||is_admin()
            || !Runevel_SEO_Output::can_emit_languages()){return false;}
        $integration=Runevel_Languages_Model::integration();
        if($integration['name']!==$name||!$integration['available']){return false;}
        $kind='';$id=0;$taxonomy='';
        if(is_singular()){$kind='post';$id=(int)get_queried_object_id();}
        elseif(is_category()||is_tag()||is_tax()){$term=get_queried_object();if($term instanceof WP_Term){$kind='term';$id=(int)$term->term_id;$taxonomy=$term->taxonomy;}}
        if($id<1){return false;}$record=Runevel_Languages_Store::read();
        if(is_wp_error($record)){return false;}
        foreach($record['groups'] as $group){
            if(($group['integration']['name']??'')!==$name){continue;}
            foreach($group['rows'] as $row){
                if(is_array($row)&&($row['blog_id']??null)===get_current_blog_id()
                    &&($row['kind']??'')===$kind&&($row['id']??null)===$id&&($row['taxonomy']??'')===$taxonomy){return true;}
            }
        }
        return false;
    }

    public static function polylang_handover($links)
    {
        return self::claimed_integration('Polylang')?array():$links;
    }

    public static function wpml_handover($html)
    {
        return self::claimed_integration('WPML')?'':$html;
    }

    public static function tags():string
    {
        $group=self::current_group();if(!$group){return '';}$tags='';
        foreach($group['rows'] as $row){$tags.='<link rel="alternate" hreflang="'.esc_attr($row['locale']).'" href="'.esc_url(str_replace('&', '&amp;', (string) ($row['url']))).'">'."\n";}
        if($group['x_default']!==''){$tags.='<link rel="alternate" hreflang="x-default" href="'.esc_url(str_replace('&', '&amp;', (string) ($group['x_default']))).'">'."\n";}
        return $tags;
    }

    public static function has_alternates(string $html):bool
    {
        $parser=new WP_HTML_Tag_Processor($html);
        while($parser->next_tag(array('tag_name'=>'LINK'))){
            if($parser->get_attribute('hreflang')!==null
                &&in_array('alternate',preg_split('/\s+/',strtolower((string)$parser->get_attribute('rel'))),true)){return true;}
        }return false;
    }

    public static function header_allows_indexing():bool
    {
        foreach(headers_list() as $header){if(stripos($header,'X-Robots-Tag:')===0&&preg_match('/\b(?:noindex|none)\b/i',$header)){return false;}}
        return true;
    }

    public static function final_allowed(string $html, string $request_url):bool
    {
        if($request_url===''||self::has_alternates($html)||!self::header_allows_indexing()){return false;}
        $parser=new WP_HTML_Tag_Processor($html);$canonical=array();
        while($parser->next_tag()){
            if($parser->get_tag()==='META'&&in_array(strtolower((string)$parser->get_attribute('name')),array('robots','googlebot'),true)
                &&preg_match('/\b(?:noindex|none)\b/i',(string)$parser->get_attribute('content'))){return false;}
            if($parser->get_tag()==='LINK'&&in_array('canonical',preg_split('/\s+/',strtolower((string)$parser->get_attribute('rel'))),true)){$canonical[]=(string)$parser->get_attribute('href');}
        }
        return count($canonical)===1&&untrailingslashit($canonical[0])===untrailingslashit($request_url);
    }
}
