<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Bounded schema graph candidates. Validation does not publish or claim rich results. */
final class Runevel_Schema_Graph
{
    public const MAX_BYTES = 524288;
    public const MAX_NODES = 100;
    public const MAX_PROPERTIES = 64;
    public const EDITOR_KINDS = array('text', 'url', 'date', 'number', 'boolean', 'reference', 'references', 'texts',
        'custom-text', 'custom-url', 'custom-date', 'custom-number', 'custom-boolean', 'typed_json');
    public const EDITOR_SOURCES = array('literal', 'native_title', 'native_excerpt', 'native_url',
        'native_date_published', 'native_date_modified');

    /** Template fields guide the editor; they never generate factual values. */
    public static function templates(): array
    {
        return array(
            'WebSite' => array('name' => 'text', 'url' => 'url'),
            'WebPage' => array('name' => 'text', 'url' => 'url'),
            'Article' => array('headline' => 'text', 'datePublished' => 'date', 'author' => 'reference'),
            'BlogPosting' => array('headline' => 'text', 'datePublished' => 'date', 'author' => 'reference'),
            'NewsArticle' => array('headline' => 'text', 'datePublished' => 'date', 'author' => 'reference'),
            'Product' => array('name' => 'text', 'description' => 'text', 'offers' => 'reference'),
            'Offer' => array('price' => 'number', 'priceCurrency' => 'text', 'itemOffered' => 'reference'),
            'Organization' => array('name' => 'text', 'url' => 'url'),
            'LocalBusiness' => array('name' => 'text', 'address' => 'reference', 'telephone' => 'text'),
            'Person' => array('name' => 'text', 'url' => 'url'),
            'BreadcrumbList' => array('itemListElement' => 'references'),
            'FAQPage' => array('mainEntity' => 'references'),
            'HowTo' => array('name' => 'text', 'step' => 'references'),
            'Event' => array('name' => 'text', 'startDate' => 'date', 'location' => 'reference'),
            'JobPosting' => array('title' => 'text', 'description' => 'text', 'hiringOrganization' => 'reference'),
            'VideoObject' => array('name' => 'text', 'description' => 'text', 'contentUrl' => 'url', 'embedUrl' => 'url',
                'thumbnailUrl' => 'url', 'uploadDate' => 'date', 'duration' => 'text'),
            'SoftwareApplication' => array('name' => 'text', 'applicationCategory' => 'text'),
            'Recipe' => array('name' => 'text', 'recipeIngredient' => 'texts', 'recipeInstructions' => 'references'),
            'Review' => array('reviewBody' => 'text', 'author' => 'reference', 'itemReviewed' => 'reference'),
            'Service' => array('name' => 'text', 'provider' => 'reference'),
            'ItemList' => array('itemListElement' => 'references'),
            'CollectionPage' => array('name' => 'text', 'mainEntity' => 'reference'),
        );
    }

    /** Factual minima are product validation, not a promise of search eligibility. */
    private const REQUIRED = array(
        'WebSite' => array('name', 'url'), 'WebPage' => array('name', 'url'),
        'Article' => array('headline'), 'BlogPosting' => array('headline'),
        'NewsArticle' => array('headline'), 'Product' => array('name'),
        'Offer' => array('price', 'priceCurrency'), 'Organization' => array('name'),
        'LocalBusiness' => array('name'), 'Person' => array('name'),
        'BreadcrumbList' => array('itemListElement'), 'FAQPage' => array('mainEntity'),
        'HowTo' => array('name', 'step'), 'Event' => array('name', 'startDate'),
        'JobPosting' => array('title', 'description', 'hiringOrganization'),
        'VideoObject' => array('name'), 'SoftwareApplication' => array('name'),
        'Recipe' => array('name', 'recipeIngredient', 'recipeInstructions'),
        'Review' => array('reviewBody', 'author', 'itemReviewed'),
        'Service' => array('name'), 'ItemList' => array('itemListElement'),
        'CollectionPage' => array('name'),
    );

