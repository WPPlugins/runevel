<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Public cards and the existing head writer consume the same confirmed values. */
final class Runevel_Organization_Public
{
    public static function register(): void
    {
        add_shortcode('runevel_contacts', array(__CLASS__, 'contacts'));
        add_shortcode('navira_contacts', array(__CLASS__, 'contacts'));
        add_shortcode('runevel_author', array(__CLASS__, 'author'));
        add_shortcode('navira_author', array(__CLASS__, 'author'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function assets(): void
    {
        $post = is_singular() ? Runevel_Organization_Model::public_post((int) get_queried_object_id()) : null;
        if ($post && (has_shortcode($post->post_content, 'runevel_contacts') || has_shortcode($post->post_content, 'navira_contacts')
            || has_shortcode($post->post_content, 'runevel_author') || has_shortcode($post->post_content, 'navira_author'))) {
            wp_enqueue_style('runevel-organization', RUNEVEL_URL . 'assets/runevel-organization.css', array(), RUNEVEL_VERSION);
        }
    }

    public static function entities(): array
    {
        $record = Runevel_Organization_Store::read();
        if (is_wp_error($record)) { return array(); }
        $result = array();
        foreach ($record['entities'] as $id => $entity) {
            $checked = Runevel_Organization_Model::validate($entity, $record['entities'], false);
            if (is_array($checked) && $checked === $entity) { $result[$id] = $entity; }
        }
        foreach ($result as $id => $entity) {
            if ($entity['organization'] !== '' && !isset($result[$entity['organization']])) { unset($result[$id]); }
        }
        return $result;
    }

    public static function author_entity(int $post_id, array $entities): ?array
    {
        if (Runevel_Organization_Model::public_post($post_id) === null) { return null; }
        foreach ($entities as $entity) {
            if ($entity['kind'] === 'Person' && in_array($post_id, $entity['posts'], true)
                && Runevel_Organization_Model::author_compatible($post_id, $entity['id'])) { return $entity; }
        }
        return null;
    }

    public static function contact_entities(string $id, array $entities): array
    {
        $result = array();
        if ($id === '') {
            foreach ($entities as $key => $entity) { if ($entity['kind'] !== 'Person') { $result[$key] = $entity; } }
        } elseif (isset($entities[$id])) {
            $result[$id] = $entities[$id];
            if ($entities[$id]['kind'] === 'Organization') {
                foreach ($entities as $key => $entity) {
                    if ($entity['kind'] === 'Location' && $entity['organization'] === $id) { $result[$key] = $entity; }
                }
            }
            if ($entities[$id]['organization'] !== '' && isset($entities[$entities[$id]['organization']])) {
                $parent = $entities[$id]['organization']; $result = array($parent => $entities[$parent]) + $result;
            }
        }
        return $result;
    }

    private static function caption(string $key): string
    {
        return '<span data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key)) . '</span>';
    }

    private static function detail(string $key, string $html, bool $admin = false): string
    {
        $slots = array('seo.organization.telephone' => 'telephone', 'seo.organization.email' => 'email',
            'seo.organization.url' => 'url', 'seo.organization.logo' => 'logo', 'seo.organization.same_as' => 'same_as',
            'seo.organization.timezone' => 'timezone');
        $slot = $admin ? ($slots[$key] ?? '') : '';
        return '<div' . ($slot !== '' ? ' data-runevel-slot="' . $slot . '-table-heading"' : '') . '><dt'
            . ($slot !== '' ? ' data-runevel-slot="' . $slot . '-mobile-caption"' : '') . '>' . wp_kses_post(self::caption($key)) . '</dt><dd>' . $html . '</dd></div>';
    }

    /** Fields are escaped at this consumer boundary, never treated as imported HTML. */
    private static function hour_text(string $state, string $opens, string $closes): string
    {
        if ($state === 'closed') { return Runevel_Copy::text('seo.organization.closed'); }
        if ($state === 'all_day') { return Runevel_Copy::text('seo.organization.all_day'); }
        return $opens . '-' . $closes;
    }

    private static function schema_times(string $state, string $opens, string $closes): array
    {
        return array('opens' => $state === 'open' ? $opens . ':00' : '00:00:00',
            'closes' => $state === 'open' ? $closes . ':00' : ($state === 'all_day' ? '23:59:59' : '00:00:00'));
    }

    private static function display_periods(array $entity, bool $admin = false): array
    {
        $periods = $entity['special_hours'] ?? array();
        if ($periods === array() || $admin) { return $periods; }
        $today = current_datetime()->setTimezone(new DateTimeZone($entity['timezone']))->format('Y-m-d');
        return array_values(array_filter($periods, static fn($period) => $period['through'] >= $today));
    }

    private static function calendar_date(string $value): string
    {
        // A calendar date has no wall time. Use UTC for formatting to avoid moving the date
        // in zones that skipped a midnight or an entire local date.
        $zone = new DateTimeZone('UTC');
        $date = new DateTimeImmutable($value, $zone);
        return '<time datetime="' . esc_attr($value) . '">' . esc_html(wp_date((string) get_option('date_format'), $date->getTimestamp(), $zone)) . '</time>';
    }

    private static function status_indicator(array $entity, bool $show_next_opening): string
    {
        if ($entity['kind'] !== 'Location' || $entity['timezone'] === '') { return ''; }
        $zone = new DateTimeZone($entity['timezone']);
        // An overnight interval can still be active on the day after a dated exception.
        $yesterday = current_datetime()->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
        $periods = array_values(array_filter($entity['special_hours'] ?? array(),
            static fn($period) => $period['through'] >= $yesterday));
        if ($entity['hours'] === array() && $periods === array()) { return ''; }

        $payload = array('zone' => $entity['timezone'], 'weekly' => $entity['hours'], 'dates' => $periods,
            'labels' => array('open' => Runevel_Copy::text('seo.organization.open_now'),
                'closed' => Runevel_Copy::text('seo.organization.closed_now')));
        if ($show_next_opening) {
            $payload['next_opening'] = array('label' => Runevel_Copy::text('seo.organization.next_opening'),
                'locale' => str_replace('_', '-', Runevel_Copy::locale()));
        }
        $schedule = wp_json_encode($payload);
        if (!is_string($schedule)) { return ''; }
        wp_enqueue_script('runevel-location-hours-status', RUNEVEL_URL . 'assets/runevel-location-hours-status.js',
            array(), RUNEVEL_VERSION, true);
        return '<p class="runevel-contact-status" data-runevel-hours-status="' . esc_attr($schedule) . '" role="status" hidden></p>';
    }

    public static function card(array $entity, bool $admin = false, bool $show_status = false, bool $show_next_opening = false): string
    {
        $html = '<article class="runevel-contact-card" data-runevel-entity="' . esc_attr($entity['id']) . '">'
            . '<h3>' . esc_html(str_replace('&', '&amp;', (string) ($entity['name']))) . '</h3><dl>';
        if ($entity['address'] !== '') { $html .= self::detail('seo.field.address', esc_html(str_replace('&', '&amp;', (string) ($entity['address'])))); }
        if (RUNEVEL_EDITION === 'pro' && isset($entity['geo'])) {
            $latitude = Runevel_Organization_Model::coordinate_text($entity['geo']['latitude']);
            $longitude = Runevel_Organization_Model::coordinate_text($entity['geo']['longitude']);
            $html .= self::detail('seo.organization.geo', esc_html($latitude . ', ' . $longitude));
        }
        if ($entity['telephone'] !== '') { $html .= self::detail('seo.organization.telephone', esc_html($entity['telephone']), $admin); }
        if ($entity['email'] !== '') {
            $html .= self::detail('seo.organization.email', '<a href="' . esc_url(str_replace('&', '&amp;', (string) ('mailto:' . $entity['email']))) . '">' . esc_html($entity['email']) . '</a>', $admin);
        }
        if ($entity['url'] !== '') { $html .= self::detail('seo.organization.url', '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($entity['url']))) . '">' . esc_html(str_replace('&', '&amp;', (string) ($entity['url']))) . '</a>', $admin); }
        if ($entity['logo'] !== '') {
            $html .= self::detail('seo.organization.logo', '<img loading="lazy" src="' . esc_url(str_replace('&', '&amp;', (string) ($entity['logo'])))
                . '" alt="' . esc_attr(str_replace('&', '&amp;', (string) ($entity['name']))) . '" width="160" height="160">', $admin);
        }
        if ($entity['same_as'] !== array()) {
            $links = array_map(static fn($url) => '<a href="' . esc_url(str_replace('&', '&amp;', (string) ($url))) . '" rel="me">' . esc_html(str_replace('&', '&amp;', (string) ($url))) . '</a>', $entity['same_as']);
            $html .= self::detail('seo.organization.same_as', implode('<br>', $links), $admin);
        }
        if (isset($entity['profile'])) {
            $profile = $entity['profile'];
            if ($profile['job_title'] !== '') {
                $html .= self::detail('seo.organization.author_job_title', esc_html(str_replace('&', '&amp;', $profile['job_title'])), $admin);
            }
            if ($profile['biography'] !== '') {
                $html .= self::detail('seo.organization.author_biography', nl2br(esc_html(str_replace('&', '&amp;', $profile['biography'])), false), $admin);
            }
            foreach (array('topics', 'awards', 'languages') as $field) {
                $items = $profile[$field] ?? array();
                if ($items === array()) { continue; }
                $items = array_map(static fn(string $text): string => '<li>' . esc_html(str_replace('&', '&amp;', $text)) . '</li>', $items);
                $html .= self::detail('seo.organization.author_' . $field, '<ul>' . implode('', $items) . '</ul>', $admin);
            }
            if (!empty($profile['education'])) {
                $schools = array_map(static function (array $school): string {
                    $name = esc_html(str_replace('&', '&amp;', $school['name']));
                    $url = esc_url($school['url']);
                    return '<li>' . ($url === '' ? $name : '<a href="' . $url . '">' . $name . '</a>') . '</li>';
                }, $profile['education']);
                $html .= self::detail('seo.organization.author_education', '<ul>' . implode('', $schools) . '</ul>', $admin);
            }
        }
        if ($entity['hours'] !== array()) {
            $rows = '';
            $by_day = array();
            foreach ($entity['hours'] as $row) {
                $by_day[$row['day']][] = self::hour_text($row['state'], $row['opens'], $row['closes']);
            }
            foreach ($by_day as $day => $intervals) {
                $rows .= '<li>' . wp_kses_post(self::caption('seo.organization.day.' . strtolower($day))) . ': '
                    . esc_html(implode(', ', $intervals)) . '</li>';
            }
            $html .= self::detail('seo.field.hours', '<ul>' . $rows . '</ul>');
        }
        $periods = self::display_periods($entity, $admin);
        if ($periods !== array()) {
            $rows = '';
            foreach ($periods as $period) {
                $dates = self::calendar_date($period['from']);
                if ($period['through'] !== $period['from']) { $dates .= ' – ' . self::calendar_date($period['through']); }
                $hours = self::hour_text($period['state'], $period['opens'], $period['closes']);
                if ($period['second_opens'] !== '') {
                    $hours .= ', ' . self::hour_text('open', $period['second_opens'], $period['second_closes']);
                }
                $rows .= '<li>' . $dates . ': ' . esc_html($hours) . '</li>';
            }
            $html .= self::detail('seo.organization.special_hours', '<ul>' . $rows . '</ul>', $admin);
        }
        if ($entity['hours'] !== array() || $periods !== array()) {
            $html .= self::detail('seo.organization.timezone', esc_html($entity['timezone']), $admin);
        }
        $html .= '</dl>';
        if ($show_status) { $html .= self::status_indicator($entity, $show_next_opening); }
        if ($entity['map_url'] !== '' && $entity['map_consent'] && Runevel_Organization_Model::map_embed($entity['map_url'])) {
            $html .= '<iframe class="runevel-contact-map" title="' . esc_attr(Runevel_Copy::text('seo.organization.location') . ': ' . $entity['address'])
                . '" src="' . esc_url(str_replace('&', '&amp;', (string) ($entity['map_url']))) . '" loading="lazy" referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin"></iframe>';
        }
        return $html . '</article>';
    }

    public static function contacts($attributes = array()): string
    {
        if (Runevel_Organization_Model::public_post((int) get_the_ID()) === null) { return ''; }
        // Both shortcode names retain the established attribute-filter contract.
        $attributes = shortcode_atts(array('id' => '', 'show_status' => ''), is_array($attributes) ? $attributes : array(), 'navira_contacts');
        $selected = self::contact_entities((string) $attributes['id'], self::entities());
        if (!$selected) { return ''; }
        $show_next_opening = ($attributes['show_status'] ?? null) === 'next';
        $show_status = $show_next_opening || ($attributes['show_status'] ?? null) === 'yes';
        return '<section class="runevel-public-contacts" aria-label="' . esc_attr(Runevel_Copy::text('seo.section.organization')) . '">'
            . implode('', array_map(static fn($entity) => self::card($entity, false, $show_status, $show_next_opening), $selected)) . '</section>';
    }

    public static function author($attributes = array()): string
    {
        $entities = self::entities(); $entity = self::author_entity((int) get_the_ID(), $entities);
        if ($entity === null) { return ''; }
        $html = '<section class="runevel-public-author"><h2>' . wp_kses_post(self::caption('seo.field.author')) . '</h2>' . self::card($entity);
        if ($entity['organization'] !== '' && isset($entities[$entity['organization']])) {
            $html .= '<p>' . wp_kses_post(self::caption('seo.organization.organization')) . ': ' . esc_html(str_replace('&', '&amp;', (string) ($entities[$entity['organization']]['name']))) . '</p>';
        }
        return $html . '</section>';
    }

    /** Read declared visible cards from this post; never execute content to invent schema facts. */
    private static function selections(int $post_id, array $entities): array
    {
        $post = Runevel_Organization_Model::public_post($post_id); $selected = array(); $author = null;
        if ($post === null) { return array('entities' => array(), 'author' => null); }
        preg_match_all('/' . get_shortcode_regex(array('runevel_contacts', 'navira_contacts', 'runevel_author', 'navira_author')) . '/s', $post->post_content, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if ($match[1] === '[' && $match[6] === ']') { continue; }
            if (in_array($match[2], array('runevel_contacts', 'navira_contacts'), true)) {
                $attrs = shortcode_parse_atts($match[3]);
                $selected += self::contact_entities(is_array($attrs) ? (string) ($attrs['id'] ?? '') : '', $entities);
            } elseif (in_array($match[2], array('runevel_author', 'navira_author'), true)) {
                $author = self::author_entity($post_id, $entities);
                if ($author !== null) { $selected[$author['id']] = $author; }
            }
        }
        return array('entities' => $selected, 'author' => $author);
    }

    private static function nodes(array $selected, array $all): array
    {
        $nodes = array(); $id = static fn($key) => Runevel_Organization_Model::identity($key);
        foreach ($selected as $key => $entity) {
            $node = array('@type' => $entity['kind'] === 'Location' ? 'Place' : $entity['kind'], '@id' => $id($key), 'name' => $entity['name']);
            foreach (array('address', 'telephone', 'url') as $field) { if ($entity[$field] !== '') { $node[$field] = $entity[$field]; } }
            if ($entity['logo'] !== '') { $node[$entity['kind'] === 'Person' ? 'image' : 'logo'] = $entity['logo']; }
            if ($entity['same_as'] !== array()) { $node['sameAs'] = $entity['same_as']; }
            if ($entity['email'] !== '') {
                if ($entity['kind'] !== 'Location') { $node['email'] = $entity['email']; }
                else {
                    $pid = $id($key) . '/email'; $node['additionalProperty'][] = array('@id' => $pid);
                    $nodes[$pid] = array('@id' => $pid, '@type' => 'PropertyValue', 'name' => 'email', 'value' => $entity['email']);
                }
            }
            if ($entity['kind'] === 'Organization') {
                foreach ($selected as $location) {
                    if ($location['kind'] === 'Location' && $location['organization'] === $key) { $node['location'][] = array('@id' => $id($location['id'])); }
                }
            }
            if (isset($entity['profile'])) {
                $profile = $entity['profile'];
                if ($profile['job_title'] !== '') { $node['jobTitle'] = $profile['job_title']; }
                if ($profile['biography'] !== '') { $node['description'] = $profile['biography']; }
                if ($profile['topics'] !== array()) { $node['knowsAbout'] = $profile['topics']; }
                if (!empty($profile['awards'])) { $node['award'] = $profile['awards']; }
                if (!empty($profile['languages'])) { $node['knowsLanguage'] = $profile['languages']; }
                foreach ($profile['education'] ?? array() as $school) {
                    $education_id = $id($key) . '/education/' . substr(hash('sha256', $school['name'] . "\n" . $school['url']), 0, 20);
                    $education = array('@id' => $education_id, '@type' => 'EducationalOrganization', 'name' => $school['name']);
                    if ($school['url'] !== '') { $education['url'] = $school['url']; }
                    $nodes[$education_id] = $education;
                    $node['alumniOf'][] = array('@id' => $education_id);
                }
            }
            if ($entity['kind'] === 'Person' && $entity['organization'] !== '' && isset($all[$entity['organization']])) {
                $parent = $entity['organization']; $node['affiliation'] = array('@id' => $id($parent));
                // The author card shows just this parent's name unless its contact card is also visible.
                if (!isset($selected[$parent])) { $nodes[$id($parent)] = array('@id' => $id($parent), '@type' => 'Organization', 'name' => $all[$parent]['name']); }
            }
            foreach ($entity['hours'] as $row) {
                $hid = $id($key) . '/hours/' . strtolower($row['day']);
                if (isset($nodes[$hid])) { $hid .= '/2'; }
                $node['openingHoursSpecification'][] = array('@id' => $hid);
                $nodes[$hid] = array('@id' => $hid, '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => 'https://schema.org/' . $row['day'])
                    + self::schema_times($row['state'], $row['opens'], $row['closes']);
            }
            $periods = self::display_periods($entity);
            foreach ($periods as $period) {
                $date = array('@type' => 'OpeningHoursSpecification', 'validFrom' => $period['from'], 'validThrough' => $period['through']);
                $node['specialOpeningHoursSpecification'][] = $date + self::schema_times($period['state'], $period['opens'], $period['closes']);
                if ($period['second_opens'] !== '') {
                    $node['specialOpeningHoursSpecification'][] = $date + self::schema_times('open', $period['second_opens'], $period['second_closes']);
                }
            }
            if ($entity['hours'] !== array() || $periods !== array()) {
                $pid = $id($key) . '/timezone'; $node['additionalProperty'][] = array('@id' => $pid);
                $nodes[$pid] = array('@id' => $pid, '@type' => 'PropertyValue', 'name' => 'scheduleTimezone', 'value' => $entity['timezone']);
            }
            if (RUNEVEL_EDITION === 'pro' && isset($entity['geo'])) {
                $geo_id = $id($key) . '/geo';
                $node['geo'] = array('@id' => $geo_id);
                $nodes[$geo_id] = array('@id' => $geo_id, '@type' => 'GeoCoordinates') + $entity['geo'];
            }
            if ($entity['map_url'] !== '' && $entity['map_consent']) { $node['hasMap'] = $entity['map_url']; }
            $nodes[$id($key)] = $node;
        }
        return $nodes;
    }

    /** Counterfactual preview uses the same selected cards and schema-node producer as public output. */
    public static function impact_actual(int $post_id, array $entities): array
    {
        $selection = self::selections($post_id, $entities); $cards = array();
        foreach ($selection['entities'] as $id => $entity) { $cards[$id] = self::card($entity); }
        $author = $selection['author'];
        $affiliation = $author !== null && $author['organization'] !== ''
            ? ($entities[$author['organization']]['name'] ?? '') : '';
        return array('cards' => $cards, 'schema_nodes' => self::nodes($selection['entities'], $entities),
            'author_affiliation' => $affiliation);
    }

    public static function compose(array $document, int $post_id): ?array
    {
        if ($post_id < 1) { return $document; }
        $all = self::entities(); $selection = self::selections($post_id, $all);
        if (!$selection['entities']) { return $document; }
        $nodes = self::nodes($selection['entities'], $all); $existing = array();
        foreach ($document['@graph'] as $node) {
            if (isset($nodes[$node['@id']]) && $nodes[$node['@id']] !== $node) { return null; }
            $existing[$node['@id']] = $node;
        }
        $author = $selection['author'];
        if ($author !== null) {
            $page = Runevel_Schema_Graph::stable_id($post_id, 'page');
            foreach ($existing as &$node) {
                if ($node['@id'] === $page || in_array($node['@type'], array('Article', 'BlogPosting', 'NewsArticle'), true)) {
                    $reference = array('@id' => Runevel_Organization_Model::identity($author['id']));
                    if (isset($node['author']) && $node['author'] !== $reference) { return null; }
                    $node['author'] = $reference;
                }
            }
            unset($node);
        }
        $result = array('@context' => 'https://schema.org', '@graph' => array_values($existing + $nodes));
        $valid = Runevel_Schema_Graph::validate($result);
        return is_array($valid) ? $valid : null;
    }
}
