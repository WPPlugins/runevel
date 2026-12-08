<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared public projection. Credentials and provider requests are not exported. */
final class Runevel_Drafts_Read
{
    public const OPTION = 'navira_ai_drafts';
    public const KIND = 'ai_draft_request';
    public const ARTICLE = 'article';
    public const LEAD_LINK = 'lead_link';
    public const EDITORIAL_OPERATIONS = array(self::ARTICLE, self::LEAD_LINK);
    public const LINK_VARIANTS = 'link_variants';
    public const RELATED_ORDER = 'related_order';
    public const LINK_FEATURES = array(self::LINK_VARIANTS, self::RELATED_ORDER);
    public const OPERATIONS = array('title','description','outline','paragraph','questions','image_alt','image',self::LINK_VARIANTS,self::RELATED_ORDER,self::ARTICLE,self::LEAD_LINK);
    public static function scope(int $blog): bool
    {
        if (class_exists('Runevel_AI_Service_Context',false) && Runevel_AI_Service_Context::active()) {
            return defined('RUNEVEL_EDITION') && RUNEVEL_EDITION==='pro' && $blog===get_current_blog_id();
        }
        return Runevel_AI_Read::scope($blog);
    }
    public static function error(string $field, string $copy = 'seo.error.validation', int $status = 422): WP_Error
    {
        return new WP_Error('navira_drafts_'.$field,Runevel_Copy::text($copy),array('field'=>$field,'status'=>$status,'message_key'=>$copy));
    }
    private static function config_shape($value, bool $fallback = false): bool
    {
        if ($value === array()) { return !$fallback; }
        if (!$value instanceof stdClass) { return false; }
        $v = get_object_vars($value); if ($v === array()) { return !$fallback; }
        $required = array('mode','protocol','endpoint','model','vision','allowed_fields','budget_minor','currency','cost_minor','cost_confirmed','image');
        if (array_diff($required, array_keys($v)) || array_diff(array_keys($v), array_merge($required, array('provider','pricing','fallbacks','key_configured','oauth_scope')))
            || !in_array($v['mode'], array('local','https'), true)
            || !in_array($v['protocol'], array('native_json','chat_completions','provider_chat_completions'), true)
            || !is_string($v['endpoint']) || !is_string($v['model']) || !is_string($v['currency'])
            || ($v['currency'] !== '' && !preg_match('/^[A-Z]{3}$/D', $v['currency']))
            || !is_bool($v['vision']) || !is_bool($v['cost_confirmed'])
            || !is_int($v['budget_minor']) || $v['budget_minor'] < 0 || $v['budget_minor'] > 1000000000
            || ($v['cost_minor'] !== null && (!is_int($v['cost_minor']) || $v['cost_minor'] < 0 || $v['cost_minor'] > 1000000000))
            || (array_key_exists('key_configured', $v) && !is_bool($v['key_configured']))
            || !is_array($v['allowed_fields']) || !array_is_list($v['allowed_fields']) || count($v['allowed_fields']) > 4) { return false; }
        foreach ($v['allowed_fields'] as $field) {
            if (!is_string($field) || !in_array($field, array('approved_facts','selected_content','evidence_refs','constraints'), true)) { return false; }
        }
        if (count(array_unique($v['allowed_fields'])) !== count($v['allowed_fields'])) { return false; }
        if ($v['protocol'] === 'provider_chat_completions') {
            if (!in_array($v['provider'] ?? null, array('openai','yandex','cloudru','gigachat','deepseek'), true) || !($v['pricing'] ?? null) instanceof stdClass) { return false; }
            $pricing = get_object_vars($v['pricing']);
            $keys = array('input_micros_per_million','output_micros_per_million','max_input_tokens','max_output_tokens');
            if ($v['provider']==='deepseek') { $keys[]='cached_input_micros_per_million'; }
            if (count($pricing) !== count($keys) || array_diff($keys, array_keys($pricing))) { return false; }
            foreach ($pricing as $amount) { if (!is_int($amount) || $amount < 1) { return false; } }
        } elseif (isset($v['provider']) || isset($v['pricing'])) { return false; }
        if (($v['provider'] ?? '') === 'gigachat') {
            if (!in_array($v['oauth_scope'] ?? '', array('GIGACHAT_API_PERS','GIGACHAT_API_B2B','GIGACHAT_API_CORP'), true)) { return false; }
        } elseif (array_key_exists('oauth_scope', $v)) { return false; }
        if ($v['image'] !== null) {
            if (!$v['image'] instanceof stdClass) { return false; }
            $image = get_object_vars($v['image']);
            $keys = array('mode','endpoint','model','cost_minor','cost_confirmed');
            if (array_diff($keys, array_keys($image)) || array_diff(array_keys($image), array_merge($keys, array('key_configured')))
                || !in_array($image['mode'], array('local','https'), true) || !is_string($image['endpoint']) || !is_string($image['model'])
                || !is_bool($image['cost_confirmed']) || !is_int($image['cost_minor']) || $image['cost_minor'] < 0 || $image['cost_minor'] > 1000000000
                || (array_key_exists('key_configured', $image) && !is_bool($image['key_configured']))) { return false; }
        }
        if (array_key_exists('fallbacks', $v)) {
            if ($fallback || !is_array($v['fallbacks']) || !array_is_list($v['fallbacks']) || count($v['fallbacks']) > 3) { return false; }
            foreach ($v['fallbacks'] as $profile) { if (!self::config_shape($profile, true)) { return false; } }
        }
        return true;
    }
    public static function state(): array
    {
        if (!self::scope(get_current_blog_id())) { throw new RuntimeException('scope'); }
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current owned draft/job and reserved-currency state is schema/site checked before projection; raw JSON/error semantics and fresh workflow/balance state cannot be supplied by an entity cache. */ $row=$wpdb->get_row($wpdb->prepare('SELECT option_value FROM '.$wpdb->options.' WHERE option_name=%s',Runevel_Client_Options::name(self::OPTION)),ARRAY_A);
        $raw=$row===null?null:$row['option_value'];
        if ($wpdb->last_error!=='') { throw new RuntimeException('storage'); }
        if ($raw!==null) {
            $ast=Runevel_Strict_Json::decode_object($raw);
            if (!self::config_shape($ast->config??null) || (property_exists($ast,'reserved_by_currency')
                && !$ast->reserved_by_currency instanceof stdClass && $ast->reserved_by_currency!==array())) { throw new RuntimeException('state_shape'); }
        }
        $v=$raw===null ? array('schema'=>'navira.ai-drafts.v1','blog_id'=>get_current_blog_id(),'site'=>home_url('/'),'version'=>0,
            'config'=>array(),'config_version'=>0,'reserved_minor'=>0) : json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (($v['schema']??'')!=='navira.ai-drafts.v1' || ($v['blog_id']??0)!==get_current_blog_id()
            || ($v['site']??'')!==home_url('/') || !is_int($v['version']??null) || !is_int($v['config_version']??null)
            || $v['version']<0 || $v['config_version']<0 || !is_array($v['config']??null) || !is_int($v['reserved_minor']??null) || $v['reserved_minor']<0) { throw new RuntimeException('state'); }
        $currency=$v['config']['currency']??'';
        if (!is_string($currency) || ($currency!=='' && !preg_match('/^[A-Z]{3}$/D',$currency))
            || ($currency==='' && $v['reserved_minor']!==0)) { throw new RuntimeException('state_currency'); }
        $balances=array_key_exists('reserved_by_currency',$v)?$v['reserved_by_currency']:
            ($currency===''?array():array($currency=>$v['reserved_minor']));
        if (!is_array($balances)) { throw new RuntimeException('state_balances'); }
        foreach ($balances as $code=>$amount) {
            if (!is_string($code) || !preg_match('/^[A-Z]{3}$/D',$code) || !is_int($amount)
                || $amount<0 || $amount>1000000000) { throw new RuntimeException('state_balances'); }
        }
        if ($currency!=='' && (!array_key_exists($currency,$balances) || $balances[$currency]!==$v['reserved_minor'])) {
            throw new RuntimeException('state_balance_mismatch');
        }
        $v['reserved_by_currency']=$balances;
        return $v;
    }

