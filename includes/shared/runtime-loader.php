<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
$runevel_runtime = Runevel_Shared_Bootstrap::selected();
if ($runevel_runtime === null) {
    exit;
}
$runevel_constants = array(
    'RUNEVEL_VERSION' => $runevel_runtime['version'],
    'RUNEVEL_FILE' => $runevel_runtime['file'],
    'RUNEVEL_DIR' => $runevel_runtime['dir'],
    'RUNEVEL_URL' => $runevel_runtime['url'],
    'RUNEVEL_EDITION' => $runevel_runtime['edition'],
    'RUNEVEL_SHARED_RUNTIME_VERSION' => $runevel_runtime['shared_version'],
);
foreach ($runevel_constants as $runevel_name => $runevel_value) {
    if (!defined($runevel_name)) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Only the six literal runtime names above can be defined here.
        define($runevel_name, $runevel_value);
    }
}
unset($runevel_runtime, $runevel_constants, $runevel_name, $runevel_value);

// Read previous configuration names during an upgrade. The active code uses the Runevel names.
foreach (array(
    'RUNEVEL_AI_OPERATOR_UI' => 'NAVIRA_AI_OPERATOR_UI',
    'RUNEVEL_STORE_TEST_ORIGIN' => 'NAVIRA_STORE_TEST_ORIGIN',
    'RUNEVEL_STORE_TEST_TLS_CA' => 'NAVIRA_STORE_TEST_TLS_CA',
    'RUNEVEL_STORE_TEST_TLS_HOST' => 'NAVIRA_STORE_TEST_TLS_HOST',
 ) as $runevel_current => $runevel_legacy) {
    if (defined($runevel_legacy)) {
        if (defined($runevel_current)) {
            if (constant($runevel_current) !== constant($runevel_legacy)) {
                throw new \RuntimeException('Conflicting Runevel client configuration.');
            }
        } else {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- The name is one of the explicit Runevel configuration constants above.
            define($runevel_current, constant($runevel_legacy));
        }
    }
}
unset($runevel_current, $runevel_legacy);

$navira_module_map = require RUNEVEL_DIR . 'includes/shared/module-map.php';
foreach ($navira_module_map as $navira_module) {
    require_once RUNEVEL_DIR . 'includes/' . $navira_module;
}
unset($navira_module, $navira_module_map);

// The older selector activates the selected loader through its original storage class name.
if (class_exists(Runevel_Storage::class, false)
    && class_exists(Runevel_Shared_Bootstrap::class, false)
    && (new ReflectionClass(Runevel_Shared_Bootstrap::class))->getName() === 'Navira_Shared_Bootstrap'
    && !class_exists('Navira_Storage', false)) {
    class_alias(Runevel_Storage::class, 'Navira_Storage');
}


