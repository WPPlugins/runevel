<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Read-only current commerce APIs projected into the existing typed registry. */
final class Runevel_Commerce
{
    private const FIELDS = array('product_kind', 'sku', 'price', 'price_minor', 'currency',
        'availability', 'stock', 'brand', 'gtin', 'rating', 'review_count');
    private const STOCK = array('instock' => 'InStock', 'outofstock' => 'OutOfStock', 'onbackorder' => 'BackOrder');

    public static function supports(string $type): bool
    {
        return in_array($type, array('post:product', 'post:product_variation', 'post:download'), true)
            || in_array($type, self::digital_types(), true);
    }

    /** Additional digital CPTs explicitly opt in; their fields use the same per-blog schemas. */
    public static function digital_types(): array
    {
        $types = get_option(Runevel_Client_Options::name('navira_commerce_digital_types'), array());
        return is_array($types) ? array_values(array_filter($types, static function ($type): bool {
            return is_string($type) && preg_match('/^post:[a-z][a-z0-9_-]{0,63}$/D', $type) === 1
                && (get_post_type_object(substr($type, 5))->public ?? false);
        })) : array();
    }

    public static function schemas(string $type, array $configured): array
    {
        if (!self::supports($type)) { return $configured; }
        $result = array();
        foreach ($configured as $schema) {
            if (in_array($schema['field_key'], self::FIELDS, true)
                && ($schema['field_type'] ?? '') !== 'url') { $result[$schema['field_key']] = $schema; }
        }
        // Arbitrary meta is permitted only by the owner's explicit digital CPT mapping.
        if (in_array($type, self::digital_types(), true)) { return array_values($result); }
        foreach (self::FIELDS as $key) {
            $message = match ($key) {
                'price', 'currency', 'availability' => 'seo.field.' . $key,
                'price_minor' => 'seo.field.price',
                default => 'seo.commerce.' . $key,
            };
            $result[$key] = array('entity_type' => $type, 'field_key' => $key,
                'source_field' => 'commerce:' . $key, 'display_label' => Runevel_Copy::text($message),
                'field_type' => in_array($key, array('price_minor', 'stock', 'review_count'), true) ? 'integer'
                    : (in_array($key, array('price', 'rating'), true) ? 'decimal' : 'string'),
                'nullable' => true, 'unit' => $key === 'price_minor' ? 'minor' : null);
        }
        return array_values($result);
    }

    /** Decimal strings, not floating point, define the monetary boundary. */
    public static function money($amount, ?string $currency, bool $minor = false): ?array
    {
        if ($currency === null) { return null; }
        $money = $minor ? Runevel_Currency_Amount::from_minor($amount, $currency)
            : Runevel_Currency_Amount::from_major($amount, $currency);
        if ($money === null) { return null; }
        // The existing registry field remains a bounded integer; no DB migration.
        $digits = $money->minor_units();
        if (preg_match('/^(?:0|[1-9][0-9]{0,13})$/D', $digits) !== 1
            || (!$minor && strlen(explode('.', $money->major_units(), 2)[0]) > 12)) { return null; }
        return array('price' => $money->major_units(), 'price_minor' => (int) $digits, 'currency' => $money->currency());
    }

    private static function public_post(int $id): ?WP_Post
    {
        $post = get_post($id);
        return $post instanceof WP_Post && $post->post_status === 'publish' && $post->post_password === ''
            ? $post : null;
    }

