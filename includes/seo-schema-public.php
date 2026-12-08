<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Read-only, current-blog pagination over confirmed public schema records. */
final class Runevel_Schema_Public
{
    public static function register(): void
    {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
    }

    public static function routes(): void
    {
        Runevel_Site::register_api_route('/public/graph', array(
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => '__return_true',
            'callback' => array(__CLASS__, 'graph'),
            'args' => array(
                'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100000,
                    'default' => 1, 'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'rest_sanitize_request_arg'),
                'per_page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 20,
                    'default' => 20, 'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'rest_sanitize_request_arg'),
            ),
        ));
    }

    public static function graph(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $document = array('@context' => 'https://schema.org', '@graph' => array());
        $owner = Runevel_SEO_Owner::view();
        $types = array_values(array_filter(get_post_types(array(), 'names'), 'is_post_type_viewable'));
        $total = 0;
        $pages = 0;
        $bytes = 0;
        if (!is_wp_error($owner) && ($owner['groups']['schema']['mode'] ?? '') === 'active' && $types !== array()) {
            $arguments = array(
                'post_type' => $types, 'post_status' => 'publish', 'has_password' => false,
                'posts_per_page' => (int) $request['per_page'], 'paged' => (int) $request['page'],
                'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids',
                'ignore_sticky_posts' => true, 'suppress_filters' => false,
                'update_post_meta_cache' => false, 'update_post_term_cache' => false,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Constant indexed record-key EXISTS selects confirmed schema candidates while native visibility filters and pagination/counts are retained; no meta_value search, at most 20 posts per page.
                'meta_query' => array(array('key' => Runevel_Client_Meta::name(Runevel_Schema_Store::RECORD), 'compare' => 'EXISTS')),
            );
            $query = Runevel_Languages_Model::query_all_languages($arguments);
            if (is_wp_error($query)) { return $query; }
            $total = (int) $query->found_posts;
            if ($query->posts === array() && (int) $request['page'] > 1) {
                // WordPress skips found_rows on an empty page. Read at most one
                // candidate using the identical visibility/meta filters so the
                // totals still describe the collection, not the empty slice.
                $count_query = Runevel_Languages_Model::query_all_languages(array_replace($arguments, array('posts_per_page' => 1, 'paged' => 1)));
                if (is_wp_error($count_query)) { return $count_query; }
                $total = (int) $count_query->found_posts;
            }
            $pages = $total > 0 ? (int) ceil($total / (int) $request['per_page']) : 0;
            foreach ($query->posts as $post_id) {
                // The same reader supplies the native HTML writer; it never returns
                // editor labels, drafts, passwords or a graph with a stale source.
                $graph = Runevel_Schema_Store::output_document((int) $post_id);
                if ($graph !== null) {
                    $raw = Runevel_Schema_Graph::serialize($graph);
                    $bytes += is_string($raw) ? strlen($raw) : 2097153;
                    if ($bytes > 2097152) {
                        return new WP_Error('navira_schema_public_size', Runevel_Copy::text('seo.error.validation'),
                            array('status' => 413, 'field' => 'per_page'));
                    }
                    array_push($document['@graph'], ...$graph['@graph']);
                }
            }
        }
        $response = new WP_REST_Response($document, 200);
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) $pages);
        // Confirmed records can be cleared or become stale between requests.
        // Total counts public record candidates, not fabricated schema nodes.
        $response->header('Cache-Control', 'no-store');
        return $response;
    }
}
