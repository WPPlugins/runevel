<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** One atomic reciprocal map per site, with explicit approval and exact revision rollback. */
final class Runevel_Languages_Store
{
    public const OPTION='navira_seo_languages';
    private const PREVIEW='navira_languages_preview_';
    private const MAX_BYTES=1048576;


    private static function valid_rows($rows): bool
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < 2 || count($rows) > 32) { return false; }
        $ids = $locales = array();
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 6 || array_diff(array_keys($row), array('blog_id','kind','id','taxonomy','locale','url'))
                || ($row['blog_id'] ?? null) !== get_current_blog_id() || !is_int($row['id'] ?? null) || $row['id'] < 1
                || !in_array($row['kind'] ?? null, array('post','term'), true) || !is_string($row['taxonomy'] ?? null)
                || ($row['kind'] === 'post' && $row['taxonomy'] !== '')
                || ($row['kind'] === 'term' && preg_match('/^[a-z0-9_-]{1,32}$/D', $row['taxonomy']) !== 1)
                || !is_string($row['locale'] ?? null) || preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/D', $row['locale']) !== 1
                || !is_string($row['url'] ?? null)) { return false; }
            $url = wp_parse_url($row['url']);
            if (!is_array($url) || !in_array($url['scheme'] ?? '', array('http','https'), true) || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) || preg_match('/[\x00-\x20\x7f<>]/', $row['url'])) { return false; }
            $id = $row['kind'] . ':' . $row['id'] . ':' . $row['taxonomy']; $locale = strtolower(str_replace('_','-',$row['locale']));
            if (isset($ids[$id]) || isset($locales[$locale])) { return false; }
            $ids[$id] = true; $locales[$locale] = true;
        }
        return true;
    }

    private static function valid_group($group): bool
    {
        if (!is_array($group) || count($group) !== 4 || array_diff(array_keys($group), array('rows','x_default','integration','source_sha256'))
            || !self::valid_rows($group['rows'] ?? null) || !is_string($group['x_default'] ?? null)
            || ($group['x_default'] !== '' && !in_array($group['x_default'], array_column($group['rows'], 'url'), true))
            || !is_string($group['source_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $group['source_sha256']) !== 1
            || !is_array($group['integration'] ?? null) || count($group['integration']) !== 3
            || array_diff(array_keys($group['integration']), array('name','version','available'))
            || !in_array($group['integration']['name'] ?? null, array('manual','WPML','Polylang'), true)
            || !is_bool($group['integration']['available'] ?? null)
            || (!is_string($group['integration']['version'] ?? null) && ($group['integration']['version'] ?? null) !== null)) { return false; }
        return true;
    }

    public static function valid_groups($groups): bool
    {
        if (!is_array($groups) || count($groups) > 100) { return false; }
        foreach ($groups as $key => $group) {
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D',$key) !== 1 || !self::valid_group($group)) { return false; }
        }
        return true;
    }

    private static function groups_shape($value): bool
    {
        if ($value === array()) { return true; }
        if (!$value instanceof stdClass) { return false; }
        foreach ($value as $group) {
            if (!$group instanceof stdClass || !is_array($group->rows ?? null) || !($group->integration ?? null) instanceof stdClass) { return false; }
            foreach ($group->rows as $row) { if (!$row instanceof stdClass) { return false; } }
        }
        return true;
    }

    public static function read()
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $row=$wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",Runevel_Client_Options::name(self::OPTION)), ARRAY_A);
        $raw=is_array($row)?$row['option_value']:null;
        if ($wpdb->last_error!=='') { return Runevel_Languages_Model::error('record'); }
        if ($row===null) { return array('schema'=>'navira.languages.v1','blog_id'=>get_current_blog_id(),
            'home'=>(string)get_option('home'),'version'=>0,'groups'=>array(),'history'=>array(),'_raw'=>null); }
        try {
            $object=is_string($raw)&&strlen($raw)<=self::MAX_BYTES?json_decode($raw,false,32,JSON_THROW_ON_ERROR):null;
            if (!$object instanceof stdClass || !self::groups_shape($object->groups??null) || !is_array($object->history??null)) { return Runevel_Languages_Model::error('record'); }
            foreach ($object->history as $item) {
                if (!$item instanceof stdClass || !self::groups_shape($item->before_groups??null)
                    || !($item->group??null) instanceof stdClass || !is_array($item->rows??null)
                    || !self::groups_shape((object)array('group'=>$item->group))) { return Runevel_Languages_Model::error('record'); }
                foreach ($item->rows as $row_value) { if (!$row_value instanceof stdClass) { return Runevel_Languages_Model::error('record'); } }
            }
            wp_json_encode($object, JSON_THROW_ON_ERROR);
            $v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        } catch (JsonException $error) { return Runevel_Languages_Model::error('record'); }
        if (!is_array($v)||count($v)!==7||array_diff(array_keys($v),array('schema','blog_id','home','version','groups','history','last_batch'))
            ||$v['schema']!=='navira.languages.v1'||$v['blog_id']!==get_current_blog_id()
            ||$v['home']!==(string)get_option('home')||!is_int($v['version'])||$v['version']<1
            ||!is_array($v['groups'])||count($v['groups'])>100||!is_array($v['history'])||count($v['history'])>5
            ||!is_string($v['last_batch'])||!preg_match('/^[a-f0-9]{48}$/D',$v['last_batch'])) { return Runevel_Languages_Model::error('record'); }
        if (!self::valid_groups($v['groups']) || !array_is_list($v['history'])) { return Runevel_Languages_Model::error('record'); }
        foreach ($v['history'] as $batch) {
            if (!is_array($batch) || !is_string($batch['id']??null) || preg_match('/^[a-f0-9]{48}$/D',$batch['id'])!==1
                || !is_int($batch['actor_id']??null) || $batch['actor_id']<1
                || !self::valid_groups($batch['before_groups']??null) || !self::valid_group($batch['group']??null)
                || !self::valid_rows($batch['rows']??null)
                || Runevel_Data_Contract::canonical_json($batch['rows'])!==Runevel_Data_Contract::canonical_json($batch['group']['rows'])
                || !is_string($batch['after_groups_sha256']??null) || preg_match('/^[a-f0-9]{64}$/D',$batch['after_groups_sha256'])!==1
                || !array_key_exists('owner_raw',$batch) || ($batch['owner_raw']!==null&&!is_string($batch['owner_raw']))
                || !in_array($batch['state']??null,array('applied','rolled_back'),true)) { return Runevel_Languages_Model::error('record'); }
        }
        return array_merge($v,array('_raw'=>$raw));
    }

    public static function preview(int $blog_id,int $version,array $rows,string $default_url,bool $reciprocal)
    {
        $allowed=Runevel_Languages_Model::authorize($blog_id,$rows);if(is_wp_error($allowed)){return $allowed;}
        $before=self::read();$owner=Runevel_SEO_Owner::read();
        if(is_wp_error($before)||is_wp_error($owner)){return is_wp_error($before)?$before:$owner;}
        if($version!==$before['version']||$version>PHP_INT_MAX-2){return Runevel_Languages_Model::error('version');}
        $group=Runevel_Languages_Model::validate($rows,$default_url,$reciprocal);if(is_wp_error($group)){return $group;}
        $groups=$before['groups'];$keys=array_map(static fn($r)=>$r['kind'].':'.$r['id'].':'.$r['taxonomy'],$group['rows']);sort($keys);
        foreach($groups as $key=>$old){foreach($old['rows'] as $row){if(in_array($row['kind'].':'.$row['id'].':'.$row['taxonomy'],$keys,true)){unset($groups[$key]);break;}}}
        $groups[hash('sha256',implode('|',$keys))]=$group;ksort($groups);
        if(count($groups)>100){return Runevel_Languages_Model::error('limit');}
        $token=bin2hex(random_bytes(24));$preview=array('blog_id'=>$blog_id,'actor_id'=>get_current_user_id(),
            'home'=>(string)get_option('home'),'before_raw'=>$before['_raw'],'before_version'=>$version,
            'after_groups'=>$groups,'group'=>$group,'owner_raw'=>$owner['_raw'],'approved'=>false,'created_at'=>time());
        $preview['impact']=Runevel_Impact::existing('languages',$preview);if(is_wp_error($preview['impact'])){return $preview['impact'];}
        if(!Runevel_Client_Options::set_transient(self::PREVIEW.$token,$preview,600)){return Runevel_Languages_Model::error('preview');}
        Runevel_Impact::remember($preview['impact'],array('operation'=>'languages','token'=>$token,'preview'=>$preview));
        return array_merge($preview,array('token'=>$token));
    }

    private static function preview_read(string $token)
    {
        if(!preg_match('/^[a-f0-9]{48}$/D',$token)){return Runevel_Languages_Model::error('preview');}
        $v=Runevel_Client_Options::get_transient(self::PREVIEW.$token);
        if(!is_array($v)||count($v)!==11||($v['blog_id']??null)!==get_current_blog_id()
            ||($v['actor_id']??null)!==get_current_user_id()||($v['home']??null)!==(string)get_option('home')
            ||!is_int($v['created_at']??null)||time()-$v['created_at']<0||time()-$v['created_at']>600
            ||!self::valid_group($v['group']??null)||!self::valid_groups($v['after_groups']??null)||!is_bool($v['approved']??null)
            ||!is_int($v['before_version']??null)||$v['before_version']<0||$v['before_version']>PHP_INT_MAX-2||!array_key_exists('before_raw',$v)
            ||($v['before_raw']!==null&&!is_string($v['before_raw']))||!array_key_exists('owner_raw',$v)
            ||($v['owner_raw']!==null&&!is_string($v['owner_raw']))||!is_array($v['impact']??null)
            ||!in_array($v['group'],$v['after_groups'],true)) { return Runevel_Languages_Model::error('preview'); }
        $allowed=Runevel_Languages_Model::authorize($v['blog_id'],$v['group']['rows']);
        $impact=Runevel_Impact::validate_existing('languages',$v);if(is_wp_error($impact)){return $impact;}
        return is_wp_error($allowed)?$allowed:$v;
    }

    public static function approve(string $token,bool $confirmed)
    {
        $v=self::preview_read($token);if(is_wp_error($v)){return $v;}
        if(!$confirmed){return Runevel_Languages_Model::error('approval',400);}
        $before=self::read();$owner=Runevel_SEO_Owner::read();
        if(is_wp_error($before)||is_wp_error($owner)||$before['_raw']!==$v['before_raw']||$owner['_raw']!==$v['owner_raw']){return Runevel_Languages_Model::error('version');}
        $group=Runevel_Languages_Model::validate($v['group']['rows'],$v['group']['x_default'],true);
        if(is_wp_error($group)||$group!==$v['group']){return is_wp_error($group)?$group:Runevel_Languages_Model::error('source');}
        $v['approved']=true;
        return Runevel_Client_Options::set_transient(self::PREVIEW.$token,$v,max(1,600-(time()-$v['created_at'])))?true:Runevel_Languages_Model::error('preview');
    }

    public static function preview_view(string $token) { return self::preview_read($token); }

    /** No nested transaction or implicit commit; all map/source/owner tables must be InnoDB. */
    private static function begin()
    {
        global $wpdb;
        if(!Runevel_Database::autocommit_enabled()){return Runevel_Languages_Model::error('transaction');}
        $tables=array($wpdb->options,$wpdb->posts,$wpdb->postmeta,$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships,$wpdb->termmeta,Runevel_SEO_Metadata::tables()['records']);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ foreach($tables as $table){$status=$wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like($table)),ARRAY_A);
            if(!is_array($status)||($status['Name']??'')!==$table||strtoupper($status['Engine']??'')!=='INNODB'){return Runevel_Languages_Model::error('engine');}}
        // The shared backend guard rejects an existing transaction without changing its data.
        return Runevel_Database::begin_transaction()?true:Runevel_Languages_Model::error('transaction');
    }

    private static function lock(array $rows)
    {
        global $wpdb;
        $shown = $wpdb->hide_errors();
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,'home','siteurl','permalink_structure','rewrite_rules','active_plugins','stylesheet','template','blog_public') ORDER BY option_name FOR UPDATE",Runevel_Client_Options::name(self::OPTION),Runevel_Client_Options::name(Runevel_SEO_Owner::OPTION)));
            if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
            foreach($rows as $row){$id=$row['id'];
                if($row['kind']==='post'){
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$id));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id FOR UPDATE",$id));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT r.term_taxonomy_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON r.term_taxonomy_id=t.term_taxonomy_id WHERE r.object_id=%d ORDER BY r.term_taxonomy_id FOR UPDATE",$id));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    clean_post_cache($id);wp_cache_delete($id,'post_meta');
                }else{
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT term_id FROM {$wpdb->terms} WHERE term_id=%d FOR UPDATE",$id));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id=%d AND taxonomy=%s FOR UPDATE",$id,$row['taxonomy']));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare("SELECT meta_id FROM {$wpdb->termmeta} WHERE term_id=%d ORDER BY meta_id FOR UPDATE",$id));
                    if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
                    clean_term_cache($id,$row['taxonomy']);
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $locked=$wpdb->get_results($wpdb->prepare('SELECT version FROM %i WHERE blog_id=%d AND object_kind=%s AND object_id=%s FOR UPDATE',Runevel_SEO_Metadata::tables()['records'],get_current_blog_id(),$row['kind'],(string)$id));
                if(!is_array($locked)||$wpdb->last_error!==''){return Runevel_Languages_Model::error('lock');}
            }
            return true;
        } finally { $wpdb->show_errors($shown); }
    }

    private static function write(array $before,array $record)
    {
        global $wpdb;unset($record['_raw']);$raw=wp_json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(!is_string($raw)||strlen($raw)>self::MAX_BYTES){return Runevel_Languages_Model::error('limit');}
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ $n=$before['_raw']===null?$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",Runevel_Client_Options::name(self::OPTION),$raw))
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This store requires raw source bytes, row locks or compare-and-swap inside its approval transaction; WordPress cached entity APIs do not preserve that contract, and the writer invalidates affected caches. */ :$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",$raw,Runevel_Client_Options::name(self::OPTION),$before['_raw']));
        return $n===1?true:Runevel_Languages_Model::error('cas');
    }

    private static function changed(array $before,array $after):void
    {
        wp_cache_delete(Runevel_Client_Options::name(self::OPTION),'options');wp_cache_delete('notoptions','options');
        $objects=array();foreach(array_merge(array_values($before),array_values($after)) as $group){foreach($group['rows'] as $row){$objects[$row['kind'].':'.$row['id'].':'.$row['taxonomy']]=$row;}}
        Runevel_SEO_Metadata::page_cache_urls(array_column($objects,'url'));
        foreach($objects as $row){if($row['kind']==='post'){Runevel_SEO_Sitemap::refresh_post($row['id']);}
            else{Runevel_SEO_Sitemap::term_changed($row['id'],0,$row['taxonomy']);}}
    }

    public static function apply(string $token)
    {
        global $wpdb;$v=self::preview_read($token);if(is_wp_error($v)){return $v;}
        if(!$v['approved']){return Runevel_Languages_Model::error('approval',400);}
        // Network observations precede SQL locks; a second local source read follows the lock.
        $current=Runevel_Languages_Model::validate($v['group']['rows'],$v['group']['x_default'],true);
        if(is_wp_error($current)||$current!==$v['group']){return is_wp_error($current)?$current:Runevel_Languages_Model::error('source');}
        $start=self::begin();if(is_wp_error($start)){return $start;}$committed=false;
        try{
            $lock=self::lock($v['group']['rows']);if(is_wp_error($lock)){return $lock;}
            $impact=Runevel_Impact::validate_existing('languages',$v,true);if(is_wp_error($impact)){return $impact;}
            $before=self::read();$owner=Runevel_SEO_Owner::read();
            $current=Runevel_Languages_Model::validate($v['group']['rows'],$v['group']['x_default'],true,false);
            if(is_wp_error($before)||is_wp_error($owner)||is_wp_error($current)||$before['_raw']!==$v['before_raw']
                ||$owner['_raw']!==$v['owner_raw']||$current!==$v['group']){return Runevel_Languages_Model::error('source');}
            $allowed=Runevel_Languages_Model::authorize($v['blog_id'],$v['group']['rows']);if(is_wp_error($allowed)){return $allowed;}
            $batch=bin2hex(random_bytes(24));$record=$before;$record['groups']=$v['after_groups'];$record['version']++;
            $record['last_batch']=$batch;$record['history'][]=array('id'=>$batch,'actor_id'=>get_current_user_id(),
                'before_groups'=>$before['groups'],'after_groups_sha256'=>hash('sha256',wp_json_encode($record['groups'])),
                'owner_raw'=>$owner['_raw'],'rows'=>$v['group']['rows'],'group'=>$v['group'],'state'=>'applied');
            $record['history']=array_slice($record['history'],-5);
            $write=self::write($before,$record);if(is_wp_error($write)){return $write;}
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if($wpdb->query('COMMIT')===false){return Runevel_Languages_Model::error('commit');}$committed=true;
            Runevel_Client_Options::delete_transient(self::PREVIEW.$token);self::changed($before['groups'],$record['groups']);
            Runevel_Impact::record_applied('languages',$token,$v['impact'],array('version'=>$record['version'],'batch_id'=>$batch));
            return array('version'=>$record['version'],'batch_id'=>$batch,'groups'=>$record['groups']);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ }finally{if(!$committed){$wpdb->query('ROLLBACK');}}
    }

    public static function rollback(int $blog_id,int $version,string $batch_id,bool $confirmed)
    {
        global $wpdb;$allowed=Runevel_Languages_Model::authorize($blog_id);if(is_wp_error($allowed)){return $allowed;}
        if(!$confirmed){return Runevel_Languages_Model::error('approval',400);}
        $before=self::read();if(is_wp_error($before)){return $before;}$batch=end($before['history']);
        if($before['version']!==$version||$version===PHP_INT_MAX||($before['last_batch']??null)!==$batch_id||!is_array($batch)
            ||($batch['id']??null)!==$batch_id||($batch['state']??null)!=='applied'
            ||!is_array($batch['before_groups']??null)||!is_array($batch['rows']??null)
            ||hash('sha256',wp_json_encode($before['groups']))!==($batch['after_groups_sha256']??null)){return Runevel_Languages_Model::error('version');}
        $allowed=Runevel_Languages_Model::authorize($blog_id,$batch['rows']);if(is_wp_error($allowed)){return $allowed;}
        $start=self::begin();if(is_wp_error($start)){return $start;}$committed=false;
        try{
            $lock=self::lock($batch['rows']);if(is_wp_error($lock)){return $lock;}
            $current=self::read();$owner=Runevel_SEO_Owner::read();
            $group=Runevel_Languages_Model::validate($batch['group']['rows'],$batch['group']['x_default'],true,false);
            if(is_wp_error($current)||is_wp_error($owner)||is_wp_error($group)||$current['_raw']!==$before['_raw']
                ||$owner['_raw']!==$batch['owner_raw']||$group!==$batch['group']){return Runevel_Languages_Model::error('source');}
            $record=$before;$record['groups']=$batch['before_groups'];$record['version']++;
            $record['history'][count($record['history'])-1]['state']='rolled_back';
            $write=self::write($before,$record);if(is_wp_error($write)){return $write;}
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if($wpdb->query('COMMIT')===false){return Runevel_Languages_Model::error('commit');}$committed=true;
            self::changed($before['groups'],$record['groups']);return array('version'=>$record['version'],'batch_id'=>$batch_id);
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ }finally{if(!$committed){$wpdb->query('ROLLBACK');}}
    }

    public static function group(string $kind,int $id,string $taxonomy=''):?array
    {
        $record=self::read();if(is_wp_error($record)){return null;}
        foreach($record['groups'] as $group){foreach($group['rows'] as $row){
            if(!is_array($row)||!isset($row['kind'],$row['id'],$row['taxonomy'])){return null;}
            if($row['kind']===$kind&&$row['id']===$id&&$row['taxonomy']===$taxonomy){
                $current=Runevel_Languages_Model::validate($group['rows'],$group['x_default'],true,false);
                return is_array($current)&&$current===$group?$group:null;
            }
        }}return null;
    }
}
