<?php

declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }

/** Owns one optional Apache block. A missing activation file leaves its rules dormant. */
final class Runevel_Redirect_Apache
{
    private const MARKER_PREFIX = '.ht.runevel-redirects-';
    private const BEGIN = '# BEGIN Runevel Redirects';
    private const END = '# END Runevel Redirects';
    private const MAX_BYTES = 1048576;

    private static function root(): string
    {
        if (!function_exists('get_home_path')) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
        $root = realpath(get_home_path());
        return $root === false ? '' : untrailingslashit(wp_normalize_path($root));
    }

    public static function supported(): bool
    {
        $root = self::root();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare server-provided paths and software metadata only; neither sets the file target.
        $document_root = realpath(is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? wp_unslash($_SERVER['DOCUMENT_ROOT']) : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only Apache capability check.
        $server = is_string($_SERVER['SERVER_SOFTWARE'] ?? null) ? wp_unslash($_SERVER['SERVER_SOFTWARE']) : '';
        return !is_multisite() && $root !== '' && $document_root !== false
            && $root === untrailingslashit(wp_normalize_path($document_root))
            && str_starts_with($server, 'Apache/') && wp_is_file_mod_allowed('runevel_apache_redirects')
            && wp_is_writable($root);
    }

    private static function marker(string $token): string
    {
        return self::MARKER_PREFIX . $token;
    }

    public static function gate(string $token): string
    {
        return 'RewriteCond %{DOCUMENT_ROOT}/' . self::marker($token) . ' -f';
    }

    private static function markers(string $root): array|WP_Error
    {
        if ($root === '') { return array(); }
        $entries = @scandir($root, SCANDIR_SORT_NONE);
        if ($entries === false) { return Runevel_Redirect_Model::error('server_sync_storage', 409); }
        $matches = array_filter($entries, static fn(string $entry): bool =>
            preg_match('/\A' . preg_quote(self::MARKER_PREFIX, '/') . '[a-f0-9]{32}\z/D', $entry) === 1);
        return array_values(array_map(static fn(string $entry): string => $root . '/' . $entry, $matches));
    }

    public static function active_token(): ?string
    {
        $paths = self::markers(self::root());
        if (is_wp_error($paths) || count($paths) !== 1 || is_link($paths[0]) || !is_file($paths[0])) { return null; }
        return substr(basename($paths[0]), strlen(self::MARKER_PREFIX));
    }

    /** Disable the server copy before changing the authoritative rule set or ownership. */
    public static function disarm(): bool|WP_Error
    {
        $paths = self::markers(self::root());
        if (is_wp_error($paths)) { return $paths; }
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the plugin's empty activation file and observe failure before changing authoritative rules.
            if (is_link($path) || !is_file($path) || !@unlink($path)) {
                return Runevel_Redirect_Model::error('server_sync_storage', 409);
            }
        }
        return $paths !== array();
    }

    public static function on_deactivation(string $plugin): void
    {
        $edition = Runevel_Shared_Bootstrap::selected();
        if ($edition === null || $plugin !== plugin_basename($edition['file'])) { return; }
        $result = self::disarm();
        if (is_wp_error($result)) {
            wp_die(esc_html(Runevel_Copy::text('seo.redirect_editor.server_sync_storage')), '', array('response' => 409));
        }
    }

    /** Also handle a silent change to the installed edition. */
    public static function on_plugins_updated(string $option, mixed $before, mixed $after): void
    {
        if ($option !== 'active_plugins' || !is_array($before) || !is_array($after)) { return; }
        $plugin = plugin_basename(RUNEVEL_FILE);
        if (in_array($plugin, $before, true) && !in_array($plugin, $after, true)) {
            self::on_deactivation($plugin);
        }
    }

