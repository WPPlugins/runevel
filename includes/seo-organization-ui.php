<?php

declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

/** Typed editor; the write buttons do not exist for a reader. */
final class Runevel_Organization_UI
{
    private const FLASH = 'navira_organization_ui_';

    public static function register(): void
    {
        foreach (array('preview', 'approve', 'apply', 'rollback', 'cancel') as $action) {
            Runevel_Site::register_client_action('admin_post_runevel_organization_' . $action, array(__CLASS__, 'handle'));
        }
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    public static function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only local admin asset selection using closed literal page/view values; no state-changing request is processed here.
        if (isset($_GET['page'], $_GET['view']) && in_array($_GET['page'], array('runevel', 'navira'), true) && $_GET['view'] === 'settings') {
            wp_enqueue_script('runevel-organization-editor', RUNEVEL_URL . 'assets/runevel-organization-editor.js', array(), RUNEVEL_VERSION, true);
            wp_enqueue_style('runevel-organization', RUNEVEL_URL . 'assets/runevel-organization.css', array(), RUNEVEL_VERSION);
        }
    }

    private static function caption(string $key): string
    {
        return '<span data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key)) . '</span>';
    }

    private static function scalar($value): string { return is_string($value) ? $value : ''; }

    private static function integer($value): ?int
    {
        return is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $value) ? (int) $value : null;
    }

    public static function blank(): array
    {
        return array('id' => '', 'kind' => 'Organization', 'name' => '', 'address' => '', 'telephone' => '',
            'email' => '', 'url' => '', 'logo' => '', 'same_as' => array(), 'organization' => '',
            'timezone' => '', 'hours' => array(), 'map_url' => '', 'map_consent' => false, 'posts' => array());
    }

    private static function bounded_input($input): bool
    {
        if (!is_array($input) || count($input) > 20) {
            return false;
        }
        $json = wp_json_encode($input);
        return is_string($json) && strlen($json) <= 65536;
    }

    private static function entity_id($value): string
    {
        $value = self::scalar($value);
        return preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $value) === 1 ? $value : '';
    }

    private static function coordinates($input)
    {
        if (!is_array($input) || count($input) !== 2
            || !is_string($input['latitude'] ?? null) || !is_string($input['longitude'] ?? null)) {
            return Runevel_Organization_Model::error('field', 'geo');
        }
        $latitude = trim($input['latitude']);
        $longitude = trim($input['longitude']);
        if ($latitude === '' && $longitude === '') {
            return null;
        }
        $coordinates = array('latitude' => $latitude, 'longitude' => $longitude);
        foreach (Runevel_Organization_Model::COORDINATE_LIMITS as $field => $limit) {
            $value = $coordinates[$field];
            if (preg_match('/^[+-]?([0-9]{1,3})(?:[.,]([0-9]{1,15}))?$/D', $value, $parts) !== 1
                || (int) $parts[1] > $limit
                || ((int) $parts[1] === $limit && trim($parts[2] ?? '', '0') !== '')) {
                return Runevel_Organization_Model::error('field', 'geo');
            }
            $coordinates[$field] = (float) str_replace(',', '.', $value);
        }
        return $coordinates;
    }

    private static function author_lines($input)
    {
        if (!is_string($input)) { return $input; }
        $lines = preg_split('/\r\n|\r|\n/', $input);
        return array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
    }

    private static function author_profile($input, string $kind): array|WP_Error|null
    {
        if (!is_array($input) || array_diff(Runevel_Organization_Model::AUTHOR_PROFILE_FIELDS, array_keys($input))
            || array_diff(array_keys($input), array_merge(Runevel_Organization_Model::AUTHOR_PROFILE_FIELDS, Runevel_Organization_Model::AUTHOR_PROFILE_OPTIONAL))
            || !is_string($input['job_title']) || !is_string($input['biography'])) {
            return Runevel_Organization_Model::error('field', 'profile');
        }
        $title = trim($input['job_title']);
        $biography = trim(str_replace(array("\r\n", "\r"), "\n", $input['biography']));
        $profile = array('job_title' => $title, 'biography' => $biography, 'topics' => self::author_lines($input['topics']));
        foreach (array('awards', 'languages') as $field) {
            if (!array_key_exists($field, $input)) { continue; }
            $lines = self::author_lines($input[$field]);
            if ($lines !== array()) { $profile[$field] = $lines; }
        }
        if (array_key_exists('education', $input)) {
            if (!is_array($input['education']) || !array_is_list($input['education'])
                || count($input['education']) > Runevel_Organization_Model::AUTHOR_EDUCATION_LIMIT) {
                return Runevel_Organization_Model::error('field', 'profile');
            }
            foreach ($input['education'] as $school) {
                if (!is_array($school) || count($school) !== 2
                    || !is_string($school['name'] ?? null) || !is_string($school['url'] ?? null)) {
                    return Runevel_Organization_Model::error('field', 'profile');
                }
                $name = trim($school['name']);
                $url = trim($school['url']);
                if ($name !== '' || $url !== '') { $profile['education'][] = array('name' => $name, 'url' => $url); }
            }
        }
        if ($profile === array('job_title' => '', 'biography' => '', 'topics' => array())) { return null; }
        return Runevel_Organization_Model::valid_author_profile($profile, $kind)
            ? $profile : Runevel_Organization_Model::error('field', 'profile');
    }

    /** Recover independently valid form fields after a rejected edit, without external requests. */
    private static function form_snapshot($input): ?array
    {
        if (!self::bounded_input($input)) {
            return null;
        }
        $clean = self::blank();
        $clean['id'] = self::entity_id($input['id'] ?? null);
        $clean['organization'] = self::entity_id($input['organization'] ?? null);
        if (in_array($input['kind'] ?? null, array('Organization', 'Person', 'Location'), true)) {
            $clean['kind'] = $input['kind'];
        }
        foreach (array('name', 'address') as $key) {
            $text = trim(self::scalar($input[$key] ?? null));
            if (Runevel_Organization_Model::plain_text($text)) {
                $clean[$key] = $text;
            }
        }
        $telephone = self::scalar($input['telephone'] ?? null);
        if (preg_match('/^\+?[0-9][0-9 ().-]{2,39}$/D', $telephone) === 1) {
            $clean['telephone'] = $telephone;
        }
        $email = self::scalar($input['email'] ?? null);
        if (strlen($email) <= 512 && is_email($email)) {
            $clean['email'] = $email;
        }
        foreach (array('url', 'logo', 'map_url') as $key) {
            $url = self::scalar($input[$key] ?? null);
            if (($key !== 'map_url' || Runevel_Organization_Model::map_embed($url))
                && Runevel_Organization_Model::url($url, $key, false) === true) {
                $clean[$key] = $url;
            }
        }
        $profiles = $input['same_as'] ?? array();
        if (is_string($profiles)) {
            $profiles = preg_split('/\r?\n/', $profiles);
        }
        foreach (is_array($profiles) ? array_slice($profiles, 0, 10) : array() as $profile) {
            $url = trim(self::scalar($profile));
            if ($url !== '' && Runevel_Organization_Model::url($url, 'same_as', false) === true) {
                $clean['same_as'][] = $url;
            }
        }
        $clean['same_as'] = array_values(array_unique($clean['same_as']));
        $timezone = self::scalar($input['timezone'] ?? null);
        if (in_array($timezone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
            $clean['timezone'] = $timezone;
        }
        $hours = is_array($input['hours'] ?? null)
            ? array_slice($input['hours'], 0, Runevel_Organization_Model::HOURS_LIMIT) : array();
        $day_counts = array();
        foreach ($hours as $input_row) {
            foreach (self::hour_rows($input_row) ?? array() as $row) {
                $day = $row['day'];
                $count = $day_counts[$day] ?? 0;
                if ($count < 2 && in_array($row['state'], array('open', 'closed', 'all_day'), true)
                    && preg_match('/^[0-9:]{0,5}$/D', $row['opens']) && preg_match('/^[0-9:]{0,5}$/D', $row['closes'])) {
                    $clean['hours'][] = $row;
                    $day_counts[$day] = $count + 1;
                }
            }
        }
        if (RUNEVEL_EDITION === 'pro' && $clean['kind'] === 'Location' && is_array($input['geo'] ?? null)) {
            foreach (array('latitude', 'longitude') as $field) {
                $value = trim(self::scalar($input['geo'][$field] ?? null));
                if (preg_match('/^[0-9+.,-]{0,24}$/D', $value) === 1) {
                    $clean['geo'][$field] = $value;
                }
            }
        }
        if (is_array($input['special_hours'] ?? null)) {
            $clean['special_hours'] = array();
            foreach (array_slice($input['special_hours'], 0, Runevel_Organization_Model::SPECIAL_HOURS_LIMIT) as $period) {
                if (!is_array($period)) { continue; }
                $row = self::empty_period();
                foreach ($row as $field => $default) {
                    $value = self::scalar($period[$field] ?? null);
                    $safe = $field === 'state' ? in_array($value, array('', 'open', 'closed', 'all_day'), true)
                        : preg_match('/^[0-9:-]{0,10}$/D', $value) === 1;
                    if ($safe) { $row[$field] = $value; }
                }
                $clean['special_hours'][] = $row;
            }
        }
        $clean['map_consent'] = in_array($input['map_consent'] ?? null, array('1', true), true);
        $posts = is_array($input['posts'] ?? null) ? array_slice($input['posts'], 0, 100) : array();
        foreach ($posts as $value) {
            $id = is_int($value) ? $value : self::integer($value);
            if ($id !== null && $id > 0 && current_user_can('edit_post', $id) && Runevel_Organization_Model::public_post($id)) {
                $clean['posts'][] = $id;
            }
        }
        $clean['posts'] = array_values(array_unique($clean['posts']));
        if (array_key_exists('profile', $input)) {
            $profile = self::author_profile($input['profile'], $clean['kind']);
            if (is_array($profile)) { $clean['profile'] = $profile; }
        }
        return $clean;
    }

    /** Expand the optional second interval from one editor row into the stored schedule. */
    private static function hour_rows($input): ?array
    {
        $fields = array('day', 'state', 'opens', 'closes');
        $optional = array('second_opens', 'second_closes');
        if (!is_array($input) || array_diff($fields, array_keys($input))
            || array_diff(array_keys($input), array_merge($fields, $optional))
            || !in_array($input['day'], Runevel_Organization_Model::DAYS, true)) { return null; }
        foreach ($input as $value) {
            if (!is_string($value)) { return null; }
        }
        $row = array_intersect_key($input, array_flip($fields));
        $opens = $input['second_opens'] ?? '';
        $closes = $input['second_closes'] ?? '';
        if ($opens !== '' || $closes !== '') {
            if ($row['state'] !== 'open') { return null; }
            return array($row, array('day' => $row['day'], 'state' => 'open', 'opens' => $opens, 'closes' => $closes));
        }
        return $row['state'] === '' && $row['opens'] === '' && $row['closes'] === '' ? array() : array($row);
    }

    public static function candidate($input)
    {
        if (!self::bounded_input($input)) { return Runevel_Organization_Model::error('field', 'entity'); }
        $candidate = array_replace(self::blank(), $input);
        if (array_key_exists('profile', $candidate)) {
            $profile = self::author_profile($candidate['profile'], self::scalar($candidate['kind']));
            if (is_wp_error($profile)) { return $profile; }
            if ($profile === null) { unset($candidate['profile']); }
            else { $candidate['profile'] = $profile; }
        }
        if (array_key_exists('geo', $candidate)) {
            if (RUNEVEL_EDITION !== 'pro') { return Runevel_Organization_Model::error('field', 'geo'); }
            $geo = self::coordinates($candidate['geo']);
            if (is_wp_error($geo)) { return $geo; }
            if ($geo === null) { unset($candidate['geo']); }
            else { $candidate['geo'] = $geo; }
        }
        if (is_string($candidate['same_as'])) {
            $candidate['same_as'] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $candidate['same_as'])), static fn($v) => $v !== ''));
        }
        if (!is_array($candidate['posts']) || !is_array($candidate['hours'])) { return Runevel_Organization_Model::error('field', 'posts'); }
        $posts = array();
        foreach ($candidate['posts'] as $value) {
            $id = self::integer($value); if ($id === null || $id < 1) { return Runevel_Organization_Model::error('field', 'posts'); }
            $posts[] = $id;
        }
        $candidate['posts'] = $posts; $hours = array();
        foreach ($candidate['hours'] as $input_row) {
            $rows = self::hour_rows($input_row);
            if ($rows === null) { return Runevel_Organization_Model::error('hours', 'hours'); }
            array_push($hours, ...$rows);
        }
        $candidate['hours'] = $hours;
        if (array_key_exists('special_hours_editor', $candidate)) {
            if ($candidate['special_hours_editor'] !== '1') { return Runevel_Organization_Model::error('hours', 'special_hours'); }
            unset($candidate['special_hours_editor']);
            if (!array_key_exists('special_hours', $candidate)) { $candidate['special_hours'] = array(); }
        }
        if (array_key_exists('special_hours', $candidate)) {
            $periods = $candidate['special_hours'];
            if (!is_array($periods) || count($periods) > Runevel_Organization_Model::SPECIAL_HOURS_LIMIT) {
                return Runevel_Organization_Model::error('hours', 'special_hours');
            }
            $candidate['special_hours'] = array();
            foreach ($periods as $period) {
                if (!is_array($period) || count($period) !== count(Runevel_Organization_Model::SPECIAL_HOURS_FIELDS)
                    || array_diff(Runevel_Organization_Model::SPECIAL_HOURS_FIELDS, array_keys($period))
                    || count(array_filter($period, 'is_string')) !== count($period)) {
                    return Runevel_Organization_Model::error('hours', 'special_hours');
                }
                if (array_filter($period, static fn($value) => $value !== '') !== array()) {
                    $candidate['special_hours'][] = $period;
                }
            }
        }
        if (!in_array($candidate['map_consent'], array(false, '1'), true)) { return Runevel_Organization_Model::error('field', 'map_consent'); }
        $candidate['map_consent'] = $candidate['map_consent'] === '1';
        return $candidate;
    }

    public static function handle(): void
    {
        if (Runevel_Site::request_method() !== 'POST') {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 405));
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only an allowlisted command chooses the action-specific nonce.
        $requested = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        $hook_action = Runevel_Site::legacy_client_action($requested);
        $action = str_starts_with($hook_action, 'navira_organization_') ? substr($hook_action, strlen('navira_organization_')) : '';
        if (!in_array($action, array('preview', 'approve', 'apply', 'rollback', 'cancel'), true)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'navira_organization_' . $action)) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $submitted = $_POST;
        $blog = self::integer($submitted['blog_id'] ?? null);
        $version = self::integer($submitted['version'] ?? null);
        if ($blog === null || is_wp_error(Runevel_Organization_Model::authorize($blog))) {
            wp_die(esc_html(Runevel_Copy::text('error.forbidden')), '', array('response' => 403));
            return;
        }
        $token = wp_unslash(self::scalar($submitted['token'] ?? null)); $entity_input = null; $preview_token = '';
        if ($action === 'preview') {
            $entity_input = wp_unslash($submitted['entity'] ?? null);
            $candidate = self::candidate($entity_input);
            $result = is_wp_error($candidate) ? $candidate : ($version === null ? Runevel_Organization_Model::error('version', 'version', 409)
                : Runevel_Organization_Store::preview($blog, $version, $candidate));
            if (is_array($result)) { $preview_token = $result['token']; }
        } elseif ($action === 'approve') {
            $result = Runevel_Organization_Store::approve($token, ($submitted['confirmed'] ?? '') === '1'); $preview_token = $token;
        } elseif ($action === 'apply') { $result = Runevel_Organization_Store::apply($token, ($submitted['confirmed'] ?? '') === '1'); }
        elseif ($action === 'cancel') { $result = Runevel_Organization_Store::cancel($token); }
        else {
            $result = $version === null ? Runevel_Organization_Model::error('version', 'version', 409)
                : Runevel_Organization_Store::rollback($blog, $version, wp_unslash(self::scalar($submitted['batch_id'] ?? null)), ($submitted['confirmed'] ?? '') === '1');
        }
        if (is_wp_error($result) && ($action !== 'preview'
            || in_array((int) ($result->get_error_data()['status'] ?? 0), array(401, 403), true))) {
            Runevel_Site::reject_request($result);
            return;
        }
        $flash = bin2hex(random_bytes(24));
        $message_key = is_wp_error($result) ? (string) ($result->get_error_data()['message_key'] ?? 'seo.error.validation')
            : ($action === 'rollback' ? 'seo.state.rolled_back' : ($action === 'cancel' ? 'seo.organization.cancelled'
                : ($action === 'apply' ? 'common.saved' : 'seo.action.preview')));
        $message = is_wp_error($result) ? $result->get_error_message() : Runevel_Copy::text($message_key);
        $field = is_wp_error($result) ? explode('.', (string) ($result->get_error_data()['field'] ?? ''), 2)[0] : '';
        if (self::field_key($field) === '') {
            $field = '';
        }
        $candidate = $action !== 'preview' ? null
            : (is_wp_error($result) ? self::form_snapshot($entity_input) : $result['candidate']);
        Runevel_Client_Options::set_transient(self::FLASH . $flash, array('actor_id' => get_current_user_id(), 'blog_id' => get_current_blog_id(),
            'message' => $message, 'message_key' => $message_key, 'field' => $field, 'error' => is_wp_error($result), 'preview_token' => $preview_token,
            'candidate' => $candidate), 600);
        $id = $candidate !== null ? $candidate['id'] : self::entity_id(wp_unslash($submitted['selected_id'] ?? null));
        wp_safe_redirect(add_query_arg(array('page' => 'runevel', 'view' => 'settings', 'runevel_organization_ui' => $flash,
            'runevel_organization_id' => $id), admin_url('admin.php')) . '#organization'); exit;
    }

    private static function form(string $action, int $version, string $id): void
    {
        echo '<form method="post" class="runevel-organization-form" data-runevel-slot="seo-action-' . esc_attr($action) . '-action" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="runevel_organization_' . esc_attr($action) . '">'
            . '<input type="hidden" name="blog_id" value="' . (int) get_current_blog_id() . '">'
            . '<input type="hidden" name="version" value="' . esc_attr((string) $version) . '">'
            . '<input type="hidden" name="selected_id" value="' . esc_attr($id) . '">';
        wp_nonce_field('navira_organization_' . $action);
    }

    private static function button(string $action, bool $primary = false): string
    {
        $key = 'seo.action.' . $action;
        return '<button type="submit" class="button' . ($primary ? ' button-primary' : '')
            . '" data-runevel-slot="seo-action-' . esc_attr($action) . '" data-runevel-copy-aria-label="' . esc_attr($key)
            . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '">' . wp_kses_post(self::caption($key)) . '</button>'
            . '<p class="runevel-organization-loading" data-runevel-slot="loading-status" role="status" aria-live="polite" hidden>' . wp_kses_post(self::caption('common.loading')) . '</p>';
    }

    private static function confirmation(string $key, string $label_slot, string $control_slot): string
    {
        return '<label data-runevel-slot="' . esc_attr($label_slot) . '"><input type="checkbox" name="confirmed" value="1" required'
            . ' data-runevel-slot="' . esc_attr($control_slot) . '" data-runevel-copy-aria-label="' . esc_attr($key)
            . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '"> ' . wp_kses_post(self::caption($key)) . '</label>';
    }

    private static function status(string $key, string $text): string
    {
        $slots = array('seo.organization.invalid_hours' => 'invalid_hours-error', 'seo.organization.address_required' => 'address_required-error',
            'seo.organization.facts_missing' => 'facts_missing-status', 'seo.state.conflict' => 'seo-state-conflict-status',
            'common.saved' => 'common-saved-status', 'seo.state.rolled_back' => 'seo-state-rolled_back-status',
            'error.preview_unavailable' => 'error-preview_unavailable-status', 'error.apply_unconfirmed' => 'error-apply_unconfirmed-status');
        if ($key === '') { return esc_html($text); }
        return '<span' . (isset($slots[$key]) ? ' data-runevel-slot="' . esc_attr($slots[$key]) . '"' : '')
            . '><span data-runevel-copy="' . esc_attr($key) . '">' . esc_html($text) . '</span></span>';
    }

    private static function hour_fields(string $name, string $prefix, array $row): void
    {
        foreach (array('opens', 'closes') as $key) {
            $slot = $prefix . $key;
            $copy = 'seo.organization.' . $key;
            echo '<label data-runevel-slot="' . esc_attr($slot) . '-field">' . wp_kses_post(self::caption($copy))
                . '<input type="text" inputmode="numeric" maxlength="5" name="' . esc_attr($name . '[' . $slot . ']')
                . '" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($copy)
                . '" aria-label="' . esc_attr(Runevel_Copy::text($copy)) . '" data-runevel-copy-placeholder="seo.organization.hours_example" placeholder="'
                . esc_attr(Runevel_Copy::text('seo.organization.hours_example')) . '" value="' . esc_attr($row[$slot] ?? $row[$key]) . '" data-organization-hour></label>';
        }
    }

    private static function empty_period(): array
    {
        return array_fill_keys(Runevel_Organization_Model::SPECIAL_HOURS_FIELDS, '');
    }

    private static function special_period(string $index, array $row): void
    {
        $prefix = 'entity[special_hours][' . $index . ']';
        echo '<div class="runevel-organization-special-period" data-organization-hour-row data-special-hours-period>';
        foreach (array('from', 'through') as $field) {
            $label = 'seo.organization.special_' . $field;
            echo '<label>' . wp_kses_post(self::caption($label)) . '<input type="date" name="'
                . esc_attr($prefix . '[' . $field . ']') . '" value="' . esc_attr($row[$field]) . '"></label>';
        }
        echo '<label>' . wp_kses_post(self::caption('seo.organization.day_state')) . '<select name="'
            . esc_attr($prefix . '[state]') . '" data-organization-hours-state>';
        foreach (array('' => 'seo.organization.unspecified', 'open' => 'seo.organization.open',
            'closed' => 'seo.organization.closed', 'all_day' => 'seo.organization.all_day') as $state => $label) {
            echo '<option value="' . esc_attr($state) . '"' . selected($row['state'], $state, false) . ' data-runevel-copy="'
                . esc_attr($label) . '">' . esc_html(Runevel_Copy::text($label)) . '</option>';
        }
        echo '</select></label><div class="runevel-organization-special-interval">';
        self::hour_fields($prefix, '', $row);
        echo '</div><details class="runevel-organization-special-interval"';
        if ($row['second_opens'] !== '' || $row['second_closes'] !== '') { echo ' open'; }
        echo '><summary>' . wp_kses_post(self::caption('seo.organization.second_interval')) . '</summary><div>';
        self::hour_fields($prefix, 'second_', $row);
        echo '</div></details><button type="button" class="button" data-special-hours-remove>'
            . wp_kses_post(self::caption('seo.organization.special_remove')) . '</button></div>';
    }

    private static function special_hours_editor(array $periods): void
    {
        echo '<fieldset data-organization-location data-special-hours-editor><legend>'
            . wp_kses_post(self::caption('seo.organization.special_hours')) . '</legend>'
            . '<input type="hidden" name="entity[special_hours_editor]" value="1">'
            . '<div data-special-hours-list data-next-index="' . esc_attr((string) count($periods)) . '">';
        foreach ($periods as $i => $period) { self::special_period((string) $i, $period); }
        echo '</div><template>';
        self::special_period('__period__', self::empty_period());
        echo '</template><button type="button" class="button" data-special-hours-add data-limit="'
            . esc_attr((string) Runevel_Organization_Model::SPECIAL_HOURS_LIMIT) . '">'
            . wp_kses_post(self::caption('seo.organization.special_add')) . '</button></fieldset>';
    }

    private static function field(string $name, string $key, $value, string $type = 'text', string $extra = '', string $slot = ''): void
    {
        $slot = $slot === '' ? $name : $slot;
        echo '<label data-runevel-slot="' . esc_attr($slot) . '-field">' . wp_kses_post(self::caption($key))
            . '<input id="runevel-organization-' . esc_attr($name) . '" name="entity[' . esc_attr($name) . ']" type="' . esc_attr($type)
            . '" data-runevel-slot="' . esc_attr($slot) . '" data-runevel-copy-aria-label="' . esc_attr($key)
            . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '" maxlength="' . ($type === 'url' ? 2048 : 512)
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Private field callers supply only literal control attributes; value/name/labels are escaped above.
            . '" value="' . esc_attr(str_replace('&', '&amp;', (string) (self::scalar($value)))) . '" ' . $extra . '></label>';
    }

    private static function field_key(string $field, string $kind = ''): string
    {
        $field = explode('.', $field)[0];
        if ($field === 'name') { return $kind === 'Organization' ? 'seo.field.organization' : ($kind === 'Location' ? 'seo.organization.branch' : 'seo.organization.person_name'); }
        $keys = array('id' => 'field.object_id', 'kind' => 'seo.organization.kind', 'name' => 'seo.organization.person_name',
            'address' => 'seo.field.address', 'organization' => 'seo.organization.organization', 'hours' => 'seo.field.hours',
            'posts' => 'seo.organization.author_posts', 'same_as' => 'seo.organization.same_as', 'aggregateRating' => 'seo.schema.property.aggregaterating',
            'confirmed' => 'seo.organization.facts_confirm', 'map_consent' => 'seo.organization.map_consent',
            'geo' => 'seo.organization.geo', 'profile' => 'seo.field.author', 'special_hours' => 'seo.organization.special_hours');
        return $keys[$field] ?? (in_array($field, array('telephone', 'email', 'url', 'logo', 'timezone', 'map_url'), true)
            ? 'seo.organization.' . $field : '');
    }

    private static function ui_payload(array $value): bool
    {
        if (!is_string($value['message'] ?? null) || !is_string($value['field'] ?? null)
            || !is_bool($value['error'] ?? null) || !is_string($value['preview_token'] ?? null)
            || (isset($value['message_key']) && !is_string($value['message_key']))
            || !array_key_exists('candidate', $value)) { return false; }
        $candidate = $value['candidate'];
        if ($candidate === null) { return true; }
        if (!is_array($candidate)) { return false; }
        foreach (self::blank() as $field => $default) {
            if (!array_key_exists($field, $candidate) || (is_string($default) && !is_string($candidate[$field]))) { return false; }
        }
        if (!is_bool($candidate['map_consent']) || !is_array($candidate['same_as'])
            || count(array_filter($candidate['same_as'], 'is_string')) !== count($candidate['same_as'])
            || !is_array($candidate['hours']) || !is_array($candidate['posts'])) { return false; }
        if (array_key_exists('profile', $candidate)
            && !Runevel_Organization_Model::valid_author_profile($candidate['profile'], $candidate['kind'])) { return false; }
        foreach ($candidate['posts'] as $id) { if (!is_int($id) || $id < 1) { return false; } }
        if (array_key_exists('special_hours', $candidate)) {
            if (!is_array($candidate['special_hours'])) { return false; }
            foreach ($candidate['special_hours'] as $period) {
                if (!is_array($period)) { return false; }
                foreach (Runevel_Organization_Model::SPECIAL_HOURS_FIELDS as $field) {
                    if (!is_string($period[$field] ?? null)) { return false; }
                }
            }
        }
        foreach ($candidate['hours'] as $row) {
            if (!is_array($row)) { return false; }
            foreach (array('day', 'state', 'opens', 'closes') as $field) { if (!is_string($row[$field] ?? null)) { return false; } }
        }
        return true;
    }

    private static function local_business_platforms(): void
    {
        $services = Runevel_Market_Profile::local_business_platforms();
        if ($services === array()) { return; }
        $destinations = array(
            'google_business' => array('Google Business Profile', 'https://www.google.com/business/'),
            'bing_places' => array('Bing Places for Business', 'https://www.bing.com/forbusiness'),
            'yandex_business' => array('Яндекс Бизнес', 'https://business.yandex.ru/'),
            'two_gis' => array('2ГИС', 'https://help.2gis.ru/question/kak-dobavit-kompaniyu-v-2gis'),
            'baidu_maps' => array('百度地图 · Baidu Maps', 'https://biaozhu.baidu.com/'),
            'naver_smartplace' => array('네이버 스마트플레이스 · Naver SmartPlace', 'https://new.smartplace.naver.com/introduction/smartplace'),
            'yahoo_place_notice' => array('Yahoo!プレイス', 'https://yplace.yahoo.co.jp/notices/archive/30619423'),
        );
        echo '<section id="runevel-local-business-platforms"><h3>'
            . wp_kses_post(self::caption('seo.organization.local_platforms')) . '</h3><p>'
            . wp_kses_post(self::caption('seo.organization.local_platforms_help')) . '</p><ul>';
        foreach ($services as $service) {
            [$label, $url] = $destinations[$service];
            echo '<li><a href="' . esc_url($url) . '">' . esc_html($label) . '</a></li>';
        }
        echo '</ul>';
        if (in_array('yahoo_place_notice', $services, true)) {
            echo '<p>' . wp_kses_post(self::caption('seo.organization.yahoo_place_notice')) . '</p>';
        }
        echo '</section>';
    }

    public static function render(): void
    {
        if (!current_user_can('runevel_read')) { return; }
        $can = !is_wp_error(Runevel_Organization_Model::authorize(get_current_blog_id())); $record = Runevel_Organization_Store::read();
        echo '<section id="organization" class="runevel-organization-editor" data-runevel-screen="settings" data-runevel-section="organization">'
            . '<h2>' . wp_kses_post(self::caption('seo.section.organization')) . '</h2>';
        if ($can) { echo '<p>' . wp_kses_post(self::caption('seo.help.organization')) . '</p>'; }
        if (is_wp_error($record)) { echo '<p role="alert" data-runevel-slot="load-error-status">' . wp_kses_post(self::caption('error.read_unavailable')) . '</p></section>'; return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only opaque flash key: validated as 48 hex characters below, then bound to the current actor and blog; no command is executed.
        $flash_key = self::scalar(Runevel_Site::client_field(wp_unslash($_GET), 'navira_organization_ui'));
        $flash = preg_match('/^[a-f0-9]{48}$/D', $flash_key) ? Runevel_Client_Options::get_transient(self::FLASH . $flash_key) : null;
        if (!is_array($flash) || ($flash['actor_id'] ?? null) !== get_current_user_id() || ($flash['blog_id'] ?? null) !== get_current_blog_id() || !self::ui_payload($flash)) { $flash = null; }
        if ($flash && $flash['error']) {
            $flash['candidate'] = self::form_snapshot($flash['candidate']);
        }
        $preview = null;
        if ($can && $flash && $flash['preview_token'] !== '') {
            $pending = Runevel_Organization_Store::preview_view($flash['preview_token']);
            if (!is_wp_error($pending)) { $preview = $pending; }
        }
        if ($flash) {
            echo '<p class="notice ' . ($flash['error'] ? 'notice-error' : 'notice-success') . '" role="' . ($flash['error'] ? 'alert' : 'status') . '">' . wp_kses_post(self::status($flash['message_key'] ?? '', $flash['message']));
            $kind = self::scalar($flash['candidate']['kind'] ?? null);
            $field_key = self::field_key($flash['field'], $kind);
            if (($flash['message_key'] ?? '') !== 'error.read_unavailable' && $flash['field'] !== '' && $field_key !== '') {
                echo ' <span data-runevel-slot="validation-error-status"><span data-runevel-copy="seo.reason.field">'
                    . esc_html(Runevel_Copy::text('seo.reason.field', array('field' => Runevel_Copy::text($field_key)))) . '</span></span>';
            }
            echo '</p>';
        }
        if (!$record['entities']) { echo '<p data-runevel-slot="empty-status">' . wp_kses_post(self::caption('seo.state.empty')) . '</p>'; }
        else {
            echo '<div class="runevel-organization-list">';
            foreach ($record['entities'] as $entity) {
                echo '<div class="runevel-organization-saved"><p>' . wp_kses_post(self::caption('seo.organization.' . strtolower($entity['kind']))) . '</p>';
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card() escapes text/URLs/attributes; its iframe is consent-gated and provider-validated.
                echo Runevel_Organization_Public::card($entity, true);
                if ($can) { echo '<a class="button" href="' . esc_url(add_query_arg(array('page' => 'runevel', 'view' => 'settings', 'runevel_organization_id' => $entity['id']), admin_url('admin.php')) . '#organization') . '">' . wp_kses_post(self::caption('seo.organization.edit')) . '</a>'; }
                echo '</div>';
            }
            echo '</div>';
        }
        if (!$can) { echo '<p data-runevel-slot="readonly-status">' . wp_kses_post(self::caption('seo.state.readonly')) . '</p></section>'; return; }
        if (class_exists('Runevel_Location_Export', false)) { Runevel_Location_Export::render(); }
        if (class_exists('Runevel_Market_Profile', false)) { self::local_business_platforms(); }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only selector is matched against this blog's validated entity IDs; unknown IDs use the blank form and all rendered fields are escaped.
        $id = self::scalar(Runevel_Site::client_field(wp_unslash($_GET), 'navira_organization_id')); $entity = $record['entities'][$id] ?? self::blank();
        if ($flash && is_array($flash['candidate'])) { $entity = $flash['candidate']; }
        elseif (is_array($preview)) { $entity = $preview['candidate']; }
        $posts_query = Runevel_Languages_Model::query_all_languages(array('post_type' => array_values(get_post_types(array('public' => true), 'names')),
            'post_status' => 'publish', 'posts_per_page' => 200, 'no_found_rows' => true, 'ignore_sticky_posts' => true,
            'orderby' => 'ID', 'order' => 'ASC'));
        if (is_wp_error($posts_query)) { echo '<p role="alert">' . esc_html($posts_query->get_error_message()) . '</p></section>'; return; }
        $posts = $posts_query->posts;
        self::form('preview', $record['version'], self::scalar($entity['id']));
        echo '<div class="runevel-organization-fields"><label data-runevel-slot="kind-field">' . wp_kses_post(self::caption('seo.organization.kind'))
            . '<select id="runevel-organization-kind" name="entity[kind]" data-runevel-slot="kind" data-organization-kind data-runevel-copy-aria-label="seo.organization.kind" aria-label="'
            . esc_attr(Runevel_Copy::text('seo.organization.kind')) . '">';
        foreach (array('Organization', 'Person', 'Location') as $kind) {
            echo '<option value="' . esc_attr((string) $kind) . '" data-runevel-slot="' . esc_attr(strtolower($kind)) . '-option"' . selected(self::scalar($entity['kind']), $kind, false) . '>' . wp_kses_post(self::caption('seo.organization.' . strtolower($kind))) . '</option>';
        }
        echo '</select></label>';
        self::field('id', $entity['kind'] === 'Location' ? 'seo.organization.branch_id' : 'field.object_id', $entity['id'], 'text',
            isset($record['entities'][self::scalar($entity['id'])]) ? 'readonly' : 'required pattern="[a-z][a-z0-9_-]{0,63}"',
            $entity['kind'] === 'Location' ? 'branch_id' : 'id');
        echo '<span hidden data-organization-id-copy="' . esc_attr((string) wp_json_encode(array(
            'id' => array('key' => 'field.object_id', 'text' => Runevel_Copy::text('field.object_id')),
            'branch_id' => array('key' => 'seo.organization.branch_id', 'text' => Runevel_Copy::text('seo.organization.branch_id'))), JSON_HEX_AMP)) . '"></span>';
        self::field('name', $entity['kind'] === 'Organization' ? 'seo.field.organization' : ($entity['kind'] === 'Location' ? 'seo.organization.branch' : 'seo.organization.person_name'), $entity['name'], 'text', 'required',
            $entity['kind'] === 'Organization' ? 'seo-field-organization' : ($entity['kind'] === 'Location' ? 'branch' : 'person_name'));
        echo '<span hidden data-organization-name-copy="' . esc_attr((string) wp_json_encode(array(
            'Organization' => array('key' => 'seo.field.organization', 'text' => Runevel_Copy::text('seo.field.organization')),
            'Person' => array('key' => 'seo.organization.person_name', 'text' => Runevel_Copy::text('seo.organization.person_name')),
            'Location' => array('key' => 'seo.organization.branch', 'text' => Runevel_Copy::text('seo.organization.branch'))), JSON_HEX_AMP)) . '"></span>';
        echo '<label>' . wp_kses_post(self::caption('seo.organization.organization')) . '<select name="entity[organization]">'
            . '<option value="">' . esc_html(Runevel_Copy::text('common.unknown')) . '</option>';
        foreach ($record['entities'] as $org) {
            if ($org['kind'] === 'Organization' && $org['id'] !== $entity['id']) { echo '<option value="' . esc_attr($org['id']) . '"' . selected(self::scalar($entity['organization']), $org['id'], false) . '>' . esc_html(str_replace('&', '&amp;', (string) ($org['name']))) . '</option>'; }
        }
        echo '</select></label>';
        self::field('address', 'seo.field.address', $entity['address'], 'text', '', 'seo-field-address');
        foreach (array('telephone', 'email', 'url', 'logo') as $key) { self::field($key, 'seo.organization.' . $key, $entity[$key], in_array($key, array('url', 'logo'), true) ? 'url' : ($key === 'email' ? 'email' : 'text')); }
        echo '<label data-runevel-slot="same_as-field">' . wp_kses_post(self::caption('seo.organization.same_as')) . '<textarea name="entity[same_as]" rows="3" maxlength="20480" data-runevel-slot="same_as" data-runevel-copy-aria-label="seo.organization.same_as" aria-label="' . esc_attr(Runevel_Copy::text('seo.organization.same_as')) . '">'
            . esc_textarea(is_array($entity['same_as']) ? implode("\n", array_filter($entity['same_as'], 'is_string')) : '') . '</textarea></label></div>';
        if (RUNEVEL_EDITION === 'pro') {
            echo '<fieldset data-organization-location><legend>' . wp_kses_post(self::caption('seo.organization.geo'))
                . '</legend><p>' . wp_kses_post(self::caption('seo.organization.geo_help')) . '</p>';
            foreach (array('latitude', 'longitude') as $field) {
                $key = 'seo.organization.' . $field;
                $value = $entity['geo'][$field] ?? '';
                if (is_float($value) || is_int($value)) {
                    $value = Runevel_Organization_Model::coordinate_text($value);
                }
                echo '<label data-runevel-slot="' . esc_attr($field) . '-field">' . wp_kses_post(self::caption($key))
                    . '<input type="text" inputmode="decimal" maxlength="24" name="entity[geo][' . esc_attr($field)
                    . ']" data-runevel-slot="' . esc_attr($field) . '" data-runevel-copy-aria-label="' . esc_attr($key)
                    . '" aria-label="' . esc_attr(Runevel_Copy::text($key)) . '" value="' . esc_attr($value) . '"></label>';
            }
            echo '</fieldset>';
        }
        echo '<fieldset data-organization-location data-runevel-slot="seo-field-hours" data-runevel-copy-aria-label="seo.field.hours" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.hours')) . '"><legend data-runevel-slot="seo-field-hours-field">' . wp_kses_post(self::caption('seo.field.hours')) . '</legend><p data-runevel-slot="hours_help-help">' . wp_kses_post(self::caption('seo.organization.hours_help')) . '</p>';
        self::field('timezone', 'seo.organization.timezone', $entity['timezone']);
        $by_day = array();
        foreach ($entity['hours'] as $row) {
            $by_day[$row['day']][] = $row;
        }
        foreach (Runevel_Organization_Model::DAYS as $i => $day) {
            $row = $by_day[$day][0] ?? array('state' => '', 'opens' => '', 'closes' => '');
            $extra = $by_day[$day][1] ?? array('opens' => '', 'closes' => '');
            echo '<div class="runevel-organization-day" data-organization-hour-row data-runevel-object-id="' . esc_attr((string) $day) . '"><label for="runevel-organization-day-' . esc_attr((string) $i) . '" data-runevel-slot="weekday-field">'
                . wp_kses_post(self::caption('seo.organization.weekday')) . '<output id="runevel-organization-day-' . esc_attr((string) $i)
                . '" data-runevel-slot="weekday" data-runevel-copy-aria-label="seo.organization.weekday" aria-label="'
                . esc_attr(Runevel_Copy::text('seo.organization.weekday')) . '">' . wp_kses_post(self::caption('seo.organization.day.' . strtolower($day))) . '</output></label>'
                . '<input type="hidden" name="entity[hours][' . esc_attr((string) $i) . '][day]" value="' . esc_attr((string) $day) . '">'
                . '<label>' . wp_kses_post(self::caption('seo.organization.day_state')) . '<select name="entity[hours][' . esc_attr((string) $i) . '][state]" data-organization-hours-state>';
            foreach (array('' => 'seo.organization.unspecified', 'open' => 'seo.organization.open', 'closed' => 'seo.organization.closed', 'all_day' => 'seo.organization.all_day') as $state => $key) {
                echo '<option value="' . esc_attr((string) $state) . '"' . selected(self::scalar($row['state']), $state, false) . ' data-runevel-copy="' . esc_attr($key) . '">' . esc_html(Runevel_Copy::text($key)) . '</option>';
            }
            echo '</select></label>';
            $field_name = 'entity[hours][' . $i . ']';
            self::hour_fields($field_name, '', $row);
            echo '<details class="runevel-organization-extra-hours"'
                . ($extra['opens'] !== '' || $extra['closes'] !== '' ? ' open' : '') . '>'
                . '<summary>' . wp_kses_post(self::caption('seo.organization.second_interval')) . '</summary>'
                . '<div role="group" aria-label="' . esc_attr(Runevel_Copy::text('seo.organization.second_interval')) . '">';
            self::hour_fields($field_name, 'second_', $extra);
            echo '</div></details></div>';
        }
        self::field('map_url', 'seo.organization.map_url', $entity['map_url'], 'url');
        echo '<label data-runevel-slot="map_consent-checkbox"><input type="checkbox" name="entity[map_consent]" value="1" data-runevel-slot="map_consent" data-runevel-copy-aria-label="seo.organization.map_consent" aria-label="' . esc_attr(Runevel_Copy::text('seo.organization.map_consent')) . '"' . checked($entity['map_consent'] === true, true, false) . '> ' . wp_kses_post(self::caption('seo.organization.map_consent')) . '</label></fieldset>';
        self::special_hours_editor($entity['special_hours'] ?? array());
        echo '<fieldset data-organization-person data-runevel-slot="seo-field-author" data-runevel-copy-aria-label="seo.field.author" aria-label="' . esc_attr(Runevel_Copy::text('seo.field.author')) . '"><legend data-runevel-slot="seo-field-author-field">' . wp_kses_post(self::caption('seo.field.author')) . '</legend><p data-runevel-slot="author_help-help">' . wp_kses_post(self::caption('seo.organization.author_help')) . '</p>';
        $profile = $entity['profile'] ?? array('job_title' => '', 'biography' => '', 'topics' => array());
        echo '<label data-runevel-slot="author_job_title-field">' . wp_kses_post(self::caption('seo.organization.author_job_title'))
            . '<input type="text" name="entity[profile][job_title]" maxlength="120" value="' . esc_attr($profile['job_title']) . '"></label>';
        echo '<label data-runevel-slot="author_biography-field">' . wp_kses_post(self::caption('seo.organization.author_biography'))
            . '<textarea name="entity[profile][biography]" rows="4" maxlength="1024">' . esc_textarea($profile['biography']) . '</textarea></label>';
        echo '<label data-runevel-slot="author_topics-field">' . wp_kses_post(self::caption('seo.organization.author_topics'))
            . '<textarea name="entity[profile][topics]" rows="3" maxlength="4096" aria-describedby="runevel-author-topics-help">'
            . esc_textarea(implode("\n", $profile['topics'])) . '</textarea></label>'
            . '<p id="runevel-author-topics-help" data-runevel-slot="author_topics-help">'
            . wp_kses_post(self::caption('seo.organization.author_topics_help')) . '</p>';
        for ($row = 0; $row < Runevel_Organization_Model::AUTHOR_EDUCATION_LIMIT; $row++) {
            $school = $profile['education'][$row] ?? array('name' => '', 'url' => '');
            echo '<div class="runevel-author-education"><label data-runevel-slot="author_education-field">'
                . wp_kses_post(self::caption('seo.organization.author_education'))
                . '<input type="text" name="entity[profile][education][' . esc_attr((string) $row) . '][name]" maxlength="128" value="' . esc_attr($school['name']) . '"></label>'
                . '<label data-runevel-slot="author_education_url-field">' . wp_kses_post(self::caption('seo.organization.author_education_url'))
                . '<input type="url" name="entity[profile][education][' . esc_attr((string) $row) . '][url]" maxlength="2048" value="' . esc_attr($school['url']) . '"></label></div>';
        }
        foreach (array('awards', 'languages') as $field) {
            echo '<label data-runevel-slot="author_' . esc_attr($field) . '-field">'
                . wp_kses_post(self::caption('seo.organization.author_' . $field))
                . '<textarea name="entity[profile][' . esc_attr($field) . ']" rows="3" maxlength="3084" aria-describedby="runevel-author-lines-help">'
                . esc_textarea(implode("\n", $profile[$field] ?? array())) . '</textarea></label>';
        }
        echo '<p id="runevel-author-lines-help" data-runevel-slot="author_lines-help">'
            . wp_kses_post(self::caption('seo.organization.author_lines_help')) . '</p>';
        echo '<p id="runevel-author-posts-label">' . wp_kses_post(self::caption('seo.organization.author_posts')) . '</p>'
            . '<div class="runevel-author-posts" role="group" aria-labelledby="runevel-author-posts-label">';
        $known_ids = array_map(static fn($p) => (int) $p->ID, $posts);
        foreach (is_array($entity['posts']) ? $entity['posts'] : array() as $post_id) {
            if (!in_array($post_id, $known_ids, true)) { $extra = Runevel_Organization_Model::public_post($post_id); if ($extra) { $posts[] = $extra; } }
        }
        foreach ($posts as $post) {
            if ($post->post_password === '' && current_user_can('edit_post', $post->ID)) {
                echo '<label><input type="checkbox" name="entity[posts][]" value="' . (int) $post->ID . '"'
                    . checked(in_array((int) $post->ID, is_array($entity['posts']) ? $entity['posts'] : array(), true), true, false)
                    . '><span>' . esc_html(str_replace('&', '&amp;', (string) ($post->post_title . ' · ' . $post->ID))) . '</span></label>';
            }
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button()/confirmation() construct complete controls with escaped attributes and filtered captions.
        echo '</div></fieldset>' . self::button('preview', true) . '</form>';
        if ($flash && $flash['preview_token'] !== '') {
            if (is_array($preview)) {
                echo '<div class="runevel-organization-compare"><div><h3>' . wp_kses_post(self::caption('seo.organization.before')) . '</h3>';
                $old = $record['entities'][$preview['candidate']['id']] ?? null;
                $facts_key = RUNEVEL_EDITION === 'pro' && ($old['geo'] ?? null) != ($preview['candidate']['geo'] ?? null)
                    ? 'seo.organization.geo_facts_confirm' : 'seo.organization.facts_confirm';
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card() escapes text/URLs/attributes; its iframe is consent-gated and provider-validated.
                echo $old ? Runevel_Organization_Public::card($old, true) : '<p>' . wp_kses_post(self::caption('seo.state.empty')) . '</p>';
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card() escapes text/URLs/attributes; its iframe is consent-gated and provider-validated.
                echo '</div><div><h3>' . wp_kses_post(self::caption('seo.organization.after')) . '</h3>' . Runevel_Organization_Public::card($preview['candidate'], true) . '</div></div>';
                $action = $preview['approved'] ? 'apply' : 'approve'; self::form($action, $record['version'], $preview['candidate']['id']);
                echo '<input type="hidden" name="token" value="' . esc_attr($flash['preview_token']) . '">'
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- confirmation() escapes all attributes and filters its caption; do not strip its input element.
                    . ($preview['approved'] ? self::confirmation('seo.confirm.apply', 'seo-confirm-apply-dialog', 'seo-confirm-apply-aria')
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- confirmation() escapes all attributes and filters its caption; do not strip its input element.
                        : self::confirmation($facts_key, 'facts_confirm-checkbox', 'facts_confirm'))
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button()/confirmation() construct complete controls with escaped attributes and filtered captions.
                    . self::button($action, true) . '</form>';
                self::form('cancel', $record['version'], $preview['candidate']['id']);
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button()/confirmation() construct complete controls with escaped attributes and filtered captions.
                echo '<input type="hidden" name="token" value="' . esc_attr($flash['preview_token']) . '">' . self::button('cancel') . '</form>';
            }
        }
        $batch = end($record['history']);
        if (is_array($batch) && $batch['state'] === 'applied') {
            self::form('rollback', $record['version'], self::scalar($entity['id']));
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- confirmation() escapes all attributes and filters its caption; do not strip its input element.
            echo '<input type="hidden" name="batch_id" value="' . esc_attr($record['last_batch']) . '">' . self::confirmation('seo.confirm.rollback', 'seo-confirm-rollback-dialog', 'seo-confirm-rollback-aria')
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button()/confirmation() construct complete controls with escaped attributes and filtered captions.
                . self::button('rollback') . '</form>';
        }
        $shortcode = self::scalar($entity['id']) !== '' && preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', self::scalar($entity['id']))
            ? '[runevel_contacts id="' . $entity['id'] . '"]' : '[runevel_contacts]';
        echo '<p>' . wp_kses_post(self::caption('seo.organization.blocks_help')) . '</p><p><code>' . esc_html($shortcode) . '</code> <code>[runevel_author]</code></p>';
        if ($entity['kind'] === 'Location' && $entity['id'] !== '' && ($entity['hours'] !== array() || !empty($entity['special_hours']))) {
            echo '<p>' . wp_kses_post(self::caption('seo.organization.status_shortcode')) . ' <code>'
                . esc_html(substr($shortcode, 0, -1) . ' show_status="yes"]') . '</code></p>';
            echo '<p>' . wp_kses_post(self::caption('seo.organization.next_opening_shortcode')) . ' <code>'
                . esc_html(substr($shortcode, 0, -1) . ' show_status="next"]') . '</code></p>';
        }
        echo '</section>';
    }
}
