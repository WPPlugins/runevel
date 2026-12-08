<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/** Внутренний потоковый контейнер; криптография предоставляется Sodium/WordPress. */
final class Runevel_Private_Preimage_Stream
{
    public const MAGIC = "NAVIRA_PRIVATE_PREIMAGE_STREAM_V2\n";
    public const ENCODING = 'navira.private-preimage.secretstream.v2';
    private const HTTP_GUARD = '<?php http_response_code(404); exit; __halt_compiler();';
    private const CHUNK = 65536;

    public static function signature(string $path): string
    {
        return str_ends_with($path, '.php') ? self::HTTP_GUARD . self::MAGIC : self::MAGIC;
    }

    private static function context(string $path, string $kind): string
    {
        $context = self::ENCODING . '|' . $kind;
        return str_ends_with($path, '.php') ? $context . '|site:' . get_current_blog_id() : $context;
    }

    /** Resolve a private directory for this site within the configured uploads tree. */
    public static function uploads_directory(string $purpose, bool $create = false): ?string
    {
        if (!in_array($purpose, array('migration-002', 'import-preview'), true)) { return null; }
        $uploads = wp_upload_dir(null, false);
        $basedir = $uploads['basedir'] ?? '';
        if (!empty($uploads['error']) || !is_string($basedir) || !path_is_absolute($basedir) || wp_is_stream($basedir)) {
            return null;
        }
        if ($create && !is_dir($basedir) && !wp_mkdir_p($basedir)) { return null; }
        $base = realpath($basedir);
        if (!is_string($base) || !is_dir($base)) { return null; }
        $root = rtrim(wp_normalize_path($base), '/');
        foreach (array('runevel', $purpose, 'site-' . get_current_blog_id()) as $component) {
            $root .= '/' . $component;
            if (is_link($root) || ($create && !is_dir($root) && !wp_mkdir_p($root)) || !is_dir($root)) { return null; }
            $actual = realpath($root);
            if (!is_string($actual) || wp_normalize_path($actual) !== $root) { return null; }
        }
        return $root;
    }

    private static function compatible(): void
    {
        if (function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) { return; }
        if (!class_exists('ParagonIE_Sodium_Compat', false)) {
            require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
        }
        if (!is_callable(array('ParagonIE_Sodium_Compat', 'crypto_secretstream_xchacha20poly1305_init_push'))) {
            throw new RuntimeException('preimage_stream_unavailable');
        }
    }

    private static function init_push(string $key): array
    {
        self::compatible();
        return function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')
            ? sodium_crypto_secretstream_xchacha20poly1305_init_push($key)
            : ParagonIE_Sodium_Compat::crypto_secretstream_xchacha20poly1305_init_push($key);
    }

    private static function init_pull(string $header, string $key): string
    {
        self::compatible();
        return function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_pull')
            ? sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key)
            : ParagonIE_Sodium_Compat::crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
    }

    private static function push(string &$state, string $plain, string $aad, int $tag = 0): string
    {
        return function_exists('sodium_crypto_secretstream_xchacha20poly1305_push')
            ? sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, $aad, $tag)
            : ParagonIE_Sodium_Compat::crypto_secretstream_xchacha20poly1305_push($state, $plain, $aad, $tag);
    }

    private static function pull(string &$state, string $cipher, string $aad): array|false
    {
        return function_exists('sodium_crypto_secretstream_xchacha20poly1305_pull')
            ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad)
            : ParagonIE_Sodium_Compat::crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad);
    }

    private static function write_all($handle, string $bytes): void
    {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            $written = fwrite($handle, substr($bytes, $offset));
            if (!is_int($written) || $written < 1) { throw new RuntimeException('preimage_stream_write'); }
            $offset += $written;
        }
    }

    private static function exact($handle, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            $part = fread($handle, $length - strlen($bytes));
            if (!is_string($part) || $part === '') { throw new RuntimeException('preimage_stream_truncated'); }
            $bytes .= $part;
        }
        return $bytes;
    }

    public static function can_buffer(int $bytes, int $copies = 1): bool
    {
        $limit = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));
        return $limit < 0 || $bytes * $copies < $limit - memory_get_usage(true) - 16777216;
    }

    /** Открытый текст существует только в ограниченных буферах; временный файл уже зашифрован. */
    public static function write(string $path, string $kind, callable $producer, ?string $predecessor = null, bool $binary_sql = false): array|WP_Error
    {
        $temporary = null; $handle = null;
        try {
            if (!in_array($kind, array('sql', 'json', 'import'), true)) { throw new RuntimeException('preimage_kind'); }
            $aad = self::context($path, $kind);
            $key = hash_hkdf('sha256', wp_salt('auth'), 32, $aad);
            list($state, $header) = self::init_push($key); unset($key);
            $staging = dirname($path) . '/.runevel-preimage-' . wp_generate_uuid4() . (str_ends_with($path, '.php') ? '.php' : '');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation keeps the encrypted temporary file in the verified destination directory.
            $handle = @fopen($staging, 'x+b');
            if (!is_resource($handle)) { throw new RuntimeException('preimage_temporary'); }
            $temporary = $staging;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            if (!chmod($temporary, 0600)) { throw new RuntimeException('preimage_temporary'); }
            self::write_all($handle, self::signature($path) . $header);
            $record = static function (string $plain, int $tag = 0) use ($handle, &$state, $aad): void {
                $cipher = self::push($state, $plain, $aad, $tag);
                self::write_all($handle, pack('N', strlen($cipher)) . $cipher);
            };
            $meta = array('schema' => self::ENCODING, 'kind' => $kind,
                'sql_literals' => $kind === 'sql' ? ($binary_sql ? 'binary' : 'legacy') : 'none');
            $record((string) wp_json_encode($meta));
            $hash = hash_init('sha256'); $total = 0; $buffer = '';
            $emit = static function (string $piece) use (&$buffer, &$total, $hash, $record): void {
                if (strlen($piece) > PHP_INT_MAX - $total) { throw new RuntimeException('preimage_size'); }
                hash_update($hash, $piece); $total += strlen($piece); $offset = 0;
                while ($offset < strlen($piece)) {
                    $take = min(self::CHUNK - strlen($buffer), strlen($piece) - $offset);
                    $buffer .= substr($piece, $offset, $take); $offset += $take;
                    if (strlen($buffer) === self::CHUNK) { $record($buffer); $buffer = ''; }
                }
            };
            $producer($emit);
            if ($buffer !== '') { $record($buffer); }
            unset($buffer, $emit);
            $digest = hash_final($hash);
            $record((string) wp_json_encode(array('bytes' => $total, 'sha256' => $digest)), 3);
            unset($record, $state);
            if (!fflush($handle)) { throw new RuntimeException('preimage_flush'); }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            fclose($handle); $handle = null;
            $cipher_hash = hash_file('sha256', $temporary);
            $verified = self::read($temporary, $kind, $cipher_hash);
            if (is_wp_error($verified) || $verified['plain_sha256'] !== $digest || $verified['bytes'] !== $total
                || ($predecessor === null ? file_exists($path) : (!is_file($path) || hash_file('sha256', $path) !== $predecessor))
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
                || is_link($path) || !rename($temporary, $path) || hash_file('sha256', $path) !== $cipher_hash) {
                throw new RuntimeException('preimage_commit');
            }
            return array('file_sha256' => $cipher_hash, 'plain_sha256' => $digest, 'bytes' => $total, 'encoding' => self::ENCODING);
        } catch (Throwable $error) {
            return new WP_Error('navira_backup_stream', Runevel_Copy::text('error.migration'));
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            if (is_resource($handle)) { fclose($handle); }
            if (is_string($temporary) && is_file($temporary)) { wp_delete_file($temporary); }
        }
    }

    /** Потребитель не фиксирует результат до успешного FINAL и проверки EOF. */
    public static function read(string $path, string $kind, ?string $expected_hash = null, ?callable $consumer = null): array|WP_Error
    {
        $handle = null;
        try {
            if (!is_file($path) || !is_readable($path)) { throw new RuntimeException('preimage_open'); }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            $handle = @fopen($path, 'rb'); // A revoked permission is returned as WP_Error, never as path-bearing output.
            if (!is_resource($handle)) { throw new RuntimeException('preimage_open'); }
            $file_hash = hash_init('sha256');
            $read = static function (int $length) use ($handle, $file_hash): string {
                $bytes = self::exact($handle, $length); hash_update($file_hash, $bytes); return $bytes;
            };
            $signature = self::signature($path);
            if ($read(strlen($signature)) !== $signature) { throw new RuntimeException('preimage_magic'); }
            $aad = self::context($path, $kind); $header = $read(24);
            $key = hash_hkdf('sha256', wp_salt('auth'), 32, $aad);
            $state = self::init_pull($header, $key); unset($key);
            $meta = null; $hash = hash_init('sha256'); $total = 0; $prefix = '';
            while (true) {
                $length = unpack('Nsize', $read(4))['size'];
                if ($length < 17 || $length > self::CHUNK + 17) { throw new RuntimeException('preimage_frame'); }
                $decoded = self::pull($state, $read($length), $aad);
                if (!is_array($decoded)) { throw new RuntimeException('preimage_authentication'); }
                list($plain, $tag) = $decoded;
                if ($meta === null) {
                    $meta = json_decode($plain, true);
                    if ($tag !== 0 || !is_array($meta) || count($meta) !== 3 || ($meta['schema'] ?? '') !== self::ENCODING
                        || ($meta['kind'] ?? '') !== $kind || !in_array($meta['sql_literals'] ?? '', $kind === 'sql' ? array('binary', 'legacy') : array('none'), true)) {
                        throw new RuntimeException('preimage_metadata');
                    }
                    continue;
                }
                if ($tag === 3) {
                    $final = json_decode($plain, true); $digest = hash_final($hash);
                    $actual_hash = hash_final($file_hash);
                    if (!is_array($final) || count($final) !== 2 || ($final['bytes'] ?? null) !== $total
                        || !is_string($final['sha256'] ?? null) || !hash_equals($final['sha256'], $digest)
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
                        || fread($handle, 1) !== '' || ($expected_hash !== null && !hash_equals($expected_hash, $actual_hash))) {
                        throw new RuntimeException('preimage_final');
                    }
                    return array('file_sha256' => $actual_hash, 'plain_sha256' => $digest, 'bytes' => $total,
                        'encoding' => self::ENCODING, 'prefix' => $prefix, 'sql_literals' => $meta['sql_literals']);
                }
                if ($tag !== 0 || $plain === '' || strlen($plain) > PHP_INT_MAX - $total) { throw new RuntimeException('preimage_data'); }
                hash_update($hash, $plain); $total += strlen($plain);
                if (strlen($prefix) < 64) { $prefix .= substr($plain, 0, 64 - strlen($prefix)); }
                if ($consumer !== null) { $consumer($plain); }
            }
        } catch (Throwable $error) {
            return new WP_Error('navira_backup_stream', Runevel_Copy::text('error.migration'));
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Authenticated preimages require bounded stream IO, exclusive 0600 files and atomic same-directory rename; whole-file filesystem APIs are not equivalent.
            if (is_resource($handle)) { fclose($handle); }
        }
    }
}