    private static function read(string $path): array|WP_Error
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) { return array('exists' => false, 'bytes' => ''); }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || $stat['size'] > self::MAX_BYTES
            || !is_readable($path) || is_link($path)) {
            return Runevel_Redirect_Model::error('server_sync_storage', 409);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the bounded, verified local Apache file without changing unrelated bytes.
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($bytes) || strlen($bytes) !== $stat['size']) {
            return Runevel_Redirect_Model::error('server_sync_storage', 409);
        }
        return array('exists' => true, 'bytes' => $bytes, 'mode' => $stat['mode'] & 0777,
            'owner' => $stat['uid'], 'group' => $stat['gid'], 'inode' => $stat['ino'], 'device' => $stat['dev']);
    }

    /** Locate only an intact Runevel block and leave all adjacent bytes untouched. */
    private static function block(string $bytes): array|WP_Error
    {
        $begin = substr_count($bytes, self::BEGIN);
        $end = substr_count($bytes, self::END);
        if ($begin === 0 && $end === 0) { return array(); }
        $pattern = '/^' . preg_quote(self::BEGIN, '/') . '\r?\n# SHA256 ([a-f0-9]{64})\r?\n'
            . '(.*?)^' . preg_quote(self::END, '/') . '(?:\r?\n|\z)/ms';
        if ($begin !== 1 || $end !== 1 || preg_match($pattern, $bytes, $matches, PREG_OFFSET_CAPTURE) !== 1
            || !hash_equals($matches[1][0], hash('sha256', $matches[2][0]))) {
            return Runevel_Redirect_Model::error('server_sync_conflict', 409);
        }
        return array('offset' => $matches[0][1], 'length' => strlen($matches[0][0]));
    }

    public static function has_block(): bool
    {
        $root = self::root();
        $file = $root === '' ? null : self::read($root . '/.htaccess');
        return is_array($file) && str_contains($file['bytes'], self::BEGIN);
    }

    private static function insert_at(string $bytes): int
    {
        if (preg_match('/^# BEGIN WordPress\r?$/m', $bytes, $marker, PREG_OFFSET_CAPTURE) === 1) { return $marker[0][1]; }
        return str_ends_with($bytes, "\n") ? strlen($bytes) : 0;
    }

    /** Stage beside the destination, preserve permissions, and atomically replace the checked preimage. */
    private static function replace(string $path, array $before, ?string $bytes): bool
    {
        if (self::read($path) !== $before) { return false; }
        if ($bytes === null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Roll back our exact previously absent file only.
            return !$before['exists'] || @unlink($path);
        }
        if ($before['bytes'] === $bytes && $before['exists']) { return true; }
        if (strlen($bytes) > self::MAX_BYTES) { return false; }
        $temporary = dirname($path) . '/.ht.runevel-tmp-' . bin2hex(random_bytes(16));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An exclusive sibling is required for atomic local replacement.
        $out = @fopen($temporary, 'xb');
        if ($out === false) { return false; }
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close and flush only our exclusive local sibling before replacement.
            $written = fwrite($out, $bytes) === strlen($bytes) && fflush($out)
                && (!function_exists('fsync') || fsync($out));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The checked sibling is installed only once its stream is closed.
            fclose($out);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve permission bits of the exact Apache preimage.
            if (!$written || !@chmod($temporary, $before['mode'] ?? 0644)) { return false; }
            $staged = self::read($temporary);
            if (is_wp_error($staged) || $staged['bytes'] !== $bytes || ($before['exists']
                && ($before['owner'] !== $staged['owner'] || $before['group'] !== $staged['group']))) {
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of the same-directory preimage avoids exposing partially written Apache directives.
            return self::read($path) === $before && @rename($temporary, $path);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean only the exact sibling created by this call.
            if (is_file($temporary)) { @unlink($temporary); }
        }
    }

    /** Called with the owner and redirect records locked. Report success only after a fresh Apache probe. */
    public static function synchronize(array $record, bool $enable): array|WP_Error
    {
        if (RUNEVEL_EDITION !== 'pro' || ($enable && !self::supported())) {
            return Runevel_Redirect_Model::error('server_sync_unsupported', 409);
        }
        $root = self::root();
        if ($root === '' || is_multisite()) { return Runevel_Redirect_Model::error('server_sync_unsupported', 409); }
        if (!$enable) {
            $stopped = self::disarm();
            if (is_wp_error($stopped)) { return $stopped; }
        }
        $path = $root . '/.htaccess';
        $before = self::read($path);
        if (is_wp_error($before)) { return $before; }
        $block = self::block($before['bytes']);
        if (is_wp_error($block)) { return $block; }
        $offset = $block['offset'] ?? self::insert_at($before['bytes']);
        $length = $block['length'] ?? 0;
        $token = $enable ? bin2hex(random_bytes(16)) : null;
        $replacement = '';
        if ($enable) {
            $file = Runevel_Redirect_Server_Export::file($record, 'apache', $token);
            if (is_wp_error($file)) { return $file; }
            if ($file['check_digest'] === '') { return Runevel_Redirect_Model::error('server_sync_unsupported', 409); }
            $eol = str_contains($before['bytes'], "\r\n") ? "\r\n" : "\n";
            $payload = str_replace("\n", $eol, "<IfModule mod_rewrite.c>\n" . $file['bytes'] . "</IfModule>\n");
            $replacement = self::BEGIN . $eol . '# SHA256 ' . hash('sha256', $payload) . $eol . $payload . self::END . $eol;
            $stopped = self::disarm();
            if (is_wp_error($stopped)) { return $stopped; }
        }
        if (!$enable && $block === array()) { return array('result' => 'php'); }
        $next = substr_replace($before['bytes'], $replacement, $offset, $length);
        if (!self::replace($path, $before, $next)) { return Runevel_Redirect_Model::error('server_sync_conflict', 409); }
        if (!$enable) { return array('result' => 'php'); }
        $installed = self::read($path);
        $flag = $root . '/' . self::marker($token);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- This new empty file gates only the newly generated Apache block.
        $activation = is_array($installed) && $installed['bytes'] === $next ? @fopen($flag, 'xb') : false;
        if ($activation !== false) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- No data is written to the Apache activation file.
            fclose($activation);
            $check = Runevel_Redirect_Server_Export::check($record, $token);
            if ($check['result'] === 'current' && $check['format'] === 'apache') {
                return $check + array('activation' => $token);
            }
        }
        $stopped = self::disarm();
        $restored = !is_wp_error($stopped) && is_array($installed) && $installed['bytes'] === $next
            && self::replace($path, $installed, $before['exists'] ? $before['bytes'] : null);
        return Runevel_Redirect_Model::error($restored ? 'server_sync_verify' : 'server_sync_storage', 409);
    }
}