    public static function vocabulary(): array
    {
        static $vocabulary = null;
        if ($vocabulary === null) {
            $path = dirname(__DIR__) . '/assets/schema-vocabulary.json';
            $raw = is_readable($path) ? file_get_contents($path) : false;
            $document = is_string($raw) ? json_decode($raw) : null;
            $shape = $document instanceof stdClass && is_array($document->types ?? null)
                && ($document->properties ?? null) instanceof stdClass
                && ($document->parents ?? null) instanceof stdClass;
            foreach ($shape ? get_object_vars($document->properties) : array() as $definition) {
                if (!$definition instanceof stdClass || !is_array($definition->ranges ?? null)
                    || !is_array($definition->domains ?? null)) {
                    $shape = false;
                    break;
                }
            }
            foreach ($shape ? get_object_vars($document->parents) : array() as $parents) {
                if (!is_array($parents)) {
                    $shape = false;
                    break;
                }
            }
            $decoded = $shape ? json_decode($raw, true) : null;
            $valid = is_array($decoded) && ($decoded['schema'] ?? '') === 'navira.schema-vocabulary.v1'
                && is_array($decoded['types'] ?? null) && array_is_list($decoded['types'])
                && is_array($decoded['properties'] ?? null) && is_array($decoded['parents'] ?? null);
            foreach ($valid ? $decoded['types'] : array() as $type) {
                if (!is_string($type) || preg_match('/^[A-Za-z0-9_]+$/D', $type) !== 1) {
                    $valid = false;
                    break;
                }
            }
            foreach ($valid ? $decoded['properties'] : array() as $property => $definition) {
                if (!is_string($property) || !is_array($definition)
                    || !is_array($definition['ranges'] ?? null) || !array_is_list($definition['ranges'])
                    || !is_array($definition['domains'] ?? null) || !array_is_list($definition['domains'])) {
                    $valid = false;
                    break;
                }
                foreach (array_merge($definition['ranges'], $definition['domains']) as $term) {
                    if (!is_string($term) || !in_array($term, $decoded['types'], true)) {
                        $valid = false;
                        break 2;
                    }
                }
            }
            foreach ($valid ? $decoded['parents'] : array() as $type => $parents) {
                if (!in_array($type, $decoded['types'], true) || !is_array($parents) || !array_is_list($parents)) {
                    $valid = false;
                    break;
                }
                foreach ($parents as $parent) {
                    if (!is_string($parent) || !in_array($parent, $decoded['types'], true)) {
                        $valid = false;
                        break 2;
                    }
                }
            }
            $vocabulary = $valid ? $decoded : array('types' => array(), 'properties' => array(), 'parents' => array());
        }
        return $vocabulary;
    }

    /** Accept standard short, compact and Schema.org IRI type spellings. */
    public static function type(string $value): ?string
    {
        $value = preg_replace('~^(?:https?://schema\.org/|schema:)~', '', $value);
        return is_string($value) && in_array($value, self::vocabulary()['types'], true)
            ? $value : null;
    }

    /** IDs depend on the persistent WordPress object and editor node key, never ordering or time. */
    public static function stable_id(int $post_id, string $key): ?string
    {
        if ($post_id < 1 || preg_match('/^[a-zA-Z0-9_-]{1,48}$/D', $key) !== 1) {
            return null;
        }
        return home_url('/?p=' . $post_id) . '#runevel-schema-' . $key;
    }