/** Нормализует только литералы VALUES известного SQL-производителя, не накапливая строку SQL. */
final class Runevel_Private_Preimage_SQL
{
    private string $state = 'line';
    private string $pending = '';
    private int $repairs = 0;
    private $output;

    public function __construct(callable $output) { $this->output = $output; }
    public function repairs(): int { return $this->repairs; }
    private function emit(string $bytes): void { ($this->output)($bytes); }

    public function write(string $bytes): void
    {
        $offset = 0; $length = strlen($bytes);
        while ($offset < $length) {
            if ($this->state === 'copy') {
                $end = strpos($bytes, "\n", $offset);
                if ($end === false) { $this->emit(substr($bytes, $offset)); return; }
                $this->emit(substr($bytes, $offset, $end + 1 - $offset)); $offset = $end + 1; $this->state = 'line'; continue;
            }
            if ($this->state === 'hex') {
                $take = strspn($bytes, '0123456789abcdefABCDEF', $offset);
                if ($take > 0) { $this->emit(substr($bytes, $offset, $take)); $offset += $take; }
                if ($offset === $length) { return; }
                if ($bytes[$offset] !== "'") { throw new RuntimeException('preimage_sql_hex'); }
                $this->emit("'"); ++$offset; $this->state = 'delimiter'; continue;
            }
            $char = $bytes[$offset++];
            if ($this->state === 'line') {
                $this->pending .= $char;
                if ($char === "\n") { $this->emit($this->pending); $this->pending = ''; }
                elseif (strlen($this->pending) === 12) {
                    $this->state = $this->pending === 'INSERT INTO ' ? 'header' : 'copy';
                    if ($this->state === 'copy') { $this->emit($this->pending); $this->pending = ''; }
                }
                continue;
            }
            if ($this->state === 'header') {
                $this->pending .= $char;
                if (strlen($this->pending) > 65536 || $char === "\n") { throw new RuntimeException('preimage_sql_header'); }
                if (str_ends_with($this->pending, ') VALUES (')) { $this->emit($this->pending); $this->pending = ''; $this->state = 'value'; }
                continue;
            }
            if ($this->state === 'value') {
                $this->pending .= $char; $token = strtolower($this->pending);
                if ($token === 'null') { $this->emit($this->pending); $this->pending = ''; $this->state = 'delimiter'; }
                elseif ($token === "x'") { $this->emit('_binary ' . $this->pending); $this->pending = ''; ++$this->repairs; $this->state = 'hex'; }
                elseif ($token === "_binary x'") { $this->emit($this->pending); $this->pending = ''; $this->state = 'hex'; }
                elseif (!str_starts_with('null', $token) && !str_starts_with("x'", $token) && !str_starts_with("_binary x'", $token)) {
                    throw new RuntimeException('preimage_sql_value');
                }
                continue;
            }
            if ($this->state === 'delimiter') {
                if ($char !== ',' && $char !== ')') { throw new RuntimeException('preimage_sql_delimiter'); }
                $this->emit($char); $this->state = $char === ',' ? 'value' : 'semicolon'; continue;
            }
            if ($this->state === 'semicolon') {
                if ($char !== ';') { throw new RuntimeException('preimage_sql_semicolon'); }
                $this->emit($char); $this->state = 'end'; continue;
            }
            if ($this->state === 'end') {
                if ($char !== "\n") { throw new RuntimeException('preimage_sql_end'); }
                $this->emit($char); $this->state = 'line';
            }
        }
    }

    public function finish(): void
    {
        if ($this->state === 'line') { $this->emit($this->pending); $this->pending = ''; return; }
        if (!in_array($this->state, array('copy', 'end'), true)) { throw new RuntimeException('preimage_sql_truncated'); }
    }
}

/**
 * Resumable schema-2 migration. DDL is journaled because MySQL/MariaDB does
 * not make CREATE TABLE transactional. Existing tables are never removed as
 * compensation: every completed additive step is verified and then resumed.
 */
final class Runevel_Migration_002
{
    public const VERSION = 2;
    public const JOURNAL_OPTION = 'navira_migration_002';
    public const CHECKSUM = '7660f326845b9be6f9fd927de37632d82e4d41e6f0df4c8bcc937079f1d2c7a1';
    private const PREIMAGE_ENCODING = 'navira.private-preimage.aes256gcm.v1';
    private const PREIMAGE_MAGIC = "NAVIRA_PRIVATE_PREIMAGE_V1\n";

    /** @return true|WP_Error */
    public static function prepare()
    {
        return self::prepare_schema();
    }

    /** @return true|WP_Error */
    public static function prepare_schema()
    {
        $protected = self::protect_preimages();
        if (is_wp_error($protected)) { return $protected; }
        $journal = get_option(Runevel_Client_Options::name(self::JOURNAL_OPTION), null);
        if (is_array($journal)) {
            if (($journal['schema'] ?? '') !== 'navira.migration-002.journal.v1'
                || ($journal['checksum'] ?? '') !== self::CHECKSUM) {
                return new WP_Error('navira_migration_journal', Runevel_Copy::text('error.migration'));
            }
            foreach (array('sql', 'manifest') as $slot) {
                $decoded = self::inspect_preimage((string) ($journal['preimage'][$slot . '_path'] ?? ''),
                    (string) ($journal['preimage'][$slot . '_sha256'] ?? ''));
                if (is_wp_error($decoded)) { return $decoded; }
            }
            return true;
        }

        $preimage = self::capture_preimage();
        if (is_wp_error($preimage)) {
            return $preimage;
        }
        $journal = array(
            'schema' => 'navira.migration-002.journal.v1',
            'checksum' => self::CHECKSUM,
            'status' => 'prepared',
            'cursor' => 0,
            'preimage' => $preimage,
            'preimages_protected' => true,
            'preimage_storage_checked' => true,
            'started_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'completed_at' => null,
        );
        if (!add_option(Runevel_Client_Options::name(self::JOURNAL_OPTION), $journal, '', 'no')) {
            $stored = get_option(Runevel_Client_Options::name(self::JOURNAL_OPTION), null);
            if (!is_array($stored) || ($stored['checksum'] ?? '') !== self::CHECKSUM) {
                return new WP_Error('navira_migration_journal', Runevel_Copy::text('error.migration'));
            }
        }
        return true;
    }

