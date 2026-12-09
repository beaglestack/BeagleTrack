<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');

$languages = [];
foreach (glob(__DIR__ . '/*.json') ?: [] as $file) {
    $code = pathinfo($file, PATHINFO_FILENAME);
    if (count($languages) === 100) break;
    if (is_link($file) || !is_file($file) || !preg_match('/\A[a-z]{2,3}(?:-[a-zA-Z0-9]{2,8}){0,3}\z/D', $code)) {
        continue;
    }
    $data = @file_get_contents($file, false, null, 0, 131073);
    if ($data === false || strlen($data) > 131072) continue;
    $pack = json_decode($data, true, 5);
    $label = $pack['label'] ?? null;
    if (!is_string($label) || trim($label) === '' || strlen($label) > 120 || !is_array($pack['messages'] ?? null)) {
        continue;
    }
    $languages[] = ['code' => $code, 'label' => trim($label), 'sha256' => hash('sha256', $data)];
}

echo json_encode(['version' => 1, 'languages' => $languages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