    private static function request_hex($value, int $length): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{'.$length.'}$/D',$value)===1;
    }
    private static function request_strings($value): bool
    {
        if (!is_array($value) || !array_is_list($value)) { return false; }
        foreach ($value as $text) { if (!is_string($text)) { return false; } }
        return true;
    }
    private static function request_target($value, int $post): bool
    {
        if (!$value instanceof stdClass || ($value->post_id??null)!==$post) { return false; }
        foreach (array('post_type','post_status','post_password','post_title','post_excerpt','post_content','post_modified','post_modified_gmt') as $key) {
            if (!is_string($value->$key??null)) { return false; }
        }
        return property_exists($value,'owner_raw') && ($value->owner_raw===null || is_string($value->owner_raw));
    }
    private static function request_response($value, string $operation): bool
    {
        if (!$value instanceof stdClass || !is_bool($value->needs_review ?? null)
            || !self::request_strings($value->evidence_refs ?? null)) { return false; }
        if ($operation === self::LEAD_LINK) {
            return $value->needs_review && count($value->evidence_refs) === 1
                && class_exists('Runevel_Lead_Repair', false) && Runevel_Lead_Repair::phrase($value->draft ?? null);
        }
        if ($operation !== self::ARTICLE) { return is_string($value->draft ?? null); }
        return class_exists('Runevel_Article_Content', false) && $value->needs_review && $value->evidence_refs !== array()
            && Runevel_Article_Content::valid_draft($value->draft ?? null);
    }
    private static function request_error($value): bool
    {
        return $value===null || ($value instanceof stdClass && is_string($value->field??null)
            && is_int($value->status??null) && $value->status>=100 && $value->status<=599
            && is_string($value->message_key??null));
    }

    private static function request_usage($value): bool
    {
        if ($value===null) { return true; }
        if (!$value instanceof stdClass) { return false; }
        foreach (array('input_tokens','output_tokens','cost_micros') as $key) {
            if (!is_int($value->$key??null) || $value->$key<0) { return false; }
        }
        foreach (array('total_tokens','cost_minor') as $key) {
            if (property_exists($value,$key) && (!is_int($value->$key) || $value->$key<0)) { return false; }
        }
        foreach (array('currency','provider','configured_model','cost_source') as $key) {
            if (property_exists($value,$key) && !is_string($value->$key)) { return false; }
        }
        if (property_exists($value,'provider_model') && $value->provider_model!==null && !is_string($value->provider_model)) { return false; }
        $provider=$value->provider??(($value->currency??'')==='USD'?'openai':'');
        if ($provider==='openai' && ($value->provider_model??null)===null && !is_string($value->configured_model??null)) { return false; }
        if (property_exists($value,'pricing')) {
            if (!$value->pricing instanceof stdClass) { return false; }
            foreach (get_object_vars($value->pricing) as $amount) { if (!is_int($amount) || $amount<0) { return false; } }
        }
        return true;
    }
    private static function request_metadata($value): bool
    {
        if ($value===array()) { return true; }
        if (!$value instanceof stdClass) { return false; }
        foreach (get_object_vars($value) as $field=>$part) {
            if (!in_array($field,Runevel_SEO_Metadata::FIELDS,true)) { return false; }
            if ($field==='indexing') {
                if (!$part instanceof stdClass) { return false; }
                foreach (get_object_vars($part) as $item) { if (!is_string($item)) { return false; } }
            } elseif ($field==='social_image_id') {
                if (!is_int($part) || $part<0) { return false; }
            } elseif ($field==='watermark_enabled') {
                if (!is_bool($part)) { return false; }
            } elseif (!is_string($part)) { return false; }
        }
        return true;
    }
    private static function request_application(stdClass $r): bool
    {
        $a=$r->application;
        if ($a===null) { return !in_array($r->state,array('applying','applied','rolled_back'),true); }
        if (!$a instanceof stdClass || !in_array($r->state,array('applying','applied','rolled_back'),true)
            || !self::request_hex($a->approval_id??null,48)) { return false; }
        $kind=in_array($r->operation,array('title','description'),true)?'metadata':$r->operation;
        if (($a->kind??null)!==$kind || ($r->state==='applying' && $kind!=='metadata')) { return false; }
        if ($kind==='metadata') {
            $p=$a->preview??null;
            if (!$p instanceof stdClass || ($p->schema??null)!=='navira.seo-metadata-preview.v1'
                || ($p->blog_id??null)!==$r->blog_id || ($p->actor_id??null)!==$r->actor_id
                || !is_int($p->owner_map_version??null) || $p->owner_map_version<0
                || !self::request_hex($p->token??null,48) || !is_array($p->changes??null)
                || !array_is_list($p->changes) || count($p->changes)!==1 || !$p->changes[0] instanceof stdClass
                || !($p->impact??null) instanceof stdClass || ($p->impact->schema??null)!=='navira.seo-impact.v1'
                || ($p->impact->blog_id??null)!==$r->blog_id || ($p->impact->operation??null)!=='metadata') { return false; }
            $c=$p->changes[0];
            if (($c->kind??null)!=='post' || ($c->id??null)!==(string)$r->post_id
                || !is_int($c->expected_version??null) || $c->expected_version<0 || $c->expected_version>PHP_INT_MAX-2
                || !self::request_hex($c->source_revision??null,64)) { return false; }
            foreach (array('before','after') as $key) {
                if (!property_exists($a,$key) || !property_exists($c,$key) || !self::request_metadata($a->$key)
                    || !self::request_metadata($c->$key) || $a->$key!=$c->$key) { return false; }
            }
            foreach (array('before_render','after_render') as $key) {
                if (!($c->$key??null) instanceof stdClass) { return false; }
                foreach (array('title','description','canonical','social_title','social_description','social_image_url','social_image_alt') as $field) {
                    if (!is_string($c->$key->$field??null)) { return false; }
                }
            }
            if ($r->state!=='applying' || property_exists($a,'receipt')) {
                if (!($a->receipt??null) instanceof stdClass || !self::request_hex($a->receipt->batch_id??null,48)
                    || ($a->receipt->blog_id??null)!==$r->blog_id) { return false; }
            }
            return true;
        }
        if (!self::request_target($a->before??null,$r->post_id)) { return false; }
        if (property_exists($a, 'lead_format') && ($kind !== self::LEAD_LINK || $a->lead_format !== 'button')) { return false; }
        if (property_exists($a, 'public_read')) {
            $read = $a->public_read;
            if ($kind !== self::LEAD_LINK || !$read instanceof stdClass || count(get_object_vars($read)) !== 3
                || !is_string($read->at ?? null) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $read->at)
                || !is_string($read->applied_at ?? null) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+00:00$/D', $read->applied_at)
                || $read->applied_at > $read->at || !self::request_hex($read->html_sha256 ?? null, 64)) { return false; }
        }
        if ($kind==='image_alt') {
            if (($a->image_id??null)!==$r->target->image_id || !is_string($a->after??null)
                || !is_array($a->before_alt_rows??null) || !array_is_list($a->before_alt_rows) || count($a->before_alt_rows)>1) { return false; }
            foreach ($a->before_alt_rows as $row) {
                if (!$row instanceof stdClass || !property_exists($row,'meta_value')
                    || ($row->meta_value!==null && !is_string($row->meta_value))
                    || !(is_int($row->meta_id??null) || (is_string($row->meta_id??null) && preg_match('/^[1-9][0-9]*$/D',$row->meta_id)))
                    || (int)$row->meta_id<1 || (string)(int)$row->meta_id!==(string)$row->meta_id) { return false; }
            }
            return true;
        }
        if ($kind==='image') {
            $after=$a->after??null;
            if (!$after instanceof stdClass || !is_int($after->attachment_id??null) || $after->attachment_id<1
                || !is_string($after->file??null) || !self::request_hex($after->sha256??null,64)
                || !self::request_hex($after->signature??null,64) || ($after->generated??null)!==true
                || (property_exists($a,'reviewed_draft') && !is_string($a->reviewed_draft))) { return false; }
            return true;
        }
        return self::request_target($a->after??null,$r->post_id);
    }
    /** Validate stored data without re-resolving historical posts, assets or provider accounts. */
    public static function decode_request(string $raw, ?string $fingerprint=null, ?string $status=null): array
    {
        if (str_starts_with($raw,"\xEF\xBB\xBF")) { $raw=substr($raw,3); }
        $r=Runevel_Strict_Json::decode_object($raw,64);
        $required=array('schema','id','blog_id','site','post_id','actor_id','operation','locale','user','target','image',
            'input_sha256','config_version','state','created_at','updated_at','reserved_minor','actual_cost_minor','currency','response','error','application');
        if (array_diff($required,array_keys(get_object_vars($r))) || $r->schema!=='navira.ai-draft-request.v1'
            || !self::request_hex($r->id,32) || $r->blog_id!==get_current_blog_id() || $r->site!==home_url('/')
            || !in_array($r->operation,self::OPERATIONS,true) || !Runevel_Locale::content_language($r->locale)
            || !in_array($r->state,array('sending','uncertain','error','draft','applying','applied','rolled_back'),true)
            || !is_int($r->post_id) || !is_int($r->actor_id) || !is_int($r->config_version) || $r->config_version<0
            || !self::request_hex($r->input_sha256,64) || !is_int($r->reserved_minor) || $r->reserved_minor<0
            || ($r->actual_cost_minor!==null && (!is_int($r->actual_cost_minor) || $r->actual_cost_minor<0))
            || !is_string($r->currency) || ($r->currency!=='' && !preg_match('/^[A-Z]{3}$/D',$r->currency))
            || !$r->user instanceof stdClass || ($r->user->operation??null)!==$r->operation || ($r->user->locale??null)!==$r->locale
            || !self::request_error($r->error)) { throw new RuntimeException('request_shape'); }
        foreach (array('created_at','updated_at') as $key) {
            if (!is_string($r->$key) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})$/D',$r->$key)!==1) { throw new RuntimeException('request_time'); }
        }
        foreach (array('approved_facts','evidence_refs','constraints') as $key) {
            if (property_exists($r->user,$key) && !self::request_strings($r->user->$key)) { throw new RuntimeException('request_user'); }
        }
        if ((property_exists($r->user,'selected_content') && !is_string($r->user->selected_content))
            || ($r->operation==='paragraph' && !is_string($r->user->selected_content??null))) { throw new RuntimeException('request_user'); }
        if (property_exists($r,'hosted_tenant')) {
            if (!self::request_hex($r->hosted_tenant,32) || !is_string($r->hosted_origin??null)
                || !str_starts_with($r->hosted_origin,'https://') || $r->post_id!==0 || $r->actor_id<0
                || $r->target!==array() || $r->image!==null || in_array($r->operation,array('image','image_alt'),true)) { throw new RuntimeException('request_hosted'); }
        } elseif ($r->operation === self::ARTICLE) {
            if ($r->post_id < 0 || $r->actor_id < 1 || !$r->target instanceof stdClass
                || !self::request_hex($r->target->article_topic_id ?? null, 64)
                || !self::request_hex($r->target->article_revision ?? null, 64)
                || ($r->post_id > 0 && !self::request_target($r->target, $r->post_id))
                || ($r->post_id === 0 && count(get_object_vars($r->target)) !== 2)) {
                throw new RuntimeException('request_article_target');
            }
        } elseif ($r->post_id<1 || $r->actor_id<1 || !self::request_target($r->target,$r->post_id)) { throw new RuntimeException('request_target'); }
        if ($r->operation === self::LEAD_LINK && !property_exists($r, 'hosted_tenant')) {
            $link = $r->target->lead_link ?? null;
            if (!$link instanceof stdClass || ($link->source_id ?? null) !== $r->post_id
                || !is_int($link->service_id ?? null) || $link->service_id < 1 || $link->service_id === $r->post_id) {
                throw new RuntimeException('request_lead_target');
            }
            foreach (array('source_url', 'source_title', 'service_url', 'service_title') as $field) {
                if (!is_string($link->$field ?? null) || $link->$field === '') { throw new RuntimeException('request_lead_target'); }
            }
        }
        if ($r->operation === self::LINK_VARIANTS && !property_exists($r, 'hosted_tenant')
            && (!is_string($r->target->autolink_target ?? null) || $r->target->autolink_target === '')) {
            throw new RuntimeException('request_target');
        }
        if ($r->operation==='image_alt') {
            $i=$r->image;
            if (!$i instanceof stdClass || !is_int($i->attachment_id??null) || $i->attachment_id<1
                || ($i->mime??null)!=='image/png' || !self::request_hex($i->sha256??null,64) || !is_string($i->bytes_base64??null)
                || ($r->target->image_id??null)!==$i->attachment_id || ($r->target->image_sha256??null)!==$i->sha256
                || !is_string($r->target->image_alt??null)) { throw new RuntimeException('request_image'); }
        } elseif ($r->image!==null) { throw new RuntimeException('request_image'); }
        if ($r->response!==null && !self::request_response($r->response, $r->operation)) { throw new RuntimeException('request_response'); }
        if (in_array($r->state,array('draft','applying','applied','rolled_back'),true) && $r->response===null) { throw new RuntimeException('request_response'); }
        if (!self::request_application($r)) { throw new RuntimeException('request_application'); }
        foreach (array('send_deadline_at','client_send_deadline_at') as $key) {
            if (property_exists($r,$key) && (!is_int($r->$key) || $r->$key<0)) { throw new RuntimeException('request_deadline'); }
        }
        if ((property_exists($r,'route_complete') && !is_bool($r->route_complete))
            || (property_exists($r,'parent_request_id') && !self::request_hex($r->parent_request_id,32))
            || (property_exists($r,'provider_http_status') && $r->provider_http_status!==null && !is_int($r->provider_http_status))
            || (property_exists($r,'token_usage') && !self::request_usage($r->token_usage))) { throw new RuntimeException('request_route'); }
        if (property_exists($r,'attempts')) {
            if (!is_array($r->attempts) || !array_is_list($r->attempts)) { throw new RuntimeException('request_attempts'); }
            foreach ($r->attempts as $attempt) {
                if (!$attempt instanceof stdClass || !is_string($attempt->provider??null) || !is_string($attempt->model??null)
                    || !in_array($attempt->state??null,array('sending','uncertain','error','draft','not_sent'),true)
                    || !self::request_error($attempt->error??null)
                    || (isset($attempt->reserved_minor) && (!is_int($attempt->reserved_minor) || $attempt->reserved_minor<0))
                    || (isset($attempt->currency) && !is_string($attempt->currency))
                    || (isset($attempt->actual_cost_minor) && (!is_int($attempt->actual_cost_minor) || $attempt->actual_cost_minor<0))
                    || (isset($attempt->token_usage) && !self::request_usage($attempt->token_usage))) { throw new RuntimeException('request_attempt'); }
                if (isset($attempt->reserved_minor,$attempt->currency) && !property_exists($attempt,'actual_cost_minor')) { throw new RuntimeException('request_attempt'); }
                if ($attempt->state!=='not_sent') {
                    if (!self::request_hex($attempt->id??null,32) || !is_int($attempt->reserved_minor??null)
                        || $attempt->reserved_minor<0 || !is_string($attempt->currency??null)
                        || !property_exists($attempt,'actual_cost_minor') || ($attempt->actual_cost_minor!==null && (!is_int($attempt->actual_cost_minor) || $attempt->actual_cost_minor<0))
                        || (isset($attempt->http_status) && !is_int($attempt->http_status))
                        || (isset($attempt->token_usage) && !self::request_usage($attempt->token_usage))) { throw new RuntimeException('request_attempt'); }
                }
            }
        }
        if (property_exists($r,'client_service')) {
            $p=$r->client_payload??null;
            if ($r->client_service!==true || property_exists($r,'hosted_tenant') || !$p instanceof stdClass
                || !in_array($p->schema??null,array('navira.client-ai-request.v1','runevel.client-ai-primary-only.v2'),true) || ($p->request_id??null)!==$r->id
                || ($p->operation??null)!==$r->operation || ($p->locale??null)!==$r->locale
                || !is_string($p->billing_locale??null) || preg_match('/^[a-z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/D',$p->billing_locale)!==1 || !($p->user??null) instanceof stdClass
                || !($p->max_charge??null) instanceof stdClass || !is_string($p->max_charge->currency??null)
                || !is_string($p->max_charge->amount_minor??null) || !preg_match('/^(?:0|[1-9][0-9]*)$/D',$p->max_charge->amount_minor)
                || !property_exists($r,'client_receipt') || ($r->client_receipt!==null && !$r->client_receipt instanceof stdClass)) { throw new RuntimeException('request_client'); }
            // A resumed client request must retain the approved fields and their JSON container types.
            $approved=get_object_vars($r->user);unset($approved['operation'],$approved['locale']);
            $sent=get_object_vars($p->user);ksort($approved,SORT_STRING);ksort($sent,SORT_STRING);
            if ($sent!==$approved) { throw new RuntimeException('request_client_user'); }
        }
        $expected=hash('sha256',wp_json_encode(array(self::KIND,get_current_blog_id(),home_url('/'),$r->id)));
        if (($fingerprint!==null && $fingerprint!==$expected) || ($status!==null && $status!==$r->state)) { throw new RuntimeException('request_identity'); }
        return json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    }

    public static function view(): array
    {
        $v=self::state();$rows=array();global $wpdb;$table=Runevel_Storage::table_names()['index_observations'];
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current owned draft/job and reserved-currency state is schema/site checked before projection; raw JSON/error semantics and fresh workflow/balance state cannot be supplied by an entity cache. */ $records=$wpdb->get_results($wpdb->prepare('SELECT payload,fingerprint,status FROM %i WHERE kind=%s AND provider<>%s ORDER BY id DESC LIMIT 100',$table,self::KIND,'owner_ai_article'),ARRAY_A);
        if ($wpdb->last_error!=='') { throw new RuntimeException('storage'); }
        foreach ($records as $record) {
            $r=self::decode_request($record['payload'],$record['fingerprint'],$record['status']);$id=$r['id'];
            if (!is_array($r) || !in_array($r['operation']??'',self::OPERATIONS,true)
                || !in_array($r['state']??'',array('sending','uncertain','error','draft','applying','applied','rolled_back'),true)) { throw new RuntimeException('request'); }
            if (($r['blog_id']??0)!==get_current_blog_id() || ($r['site']??'')!==home_url('/')) { throw new RuntimeException('request_scope'); }
            if (isset($r['hosted_tenant']) && class_exists('Runevel_Client_AI',false) && !Runevel_Client_AI::operator_ui()
                && !(class_exists('Runevel_AI_Service_Context',false) && Runevel_AI_Service_Context::active())) { continue; }
            if (in_array($r['operation'], self::LINK_FEATURES, true) && $r['actor_id'] !== get_current_user_id()) { continue; }
            if (isset($r['parent_request_id'])) {
                if (!is_string($r['parent_request_id']) || !preg_match('/^[a-f0-9]{32}$/D',$r['parent_request_id'])) { throw new RuntimeException('request_parent'); }
                continue;
            }
            $rows[]=array_intersect_key(array_merge($r,array('id'=>$id)),array_flip(array('id','state','operation','locale','post_id','created_at','updated_at','reserved_minor','actual_cost_minor','currency','response','error','application','token_usage','provider_http_status','attempts','route_complete')));
            if (array_key_exists('route_complete',$r) && !$r['route_complete']) {
                $last=array_key_last($rows);$rows[$last]['state']='sending';$rows[$last]['response']=null;$rows[$last]['error']=null;
            }
        }
        if (class_exists('Runevel_Client_AI',false) && !Runevel_Client_AI::operator_ui()
            && !(class_exists('Runevel_AI_Service_Context',false) && Runevel_AI_Service_Context::active())) {
            $account=Runevel_Client_AI::account();$billing=array();
            if (!is_wp_error($account)) { foreach ($account['wallet']['requests'] as $r) { $billing[$r['id']]=$r; } }
            foreach ($rows as &$row) {
                $row=array_intersect_key($row,array_flip(array('id','state','operation','locale','post_id','created_at','updated_at','response','error','application','route_complete')));
                $row['billing']=$billing[$row['id']]??null;
            }unset($row);
            return array('schema'=>'navira.ai-drafts-view.v1','blog_id'=>$v['blog_id'],'site'=>$v['site'],'version'=>$v['version'],
                'config_version'=>Runevel_Client_AI::version(),'config'=>array(),'rows'=>$rows,'client_account'=>$account);
        }
        return array('schema'=>'navira.ai-drafts-view.v1','blog_id'=>$v['blog_id'],'site'=>$v['site'],'version'=>$v['version'],'config_version'=>$v['config_version'],
            'config'=>$v['config'],'fallback_key_configured'=>class_exists('Runevel_Drafts_Store',false)?Runevel_Drafts_Store::fallback_key_flags($v['config']['fallbacks']??array()):array(),'reserved_minor'=>$v['reserved_minor'],'rows'=>$rows);
    }
}
