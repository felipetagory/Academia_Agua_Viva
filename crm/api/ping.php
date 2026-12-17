<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

echo json_encode([
    'ok' => true,
    'php_version' => PHP_VERSION,
    'curl' => extension_loaded('curl'),
    'openssl' => extension_loaded('openssl'),
    'json' => extension_loaded('json'),
    'config_exists' => file_exists(__DIR__ . '/config.php'),
    'server_time' => date('c'),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
