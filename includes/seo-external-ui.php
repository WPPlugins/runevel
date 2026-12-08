<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Shared native supplied-data reader/export. Pro editing is a separate module. */
final class Runevel_External_UI
{
    public static function register(): void
    {
        add_action('admin_enqueue_scripts',array(__CLASS__,'assets'));
        Runevel_Site::register_client_action('admin_post_runevel_external_export',array(__CLASS__,'handle_export'));
    }
    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'sources') {
            wp_enqueue_style('runevel-connections',RUNEVEL_URL.'assets/runevel-connections.css',array(),RUNEVEL_VERSION);
            wp_enqueue_style('runevel-external',RUNEVEL_URL.'assets/runevel-external.css',array(),RUNEVEL_VERSION);
            wp_enqueue_script('runevel-external',RUNEVEL_URL.'assets/runevel-external-editor.js',array(),RUNEVEL_VERSION,true);
        }
    }
    public static function caption(string $key): string { return Runevel_Connections_UI::caption($key); }
    public static function slot(string $key): string
    {
        return str_starts_with($key,'seo.external_data.')?substr($key,strlen('seo.external_data.')):Runevel_Connections_UI::slot($key);
    }
    public static function attrs(string $key): string
    {
        return ' data-runevel-slot="'.esc_attr(self::slot($key)).'" data-runevel-copy-aria-label="'.esc_attr($key).'" aria-label="'.esc_attr(Runevel_Copy::text($key)).'"';
    }
    public static function status(string $key,string $slot,string $role='status'): void
    {
        echo '<p role="'.esc_attr($role).'" data-runevel-slot="'.esc_attr($slot).'">'.wp_kses_post(self::caption($key)).'</p>';
    }
    public static function family(string $family): string
    {
        if ($family === Runevel_Wordstat_File::FAMILY) { return wp_kses_post(self::caption('seo.demand.wordstat_title')); }
        return in_array($family,array('rendered_html','har','css_extracts'),true)
            ? esc_html(array('rendered_html'=>'HTML','har'=>'HAR','css_extracts'=>'CSS')[$family]) : wp_kses_post(self::caption('seo.external_data.'.$family));
    }
    public static function value(string $key,$value): void
    {
        $is_json=is_array($value);
        $text=$value===null?Runevel_Copy::text('common.unknown'):($is_json?wp_json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES | JSON_HEX_AMP):(string)$value);
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attrs() escapes every attribute; the optional class is literal and text/value is escaped below.
        echo '<div><dt data-runevel-slot="'.esc_attr(self::slot($key).'-field').'">'.wp_kses_post(self::caption($key)).'</dt><dd' . (preg_match('/[\r\n\t]| {2}|^ | $/', (string) $text) === 1 ? ' class="runevel-literal-text"' : '') . self::attrs($key) . '>';
        if ($is_json) {
            echo '<textarea class="runevel-literal-copy" readonly spellcheck="false" rows="6" aria-label="'
                . esc_attr(Runevel_Copy::text($key)) . '">' . esc_textarea((string) $text) . '</textarea>';
        } else {
            echo esc_html(str_replace('&', '&amp;', (string) $text));
        }
        echo '</dd></div>';
    }
    public static function render(): void
    {
        if (!Runevel_External_Read::scope(get_current_blog_id())) { return; }
        echo '<section id="external-data" class="runevel-section runevel-connections runevel-external" data-runevel-section="external_data"><h3>'.wp_kses_post(self::caption('seo.section.external_data')).'</h3>';
        $can=class_exists('Runevel_External_Editor',false) && Runevel_External_Store::authorize(get_current_blog_id());
        if ($can) { echo '<p>'.wp_kses_post(self::caption('seo.help.external_data')).'</p>'; }
        self::status('seo.external_data.method_help','method_help-help');
        if ($can) { self::status('seo.external_data.no_index_help','no_index_help-help'); }
        if (!$can) { self::status(defined('RUNEVEL_EDITION') && RUNEVEL_EDITION === 'pro' ? 'seo.state.readonly' : 'seo.release.not_in_edition','readonly-status','note'); }
        if ($can) { Runevel_External_Editor::flash();Runevel_External_Editor::form(); }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only pagination is restricted to the positive 1-to-4-digit grammar here; only its integer offset reaches the permission-scoped reader.
        $page_value=is_string($_GET['external_page']??null)?wp_unslash($_GET['external_page']):''; $page=preg_match('/^[1-9][0-9]{0,3}$/D',$page_value)?(int)$page_value:1;
        try { $total=Runevel_External_Read::total();$rows=Runevel_External_Read::rows(100,($page-1)*100); }
        catch (Throwable $e) { self::status('error.read_unavailable','load-error-status','alert');echo '</section>';return; }
        if (!$rows) { self::status('seo.state.empty','empty-status'); }
        if ($total>0) {
            echo '<form class="runevel-external-export" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="runevel_external_export"><input type="hidden" name="blog_id" value="'.get_current_blog_id().'">';wp_nonce_field('navira_external_export');
            echo '<label>'.wp_kses_post(self::caption('field.file_format')).'<select name="format"><option value="json">JSON</option><option value="csv">CSV</option></select></label><button class="button" type="submit" data-runevel-copy="action.export">'.esc_html(Runevel_Copy::text('action.export')).'</button></form>';
        }
        echo '<div class="runevel-external-observations">';
        foreach ($rows as $v) {
            $d=$v['data'];$m=$v['metric'];
            $wordstat = $v['family'] === Runevel_Wordstat_File::FAMILY;
            $unmapped = $v['unmapped'];
            $bing = $v['provenance']['preset'] === Runevel_External_Read::BING_BACKLINKS_PRESET;
            echo '<article class="runevel-connection-card" data-external-row="'.(int)$v['row_id'].'"><h4 data-runevel-slot="dataset-field">'.wp_kses_post(self::family($v['family'])).'</h4><dl>';
            foreach (array('source_service'=>'seo.field.provider','observed_at'=>'seo.field.observed_at','engine'=>'seo.field.engine','region'=>'seo.field.region','device'=>'seo.field.device','locale'=>'seo.field.locale','query'=>'seo.field.query','method'=>'seo.field.method',
                'url'=>'seo.external_data.own_url','own_url'=>'seo.external_data.own_url','target_url'=>'seo.external_data.own_url','source_url'=>'seo.external_data.source_url','anchor'=>'seo.field.anchor','reference_url'=>'seo.external_data.reference_url',
                'period_start'=>'seo.schema.property.startdate','period_end'=>'seo.schema.property.enddate','metric'=>'field.metric_name','value'=>'field.value','unit'=>'field.unit','volume'=>'seo.external_data.volume',
                'model'=>'seo.ai_readiness.model','prompt'=>'seo.ai_readiness.question','answer'=>'seo.ai_readiness.answer','citation_url'=>'seo.ai_readiness.citation') as $field=>$key) {
                if ($wordstat && in_array($field, array('region', 'device', 'method', 'volume'), true)) { continue; }
                if (array_key_exists($field,$d)) { self::value($key,$d[$field]); }
            }
            $web_share = null;
            $region_percentages = array();
            if ($wordstat) {
                self::value('seo.demand.wordstat_report', Runevel_Copy::text('seo.demand.wordstat_' . $m['report']));
                if ($m['seed_query'] !== $d['query']) { self::value('seo.demand.wordstat_seed', $m['seed_query']); }
                self::value('seo.demand.regions', $m['region_label'] . ' (' . $d['region'] . ')');
                self::value('seo.field.device', Runevel_Copy::text('seo.demand.wordstat_' . $d['device']));
                $source = Runevel_Wordstat_File::origin_caption($v['provenance']['provider_authenticated'],
                    $v['provenance']['input_format'] === Runevel_Wordstat_File::PASTE_FORMAT);
                self::value('seo.field.method', Runevel_Copy::text($source));
                self::value('seo.demand.wordstat_volume', $d['volume'] === null ? null : Runevel_Format::number($d['volume']));
                if ($v['provenance']['provider_authenticated'] && isset($unmapped['share'])) {
                    $percent = (float) $unmapped['share'] * 100;
                    self::value('seo.demand.wordstat_share', $percent > 0 && $percent < 0.01
                        ? '< ' . Runevel_Format::rate(0.01) : Runevel_Format::rate($percent));
                    unset($unmapped['share']);
                } elseif (!$v['provenance']['provider_authenticated'] && in_array($m['report'], array('daily', 'weekly', 'monthly'), true)) {
                    $column = Runevel_Wordstat_File::WEB_SHARE_COLUMN;
                    $raw = $unmapped[$column] ?? null;
                    $percent = Runevel_Wordstat_File::web_share_percent($raw);
                    if ($percent !== null || $raw === '') {
                        $web_share = $raw;
                        self::value('seo.demand.wordstat_share', $percent === null ? null
                            : Runevel_Format::rate($percent['value'], null, $percent['decimals']));
                        unset($unmapped[$column]);
                    }
                } elseif (!$v['provenance']['provider_authenticated'] && $m['report'] === 'regions') {
                    $region_percentages = Runevel_Wordstat_File::region_percentages($unmapped);
                    foreach ($region_percentages as $column => $raw) {
                        self::value(Runevel_Wordstat_File::REGION_METRIC_LABELS[$column],
                            Runevel_Wordstat_File::web_percent_label($column, $raw));
                        unset($unmapped[$column]);
                    }
                }
            }
            if (array_key_exists('position',$d)) { self::value('seo.external_data.'.(($m['metric_type']??'')==='average_position'?'average_position':'exact_position'),$d['position']); }
            foreach (array('engine','region','device','locale','method','period_start','period_end') as $field) {
                if (!array_key_exists($field,$d) && isset($m[$field])) {
                    $value = $bing && $field === 'method' ? Runevel_Copy::text('seo.external_data.bing_csv_method') : $m[$field];
                    self::value(in_array($field,array('period_start','period_end'),true)?'seo.schema.property.'.($field==='period_start'?'startdate':'enddate'):'seo.field.'.$field,$value);
                }
            }
            if ($bing) { self::value('field.status', Runevel_Copy::text('common.unknown')); }
            if ($v['family'] === 'ai_citations' && isset($d['outcome'])) {
                self::value('seo.ai_answer.mode', $d['mode']);
                self::value('seo.ai_answer.term', $d['mention_term']);
                self::value('seo.ai_answer.outcome', Runevel_Copy::text(Runevel_AI_Read::CITATION_OUTCOMES[$d['outcome']]));
            }
            if (isset($m['metric_origin'])) { self::value('seo.external_data.'.($m['metric_origin']==='field_28d'?'field_data':'lab_data'),Runevel_Copy::text('common.yes')); }
            if (isset($d['extractions'])) { self::value('seo.field.content',$d['extractions']); }
            echo '</dl>';
            if ($wordstat && class_exists('Runevel_Demand_Topics_UI', false)) {
                echo '<p><a class="button" href="' . esc_url(Runevel_Demand_Topics_UI::observation_url($v['row_id']))
                    . '">' . esc_html(Runevel_Copy::text('seo.topic.observe')) . '</a></p>';
            }
            if ($unmapped) { self::status('seo.external_data.unknown_field','unknown_field-error','note');echo '<textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('seo.external_data.unknown_field')) . '">'.esc_textarea(wp_json_encode($unmapped,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES | JSON_HEX_AMP)).'</textarea>'; }
            $details = array('data'=>$d,'metric'=>$m,'provenance'=>$v['provenance']);
            if ($v['provenance']['provider_authenticated'] && isset($v['unmapped']['share'])) {
                $details['provider_share'] = $v['unmapped']['share'];
            }
            if ($web_share !== null) {
                $details['web_share_percent'] = $web_share;
            }
            if ($region_percentages !== array()) {
                $details['wordstat_region_percentages'] = $region_percentages;
            }
            echo '<details><summary>'.wp_kses_post(self::caption('common.technical_details')).'</summary><textarea class="runevel-literal-copy" readonly spellcheck="false" rows="10" aria-label="' . esc_attr(Runevel_Copy::text('common.technical_details')) . '">'.esc_textarea(wp_json_encode($details,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES | JSON_HEX_AMP)).'</textarea></details></article>';
        }
        echo '</div><nav class="runevel-external-pages">';
        foreach (array($page-1=>'action.previous',$page+1=>'action.next') as $n=>$key) {
            if ($n<1 || ($n-1)*100>=$total) { continue; }
            echo '<a class="button" href="'.esc_url(add_query_arg(array('page'=>'runevel','view'=>'sources','external_page'=>$n),admin_url('admin.php')).'#external-data').'" data-runevel-copy="'.esc_attr($key).'">'.esc_html(Runevel_Copy::text($key)).'</a>';
        }
        echo '</nav></section>';
    }
    public static function csv(array $export): string
    {
        $keys=array('seo.external_data.dataset','seo.field.provider','seo.field.observed_at','seo.schema.property.startdate','seo.schema.property.enddate','seo.field.engine','seo.field.region','seo.field.device','seo.field.locale','seo.field.query','seo.external_data.own_url','seo.external_data.source_url','seo.external_data.reference_url','seo.external_data.exact_position','seo.external_data.average_position','seo.external_data.volume','field.metric_name','field.value','field.unit','seo.field.method','seo.external_data.field_data','seo.external_data.lab_data','common.technical_details');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        $f=fopen('php://temp','w+');if (!$f) { throw new RuntimeException('export'); }fputcsv($f,array_map(static fn($k)=>Runevel_Copy::text($k),$keys),';','"','');
        foreach ($export['records'] as $v) {
            $d=$v['data'];$m=$v['metric'];$p=$v['provenance'];$unknown=Runevel_Copy::text('common.unknown');
            $number=static fn($x)=>$x===null?$unknown:$x;
            $family = $v['family'] === Runevel_Wordstat_File::FAMILY ? Runevel_Copy::text('seo.demand.wordstat_title')
                : (in_array($v['family'],array('rendered_html','har','css_extracts'),true)
                    ? strtoupper($v['family']) : Runevel_Copy::text('seo.external_data.'.$v['family']));
            $row=array($family,$d['source_service'],$d['observed_at']??'', $d['period_start']??$m['period_start']??'',$d['period_end']??$m['period_end']??'',
                $d['engine']??$m['engine']??'',$d['region']??$m['region']??'',$d['device']??$m['device']??'',$d['locale']??$m['locale']??'',$d['query']??'',
                $d['url']??$d['own_url']??$d['target_url']??$d['citation_url']??'',$d['source_url']??'',$d['reference_url']??'',
                ($m['metric_type']??'')==='exact_position'?$number($d['position']):'',($m['metric_type']??'')==='average_position'?$number($d['position']):'',array_key_exists('volume',$d)?$number($d['volume']):'',
                $d['metric']??'',array_key_exists('value',$d)?$number($d['value']):'',$d['unit']??$m['unit']??'',$d['method']??$m['method']??'',
                ($m['metric_origin']??'')==='field_28d'?Runevel_Copy::text('common.yes'):'',($m['metric_origin']??'')==='lab_single_run'?Runevel_Copy::text('common.yes'):'',wp_json_encode(array('data'=>$d,'metric'=>$m,'provenance'=>$p,'unmapped'=>$v['unmapped']),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $row=array_map(static function($x): string { $s=(string)$x;return preg_match('/^[=+@-]/',ltrim($s," \t\r\n"))?"'".$s:$s; },$row);
            fputcsv($f,$row,';','"','');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local php://temp CSV stream for native parsing/serialization; this is not a plugin-directory or remote filesystem write.
        rewind($f);$bytes=stream_get_contents($f);fclose($f);if (!is_string($bytes)) { throw new RuntimeException('export'); }return $bytes;
    }
    public static function handle_export(): void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Pure current-site comparison before authorizing the export.
        $blog = isset($_POST['blog_id']) && is_string($_POST['blog_id']) && wp_unslash($_POST['blog_id']) === (string) get_current_blog_id()
            ? get_current_blog_id() : 0;
        if (!Runevel_External_Read::scope($blog)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_external_export')) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Output is selected from the exact list of supported formats.
        $format = isset($_POST['format']) && is_string($_POST['format']) ? wp_unslash($_POST['format']) : '';
        if (!in_array($format, array('json', 'csv'), true)) {
            wp_die(esc_html(Runevel_Copy::text('seo.error.validation')), '', array('response' => 400));
            return;
        }
        try {
            $v=Runevel_External_Read::export();
            $bytes=$format==='csv'?self::csv($v):wp_json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if (!is_string($bytes)) { throw new RuntimeException('export'); }
        } catch (Throwable $e) { wp_die(esc_html(Runevel_Copy::text('error.read_unavailable')),'',array('response'=>409)); }
        nocache_headers();header('X-Content-Type-Options: nosniff');header('Content-Type: '.($format==='csv'?'text/csv':'application/json').'; charset=utf-8');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Nonced authorized download has application/json or text/csv plus nosniff; serialized bytes must remain unchanged.
        header('Content-Disposition: attachment; filename="runevel-external.'.$format.'"');echo $bytes;exit;
    }
}