if (class_exists('Runevel_Storage', false)) {
    add_filter('map_meta_cap', array('Runevel_Client_WP', 'map_caps'), 1, 2);
    add_action('init', array('Runevel_Storage', 'maybe_upgrade'), -1000);
}
if (class_exists('Runevel_Ingest', false)) {
    Runevel_Ingest::register();
}
if (class_exists('Runevel_Wizard', false)) {
    Runevel_Wizard::register();
}
if (class_exists('Runevel_Locale', false)) {
    Runevel_Locale::register();
}
if (class_exists('Runevel_Admin', false)) {
    Runevel_Admin::register();
}
if (class_exists('Runevel_Entity_UI', false)) {
    Runevel_Entity_UI::register();
}
if (class_exists('Runevel_Commerce_UI', false)) { Runevel_Commerce_UI::register(); }
if (class_exists('Runevel_Commerce_Feed', false)) { Runevel_Commerce_Feed::register(); }
if (class_exists('Runevel_Commerce_Schema', false)) { Runevel_Commerce_Schema::register(); }
if (class_exists('Runevel_SEO_Owner_UI', false)) {
    Runevel_SEO_Owner_UI::register();
}
if (class_exists('Runevel_SEO_Metadata', false)) {
    Runevel_SEO_Metadata::register();
}
if (class_exists('Runevel_Link_Sets', false)) {
    Runevel_Link_Sets::register();
}
if (class_exists('Runevel_Link_Audit', false)) {
    Runevel_Link_Audit::register();
}
if (class_exists('Runevel_Auto_Links', false)) {
    Runevel_Auto_Links::register();
}
if (class_exists('Runevel_News_Sitemap', false)) {
    Runevel_News_Sitemap::register();
}
if (class_exists('Runevel_Video_Sitemap', false)) {
    Runevel_Video_Sitemap::register();
}
if (class_exists('Runevel_Related_Posts', false)) {
    Runevel_Related_Posts::register();
}
if (class_exists('Runevel_Query_Positions', false)) {
    Runevel_Query_Positions::register();
}
if (class_exists('Runevel_SEO_Page_Performance', false)) {
    Runevel_SEO_Page_Performance::register();
}
if (class_exists('Runevel_SEO_Metadata_UI', false)) {
    Runevel_SEO_Metadata_UI::register();
}
if (class_exists('Runevel_Schema_UI', false)) {
    Runevel_Schema_UI::register();
}
if (class_exists('Runevel_Redirect_UI', false)) {
    Runevel_Redirect_UI::register();
}
if (class_exists('Runevel_Redirect_Stats', false) && RUNEVEL_EDITION === 'pro') {
    add_action('admin_init', array(Runevel_Redirect_Stats::class, 'initialize'));
}
if (class_exists('Runevel_Schema_Public', false)) {
    Runevel_Schema_Public::register();
}
if (class_exists('Runevel_SEO_Indexing_UI', false)) {
    Runevel_SEO_Indexing_UI::register();
}
if (class_exists('Runevel_SEO_Sitemap', false)) {
    Runevel_SEO_Sitemap::register();
}
if (class_exists('Runevel_Languages_Output', false)) { Runevel_Languages_Output::register(); }
if (class_exists('Runevel_Languages_UI', false)) { Runevel_Languages_UI::register(); }
if (class_exists('Runevel_Organization_UI', false)) { Runevel_Organization_UI::register(); }
if (class_exists('Runevel_Organization_Public', false)) { Runevel_Organization_Public::register(); }
if (class_exists('Runevel_Location_Search', false)) { Runevel_Location_Search::register(); }
if (class_exists('Runevel_Location_Export', false)) { Runevel_Location_Export::register(); }
if (class_exists('Runevel_Connections_UI', false)) { Runevel_Connections_UI::register(); }
if (class_exists('Runevel_Connections_Editor', false)) { Runevel_Connections_Editor::register(); }
if (class_exists('Runevel_Connection_Collection', false)) { Runevel_Connection_Collection::register(); }
if (class_exists('Runevel_Pilot_Report_Client', false)) { Runevel_Pilot_Report_Client::register(); }
if (class_exists('Runevel_Pilot_Report_UI', false)) { Runevel_Pilot_Report_UI::register(); }
if (class_exists('Runevel_Conversion_Trial_Front', false)) { Runevel_Conversion_Trial_Front::register(); }
if (class_exists('Runevel_Conversion_Trial_UI', false)) { Runevel_Conversion_Trial_UI::register(); }
if (class_exists('Runevel_SEO_Title_Trial', false)) { Runevel_SEO_Title_Trial::register(); }
if (class_exists('Runevel_SEO_Title_Trial_UI', false)) { Runevel_SEO_Title_Trial_UI::register(); }
if (class_exists('Runevel_Order_Collection', false)) { Runevel_Order_Collection::register(); }
if (class_exists('Runevel_Order_Collection_UI', false)) { Runevel_Order_Collection_UI::register(); }
if (class_exists('Runevel_SEO_Site_Tags', false)) { Runevel_SEO_Site_Tags::register(); }
if (class_exists('Runevel_Notify_Editor', false)) { Runevel_Notify_Editor::register(); }
if (class_exists('Runevel_SEO_Output', false)) {
    Runevel_Redirect_Log::register();
    Runevel_SEO_Output::register();
}
if (class_exists('Runevel_Redirect_Publication', false)) {
    Runevel_Redirect_Publication::register();
}
if (class_exists('Runevel_Navigation_Output', false)) {
    Runevel_Navigation_Output::register();
}
if (class_exists('Runevel_Navigation_UI', false)) {
    Runevel_Navigation_UI::register();
}
if (class_exists('Runevel_Media_UI', false)) {
    Runevel_Media_UI::register();
}
if (class_exists('Runevel_SEO_Import_UI', false)) {
    Runevel_SEO_Import_UI::register();
}

