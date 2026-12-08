<?php
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** A current source read. This interface never edits a commerce product. */
final class Runevel_Commerce_UI
{
    public static function register(): void
    {
        Runevel_Site::register_client_action('wp_ajax_runevel_commerce_read', array(__CLASS__, 'ajax'));
        add_filter('woocommerce_prevent_admin_access', array(__CLASS__, 'allow_reader_page'));
    }

    public static function allow_reader_page(bool $prevent): bool
    {
        if (is_admin() && current_user_can('runevel_read')
            && is_string($_SERVER['SCRIPT_FILENAME'] ?? null)
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The executable path must be a string and is only compared with the literal admin.php basename; no path is opened, WordPress slashing cannot change this matching basename, and admin/capability/method/page guards also apply.
            && basename($_SERVER['SCRIPT_FILENAME']) === 'admin.php'
            && in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only reader route; the surrounding admin, capability, script and GET/HEAD guards remain required. No data mutation occurs here.
            && isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'pages') {
            return false;
        }
        return $prevent;
    }

    private static function copy(string $id, string $slot, string $tag = 'p'): void
    {
        echo '<' . tag_escape($tag) . ' data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy="' . esc_attr($id) . '">'
            . esc_html(Runevel_Copy::text($id)) . '</' . tag_escape($tag) . '>';
    }