    /** @return true|WP_Error */
    public static function migrate(?int $interrupt_after_step = null)
    {
        global $wpdb;
        if ($interrupt_after_step !== null && ($interrupt_after_step < 1 || $interrupt_after_step > 5)) {
            return new WP_Error('navira_migration_fixture', Runevel_Copy::text('error.schema'));
        }
        $prepared = self::prepare_schema();
        if (is_wp_error($prepared)) {
            return $prepared;
        }
        $journal = get_option(Runevel_Client_Options::name(self::JOURNAL_OPTION), array());
        if (($journal['status'] ?? '') === 'complete') {
            $verified = self::verify_new_schema();
            if (is_wp_error($verified)) {
                return $verified;
            }
            self::store_nonautoload_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), self::CHECKSUM);
            self::store_nonautoload_option(Runevel_Client_Options::name('navira_schema_version'), self::VERSION);
            update_option(Runevel_Client_Options::name('navira_schema'), self::VERSION, false);
            return true;
        }
        $journal['status'] = 'running';
        self::store_journal($journal);

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $statements = self::create_statements();
        $step = 0;
        foreach ($statements as $key => $statement) {
            ++$step;
            if ((int) ($journal['cursor'] ?? 0) < $step) {
                $created = Runevel_Database::apply_schema_statement($statement);
                $verified = is_wp_error($created) ? $created : self::verify_table($key);
                if (is_wp_error($verified)) {
                    $journal['status'] = 'failed';
                    $journal['error'] = $verified->get_error_code();
                    self::store_journal($journal);
                    return $verified;
                }
                $journal['cursor'] = $step;
                $journal['last_step'] = 'create_' . $key;
                self::store_journal($journal);
            }
            if ($interrupt_after_step === $step) {
                return new WP_Error('navira_migration_interrupted', Runevel_Copy::text('error.migration'));
            }
        }

        if ((int) ($journal['cursor'] ?? 0) < 7) {
            $mapped = self::map_legacy_rows();
            if (is_wp_error($mapped)) {
                $journal['status'] = 'failed';
                $journal['error'] = $mapped->get_error_code();
                self::store_journal($journal);
                return $mapped;
            }
            $journal['cursor'] = 7;
            $journal['last_step'] = 'map_legacy_rows';
            $journal['mapping'] = $mapped;
            self::store_journal($journal);
        }

        if ((int) ($journal['cursor'] ?? 0) < 8) {
            $configured = self::upgrade_options();
            if (is_wp_error($configured)) {
                $journal['status'] = 'failed';
                $journal['error'] = $configured->get_error_code();
                self::store_journal($journal);
                return $configured;
            }
            $journal['cursor'] = 8;
            $journal['last_step'] = 'upgrade_options';
            self::store_journal($journal);
        }

        $verified = self::verify_new_schema();
        if (is_wp_error($verified)) {
            $journal['status'] = 'failed';
            $journal['error'] = $verified->get_error_code();
            self::store_journal($journal);
            return $verified;
        }
        self::store_nonautoload_option(Runevel_Client_Options::name(Runevel_Storage::MIGRATION_CHECKSUM_OPTION), self::CHECKSUM);
        self::store_nonautoload_option(Runevel_Client_Options::name('navira_schema_version'), self::VERSION);
        update_option(Runevel_Client_Options::name('navira_schema'), self::VERSION, false);
        $journal['status'] = 'complete';
        $journal['cursor'] = 8;
        $journal['last_step'] = 'verified_complete';
        $journal['completed_at'] = gmdate('c');
        unset($journal['error']);
        self::store_journal($journal);
        return true;
    }

    /** @return array<string,string> */
    public static function create_statements(): array
    {
        global $wpdb;
        $tables = Runevel_Storage::legacy_table_names();
        $engine = ' ENGINE=InnoDB ' . $wpdb->get_charset_collate();
        return array(
            'sources' => "CREATE TABLE {$tables['sources']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                source_key char(64) NOT NULL,
                provider varchar(32) NOT NULL,
                context_json longtext NOT NULL,
                version bigint(20) unsigned NOT NULL,
                status varchar(24) NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY source_key (source_key)
            ){$engine};",
            'jobs' => "CREATE TABLE {$tables['jobs']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                job_key char(64) NOT NULL,
                kind varchar(32) NOT NULL,
                state varchar(24) NOT NULL,
                cursor_json longtext NOT NULL,
                attempts int(11) NOT NULL,
                lease_owner varchar(64) NULL,
                lease_until datetime NULL,
                payload longtext NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY job_key (job_key)
            ){$engine};",
            'import_rows' => "CREATE TABLE {$tables['import_rows']} (
                job_id bigint(20) unsigned NOT NULL,
                row_no bigint(20) unsigned NOT NULL,
                row_hash char(64) NOT NULL,
                payload longtext NOT NULL,
                PRIMARY KEY  (job_id,row_no),
                KEY job_hash (job_id,row_hash)
            ){$engine};",
            'contexts' => "CREATE TABLE {$tables['contexts']} (
                context_key char(64) NOT NULL,
                schema_version int(11) NOT NULL,
                payload longtext NOT NULL,
                PRIMARY KEY  (context_key)
            ){$engine};",
            'record_contexts' => "CREATE TABLE {$tables['record_contexts']} (
                record_type varchar(32) NOT NULL,
                record_key varchar(191) NOT NULL,
                context_key char(64) NOT NULL,
                PRIMARY KEY  (record_type,record_key,context_key),
                KEY context_record (context_key,record_type)
            ){$engine};",
            'changes' => "CREATE TABLE {$tables['changes']} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                request_key char(64) NOT NULL,
                object_id bigint(20) unsigned NOT NULL,
                object_kind varchar(32) NOT NULL,
                proposal_key varchar(191) NOT NULL,
                before_hash char(64) NOT NULL,
                after_hash char(64) NULL,
                before_payload longtext NOT NULL,
                after_payload longtext NOT NULL,
                state varchar(24) NOT NULL,
                version bigint(20) unsigned NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY request_key (request_key),
                KEY object_state (object_id,object_kind,state)
            ){$engine};",
        );
    }

    /** @return true|WP_Error */
    public static function verify_new_schema()
    {
        foreach (array_keys(self::create_statements()) as $key) {
            $result = self::verify_table($key);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        return true;
    }

    /** @return true|WP_Error */
    private static function verify_table(string $key)
    {
        global $wpdb;
        $table = Runevel_Storage::legacy_table_names()[$key] ?? '';
        $expected = self::expected_schema()[$key] ?? null;
        if ($table === '' || !is_array($expected)) {
            return new WP_Error('navira_migration_definition', Runevel_Copy::text('error.migration'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            return new WP_Error('navira_schema_missing', Runevel_Copy::text('error.migration'));
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
        if (!is_array($status) || strtoupper((string) ($status['Engine'] ?? '')) !== 'INNODB') {
            return new WP_Error('navira_storage_engine', Runevel_Copy::text('error.migration'));
        }
        $columns = array();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ foreach ((array) $wpdb->get_results('SHOW FULL COLUMNS FROM `' . esc_sql($table) . '`', ARRAY_A) as $column) {
            $columns[(string) $column['Field']] = array(
                'type' => self::normalize_column_type((string) $column['Type']),
                'null' => strtoupper((string) $column['Null']),
                'extra' => strtolower((string) $column['Extra']),
            );
        }
        if (array_keys($columns) !== array_keys($expected['columns'])) {
            return new WP_Error('navira_schema_columns', Runevel_Copy::text('error.migration'));
        }
        foreach ($expected['columns'] as $name => $definition) {
            if ($columns[$name] !== $definition) {
                return new WP_Error('navira_schema_columns', Runevel_Copy::text('error.newer_schema'));
            }
        }
        $indexes = array();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ foreach ((array) $wpdb->get_results('SHOW INDEX FROM `' . esc_sql($table) . '`', ARRAY_A) as $index) {
            $name = (string) $index['Key_name'];
            $indexes[$name][(int) $index['Seq_in_index']] = (string) $index['Column_name'];
        }
        foreach ($indexes as $name => $parts) {
            ksort($parts);
            $indexes[$name] = array_values($parts);
        }
        ksort($indexes);
        $expected_indexes = $expected['indexes'];
        ksort($expected_indexes);
        if ($indexes !== $expected_indexes) {
            return new WP_Error('navira_schema_indexes', Runevel_Copy::text('error.newer_schema'));
        }
        return true;
    }

    private static function normalize_column_type(string $type): string
    {
        $normalized = strtolower(trim($type));
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        $normalized = preg_replace('/\b(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', (string) $normalized);
        return (string) $normalized;
    }

    /** @return array<string,array<string,mixed>> */
    private static function expected_schema(): array
    {
        $required = static fn(string $type, bool $nullable = false, bool $auto = false): array => array(
            'type' => self::normalize_column_type($type),
            'null' => $nullable ? 'YES' : 'NO',
            'extra' => $auto ? 'auto_increment' : '',
        );
        return array(
            'sources' => array(
                'columns' => array('id' => $required('bigint(20) unsigned', false, true), 'source_key' => $required('char(64)'), 'provider' => $required('varchar(32)'), 'context_json' => $required('longtext'), 'version' => $required('bigint(20) unsigned'), 'status' => $required('varchar(24)'), 'updated_at' => $required('datetime')),
                'indexes' => array('PRIMARY' => array('id'), 'source_key' => array('source_key')),
            ),
            'jobs' => array(
                'columns' => array('id' => $required('bigint(20) unsigned', false, true), 'job_key' => $required('char(64)'), 'kind' => $required('varchar(32)'), 'state' => $required('varchar(24)'), 'cursor_json' => $required('longtext'), 'attempts' => $required('int(11)'), 'lease_owner' => $required('varchar(64)', true), 'lease_until' => $required('datetime', true), 'payload' => $required('longtext'), 'created_at' => $required('datetime'), 'updated_at' => $required('datetime')),
                'indexes' => array('PRIMARY' => array('id'), 'job_key' => array('job_key')),
            ),
            'import_rows' => array(
                'columns' => array('job_id' => $required('bigint(20) unsigned'), 'row_no' => $required('bigint(20) unsigned'), 'row_hash' => $required('char(64)'), 'payload' => $required('longtext')),
                'indexes' => array('PRIMARY' => array('job_id', 'row_no'), 'job_hash' => array('job_id', 'row_hash')),
            ),
            'contexts' => array(
                'columns' => array('context_key' => $required('char(64)'), 'schema_version' => $required('int(11)'), 'payload' => $required('longtext')),
                'indexes' => array('PRIMARY' => array('context_key')),
            ),
            'record_contexts' => array(
                'columns' => array('record_type' => $required('varchar(32)'), 'record_key' => $required('varchar(191)'), 'context_key' => $required('char(64)')),
                'indexes' => array('PRIMARY' => array('record_type', 'record_key', 'context_key'), 'context_record' => array('context_key', 'record_type')),
            ),
            'changes' => array(
                'columns' => array('id' => $required('bigint(20) unsigned', false, true), 'request_key' => $required('char(64)'), 'object_id' => $required('bigint(20) unsigned'), 'object_kind' => $required('varchar(32)'), 'proposal_key' => $required('varchar(191)'), 'before_hash' => $required('char(64)'), 'after_hash' => $required('char(64)', true), 'before_payload' => $required('longtext'), 'after_payload' => $required('longtext'), 'state' => $required('varchar(24)'), 'version' => $required('bigint(20) unsigned'), 'actor_id' => $required('bigint(20) unsigned'), 'created_at' => $required('datetime'), 'updated_at' => $required('datetime')),
                'indexes' => array('PRIMARY' => array('id'), 'object_state' => array('object_id', 'object_kind', 'state'), 'request_key' => array('request_key')),
            ),
        );
    }

    /** Preserve nested JSON objects and arrays while extending the root legacy object. */
    private static function legacy_payload($raw): array
    {
        if (!is_string($raw)) {
            throw new RuntimeException('legacy_payload');
        }
        $object = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (!$object instanceof stdClass) {
            throw new RuntimeException('legacy_payload');
        }
        $payload = (array) $object;
        Runevel_Data_Contract::canonical_json($payload);
        return $payload;
    }

    /** @return array<string,int>|WP_Error */
    private static function map_legacy_rows()
    {
        global $wpdb;
        $tables = Runevel_Storage::legacy_table_names();
        if (!Runevel_Database::begin_transaction()) {
            return new WP_Error('navira_migration_transaction', Runevel_Copy::text('error.migration'));
        }
        try {
            $recommendations = 0;
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $rows = $wpdb->get_results($wpdb->prepare('SELECT id,state,payload FROM %i ORDER BY id ASC FOR UPDATE', $tables['recommendations']), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                throw new RuntimeException('recommendations_read');
            }
            foreach ($rows as $row) {
                $payload = self::legacy_payload($row['payload']);
                $legacy = (string) $row['state'];
                if (!array_key_exists('legacy_state', $payload)) {
                    $payload['legacy_state'] = $legacy;
                }
                $state = $legacy === 'new' ? 'proposed' : $legacy;
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $updated = $wpdb->update($tables['recommendations'], array('state' => $state, 'payload' => Runevel_Data_Contract::canonical_json($payload)), array('id' => (int) $row['id']), array('%s', '%s'), array('%d'));
                if ($updated === false) {
                    throw new RuntimeException('recommendation_update');
                }
                ++$recommendations;
            }
            $groups = 0;
            $intent_map = array('comparison' => 'comparison', 'information' => 'informational', 'informational' => 'informational', 'commercial' => 'commercial');
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $rows = $wpdb->get_results($wpdb->prepare('SELECT id,intent,payload FROM %i ORDER BY id ASC FOR UPDATE', $tables['query_groups']), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) {
                throw new RuntimeException('query_groups_read');
            }
            foreach ($rows as $row) {
                $legacy = (string) $row['intent'];
                if (!isset($intent_map[$legacy])) {
                    continue;
                }
                $payload = self::legacy_payload($row['payload']);
                if (!array_key_exists('legacy_intent', $payload)) {
                    $payload['legacy_intent'] = $legacy;
                }
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $updated = $wpdb->update($tables['query_groups'], array('intent' => $intent_map[$legacy], 'payload' => Runevel_Data_Contract::canonical_json($payload)), array('id' => (int) $row['id']), array('%s', '%s'), array('%d'));
                if ($updated === false) {
                    throw new RuntimeException('query_group_update');
                }
                ++$groups;
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('commit');
            }
            return array('recommendations' => $recommendations, 'query_groups' => $groups, 'audit_rows_rewritten' => 0, 'funnel_identity_inferences' => 0);
        } catch (Throwable $exception) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction/session state must be read or changed on this live database connection; there is no cached WordPress equivalent. */ $wpdb->query('ROLLBACK');
            return new WP_Error('navira_migration_mapping', Runevel_Copy::text('error.migration'));
        }
    }

    /** @return true|WP_Error */
    private static function upgrade_options()
    {
        $settings = get_option(Runevel_Client_Options::name('navira_settings'), array());
        $settings = is_array($settings) ? $settings : array();
        $settings['schema_version'] = self::VERSION;
        if (!isset($settings['locale'])) {
            $settings['locale'] = Runevel_Copy::wordpress_default_locale();
        }
        if (!isset($settings['site_identity'])) {
            $settings['site_identity'] = array('url' => trailingslashit(home_url('/')));
        }
        foreach (array('selected_post_types', 'selected_taxonomies', 'selected_sources') as $key) {
            if (!isset($settings[$key]) || !is_array($settings[$key])) {
                $settings[$key] = array();
            }
        }
        if (!isset($settings['default_mode'])) {
            $settings['default_mode'] = 'observe_only';
        }
        update_option(Runevel_Client_Options::name('navira_settings'), $settings, false);

        $entitlement = get_option(Runevel_Client_Options::name('navira_entitlement'), array());
        $entitlement = is_array($entitlement) ? $entitlement : array();
        $public = array(
            'schema_version' => 1,
            'state' => isset($entitlement['state']) ? sanitize_key((string) $entitlement['state']) : 'unbound',
            'edition' => defined('RUNEVEL_EDITION') ? RUNEVEL_EDITION : 'community',
            'updates_until' => isset($entitlement['updates_until']) ? (string) $entitlement['updates_until'] : null,
        );
        self::store_nonautoload_option(Runevel_Client_Options::name('navira_entitlement'), $public);
        $readback = get_option(Runevel_Client_Options::name('navira_settings'), array());
        if (!is_array($readback) || (int) ($readback['schema_version'] ?? 0) !== self::VERSION) {
            return new WP_Error('navira_settings_upgrade', Runevel_Copy::text('error.migration'));
        }
        return true;
    }

    private static function preimage_error(): WP_Error
    {
        return new WP_Error('navira_backup_protection', Runevel_Copy::text('error.migration'));
    }

    private static function legacy_preimage_root(): string
    {
        return WP_CONTENT_DIR . '/navira-private/backups';
    }

    private static function preimage_kind(string $path): ?string
    {
        return preg_match('/^migration-002-[0-9]{8}_[0-9]{6}-[a-f0-9]{12}\.(sql|json)(?:\.nvr(?:\.php)?)?$/D', basename($path), $match)
            ? $match[1] : null;
    }

    private static function legacy_preimage_path(string $path): bool
    {
        $legacy = self::legacy_preimage_root();
        $root = realpath($legacy);
        return !str_ends_with($path, '.php') && is_string($root)
            && !is_link(dirname($legacy)) && !is_link($legacy)
            && realpath(dirname($path)) === $root && !is_link($path);
    }

    private static function guarded_preimage_name(string $path): string
    {
        $name = basename($path);
        return $name . (str_ends_with($name, '.nvr') ? '.php' : '.nvr.php');
    }

    private static function preimage_path(string $path): bool
    {
        // WordPress requires native Windows separators when the file does not exist yet.
        $native_path = DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $path) : $path;
        if (!path_is_absolute($native_path) || wp_is_stream($path) || preg_match('/[\x00-\x1f\x7f]/', $path)
            || self::preimage_kind($path) === null || is_link($path)) { return false; }
        if (!str_ends_with($path, '.php')) { return self::legacy_preimage_path($path); }
        $root = Runevel_Private_Preimage_Stream::uploads_directory('migration-002');
        $parent = realpath(dirname($path));
        return $root !== null && is_string($parent) && wp_normalize_path($parent) === $root;
    }

    private static function decode_preimage(string $bytes, ?string $kind = null): string|WP_Error
    {
        if (!str_starts_with($bytes, self::PREIMAGE_MAGIC) || !function_exists('openssl_decrypt')) {
            return self::preimage_error();
        }
        $v = json_decode(substr($bytes, strlen(self::PREIMAGE_MAGIC)), true);
        if (!is_array($v) || count($v) !== 7 || ($v['schema'] ?? '') !== self::PREIMAGE_ENCODING
            || !in_array($v['kind'] ?? '', array('sql', 'json'), true) || ($kind !== null && $v['kind'] !== $kind)
            || ($v['algorithm'] ?? '') !== 'aes-256-gcm'
            || !is_string($v['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $v['sha256']) !== 1
            || !is_string($v['iv'] ?? null) || !is_string($v['tag'] ?? null) || !is_string($v['ciphertext'] ?? null)) {
            return self::preimage_error();
        }
        $iv = base64_decode($v['iv'], true); $tag = base64_decode($v['tag'], true);
        $cipher = base64_decode($v['ciphertext'], true);
        if (!is_string($iv) || strlen($iv) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($cipher)) {
            return self::preimage_error();
        }
        $key = hash_hkdf('sha256', wp_salt('auth'), 32, self::PREIMAGE_ENCODING);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag,
            self::PREIMAGE_ENCODING . '|' . $v['kind'] . '|' . $v['sha256']);
        unset($key);
        return is_string($plain) && hash_equals($v['sha256'], hash('sha256', $plain))
            ? $plain : self::preimage_error();
    }

    /** Internal recovery reader. No HTTP route accepts a backup path. Preserve wp-config.php with backups. */
    public static function read_preimage(string $path, ?string $file_sha256 = null): string|WP_Error
    {
        if (!self::preimage_path($path) || !is_file($path) || !is_readable($path)) { return self::preimage_error(); }
        $kind = self::preimage_kind($path);
        if (self::stream_preimage($path)) {
            $plain = '';
            $result = Runevel_Private_Preimage_Stream::read($path, $kind, $file_sha256,
                static function (string $chunk) use (&$plain): void {
                    if (!Runevel_Private_Preimage_Stream::can_buffer(strlen($plain) + strlen($chunk))) {
                        throw new RuntimeException('preimage_buffer_limit');
                    }
                    $plain .= $chunk;
                });
            return is_wp_error($result) ? $result : $plain;
        }
        $size = @filesize($path);
        if (!is_int($size) || !Runevel_Private_Preimage_Stream::can_buffer($size, 6)) { return self::preimage_error(); }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || ($file_sha256 !== null && !hash_equals($file_sha256, hash('sha256', $raw)))) {
            return self::preimage_error();
        }
        return self::decode_preimage($raw, $kind);
    }

    private static function stream_preimage(string $path): bool
    {
        $signature = Runevel_Private_Preimage_Stream::signature($path);
        return is_readable($path) && @file_get_contents($path, false, null, 0, strlen($signature)) === $signature;
    }

    /** Полная проверка подлинности без накопления SQL в памяти. */
    public static function inspect_preimage(string $path, ?string $file_sha256 = null): array|WP_Error
    {
        if (!self::preimage_path($path) || !is_file($path) || !is_readable($path)) { return self::preimage_error(); }
        $kind = self::preimage_kind($path);
        if (self::stream_preimage($path)) {
            return Runevel_Private_Preimage_Stream::read($path, $kind, $file_sha256);
        }
        $plain = self::read_preimage($path, $file_sha256);
        if (is_wp_error($plain)) { return $plain; }
        $digest = @hash_file('sha256', $path);
        if (!is_string($digest)) { return self::preimage_error(); }
        return array('plain_sha256' => hash('sha256', $plain), 'bytes' => strlen($plain),
            'file_sha256' => $digest, 'encoding' => self::PREIMAGE_ENCODING,
            'prefix' => substr($plain, 0, 64), 'sql_literals' => $kind === 'sql' ? 'legacy' : 'none');
    }

    /** Explicit executable view for legacy dumps; read_preimage always retains the original bytes. */
    public static function sql_for_restore(string $path, string $file_sha256): array|WP_Error
    {
        $original = self::read_preimage($path, $file_sha256);
        if (is_wp_error($original)) { return $original; }
        if (!str_starts_with($original, "-- Navira schema 2 preimage\nSET NAMES utf8mb4;\n")) { return self::preimage_error(); }
        $sql = '';
        $normalizer = new Runevel_Private_Preimage_SQL(static function (string $part) use (&$sql): void {
            if (!Runevel_Private_Preimage_Stream::can_buffer(strlen($sql) + strlen($part))) { throw new RuntimeException('preimage_buffer_limit'); }
            $sql .= $part;
        });
        try {
            for ($offset = 0; $offset < strlen($original); $offset += 65536) { $normalizer->write(substr($original, $offset, 65536)); }
            $normalizer->finish();
        } catch (Throwable $error) { return self::preimage_error(); }
        return array('sql' => $sql, 'original_sha256' => hash('sha256', $original),
            'executable_sha256' => hash('sha256', $sql), 'legacy_literals_normalized' => $normalizer->repairs());
    }

    /**
     * Stream executable SQL to a CLI consumer that owns private staging.
     * The consumer may publish or import its staging only after this method succeeds.
     */
    public static function sql_for_restore_stream(string $path, string $file_sha256, callable $write): array|WP_Error
    {
        if (PHP_SAPI !== 'cli' || !self::preimage_path($path) || !is_file($path) || !is_readable($path)
            || self::preimage_kind($path) !== 'sql') { return self::preimage_error(); }
        $hash = hash_init('sha256');
        $buffer = '';
        $flush = static function () use ($write, &$buffer): void {
            if ($buffer === '') { return; }
            $write($buffer);
            $buffer = '';
        };
        $normalizer = new Runevel_Private_Preimage_SQL(static function (string $part) use ($hash, &$buffer, $flush): void {
            hash_update($hash, $part);
            $buffer .= $part;
            if (strlen($buffer) >= 65536) { $flush(); }
        });
        try {
            if (self::stream_preimage($path)) {
                $info = Runevel_Private_Preimage_Stream::read($path, 'sql', $file_sha256,
                    static function (string $part) use ($normalizer): void { $normalizer->write($part); });
            } else {
                $plain = self::read_preimage($path, $file_sha256);
                if (is_wp_error($plain)) { return $plain; }
                for ($offset = 0; $offset < strlen($plain); $offset += 65536) { $normalizer->write(substr($plain, $offset, 65536)); }
                $info = array('plain_sha256' => hash('sha256', $plain), 'prefix' => substr($plain, 0, 64));
            }
            if (is_wp_error($info) || !str_starts_with($info['prefix'], "-- Navira schema 2 preimage\nSET NAMES utf8mb4;\n")) {
                return self::preimage_error();
            }
            $normalizer->finish();
            $flush();
            return array('original_sha256' => $info['plain_sha256'], 'executable_sha256' => hash_final($hash),
                'legacy_literals_normalized' => $normalizer->repairs());
        } catch (Throwable $error) { return self::preimage_error(); }
    }

    private static function wrapped_preimage(string $path): bool
    {
        return self::stream_preimage($path)
            || @file_get_contents($path, false, null, 0, strlen(self::PREIMAGE_MAGIC)) === self::PREIMAGE_MAGIC;
    }

    private static function legacy_plaintext_producer(string $path, callable $emit): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read an existing private snapshot in bounded chunks.
        $input = @fopen($path, 'rb');
        if (!is_resource($input)) { throw new RuntimeException('preimage_open'); }
        try {
            while (!feof($input)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read an existing private snapshot in bounded chunks.
                $chunk = fread($input, 65536);
                if (!is_string($chunk) || ($chunk === '' && !feof($input))) { throw new RuntimeException('preimage_read'); }
                if ($chunk !== '') { $emit($chunk); }
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the private snapshot stream.
            fclose($input);
        }
    }

    private static function protected_preimage(array $preimage, string $slot, string $kind): array|WP_Error
    {
        $path = $preimage[$slot . '_path'] ?? null;
        $expected = $preimage[$slot . '_sha256'] ?? null;
        if (!is_string($path) || self::preimage_kind($path) !== $kind || !self::preimage_path($path)
            || !is_file($path) || !is_readable($path) || !is_string($expected)
            || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1) { return self::preimage_error(); }
        $wrapped = self::wrapped_preimage($path);
        $actual = @hash_file('sha256', $path);
        if (!is_string($actual)) { return self::preimage_error(); }

        if ($wrapped) {
            $info = self::inspect_preimage($path, $actual);
            if (is_wp_error($info) || (!hash_equals($expected, $actual)
                && (!self::legacy_preimage_path($path) || !hash_equals($expected, $info['plain_sha256'])))) {
                return self::preimage_error();
            }
            $prefix = $info['prefix'];
        } else {
            if (!self::legacy_preimage_path($path) || !hash_equals($expected, $actual)) { return self::preimage_error(); }
            $prefix = @file_get_contents($path, false, null, 0, 64);
        }

        if ($kind === 'sql') {
            if (!is_string($prefix) || !str_starts_with($prefix, "-- Navira schema 2 preimage\nSET NAMES utf8mb4;\n")) {
                return self::preimage_error();
            }
        } else {
            $size = @filesize($path);
            if (!$wrapped && (!is_int($size) || !Runevel_Private_Preimage_Stream::can_buffer($size, 3))) { return self::preimage_error(); }
            $text = $wrapped ? self::read_preimage($path, $actual) : @file_get_contents($path);
            try {
                if (!is_string($text) || (self::legacy_payload($text)['schema'] ?? '') !== 'navira.migration-002.preimage.v1') {
                    return self::preimage_error();
                }
            } catch (RuntimeException|JsonException $error) { return self::preimage_error(); }
        }

        if ($wrapped) {
            return array('path' => $path, 'info' => $info);
        }
        $root = self::prepare_preimage_root();
        if (is_wp_error($root)) { return self::preimage_error(); }
        $target = $root . '/' . self::guarded_preimage_name($path);
        if (!self::preimage_path($target)) { return self::preimage_error(); }
        $info = is_file($target)
            ? self::inspect_preimage($target)
            : Runevel_Private_Preimage_Stream::write($target, $kind,
                static function (callable $emit) use ($path): void { self::legacy_plaintext_producer($path, $emit); });
        if (is_wp_error($info) || !hash_equals($actual, $info['plain_sha256'])) { return self::preimage_error(); }
        return array('path' => $target, 'info' => $info, 'retire' => array('path' => $path, 'sha256' => $actual));
    }

    /** Only the active site's journal can claim a file from the historical shared directory. */
    public static function protect_preimages(bool $force = false): bool|WP_Error
    {
        $option = Runevel_Client_Options::name(self::JOURNAL_OPTION);
        $cached = get_option($option, null);
        if (!$force && $cached === null) { return true; }
        if (!$force && is_array($cached) && ($cached['preimages_protected'] ?? false) === true
            && ($cached['preimage_storage_checked'] ?? false) === true && empty($cached['preimages_to_retire'])) {
            $sql = $cached['preimage']['sql_path'] ?? null;
            $manifest = $cached['preimage']['manifest_path'] ?? null;
            if (is_string($sql) && is_string($manifest) && self::preimage_path($sql) && self::preimage_path($manifest)
                && self::wrapped_preimage($sql) && self::wrapped_preimage($manifest)) {
                return true;
            }
        }

        global $wpdb;
        $lock = 'navira:migration:' . substr(hash('sha256', $wpdb->prefix), 0, 40);
        if ((string) Runevel_Database::get_lock($lock, 10) !== '1') { return self::preimage_error(); }
        try {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the raw journal under its advisory lock to bind snapshot paths and the subsequent CAS. */
            $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $option));
            if ($wpdb->last_error !== '') { return self::preimage_error(); }
            if ($raw === null) { return true; }
            $journal = maybe_unserialize($raw);
            if (!is_array($journal) || ($journal['schema'] ?? '') !== 'navira.migration-002.journal.v1'
                || ($journal['checksum'] ?? '') !== self::CHECKSUM || !is_array($journal['preimage'] ?? null)
                || !is_array($journal['preimages_to_retire'] ?? array())) { return self::preimage_error(); }

            foreach (array('sql' => 'sql', 'manifest' => 'json') as $slot => $kind) {
                $result = self::protected_preimage($journal['preimage'], $slot, $kind);
                if (is_wp_error($result)) { return $result; }
                $journal['preimage'][$slot . '_path'] = $result['path'];
                $journal['preimage'][$slot . '_sha256'] = $result['info']['file_sha256'];
                $journal['preimage'][$slot . '_plain_sha256'] = $result['info']['plain_sha256'];
                $journal['preimage']['encoding'] = $result['info']['encoding'];
                if (isset($result['retire'])) { $journal['preimages_to_retire'][$slot] = $result['retire']; }
            }
            $journal['preimages_protected'] = true;
            $journal['preimage_storage_checked'] = true;
            $updated = self::replace_preimage_journal($option, $raw, $journal);
            if (is_wp_error($updated)) { return $updated; }

            foreach ($journal['preimages_to_retire'] ?? array() as $slot => $source) {
                if (!is_array($source)) { return self::preimage_error(); }
                $path = $source['path'] ?? null;
                $sha = $source['sha256'] ?? null;
                $target = $journal['preimage'][$slot . '_path'] ?? '';
                if (!in_array($slot, array('sql', 'manifest'), true) || !is_string($path) || !is_string($sha)
                    || !self::legacy_preimage_path($path) || !str_ends_with($target, '.nvr.php')
                    || self::guarded_preimage_name($path) !== basename($target)
                    || $sha !== $journal['preimage'][$slot . '_plain_sha256']) { return self::preimage_error(); }
                if (!file_exists($path)) { continue; }
                if (!is_file($path) || @hash_file('sha256', $path) !== $sha) { return self::preimage_error(); }
                wp_delete_file($path);
                clearstatcache(true, $path);
                if (file_exists($path) || is_link($path)) { return self::preimage_error(); }
            }
            if (isset($journal['preimages_to_retire'])) {
                unset($journal['preimages_to_retire']);
                $updated = self::replace_preimage_journal($option, $updated, $journal);
                if (is_wp_error($updated)) { return $updated; }
            }
            return true;
        } finally {
            Runevel_Database::release_lock($lock);
        }
    }

    private static function replace_preimage_journal(string $option, string $raw, array $journal): string|WP_Error
    {
        global $wpdb;
        $serialized = maybe_serialize($journal);
        if ($serialized !== $raw) {
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The backup journal CAS must bypass the option cache under its advisory lock. */
            $changed = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
                $serialized, $option, $raw));
            if ($changed !== 1) { return self::preimage_error(); }
            wp_cache_delete($option, 'options');
        }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the committed backup journal before retiring a verified plaintext source. */
        $readback = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $option));
        return $readback === $serialized && $wpdb->last_error === '' ? $serialized : self::preimage_error();
    }

    /** One row at a time, ordered by the real primary key, through the wpdb API. */
    private static function preimage_rows(string $table): Generator
    {
        global $wpdb;
        if (!in_array($table, Runevel_Storage::legacy_table_names(), true)) { throw new RuntimeException('preimage_table'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live metadata for an allowlisted table on the backup transaction; object caches cannot describe this snapshot.
        $columns = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($columns)) { throw new RuntimeException('preimage_columns'); }
        $types = array();
        foreach ($columns as $column) { $types[$column['Field']] = strtolower($column['Type']); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The real primary key controls lossless keyset iteration; cached metadata may belong to another schema version.
        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name=%s', $table, 'PRIMARY'), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($indexes) || !$indexes) { throw new RuntimeException('preimage_primary_key'); }
        $primary = array();
        foreach ($indexes as $index) { $primary[(int) $index['Seq_in_index']] = $index['Column_name']; }
        ksort($primary); $primary = array_values($primary);
        $integer = array();
        foreach ($primary as $column) {
            $type = $types[$column] ?? '';
            $integer[$column] = preg_match('/^(?:tinyint|smallint|mediumint|int|integer|bigint)(?:\([0-9]+\))?(?: unsigned)?$/D', $type) === 1;
            if (!$integer[$column] && preg_match('/^(?:char|varchar)\([0-9]+\)$/D', $type) !== 1) { throw new RuntimeException('preimage_primary_type'); }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare the emitted rows with a count from the same transaction, never with a cached count.
        $expected = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($wpdb->last_error !== '' || !is_scalar($expected) || !ctype_digit((string) $expected)) { throw new RuntimeException('preimage_count'); }
        $integer_cast = Runevel_Database::is_sqlite() ? ' CAST(%s AS SIGNED)' : ' CAST(%s AS DECIMAL(65,0))';
        $cursor = null; $count = 0;
        do {
            $args = array($table); $where = '';
            if ($cursor !== null) {
                $branches = array();
                foreach ($primary as $position => $column) {
                    $parts = array();
                    for ($prior = 0; $prior <= $position; ++$prior) {
                        $name = $primary[$prior]; $operator = $prior === $position ? '>' : '=';
                        $parts[] = '%i ' . $operator . ($integer[$name] ? $integer_cast : ' %s');
                        $args[] = $name; $args[] = $cursor[$name];
                    }
                    $branches[] = '(' . implode(' AND ', $parts) . ')';
                }
                $where = ' WHERE ' . implode(' OR ', $branches);
            }
            $order = implode(', ', array_fill(0, count($primary), '%i ASC'));
            $args = array_merge($args, $primary, array(1));
            // Only closed comparison operators and placeholder structure are interpolated; every table, key, cursor and limit is prepared.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where/$order contain only locally generated %i/%s placeholders, parentheses and closed operators. $args supplies every identifier/value/limit to prepare(); an uncached single-row read preserves the transaction snapshot and bounded memory.
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i' . $where . ' ORDER BY ' . $order . ' LIMIT %d', ...$args), ARRAY_A);
            if ($wpdb->last_error !== '') { throw new RuntimeException('preimage_rows'); }
            $wpdb->flush();
            if ($row === null) { break; }
            if (!is_array($row)) { throw new RuntimeException('preimage_row_shape'); }
            $next = array();
            foreach ($primary as $column) {
                $value = $row[$column] ?? null;
                if (!(is_string($value) || is_int($value)) || ($integer[$column] && preg_match('/^-?[0-9]+$/D', (string) $value) !== 1)) { throw new RuntimeException('preimage_cursor_value'); }
                $next[$column] = (string) $value;
            }
            if ($cursor !== null && $next === $cursor) { throw new RuntimeException('preimage_cursor_stalled'); }
            $cursor = $next;
            if ($count === PHP_INT_MAX) { throw new RuntimeException('preimage_count_overflow'); }
            ++$count;
            yield $row;
            unset($row);
        } while (true);
        if ((string) $count !== (ltrim((string) $expected, '0') ?: '0')) { throw new RuntimeException('preimage_count_mismatch'); }
    }

    /** SQLite has no CHECKSUM TABLE. Read one row at a time inside the capture snapshot. */
    private static function sqlite_table_checksum(string $table): string
    {
        global $wpdb;
        if (!Runevel_Database::is_sqlite()) { throw new RuntimeException('preimage_checksum_backend'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The caller's SHOW TABLES inventory and snapshot bind this metadata; a cached column list may describe a different schema.
        $metadata = $wpdb->get_results($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($metadata) || !$metadata) { throw new RuntimeException('preimage_checksum_columns'); }
        $columns = array_column($metadata, 'Field');
        if (count($columns) !== count($metadata)) { throw new RuntimeException('preimage_checksum_columns'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Native SQLite metadata distinguishes WITHOUT ROWID tables; the supported SQLite driver exposes this read through wpdb.
        $layout = $wpdb->get_row($wpdb->prepare('SELECT %i,%i FROM %i WHERE %i=%s AND %i=%s',
            'wr', 'type', 'pragma_table_list', 'name', $table, 'schema', 'main'), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($layout)) { throw new RuntimeException('preimage_checksum_layout'); }
        $hidden = null;
        $lower_columns = array_map('strtolower', $columns);
        if ((string) ($layout['wr'] ?? '') === '0' && ($layout['type'] ?? '') === 'table') {
            foreach (array('rowid', '_rowid_', 'oid') as $candidate) {
                if (!in_array($candidate, $lower_columns, true)) { $hidden = $candidate; break; }
            }
        }
        $alias = '_runevel_checksum_cursor';
        while (in_array(strtolower($alias), $lower_columns, true)) { $alias .= '_'; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The checksum and its row count must describe this same database snapshot.
        $expected = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($wpdb->last_error !== '' || !is_scalar($expected) || !ctype_digit((string) $expected)) { throw new RuntimeException('preimage_checksum_count'); }
        $hash = hash_init('sha256'); $cursor = null; $count = 0;
        foreach ($columns as $column) { hash_update($hash, strlen($column) . ':' . $column . ';'); }
        while (true) {
            if ($hidden !== null) {
                if ($cursor === null) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A single row bounds memory; identifiers are prepared and the hidden cursor is not a user column.
                    $row = $wpdb->get_row($wpdb->prepare('SELECT *, %i AS %i FROM %i ORDER BY %i ASC LIMIT %d',
                        $hidden, $alias, $table, $hidden, 1), ARRAY_A);
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve signed 64-bit SQLite rowids as decimal strings; never round the cursor through a PHP float.
                    $row = $wpdb->get_row($wpdb->prepare('SELECT *, %i AS %i FROM %i WHERE %i>CAST(%s AS SIGNED) ORDER BY %i ASC LIMIT %d',
                        $hidden, $alias, $table, $hidden, $cursor, $hidden, 1), ARRAY_A);
                }
            } else {
                $order = implode(', ', array_fill(0, count($columns), 'BINARY %i ASC'));
                $args = array_merge(array($table), $columns, array(1, $count));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only locally repeated BINARY %i ASC placeholders form $order; every identifier, LIMIT and OFFSET is bound. Binary ordering makes tied rows byte-identical; the held snapshot prevents offset drift.
                $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i ORDER BY ' . $order . ' LIMIT %d OFFSET %d', ...$args), ARRAY_A);
            }
            if ($wpdb->last_error !== '') { throw new RuntimeException('preimage_checksum_rows'); }
            $wpdb->flush();
            if ($row === null) { break; }
            if (!is_array($row)) { throw new RuntimeException('preimage_checksum_row'); }
            if ($hidden !== null) {
                $next = $row[$alias] ?? null;
                if (!(is_string($next) || is_int($next)) || preg_match('/^-?[0-9]+$/D', (string) $next) !== 1
                    || ($cursor !== null && $cursor === (string) $next)) { throw new RuntimeException('preimage_checksum_cursor'); }
                $cursor = (string) $next;
            }
            foreach ($columns as $column) {
                if (!array_key_exists($column, $row)) { throw new RuntimeException('preimage_checksum_value'); }
                $value = $row[$column];
                if ($value === null) { hash_update($hash, 'N;'); continue; }
                if (!is_scalar($value)) { throw new RuntimeException('preimage_checksum_value'); }
                $value = (string) $value;
                hash_update($hash, 'S' . strlen($value) . ':' . $value . ';');
            }
            hash_update($hash, "\n");
            if ($count === PHP_INT_MAX) { throw new RuntimeException('preimage_checksum_overflow'); }
            ++$count; unset($row, $value);
        }
        if ((string) $count !== (ltrim((string) $expected, '0') ?: '0')) { throw new RuntimeException('preimage_checksum_count_mismatch'); }
        return 'sqlite-row-sha256-v1:' . hash_final($hash);
    }

    /** Keep every table and owned metadata read on one consistent database snapshot. */
    private static function capture_preimage()
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true); $started = false; $complete = false; $result = null; $created_files = array();
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection identity must be read from the live session to detect a reconnect that invalidates its snapshot.
            $connection = Runevel_Database::connection_identity();
            if ($connection === null || $wpdb->last_error !== '') { return self::preimage_error(); }
            if (!Runevel_Database::begin_snapshot()) { return self::preimage_error(); }
            $started = true;
            $result = self::capture_preimage_snapshot($created_files);
            if (is_wp_error($result)) { return $result; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-read the live session identity; a cached value would conceal an automatic reconnect.
            $actual_connection = Runevel_Database::connection_identity();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Finish this read-only snapshot only after connection identity and every emitted artifact have been verified.
            if ($wpdb->last_error !== '' || $actual_connection !== $connection || $wpdb->query('COMMIT') === false) { return self::preimage_error(); }
            $started = false; $complete = true;
            return $result;
        } catch (Throwable $error) { return self::preimage_error(); }
        finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only the transaction started here after a failed capture; a caller's existing transaction is never started or committed here.
            if ($started) { $wpdb->query('ROLLBACK'); }
            $wpdb->suppress_errors($suppressed);
            if (!$complete) {
                foreach ($created_files as $path => $digest) {
                    if (self::preimage_path($path) && is_file($path) && hash_file('sha256', $path) === $digest) { wp_delete_file($path); }
                }
            }
        }
    }

    private static function prepare_preimage_root(): string|WP_Error
    {
        $uploads = Runevel_Private_Preimage_Stream::uploads_directory('migration-002', true);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify the directory used by the private, exclusive stream writer.
        if ($uploads === null || !is_writable($uploads)) {
            return new WP_Error('navira_backup_path', Runevel_Copy::text('error.migration'));
        }
        $deny = $uploads . '/.htaccess';
        if (is_link($deny) || (file_exists($deny) && !is_file($deny))) { return self::preimage_error(); }
        $deny_bytes = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
        if (!is_file($deny)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive creation prevents overwriting an existing access-control file; a competing creator must pass the exact readback below.
            $deny_handle = @fopen($deny, 'xb');
            if (is_resource($deny_handle)) {
                $created_stat = fstat($deny_handle); $written = 0; $flushed = false;
                try {
                    while ($written < strlen($deny_bytes)) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write fixed Apache denial in the verified, site-specific WordPress uploads directory. Exclusive creation and exact readback are required.
                        $part = fwrite($deny_handle, substr($deny_bytes, $written));
                        if (!is_int($part) || $part < 1) { break; }
                        $written += $part;
                    }
                    $flushed = fflush($deny_handle);
                } finally {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the exclusively created file before checking the final bytes.
                    fclose($deny_handle);
                    if ($written !== strlen($deny_bytes) || !$flushed) {
                        $current_stat = @lstat($deny);
                        if (!is_link($deny) && is_array($created_stat) && is_array($current_stat)
                            && $created_stat['dev'] === $current_stat['dev'] && $created_stat['ino'] === $current_stat['ino']) { wp_delete_file($deny); }
                    }
                }
                if ($written !== strlen($deny_bytes) || !$flushed) { return self::preimage_error(); }
            }
        }
        clearstatcache(true, $deny);
        if (is_link($deny) || !is_file($deny) || !is_readable($deny) || @filesize($deny) !== strlen($deny_bytes)
            || @file_get_contents($deny) !== $deny_bytes) { return self::preimage_error(); }
        return $uploads;
    }

    /** @return array<string,mixed>|WP_Error */
    private static function capture_preimage_snapshot(array &$created_files)
    {
        global $wpdb;
        foreach (array($wpdb->options, $wpdb->postmeta, $wpdb->usermeta) as $table) {
            if (!Runevel_Database::transactional_table($table)) { return self::preimage_error(); }
        }
        $uploads = self::prepare_preimage_root();
        if (is_wp_error($uploads)) { return $uploads; }
        $stamp = gmdate('Ymd_His') . '-' . substr(hash('sha256', wp_generate_uuid4()), 0, 12);
        $sql_path = $uploads . '/migration-002-' . $stamp . '.sql.nvr.php';
        $manifest_path = $uploads . '/migration-002-' . $stamp . '.json.nvr.php';
        $owned_existing = array();
        if (!self::preimage_path($sql_path)) { return self::preimage_error(); }
        $sql_info = Runevel_Private_Preimage_Stream::write($sql_path, 'sql',
            static function (callable $emit) use ($wpdb, &$owned_existing): void {
                $emit("-- Navira schema 2 preimage\nSET NAMES utf8mb4;\n");
                foreach (Runevel_Storage::legacy_table_names() as $key => $table) {
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
                    if ($wpdb->last_error !== '') { throw new RuntimeException('preimage_table_lookup'); }
                    if ($found !== $table) { continue; }
                    if (!Runevel_Database::transactional_table($table)) { throw new RuntimeException('preimage_table_engine'); }
                    $identifier = '`' . str_replace('`', '``', $table) . '`';
                    /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. SHOW CREATE TABLE reads metadata and performs no schema change. */ $created = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
                    if ($wpdb->last_error !== '' || !is_array($created) || !isset($created[1])) { throw new RuntimeException('preimage_schema'); }
                    $emit((string) $created[1] . ";\n"); unset($created);
                    $count = 0;
                    foreach (self::preimage_rows($table) as $row) {
                        $columns = array_map(static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`', array_keys($row));
                        $emit('INSERT INTO ' . $identifier . ' (' . implode(',', $columns) . ') VALUES (');
                        $first = true;
                        foreach ($row as $value) {
                            if (!$first) { $emit(','); } $first = false;
                            if ($value === null) { $emit('NULL'); continue; }
                            $emit("_binary X'"); $value = (string) $value;
                            for ($offset = 0; $offset < strlen($value); $offset += 32768) {
                                $emit(bin2hex(substr($value, $offset, 32768)));
                            }
                            $emit("'");
                        }
                        $emit(");\n"); ++$count; unset($row, $value, $columns);
                    }
                    $owned_existing[$key] = array('table' => $table, 'rows' => $count);
                }
            }, null, true);
        if (is_wp_error($sql_info)) { return $sql_info; }
        $created_files[$sql_path] = $sql_info['file_sha256'];

        $option_placeholders = implode(',', array_fill(0, count(Runevel_Storage::OWNED_OPTIONS), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %i plus one generated %s per closed OWNED_OPTIONS entry; prepare() receives the table and every option value.
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $options = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name,option_value,autoload FROM %i WHERE option_name IN ({$option_placeholders}) ORDER BY option_name ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated structure is one generated %s per closed OWNED_OPTIONS entry; table and every option value are bound by prepare().
            $wpdb->options, ...Runevel_Storage::OWNED_OPTIONS
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($options)) { throw new RuntimeException('preimage_options'); }
        $postmeta_pattern = $wpdb->esc_like(Runevel_Storage::OWNED_POSTMETA_MARKER) . '%';
        $usermeta_pattern = $wpdb->esc_like(Runevel_Storage::OWNED_USERMETA_MARKER) . '%';
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $postmeta = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY post_id ASC,meta_key ASC,meta_id ASC",
            $postmeta_pattern
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($postmeta)) { throw new RuntimeException('preimage_postmeta'); }
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $usermeta = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id,meta_key,meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s ORDER BY user_id ASC,meta_key ASC,umeta_id ASC",
            $usermeta_pattern
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($usermeta)) { throw new RuntimeException('preimage_usermeta'); }
        $plugin_files = array();
        // Current package roots and read-only legacy roots are all part of a migration preimage.
        foreach (array('runevel', 'runevel-pro', 'navira', 'navira-pro') as $plugin_slug) {
            $plugin_dir = trailingslashit(WP_PLUGIN_DIR) . $plugin_slug;
            if (!is_dir($plugin_dir)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile()) {
                    $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($plugin_dir))), '/');
                    $plugin_files[$plugin_slug . '/' . $relative] = hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($plugin_files);
        $foreign = array();
        $foreign_hashes = array();
        /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $foreign_tables = $wpdb->get_col('SHOW TABLES');
        if ($wpdb->last_error !== '' || !is_array($foreign_tables)) { throw new RuntimeException('preimage_foreign_tables'); }
        foreach ($foreign_tables as $table) {
            $table = (string) $table;
            if (in_array($table, Runevel_Storage::legacy_table_names(), true)) {
                continue;
            }
            if (Runevel_Database::is_sqlite()) {
                $checksum = self::sqlite_table_checksum($table);
            } else {
                /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. */ $row = $wpdb->get_row($wpdb->prepare('CHECKSUM TABLE %i', $table), ARRAY_A);
                if ($wpdb->last_error !== '' || !is_array($row) || !array_key_exists('Checksum', $row)) { throw new RuntimeException('preimage_foreign_checksum'); }
                $checksum = (string) ($row['Checksum'] ?? '');
            }
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Live database/schema metadata is required for consistency, ownership or authenticated backup checks; cached metadata or WordPress entity APIs cannot replace this read. SHOW CREATE TABLE reads metadata and performs no schema change. */ $created = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
            if ($wpdb->last_error !== '' || !is_array($created) || !isset($created[1])) { throw new RuntimeException('preimage_foreign_schema'); }
            $schema = (string) $created[1];
            /* phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration/preimage reads and owned writes must reflect current native bytes and row counts for authenticated preservation; cached WordPress objects are not a database preimage. */ $row_count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
            if ($wpdb->last_error !== '' || filter_var($row_count, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0))) === false) { throw new RuntimeException('preimage_foreign_count'); }
            $row_count = (int) $row_count;
            $binding = array('table' => $table, 'schema_sha256' => hash('sha256', $schema), 'row_count' => $row_count, 'database_checksum' => $checksum);
            $foreign[$table] = $checksum;
            $foreign_hashes[$table] = array_merge($binding, array(
                'binding_sha256' => hash('sha256', (string) wp_json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            ));
        }
        ksort($foreign);
        ksort($foreign_hashes);
        $manifest = array(
            'schema' => 'navira.migration-002.preimage.v1',
            'created_at' => gmdate('c'),
            'owned_tables' => $owned_existing,
            'own_options' => $options,
            'own_postmeta' => $postmeta,
            'own_usermeta' => $usermeta,
            'plugin_files' => $plugin_files,
            'foreign_table_checksums' => $foreign,
            'foreign_table_hashes' => $foreign_hashes,
        );
        $json = wp_json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json) || !self::preimage_path($manifest_path)) { return self::preimage_error(); }
        $manifest_info = Runevel_Private_Preimage_Stream::write($manifest_path, 'json',
            static function (callable $emit) use ($json): void { $emit($json . "\n"); });
        if (is_wp_error($manifest_info)) { return $manifest_info; }
        $created_files[$manifest_path] = $manifest_info['file_sha256'];
        return array(
            'sql_path' => $sql_path,
            'sql_sha256' => $sql_info['file_sha256'],
            'sql_plain_sha256' => $sql_info['plain_sha256'],
            'manifest_path' => $manifest_path,
            'manifest_sha256' => $manifest_info['file_sha256'],
            'manifest_plain_sha256' => $manifest_info['plain_sha256'],
            'encoding' => Runevel_Private_Preimage_Stream::ENCODING,
            'owned_table_count' => count($owned_existing),
            'option_count' => count($options),
            'postmeta_count' => count($postmeta),
            'usermeta_count' => count($usermeta),
            'plugin_file_count' => count($plugin_files),
            'foreign_table_count' => count($foreign),
        );
    }

    /** @param array<string,mixed> $journal */
    private static function store_journal(array $journal): void
    {
        $journal['updated_at'] = gmdate('c');
        self::store_nonautoload_option(Runevel_Client_Options::name(self::JOURNAL_OPTION), $journal);
    }

    /** @param mixed $value */
    private static function store_nonautoload_option(string $name, $value): void
    {
        if (get_option($name, null) === null) {
            add_option($name, $value, '', 'no');
        } else {
            update_option($name, $value, false);
        }
    }
}