if (class_exists('Runevel_SEO_Content_UI', false)) {
    Runevel_SEO_Content_UI::register();
}
if (class_exists('Runevel_SEO_Opportunities_UI', false)) {
    Runevel_SEO_Opportunities_UI::register();
}

if (class_exists('Runevel_AI_UI', false)) { Runevel_AI_UI::register(); }
if (class_exists('Runevel_AI_Editor', false)) { Runevel_AI_Editor::register(); }
if (class_exists('Runevel_AI_Output', false)) { Runevel_AI_Output::register(); }
if (class_exists('Runevel_External_UI', false)) { Runevel_External_UI::register(); }
if (class_exists('Runevel_Ad_Submission', false)) { Runevel_Ad_Submission::register(); }
if (class_exists('Runevel_Ad_Drafts', false)) { Runevel_Ad_Drafts::register(); }
if (class_exists('Runevel_Ad_Campaigns', false)) { Runevel_Ad_Campaigns::register(); }
if (class_exists('Runevel_Market_Profile', false)) { Runevel_Market_Profile::register(); }
if (class_exists('Runevel_Market_Editorial_Profile', false)) { Runevel_Market_Editorial_Profile::register(); }
if (class_exists('Runevel_Market_Reports', false)) { Runevel_Market_Reports::register(); }
if (class_exists('Runevel_Webmaster_Verification', false)) { Runevel_Webmaster_Verification::register(); }
if (class_exists('Runevel_Organic_Promotion', false)) { Runevel_Organic_Promotion::register(); }
if (class_exists('Runevel_Product_Feeds', false)) { Runevel_Product_Feeds::register(); }
if (class_exists('Runevel_Demand_UI', false)) { Runevel_Demand_UI::register(); }
if (class_exists('Runevel_Demand_Topics_UI', false)) { Runevel_Demand_Topics_UI::register(); }
if (class_exists('Runevel_Demand_Research_UI', false)) { Runevel_Demand_Research_UI::register(); }
if (class_exists('Runevel_Article_Brief_UI', false)) { Runevel_Article_Brief_UI::register(); }
if (class_exists('Runevel_Article_Preparation', false)) { Runevel_Article_Preparation::register(); }
if (class_exists('Runevel_Article_Generation_UI', false)) { Runevel_Article_Generation_UI::register(); }
if (class_exists('Runevel_Article_Editorial_UI', false)) { Runevel_Article_Editorial_UI::register(); }
if (class_exists('Runevel_Article_Publication', false)) { Runevel_Article_Publication::register(); }
if (class_exists('Runevel_Article_Publication_UI', false)) { Runevel_Article_Publication_UI::register(); }
if (class_exists('Runevel_Lead_Path_UI', false)) { Runevel_Lead_Path_UI::register(); }
if (class_exists('Runevel_CRM_Evidence', false)) { Runevel_CRM_Evidence::register(); }
if (class_exists('Runevel_Alice_Visibility', false)) { Runevel_Alice_Visibility::register(); }
if (class_exists('Runevel_Search_AI_Visibility', false)) { Runevel_Search_AI_Visibility::register(); }
if (class_exists('Runevel_Lead_Repair', false)) { Runevel_Lead_Repair::register(); }
if (class_exists('Runevel_Lead_Repair_Schedule', false)) { Runevel_Lead_Repair_Schedule::register(); }
if (class_exists('Runevel_Order_Evidence_UI', false)) { Runevel_Order_Evidence_UI::register(); }
if (class_exists('Runevel_External_Editor', false)) { Runevel_External_Editor::register(); }
if (class_exists('Runevel_Drafts_UI', false)) { Runevel_Drafts_UI::register(); }
if (class_exists('Runevel_Drafts_Editor', false)) { Runevel_Drafts_Editor::register(); }
if (class_exists('Runevel_Integrations_REST', false)) { Runevel_Integrations_REST::register(); }
if (class_exists('Runevel_Integrations_UI', false)) { Runevel_Integrations_UI::register(); }
if (class_exists('Runevel_Impact_UI', false)) { Runevel_Impact_UI::register(); }