    public static function render_pages(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        echo '<details id="commerce" class="runevel-card" data-runevel-section="commerce"><summary data-runevel-copy="seo.section.commerce">'
            . esc_html(Runevel_Copy::text('seo.section.commerce')) . '</summary>';
        echo '<section data-runevel-commerce data-runevel-ajax="' . esc_url(admin_url('admin-ajax.php'))
            . '" data-runevel-nonce="' . esc_attr(wp_create_nonce('navira_commerce_read')) . '" data-runevel-loading="' . esc_attr(Runevel_Copy::text('common.loading')) . '" data-runevel-error="' . esc_attr(Runevel_Copy::text('error.read_unavailable')) . '">';
        self::copy('seo.commerce.price_help', 'price-help');
        if (RUNEVEL_EDITION !== 'pro' || !current_user_can('runevel_manage_settings')) { self::copy('seo.state.readonly', 'readonly-status'); }
        echo '<form class="runevel-form-grid" data-runevel-commerce-query><label data-runevel-slot="product_kind-field">';
        self::copy('seo.commerce.product_kind', 'product_kind-label', 'span');
        echo '<select name="product_kind" data-runevel-slot="product_kind" data-runevel-copy-aria-label="seo.commerce.product_kind" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.commerce.product_kind')) . '">';
        foreach (array('all' => 'seo.section.commerce', 'simple' => 'seo.commerce.simple', 'variable' => 'seo.commerce.variable', 'digital' => 'seo.commerce.digital') as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '" data-runevel-copy="' . esc_attr((string) $label) . '">' . esc_html(Runevel_Copy::text($label)) . '</option>';
        }
        echo '</select></label><button type="submit" class="button" data-runevel-copy="action.refresh">' . esc_html(Runevel_Copy::text('action.refresh')) . '</button></form>';
        echo '<div data-runevel-commerce-result aria-live="polite">'; self::copy('common.loading', 'load-status'); echo '</div>';
        if (class_exists('Runevel_Commerce_Feed', false) && current_user_can('runevel_read')) {
            $feed_pages = max(1, (int) ceil(Runevel_Commerce::collection(1, 1)['total'] / 100));
            self::copy('seo.commerce.feed', 'feed-title', 'h3'); self::copy('seo.commerce.feed_help', 'feed-help');
            echo '<form method="get" action="' . esc_url(admin_url('admin-post.php')) . '" class="runevel-form-grid">'
                . '<input type="hidden" name="action" value="runevel_commerce_feed">'
                . '<input type="hidden" name="blog_id" value="' . (int) get_current_blog_id() . '">';
            wp_nonce_field('navira_commerce_feed', '_wpnonce', false);
            echo '<label data-runevel-slot="feed_format-field">'; self::copy('seo.commerce.feed_format', 'feed_format-label', 'span');
            echo '<select name="format" data-runevel-slot="feed_format" data-runevel-copy-aria-label="seo.commerce.feed_format" aria-label="'
                . esc_attr(Runevel_Copy::text('seo.commerce.feed_format')) . '"><option value="csv">CSV</option><option value="xml">XML</option></select></label>';
            echo '<label data-runevel-slot="feed_page-field">'; self::copy('field.page', 'feed_page-label', 'span');
            echo '<span>1-' . esc_attr((string) $feed_pages) . '</span><input type="number" name="page" value="1" min="1" max="' . esc_attr((string) $feed_pages)
                . '" required data-runevel-slot="feed_page" data-runevel-copy-aria-label="field.page" aria-label="'
                . esc_attr(Runevel_Copy::text('field.page')) . '"></label>';
            echo '<button class="button" data-runevel-slot="export_feed" data-runevel-copy="seo.commerce.export_feed">'
                . esc_html(Runevel_Copy::text('seo.commerce.export_feed')) . '</button></form>';
        }
        echo '<div class="runevel-actions"><button type="button" class="button" data-runevel-commerce-previous disabled>' . esc_html(Runevel_Copy::text('action.previous')) . '</button><button type="button" class="button" data-runevel-commerce-next disabled>' . esc_html(Runevel_Copy::text('action.next_page')) . '</button></div>';
        echo '</section></details>';
    }

    public static function ajax(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_send_json_error(array('message' => Runevel_Copy::text('error.read_unavailable')), 405);
        }
        if (!current_user_can('runevel_read')) {
            wp_send_json_error(array('message' => Runevel_Copy::text('error.read_unavailable')), 403);
            return;
        }
        $nonce_field = isset($_POST['_ajax_nonce']) ? '_ajax_nonce' : '_wpnonce';
        $nonce = isset($_POST[$nonce_field]) && is_string($_POST[$nonce_field])
            ? sanitize_text_field(wp_unslash($_POST[$nonce_field])) : '';
        if (!wp_verify_nonce($nonce, 'navira_commerce_read')) {
            wp_send_json_error(array('message' => Runevel_Copy::text('error.read_unavailable')), 403);
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate against the exact product-kind allowlist below.
        $kind = !isset($_POST['product_kind']) ? 'all' : (is_string($_POST['product_kind']) ? wp_unslash($_POST['product_kind']) : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the complete decimal page number below.
        $page = !isset($_POST['page']) ? '1' : (is_string($_POST['page']) ? wp_unslash($_POST['page']) : '');
        if (!in_array($kind, array('all', 'simple', 'variable', 'digital'), true) || preg_match('/^[1-9][0-9]{0,4}$/D', $page) !== 1) {
            wp_send_json_error(array('message' => Runevel_Copy::text('seo.reason.field', array('field' => Runevel_Copy::text('seo.commerce.product_kind')))), 400);
        }
        try {
            $collection = Runevel_Commerce::collection((int) $page, 20, $kind);
            if (!ob_start()) { throw new RuntimeException('commerce_render_buffer'); }
            try {
                self::result($collection, $kind);
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } catch (Throwable $error) {
            wp_send_json_error(array('message' => Runevel_Copy::text('error.read_unavailable')), 503);
            return;
        }
        wp_send_json_success(array('html' => $html, 'page' => (int) $page, 'pages' => $collection['pages'], 'production_writes' => 0));
    }

    public static function result(array $collection, string $kind): void
    {
        $items = array_values(array_filter($collection['items'], static fn ($p) => $kind === 'all' || $p['values']['product_kind'] === $kind));
        if (!$items) { self::copy('seo.state.empty', 'empty-status'); return; }
        echo '<div class="runevel-commerce-table-scroll" tabindex="0" role="region" data-runevel-copy-aria-label="seo.section.commerce" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.section.commerce')) . '"><table class="widefat striped runevel-commerce-table"><caption class="screen-reader-text" data-runevel-copy="seo.section.commerce">'
            . esc_html(Runevel_Copy::text('seo.section.commerce')) . '</caption><thead><tr>';
        $columns = array('product_kind' => 'seo.commerce.product_kind', 'sku' => 'seo.commerce.sku',
            'price' => 'seo.field.price', 'currency' => 'seo.field.currency', 'availability' => 'seo.field.availability',
            'stock' => 'seo.commerce.stock', 'brand' => 'seo.commerce.brand', 'gtin' => 'seo.commerce.gtin',
            'rating' => 'seo.commerce.rating', 'review_count' => 'seo.commerce.review_count');
        self::copy('field.name', 'title-table-heading', 'th');
        foreach ($columns as $key => $label) { self::copy($label, $key . '-table-heading', 'th'); }
        echo '</tr></thead><tbody>';
        foreach ($items as $product) {
            foreach (array_merge(array($product), $product['variants']) as $row) {
                echo '<tr data-runevel-runtime-data="commerce"><th scope="row"><a href="' . esc_url(str_replace('&', '&amp;', (string) ($row['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($row['title']))) . '</a></th>';
                foreach ($columns as $key => $label) {
                    echo '<td data-runevel-slot="' . esc_attr($key) . '-value">'; $value = $row['values'][$key];
                    if ($key === 'product_kind') { $value = Runevel_Copy::text('seo.commerce.' . ($value === 'variation' ? 'variation' : $value)); }
                    elseif ($key === 'availability') { $value = Runevel_Copy::text(match ($value) { 'instock' => 'seo.commerce.in_stock', 'outofstock' => 'seo.commerce.out_of_stock', 'onbackorder' => 'seo.commerce.backorder', default => 'seo.commerce.stock_unknown' }); }
                    elseif ($key === 'price' && $value !== null && is_string($row['values']['currency'])) {
                        $amount = Runevel_Currency_Amount::from_major($value, $row['values']['currency']);
                        if ($amount !== null) {
                            $profile = Runevel_Copy::locale_profiles()[Runevel_Copy::locale()];
                            $parts = explode('.', $amount->major_units(), 2);
                            $value = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', $profile['group'], $parts[0])
                                . (isset($parts[1]) ? $profile['decimal'] . $parts[1] : '');
                        }
                    }
                    echo $value === null ? '<span data-runevel-copy="common.unknown">' . esc_html(Runevel_Copy::text('common.unknown')) . '</span>' : esc_html(str_replace('&', '&amp;', (string) ((string) $value)));
                    echo '</td>';
                }
                echo '</tr>';
            }
        }
        echo '</tbody></table></div>';
        $without_reviews = array();
        foreach ($items as $product) {
            if (!$product['reviews']) { $without_reviews[] = $product; }
            if ($product['reviews'] || $product['values']['currency'] === null) {
                echo '<div class="runevel-commerce-product-notes"><h3><a href="' . esc_url(str_replace('&', '&amp;', (string) ($product['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($product['title']))) . '</a></h3>';
                if ($product['reviews']) { self::copy('seo.commerce.review', 'review-label'); }
                foreach ($product['reviews'] as $review) { echo '<blockquote data-runevel-slot="review-value">' . esc_html(str_replace('&', '&amp;', (string) ($review['body']))) . '</blockquote>'; }
                if ($product['values']['currency'] === null) { self::copy('seo.commerce.currency_missing', 'currency_missing-status'); }
                echo '</div>';
            }
        }
        if ($without_reviews) {
            echo '<div class="runevel-commerce-product-notes">'; self::copy('seo.commerce.no_reviews', 'no_reviews-status');
            echo '<ul>';
            foreach ($without_reviews as $product) { echo '<li><a href="' . esc_url(str_replace('&', '&amp;', (string) ($product['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($product['title']))) . '</a></li>'; }
            echo '</ul></div>';
        }
    }
}
