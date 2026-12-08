<?php
/** Bundled HTML5 dependencies, isolated from other plugins. */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

spl_autoload_register(static function (string $class): void {
    $prefixes = array(
        'Runevel\\Vendor\\Html5\\MensBeam\\HTML\\' => 'mensbeam/html-parser/',
        'Runevel\\Vendor\\Html5\\MensBeam\\Intl\\' => 'mensbeam/intl/',
        'Runevel\\Vendor\\Html5\\MensBeam\\Mime\\' => 'mensbeam/mimesniff/',
        'Runevel\\Vendor\\Html5\\Psr\\Http\\Message\\' => 'psr/http-message/',
    );
    foreach ($prefixes as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) { continue; }
        $relative = substr($class, strlen($prefix));
        if (!preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative)) { return; }
        $path = __DIR__ . '/' . $directory . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) { require_once $path; }
        return;
    }
});
require_once __DIR__ . '/mensbeam/html-parser/Parser/ctype.php';
require_once __DIR__ . '/mensbeam/html-parser/Parser/Token.php';