    /** Decode without silently turning JSON objects into lists or losing duplicate keys. */
    public static function decode_json(
        string $json, bool $list = false, int $depth = 32, int $max_bytes = self::MAX_BYTES
    ): array|WP_Error
    {
        if ($json === '' || strlen($json) > $max_bytes) { return self::error('json_size', '$'); }
        try {
            $value = json_decode($json, false, $depth, JSON_THROW_ON_ERROR);
            if (($list ? !is_array($value) : !$value instanceof stdClass) || !self::json_shape($value)) {
                return self::error('json', '$');
            }
            // The existing parser detects duplicate decoded keys, including escaped spellings.
            // Its object envelope also preserves the typed editor's top-level list.
            $decoded = Runevel_Strict_Json::decode($list ? '{"list":' . $json . '}' : $json);
            return $list ? $decoded['list'] : $decoded;
        } catch (JsonException | InvalidArgumentException $exception) {
            return self::error('json', '$');
        }
    }

    private static function json_shape(mixed $value): bool
    {
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $part) {
                // Numeric JSON object members are not schema predicates. PHP would turn
                // consecutive integer keys into a list during associative decoding.
                if (!is_string($key) || !self::json_shape($part)) { return false; }
            }
        } elseif (is_array($value)) {
            foreach ($value as $part) {
                if (!self::json_shape($part)) { return false; }
            }
        } elseif (is_float($value) && !is_finite($value)) {
            return false;
        }
        return true;
    }

    /** @return array|WP_Error */
    public static function parse(string $json)
    {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            return self::error('json_size', '$');
        }
        $value = self::decode_json($json);
        if (is_wp_error($value)) { return $value; }
        if (!isset($value['@graph']) && isset($value['@type'])) {
            $context = $value['@context'] ?? 'https://schema.org';
            unset($value['@context']);
            $value = array('@context' => $context, '@graph' => array($value));
        }
        return self::validate($value);
    }

    /** Flatten imported nodes and remap their identity to this persistent WordPress object. */
    public static function import_candidate(int $post_id, string $json)
    {
        if ($post_id < 1 || $json === '' || strlen($json) > self::MAX_BYTES) {
            return self::error('json_size', '$');
        }
        $document = self::decode_json($json);
        if (is_wp_error($document)) { return $document; }
        $context = $document['@context'] ?? null;
        if (!in_array($context, array('https://schema.org', 'https://schema.org/', 'http://schema.org', 'http://schema.org/'), true)) {
            return self::error('context', '@context');
        }
        unset($document['@context']);
        if (isset($document['@graph'])) {
            if (array_keys($document) !== array('@graph') || !is_array($document['@graph'])
                || !array_is_list($document['@graph'])) {
                return self::error('graph', '@graph');
            }
            $roots = $document['@graph'];
        } else {
            $roots = array($document);
        }
        $nodes = array();
        $identities = array();
        foreach ($roots as $index => $root) {
            $result = self::flatten($post_id, $root, 'root-' . $index, $nodes, $identities, 0);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        foreach ($nodes as &$node) {
            foreach ($node as $property => &$value) {
                if ($property !== '@id' && $property !== '@type') {
                    $value = self::remap_references($value, $identities);
                }
            }
            unset($value);
        }
        unset($node);
        return self::validate(array('@context' => 'https://schema.org', '@graph' => $nodes));
    }

    private static function flatten(int $post_id, $value, string $path, array &$nodes, array &$identities, int $depth)
    {
        if ($depth > 16 || !is_array($value) || !is_string($value['@type'] ?? null)
            || self::type($value['@type']) === null || count($nodes) >= self::MAX_NODES) {
            return self::error('node', $path);
        }
        $old = $value['@id'] ?? null;
        if ($old !== null && (!is_string($old) || $old === '' || strlen($old) > 2048)) {
            return self::error('node', $path . '.@id');
        }
        if ($old !== null && isset($identities[$old])) {
            return self::error('duplicate_id', $path . '.@id');
        }
        $prefix = home_url('/?p=' . $post_id) . '#runevel-schema-';
        $key = is_string($old) && str_starts_with($old, $prefix) ? substr($old, strlen($prefix))
            : 'import-' . substr(hash('sha256', $old ?? $path), 0, 32);
        $id = self::stable_id($post_id, $key);
        if ($id === null) {
            return self::error('node', $path . '.@id');
        }
        if ($old !== null) {
            $identities[$old] = $id;
        }
        $index = count($nodes);
        $nodes[] = array(); // Reserve the parent before walking nested objects.
        $node = array('@id' => $id, '@type' => self::type($value['@type']));
        foreach ($value as $property => $entry) {
            if ($property === '@id' || $property === '@type') {
                continue;
            }
            $result = self::flatten_value($post_id, $entry, $path . '-' . $property, $nodes, $identities, $depth + 1);
            if (is_wp_error($result)) {
                return $result;
            }
            $node[$property] = $result;
        }
        $nodes[$index] = $node;
        return array('@id' => $id);
    }

    private static function flatten_value(int $post_id, $value, string $path, array &$nodes, array &$identities, int $depth)
    {
        if ($depth > 16) {
            return self::error('value', $path);
        }
        if (is_array($value) && isset($value['@type']) && !array_key_exists('@value', $value)) {
            return self::flatten($post_id, $value, $path, $nodes, $identities, $depth);
        }
        if (is_array($value) && array_is_list($value)) {
            if (count($value) > 100) {
                return self::error('value', $path);
            }
            $result = array();
            foreach ($value as $index => $entry) {
                $child = self::flatten_value($post_id, $entry, $path . '-' . $index, $nodes, $identities, $depth + 1);
                if (is_wp_error($child)) {
                    return $child;
                }
                $result[] = $child;
            }
            return $result;
        }
        return $value;
    }

    private static function remap_references($value, array $identities)
    {
        if (is_array($value) && array_keys($value) === array('@id')) {
            return is_string($value['@id'])
                ? array('@id' => $identities[$value['@id']] ?? $value['@id']) : $value;
        }
        if (is_array($value) && array_is_list($value)) {
            return array_map(static fn($entry) => self::remap_references($entry, $identities), $value);
        }
        return $value;
    }

    /** Structural and factual minima only; own-page consistency is checked separately. */
    public static function validate(array $document)
    {
        if (!in_array($document['@context'] ?? null,
            array('https://schema.org', 'https://schema.org/', 'http://schema.org', 'http://schema.org/'), true)) {
            return self::error('context', '@context');
        }
        if (array_diff(array_keys($document), array('@context', '@graph')) !== array()
            || !is_array($document['@graph'] ?? null) || !array_is_list($document['@graph'])
            || count($document['@graph']) < 1 || count($document['@graph']) > self::MAX_NODES) {
            return self::error('graph', '@graph');
        }
        $nodes = array();
        $edges = array();
        foreach ($document['@graph'] as $index => $node) {
            $path = '@graph.' . $index;
            if (!is_array($node) || count($node) > self::MAX_PROPERTIES + 2
                || !is_string($node['@id'] ?? null) || !self::http_iri($node['@id'])
                || !is_string($node['@type'] ?? null) || self::type($node['@type']) === null) {
                return self::error('node', $path);
            }
            $id = $node['@id'];
            if (isset($nodes[$id])) {
                return self::error('duplicate_id', $path . '.@id');
            }
            $nodes[$id] = $node;
            $edges[$id] = array();
            $type = self::type($node['@type']);
            foreach (self::REQUIRED[$type] ?? array() as $required) {
                if (!array_key_exists($required, $node) || $node[$required] === ''
                    || $node[$required] === null || $node[$required] === array()) {
                    return self::error('required', $path . '.' . $required);
                }
            }
            foreach ($node as $property => $value) {
                if (in_array($property, array('@id', '@type'), true)) {
                    continue;
                }
                $result = self::property_value($property, $value, $path . '.' . $property, $edges[$id]);
                if (is_wp_error($result)) {
                    return $result;
                }
            }
            if ($type === 'VideoObject' && empty($node['contentUrl']) && empty($node['embedUrl'])) {
                return self::error('required', $path . '.contentUrl');
            }
            // A numeric zero is factual, but negative/non-finite prices cannot be silently fabricated.
            if ($type === 'Offer' && (!is_numeric($node['price'])
                || !is_finite((float) $node['price']) || (float) $node['price'] < 0
                || !is_string($node['priceCurrency'])
                || preg_match('/^[A-Z]{3}$/D', $node['priceCurrency']) !== 1)) {
                return self::error('price', $path . '.price');
            }
        }
        foreach ($edges as $id => $targets) {
            foreach ($targets as $target) {
                if (!isset($nodes[$target['id']])) {
                    return self::error('reference', $id);
                }
                $target_type = self::type($nodes[$target['id']]['@type']);
                $compatible = false;
                foreach ($target['ranges'] as $range) {
                    if (self::is_type($target_type, $range)) {
                        $compatible = true;
                        break;
                    }
                }
                if (!$compatible) {
                    return self::error('reference_type', $target['field']);
                }
            }
        }
        $visiting = array();
        $done = array();
        foreach (array_keys($nodes) as $id) {
            if (!self::acyclic($id, $edges, $visiting, $done)) {
                return self::error('cycle', $id);
            }
        }
        $json = self::serialize($document);
        return is_string($json) && strlen($json) <= self::MAX_BYTES
            ? $document : self::error('json_size', '$');
    }

    /** A form can keep one valid value while the rest of its graph is being corrected. */
    public static function editor_property(string $property): bool
    {
        return isset(self::vocabulary()['properties'][$property])
            || (self::http_iri($property) && preg_match('~^https?://schema\.org/~i', $property) !== 1);
    }

    public static function editor_label(string $label): ?string
    {
        if (strlen($label) > 160 || preg_match('//u', $label) !== 1 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $label)) {
            return null;
        }
        return sanitize_text_field($label);
    }

    public static function editor_value(string $property, $value): bool
    {
        $references = array();
        return !is_wp_error(self::property_value($property, $value, 'editor', $references));
    }

    private static function property_value(string $property, $value, string $path, array &$references)
    {
        $definition = self::vocabulary()['properties'][$property] ?? null;
        if ($definition === null) {
            // A custom predicate is an explicit absolute IRI with a typed literal.
            return self::custom_value($property, $value, $path);
        }
        if ($definition['ranges'] === array()) {
            return self::error('property_range', $path);
        }
        return self::value($property, $value, $path, $references, 0);
    }

    private static function value(string $property, $value, string $path, array &$references, int $depth)
    {
        if ($depth > 4 || $value === null || is_object($value)) {
            return self::error('value', $path);
        }
        if (is_array($value)) {
            if (array_is_list($value) && count($value) > 0 && count($value) <= 100) {
                foreach ($value as $index => $entry) {
                    $result = self::value($property, $entry, $path . '.' . $index, $references, $depth + 1);
                    if (is_wp_error($result)) {
                        return $result;
                    }
                }
                return true;
            }
            if ($property === 'specialOpeningHoursSpecification' && array_key_exists('@type', $value)) {
                return self::dated_opening_hours($value, $path, $references);
            }
            if (array_keys($value) === array('@id') && is_string($value['@id'])
                && self::http_iri($value['@id'])) {
                $references[] = array('id' => $value['@id'], 'field' => $path,
                    'ranges' => self::vocabulary()['properties'][$property]['ranges']);
                return true;
            }
            return self::error('reference', $path);
        }
        if (is_string($value) && (strlen($value) > 8192 || trim($value) === ''
            || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]|<\/?(?:script|iframe|object)\b/iu', $value) === 1)) {
            return self::error('text', $path);
        }
        if (!(is_string($value) || is_int($value) || is_float($value) || is_bool($value))
            || (is_float($value) && !is_finite($value))) {
            return self::error('value', $path);
        }
        $ranges = self::vocabulary()['properties'][$property]['ranges'];
        if (is_bool($value) && !in_array('Boolean', $ranges, true)) {
            return self::error('boolean', $path);
        }
        if ((is_int($value) || is_float($value))
            && !array_intersect($ranges, array('Number', 'Integer', 'Float', 'Text'))) {
            return self::error('number', $path);
        }
        if (is_float($value) && in_array('Integer', $ranges, true)
            && !array_intersect($ranges, array('Number', 'Float', 'Text'))) {
            return self::error('integer', $path);
        }
        if (is_string($value) && !in_array('Text', $ranges, true)) {
            if (array_intersect($ranges, array('Date', 'DateTime'))) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2}))?$/D', $value) !== 1
                    || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2),
                        (int) substr($value, 0, 4)) || strtotime($value) === false) {
                    return self::error('date', $path);
                }
            } elseif (in_array('Duration', $ranges, true) && $property === 'duration') {
                if (preg_match('/^P(?=.+)(?:\d+Y)?(?:\d+M)?(?:\d+D)?(?:T(?=\d)(?:\d+H)?(?:\d+M)?(?:\d+(?:\.\d+)?S)?)?$/D', $value) !== 1) {
                    return self::error('duration', $path);
                }
            } elseif (in_array('Time', $ranges, true)) {
                if (preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value) !== 1) {
                    return self::error('time', $path);
                }
            } elseif (in_array('DayOfWeek', $ranges, true)
                && in_array($value, array('https://schema.org/Monday', 'https://schema.org/Tuesday',
                    'https://schema.org/Wednesday', 'https://schema.org/Thursday', 'https://schema.org/Friday',
                    'https://schema.org/Saturday', 'https://schema.org/Sunday', 'https://schema.org/PublicHolidays'), true)) {
                return true;
            } elseif (in_array('URL', $ranges, true)) {
                if (!self::http_iri($value)) {
                    return self::error('url', $path);
                }
            } elseif (array_intersect($ranges, array('Number', 'Integer', 'Float'))) {
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    return self::error('number', $path);
                }
                if (in_array('Integer', $ranges, true) && !array_intersect($ranges, array('Number', 'Float'))
                    && preg_match('/^[+-]?[0-9]+$/D', trim($value)) !== 1) {
                    return self::error('integer', $path);
                }
            } elseif ($property === 'availability' && in_array('ItemAvailability', $ranges, true)
                && in_array($value, array('https://schema.org/InStock', 'https://schema.org/OutOfStock',
                    'https://schema.org/BackOrder', 'https://schema.org/PreOrder', 'https://schema.org/LimitedAvailability',
                    'https://schema.org/OnlineOnly', 'https://schema.org/InStoreOnly', 'https://schema.org/SoldOut',
                    'https://schema.org/Discontinued', 'https://schema.org/Reserved'), true)) {
                // These are vocabulary enumeration IRIs, not unresolved local graph nodes.
                return true;
            } elseif (in_array('Thing', $ranges, true) && self::http_iri($value)) {
                // A URL can identify the Thing (for example ListItem.item).
                // Preserve this terminal IRI without inventing a typed local node.
                // Explicit @id objects still require a real in-graph target below.
                return true;
            } else {
                return self::error('reference', $path);
            }
        }
        return true;
    }

    /** A dated period can be embedded in the place without using a slot in the main graph. */
    private static function dated_opening_hours(array $value, string $path, array &$references)
    {
        $fields = array('validFrom', 'validThrough', 'opens', 'closes');
        if (($value['@type'] ?? null) !== 'OpeningHoursSpecification' || count($value) !== count($fields) + 1
            || array_diff($fields, array_keys($value))) {
            return self::error('value', $path);
        }
        foreach ($fields as $field) {
            if (!is_string($value[$field])) { return self::error('value', $path . '.' . $field); }
            $result = self::property_value($field, $value[$field], $path . '.' . $field, $references);
            if (is_wp_error($result)) { return $result; }
        }
        return $value['validFrom'] <= $value['validThrough'] ? true : self::error('date', $path);
    }

    private static function custom_value(string $property, $value, string $path)
    {
        $kinds = array('string' => 'name', 'decimal' => 'price', 'boolean' => 'isAccessibleForFree',
            'anyURI' => 'url', 'date' => 'datePublished', 'dateTime' => 'datePublished');
        $prefix = 'http://www.w3.org/2001/XMLSchema#';
        if (!self::http_iri($property) || preg_match('~^https?://schema\.org/~i', $property) === 1
            || !is_array($value) || count($value) !== 2 || !array_key_exists('@value', $value)
            || !is_string($value['@type'] ?? null) || !str_starts_with($value['@type'], $prefix)) {
            return self::error('property', $path);
        }
        $kind = substr($value['@type'], strlen($prefix));
        if (!isset($kinds[$kind]) || ($kind === 'string' && !is_string($value['@value']))
            || ($kind === 'boolean' && !is_bool($value['@value']))
            || ($kind === 'decimal' && !is_int($value['@value']) && !is_float($value['@value']))
            || (in_array($kind, array('anyURI', 'date', 'dateTime'), true) && !is_string($value['@value']))) {
            return self::error('custom_type', $path);
        }
        if (($kind === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value['@value']) !== 1)
            || ($kind === 'dateTime' && !str_contains($value['@value'], 'T'))) {
            return self::error('custom_type', $path);
        }
        $unused = array();
        return self::value($kinds[$kind], $value['@value'], $path . '.@value', $unused, 0);
    }

    /** Match assertions to the stored visible object, never imported claims or generated fixtures. */
    public static function check_own_content(int $post_id, array $document)
    {
        global $wpdb;
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The schema approval validates visible facts against the current native post bytes and edit capability; cached content cannot establish the signed source revision. */ $row = $post_id > 0 ? $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A) : null;
        $post = is_array($row) ? new WP_Post((object) $row) : null;
        if (!$post instanceof WP_Post || !current_user_can('edit_post', $post_id)) {
            return self::error('object', 'post');
        }
        $validated = self::validate($document);
        if (is_wp_error($validated)) {
            return $validated;
        }
        $visible = self::source_text($post);
        if ($visible === null) {
            return self::error('visible_parser', 'post.content');
        }
        foreach ($document['@graph'] as $index => $node) {
            if (self::type($node['@type']) === 'AggregateRating' || isset($node['aggregateRating'])) {
                return self::error('rating_source', '@graph.' . $index . '.aggregateRating');
            }
            foreach ($node as $property => $value) {
                if ($property === '@id' || $property === '@type') {
                    continue;
                }
                $result = self::visible_value($property, $value, $visible, $post,
                    '@graph.' . $index . '.' . $property);
                if (is_wp_error($result)) {
                    return $result;
                }
            }
        }
        return array('graph' => $document,
            'content_sha256' => hash('sha256', $post->post_title . "\0" . $post->post_content . "\0" . $post->post_excerpt));
    }

    /** Exclude explicitly hidden HTML. Theme/CSS-dependent facts still need the user's page comparison. */
    private static function source_text(WP_Post $post): ?string
    {
        if (!class_exists('DOMDocument')) {
            return null;
        }
        $html = '<meta charset="UTF-8"><body><p>' . esc_html(str_replace('&', '&amp;', (string) ($post->post_title))) . '</p>'
            . $post->post_content . '<div>' . $post->post_excerpt . '</div></body>';
        if (preg_match('//u', $html) !== 1) {
            return null;
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$dom->loadHTML($html, LIBXML_NONET)) {
                return null;
            }
            return self::html_text($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function html_text(DOMNode $node, bool $visibility_hidden = false): string
    {
        if ($node instanceof DOMText) {
            return $visibility_hidden ? '' : $node->data;
        }
        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        if ($node instanceof DOMElement) {
            $style = (string) preg_replace('/\/\*.*?\*\//s', '', $node->getAttribute('style'));
            if (in_array($tag, array('script', 'style', 'template', 'noscript'), true) || $node->hasAttribute('hidden')
                || preg_match('/(?:^|;)\s*display\s*:\s*none\s*(?:!\s*important\s*)?(?:;|$)/i', $style) === 1) {
                return '';
            }
            if (preg_match_all('/(?:^|;)\s*visibility\s*:\s*(hidden|collapse|visible)\s*(?:!\s*important\s*)?(?=;|$)/i',
                $style, $matches) > 0) {
                $visibility_hidden = strtolower(end($matches[1])) !== 'visible';
            }
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= self::html_text($child, $visibility_hidden);
        }
        // Block and line-break boundaries must not join separate visible words.
        return in_array($tag, array('p', 'div', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'hr',
            'blockquote', 'pre', 'table', 'tr', 'td', 'th', 'section', 'article', 'header', 'footer', 'main', 'aside'), true)
            ? ' ' . $text . ' ' : $text;
    }

    private static function visible_value(string $property, $value, string $visible, WP_Post $post, string $path)
    {
        if (is_array($value)) {
            if (array_key_exists('@value', $value)) {
                return self::visible_value($property, $value['@value'], $visible, $post, $path . '.@value');
            }
            if (array_keys($value) === array('@id')) {
                return true; // Referenced nodes' factual fields are checked in the same graph.
            }
            foreach ($value as $index => $entry) {
                $result = self::visible_value($property, $entry, $visible, $post, $path . '.' . $index);
                if (is_wp_error($result)) {
                    return $result;
                }
            }
            return true;
        }
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        if (($property === 'url' && $text === (string) get_permalink($post))
            || ($property === 'datePublished' && $text === self::cms_date($post))
            || ($property === 'dateModified' && $text === self::cms_date($post, true))) {
            return true;
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($text, '/') . '(?![\p{L}\p{N}])/u';
        return preg_match($pattern, $visible) === 1
            ? true : self::error('not_visible', $path);
    }

    public static function serialize(array $document): ?string
    {
        $json = wp_json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return is_string($json) ? $json : null;
    }

    /** GMT fields are UTC instants, independent of site display timezone. */
    public static function cms_date(WP_Post $post, bool $modified = false): ?string
    {
        $raw = $modified ? $post->post_modified_gmt : $post->post_date_gmt;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date instanceof DateTimeImmutable && ($errors === false
            || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d H:i:s') === $raw ? $date->format('c') : null;
    }

    private static function http_iri(string $value): bool
    {
        $parts = wp_parse_url($value);
        return strlen($value) <= 2048 && is_array($parts)
            && in_array($parts['scheme'] ?? '', array('http', 'https'), true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && preg_match('/[\x00-\x20<>"\\\\]/', $value) !== 1;
    }

    private static function acyclic(string $id, array $edges, array &$visiting, array &$done): bool
    {
        if (isset($visiting[$id])) {
            return false;
        }
        if (isset($done[$id])) {
            return true;
        }
        $visiting[$id] = true;
        foreach ($edges[$id] as $target) {
            if (!self::acyclic($target['id'], $edges, $visiting, $done)) {
                return false;
            }
        }
        unset($visiting[$id]);
        $done[$id] = true;
        return true;
    }

    private static function is_type(string $type, string $expected, array $seen = array()): bool
    {
        if ($type === $expected) {
            return true;
        }
        if (isset($seen[$type]) || count($seen) > 100) {
            return false;
        }
        $seen[$type] = true;
        foreach (self::vocabulary()['parents'][$type] ?? array() as $parent) {
            if (self::is_type($parent, $expected, $seen)) {
                return true;
            }
        }
        return false;
    }

    private static function error(string $code, string $field): WP_Error
    {
        return new WP_Error('navira_schema_' . $code, Runevel_Copy::text('seo.error.schema_type'),
            array('status' => 400, 'field' => $field));
    }
}