    /** A selectable Woo variation has a native attribute URL, not a separate canonical page. */
    private static function variation_url(WC_Product_Variation $product): string
    {
        $parent = self::public_post((int) $product->get_parent_id());
        if ($parent === null || $parent->post_type !== 'product'
            || !(wc_get_product($parent->ID) instanceof WC_Product_Variable)) { return ''; }
        $parent_url = (string) get_permalink($parent);
        if (Runevel_Site::canonical_url($parent_url) === '') { return ''; }
        $attributes = array_filter($product->get_variation_attributes(), 'wc_array_filter_default_attributes');
        foreach ($attributes as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'attribute_') || !is_scalar($value)) { return ''; }
        }
        $expected = $parent_url;
        if ($attributes) {
            // Match Woo's own encoding, including zero-valued default attributes.
            $expected = add_query_arg(array_combine(array_map('urlencode', array_keys($attributes)),
                array_map('urlencode', $attributes)), $parent_url);
        }
        $native = (string) $product->get_permalink();
        return hash_equals($expected, $native) ? $native : '';
    }

    /** An approved native review is the only rating input. No email, IP, customer ID or URL is read. */
    private static function reviews(int $id): array
    {
        $result = array();
        foreach (get_comments(array('post_id' => $id, 'status' => 'approve', 'type' => 'review',
            'number' => 100, 'orderby' => 'comment_ID', 'order' => 'ASC')) as $comment) {
            $body = (string) $comment->comment_content;
            $rating = get_comment_meta($comment->comment_ID, 'rating', true);
            if (preg_match('/^[1-5]$/D', (string) $rating) !== 1
                || preg_match('~<\s*(?:script|iframe|object|embed)|\bon[a-z]+\s*=|javascript\s*:~i', $body)
                || mb_strlen($body, 'UTF-8') > 5000) { continue; }
            $body = trim(wp_strip_all_tags($body));
            $author = trim(wp_strip_all_tags((string) $comment->comment_author));
            if ($body !== '' && $author !== '' && mb_strlen($author, 'UTF-8') <= 200) {
                $result[] = array('id' => (int) $comment->comment_ID, 'body' => $body,
                    'author' => $author, 'rating' => (int) $rating);
            }
        }
        return $result;
    }

    /** Returns no cached import, download descriptor or customer object. */
    public static function read(int $id): ?array
    {
        $post = self::public_post($id);
        if ($post === null || !self::supports('post:' . $post->post_type)) { return null; }
        $values = array_fill_keys(self::FIELDS, null); $variants = array(); $reviews = array();
        $parent = 0; $source = ''; $variant_key = null;
        $url = Runevel_Site::canonical_url((string) get_permalink($post));
        if ($post->post_type === 'product_variation') {
            if (!function_exists('wc_get_product')) { return null; }
            $variation = wc_get_product($id);
            $url = $variation instanceof WC_Product_Variation ? self::variation_url($variation) : '';
        }
        if ($url === '') { return null; }
        if (in_array($post->post_type, array('product', 'product_variation'), true)) {
            if (!function_exists('wc_get_product') || !class_exists('WC_Product')) { return null; }
            $product = wc_get_product($id);
            if (!$product instanceof WC_Product || (int) $product->get_id() !== $id
                || !in_array($product->get_type(), array('simple', 'variable', 'variation'), true)) { return null; }
            $parent = (int) $product->get_parent_id();
            if ($parent > 0 && (self::public_post($parent) === null
                || get_post_type($parent) !== 'product' || !(wc_get_product($parent) instanceof WC_Product_Variable))) { return null; }
            $source = 'woocommerce'; $values['product_kind'] = $product->get_type();
            $values['sku'] = (string) $product->get_sku('edit');
            $currency = (string) get_woocommerce_currency();
            $money = $product->get_type() === 'variable' ? null : self::money($product->get_price('edit'), $currency);
            $values['currency'] = in_array($currency, array('RUB', 'EUR', 'USD', 'JPY', 'KWD', 'BHD', 'OMR'), true) ? $currency : null;
            if ($money !== null) { $values = array_replace($values, $money); }
            $stock = (string) $product->get_stock_status('edit');
            $values['availability'] = isset(self::STOCK[$stock]) ? $stock : null;
            $quantity = $product->get_stock_quantity('edit');
            $values['stock'] = is_int($quantity) ? $quantity : null;
            $values['gtin'] = method_exists($product, 'get_global_unique_id') ? (string) $product->get_global_unique_id('edit') : null;
            if (method_exists($product, 'get_brand_ids')) {
                $brands = array();
                foreach ($product->get_brand_ids('edit') as $brand_id) {
                    $brand = get_term($brand_id, 'product_brand');
                    if ($brand instanceof WP_Term) { $brands[] = trim(wp_strip_all_tags($brand->name)); }
                }
                $values['brand'] = $brands ? implode(', ', $brands) : null;
            }
            if ($product->get_type() === 'variable') {
                foreach (array_slice($product->get_children(), 0, 200) as $child_id) {
                    $child = self::read((int) $child_id);
                    if ($child !== null && $child['parent_id'] === $id) { $variants[] = $child; }
                }
            }
            $reviews = self::reviews($id);
        } elseif ($post->post_type === 'download') {
            if (!class_exists('EDD_Download') || !function_exists('edd_get_currency')) { return null; }
            $download = new EDD_Download($id); $source = 'easy_digital_downloads';
            $values['product_kind'] = 'digital'; $values['sku'] = (string) $download->get_sku();
            if ($values['sku'] === '-') { $values['sku'] = null; }
            $currency = (string) edd_get_currency();
            $values['currency'] = in_array($currency, array('RUB', 'EUR', 'USD', 'JPY', 'KWD', 'BHD', 'OMR'), true) ? $currency : null;
            if ($download->has_variable_prices()) {
                $stored_prices = get_post_meta($id, 'edd_variable_prices', true);
                foreach (array_slice($download->get_prices(), 0, 200, true) as $key => $price) {
                    // EDD filters can normalize a missing slot to zero. Presence comes from
                    // the same persisted public price map; the value still comes from its API.
                    if (!is_array($price) || !array_key_exists('amount', $price)
                        || !is_array($stored_prices) || !is_array($stored_prices[$key] ?? null)
                        || !array_key_exists('amount', $stored_prices[$key])
                        || $stored_prices[$key]['amount'] === null || $stored_prices[$key]['amount'] === '') { continue; }
                    $money = self::money($price['amount'], $currency);
                    if ($money === null) { continue; }
                    $variant = array_replace($values, $money);
                    $variant['product_kind'] = 'digital';
                    $variants[] = array('id' => $id, 'parent_id' => $id, 'variant_key' => (string) $key,
                        'title' => trim(wp_strip_all_tags((string) ($price['name'] ?? $post->post_title))),
                        'url' => $url, 'source_service' => $source, 'values' => $variant, 'reviews' => array(), 'variants' => array());
                }
            } elseif (metadata_exists('post', $id, 'edd_price')
                && get_post_meta($id, 'edd_price', true) !== '') {
                $money = self::money($download->get_price(), $currency);
                if ($money !== null) { $values = array_replace($values, $money); }
            }
        } else {
            $source = 'wordpress'; $values['product_kind'] = 'digital';
            global $wpdb;
            $schemas = Runevel_Entity_Store::field_schemas('post:' . $post->post_type);
            if ($wpdb->last_error !== '') { return null; }
            $raw = array();
            foreach ($schemas as $schema) {
                $field = $schema['source_field'];
                if (str_starts_with($field, 'meta:') && metadata_exists('post', $id, substr($field, 5))) {
                    $raw[$field] = get_post_meta($id, substr($field, 5), true);
                } elseif (isset($post->$field) && is_scalar($post->$field)) { $raw[$field] = $post->$field; }
            }
            try { $mapped = Runevel_Entity_Model::map_attributes($raw, $schemas); }
            catch (InvalidArgumentException $exception) { return null; }
            $values = array_replace($values, array_intersect_key($mapped, $values));
            $amount = $values['price_minor'] ?? $values['price'];
            $minor = $values['price_minor'] !== null;
            foreach ($schemas as $schema) {
                if ($schema['field_key'] === 'price' && $schema['unit'] === 'minor') { $minor = true; }
            }
            $money = self::money($amount, is_string($values['currency']) ? $values['currency'] : null, $minor);
            $values['price'] = null; $values['price_minor'] = null;
            if ($money !== null) { $values = array_replace($values, $money); }
            // Arbitrary CPT meta does not establish a real review or rating source.
            $values['rating'] = null; $values['review_count'] = 0;
        }
        $values['review_count'] = count($reviews);
        $values['rating'] = $reviews ? array_sum(array_column($reviews, 'rating')) / count($reviews) : null;
        foreach (array('sku', 'brand', 'gtin') as $key) {
            $values[$key] = is_string($values[$key]) ? trim(wp_strip_all_tags($values[$key])) : null;
            if ($values[$key] === '') { $values[$key] = null; }
        }
        if ($values['gtin'] !== null && !self::gtin($values['gtin'])) { $values['gtin'] = null; }
        return array('id' => $id, 'parent_id' => $parent, 'variant_key' => $variant_key,
            'title' => trim(wp_strip_all_tags($post->post_title)), 'url' => $url,
            'source_service' => $source, 'values' => $values, 'reviews' => $reviews, 'variants' => $variants);
    }

    private static function gtin(string $value): bool
    {
        if (preg_match('/^(?:[0-9]{8}|[0-9]{12}|[0-9]{13}|[0-9]{14})$/D', $value) !== 1) { return false; }
        $sum = 0; $weight = 3;
        for ($i = strlen($value) - 2; $i >= 0; --$i) { $sum += (int) $value[$i] * $weight; $weight = $weight === 3 ? 1 : 3; }
        return (10 - $sum % 10) % 10 === (int) substr($value, -1);
    }

    public static function native_record(array $ref, array $schemas): ?array
    {
        if ((int) $ref['blog_id'] !== (int) get_current_blog_id() || !ctype_digit((string) $ref['entity_id'])
            || get_post_type((int) $ref['entity_id']) !== substr($ref['entity_type'], 5)) { return null; }
        $product = self::read((int) $ref['entity_id']); if ($product === null) { return null; }
        $source = array();
        foreach ($schemas as $schema) {
            $source[$schema['source_field']] = $schema['field_key'] === 'price' && $schema['unit'] === 'minor'
                ? $product['values']['price_minor'] : ($product['values'][$schema['field_key']] ?? null);
        }
        try { $attributes = Runevel_Entity_Model::map_attributes($source, $schemas); }
        catch (InvalidArgumentException $exception) { return null; }
        // A minor-source custom field is presented as the same normalized major price.
        if (isset($attributes['price'])) { $attributes['price'] = $product['values']['price'] === null ? null : (float) $product['values']['price']; }
        $record = array_merge($ref, array('title' => $product['title'], 'url' => $product['url'],
            'status' => 'public', 'locale' => get_locale(), 'source_service' => $product['source_service'],
            'related_entity_ref' => $product['parent_id'] > 0 ? Runevel_Entity_Model::reference((int) get_current_blog_id(), 'post:product', (string) $product['parent_id']) : null,
            'attributes' => $attributes));
        $record['version'] = hash('sha256', Runevel_Data_Contract::canonical_json($product));
        return $record;
    }

    /** A finite source page; callers must request the next page explicitly. */
    public static function collection(int $page = 1, int $limit = 20, string $kind = 'all'): array
    {
        if ($page < 1 || $page > 100000 || $limit < 1 || $limit > 100
            || !in_array($kind, array('all', 'simple', 'variable', 'digital'), true)) { throw new InvalidArgumentException('navira_commerce_page'); }
        if ($kind === 'simple' || $kind === 'variable') {
            if (!function_exists('wc_get_products')) { return array('items' => array(), 'total' => 0, 'pages' => 0); }
            $query = wc_get_products(array('type' => $kind, 'status' => 'publish', 'has_password' => false,
                'limit' => $limit, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids', 'paginate' => true));
            $ids = $query->products; $total = (int) $query->total; $pages = (int) $query->max_num_pages;
        } else {
            $types = array_merge($kind === 'all' && function_exists('wc_get_product') ? array('product') : array(),
                class_exists('EDD_Download') ? array('download') : array(),
                array_map(static fn ($t) => substr($t, 5), self::digital_types()));
            $types = array_values(array_filter(array_unique($types), 'post_type_exists'));
            if (!$types) { return array('items' => array(), 'total' => 0, 'pages' => 0); }
            $args = array('post_type' => $types, 'post_status' => 'publish', 'has_password' => false,
                'posts_per_page' => $limit, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids',
                'ignore_sticky_posts' => true);
            if ($kind === 'all' && taxonomy_exists('product_type')) {
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- A native, at-most-100-item mixed catalog page needs these two fixed WooCommerce type slugs or no product_type term; splitting queries would change combined ordering, totals and pagination.
                $args['tax_query'] = array('relation' => 'OR',
                    array('taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array('simple', 'variable')),
                    array('taxonomy' => 'product_type', 'operator' => 'NOT EXISTS'));
            }
            $query = new WP_Query($args);
            $ids = $query->posts; $total = (int) $query->found_posts; $pages = (int) $query->max_num_pages;
        }
        $items = array();
        foreach ($ids as $id) { $product = self::read((int) $id); if ($product !== null) { $items[] = $product; } }
        return array('items' => $items, 'total' => $total, 'pages' => $pages);
    }

    public static function graph(int $id): ?array
    {
        $product = self::read($id); if ($product === null) { return null; }
        $nodes = array(); $products = array_merge(array($product), $product['variants']);
        foreach ($products as $index => $item) {
            $suffix = $item['variant_key'] === null ? '' : '-v' . rawurlencode($item['variant_key']);
            $base = home_url('/') . '#runevel-commerce-' . get_current_blog_id() . '-' . $item['id'] . $suffix;
            $values = $item['values'];
            $node = array('@type' => $item['variants'] ? 'ProductGroup' : 'Product', '@id' => $base, 'name' => $item['title'], 'url' => $item['url']);
            if ($item['variants']) {
                $node['hasVariant'] = array();
                foreach ($item['variants'] as $variant) {
                    $variant_suffix = $variant['variant_key'] === null ? '' : '-v' . rawurlencode($variant['variant_key']);
                    $node['hasVariant'][] = array('@id' => home_url('/') . '#runevel-commerce-' . get_current_blog_id() . '-' . $variant['id'] . $variant_suffix);
                }
            }
            foreach (array('sku', 'gtin') as $key) { if ($values[$key] !== null) { $node[$key] = $values[$key]; } }
            if ($values['brand'] !== null) {
                $node['brand'] = array('@id' => $base . '-brand');
                $nodes[] = array('@type' => 'Brand', '@id' => $base . '-brand', 'name' => $values['brand']);
            }
            if ($values['price'] !== null && $values['currency'] !== null) {
                $node['offers'] = array('@id' => $base . '-offer');
                $offer = array('@type' => 'Offer', '@id' => $base . '-offer', 'url' => $item['url'],
                    'price' => $values['price'], 'priceCurrency' => $values['currency']);
                if (isset(self::STOCK[$values['availability'] ?? ''])) { $offer['availability'] = 'https://schema.org/' . self::STOCK[$values['availability']]; }
                $nodes[] = $offer;
            }
            if ($item['reviews']) {
                $node['aggregateRating'] = array('@id' => $base . '-rating');
                $nodes[] = array('@type' => 'AggregateRating', '@id' => $base . '-rating',
                    'ratingValue' => $values['rating'], 'reviewCount' => $values['review_count'], 'bestRating' => 5, 'worstRating' => 1);
                foreach ($item['reviews'] as $review) {
                    $rid = $base . '-review-' . $review['id'];
                    $nodes[] = array('@type' => 'Review', '@id' => $rid, 'reviewBody' => $review['body'],
                        'author' => array('@id' => $rid . '-author'), 'reviewRating' => array('@id' => $rid . '-rating'),
                        'itemReviewed' => array('@id' => $base));
                    $nodes[] = array('@type' => 'Person', '@id' => $rid . '-author', 'name' => $review['author']);
                    $nodes[] = array('@type' => 'Rating', '@id' => $rid . '-rating', 'ratingValue' => $review['rating'], 'bestRating' => 5, 'worstRating' => 1);
                }
            }
            $nodes[] = $node;
        }
        return array('@context' => 'https://schema.org', '@graph' => $nodes);
    }

    /** The fixed public projection is shared by CSV/XML; no arbitrary metadata is exported. */
    public static function feed_rows(array $products): array
    {
        $rows = array();
        foreach ($products as $product) {
            foreach (array_merge(array($product), $product['variants']) as $item) {
                $row = array('blog_id' => get_current_blog_id(), 'id' => $item['id'], 'parent_id' => $item['parent_id'],
                    'variation' => $item['variant_key'], 'name' => $item['title'], 'url' => $item['url']);
                foreach (self::FIELDS as $key) { $row[$key] = $item['values'][$key]; }
                $rows[] = $row;
            }
        }
        return $rows;
    }
}
