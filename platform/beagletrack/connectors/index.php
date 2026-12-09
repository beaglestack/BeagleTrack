<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Link: <./LICENSE>; rel="license", <./README.md>; rel="describedby"');

$presets = [];
try {
    foreach (glob(__DIR__ . '/*.json') ?: [] as $file) {
        $id = pathinfo($file, PATHINFO_FILENAME);
        $data = is_file($file) && !is_link($file) ? @file_get_contents($file, false, null, 0, 16385) : false;
        if ($data === false || strlen($data) > 16384 || count($presets) >= 500) {
            throw new RuntimeException('Invalid catalog');
        }
        $preset = json_decode($data, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($preset) || !in_array($preset['version'] ?? null, [1, 2], true) || ($preset['id'] ?? null) !== $id
            || !preg_match('/\A[a-z0-9][a-z0-9-]{0,47}\z/', $id)
            || !in_array($preset['connector'] ?? null, ['unit3d', 'json', 'catalog-api', 'mam', 'recipe'], true)) {
            throw new RuntimeException('Invalid preset');
        }
        $presets[] = $preset;
    }
    echo json_encode(['version'=>1, 'presets'=>$presets], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (RuntimeException | JsonException) {
    http_response_code(503);
    echo '{"error":"Catalog unavailable"}';
}
