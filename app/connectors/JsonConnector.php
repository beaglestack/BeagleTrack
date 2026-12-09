<?php
declare(strict_types=1);

final class JsonConnector implements TrackerConnector
{
    public function request(array $config, ?string $credential): array
    {
        $headers = match ($config['auth']) {
            'none' => [],
            'bearer' => [bearerHeader($credential)],
            'cookie' => [cookieHeader($config['cookie'], $credential)],
        };
        return [$config['endpoint'], $headers];
    }

    public function read(array $json, array $config): array
    {
        $stats = [];
        foreach ($config['map'] as $field => $path) {
            $value = $json;
            foreach (explode('.', $path) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }
            if ($value !== null) {
                $stats[$field] = in_array($field, ['uploaded', 'downloaded'], true)
                    ? normalizeConnectorVolume($value) : $value;
            }
        }
        if (($stats['ratio'] ?? null) === '∞' && isset($stats['uploaded'])
            && in_array($stats['downloaded'] ?? null, [0, 0.0, '0'], true)) {
            unset($stats['ratio']);
        }
        $details = array_intersect_key($stats, TRACKER_DETAIL_LABELS);
        return array_diff_key($stats, $details) + ['account_details' => $details];
    }
}

function jsonConnectorConfig(mixed $config): array
{
    if (!is_array($config) || !is_string($config['endpoint'] ?? null) || strlen($config['endpoint']) > 1024) {
        throw new AppError('Inserisci l’endpoint HTTPS documentato.');
    }
    $endpoint = $config['endpoint'];
    endpointHost($endpoint);
    $auth = $config['auth'] ?? 'none';
    $cookie = $auth === 'cookie' ? ($config['cookie'] ?? null) : null;
    if (!in_array($auth, ['none', 'bearer', 'cookie'], true)
        || ($auth === 'cookie' && (!is_string($cookie) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $cookie)))) {
        throw new AppError('Autenticazione API non valida.');
    }
    if (!is_array($config['map'] ?? null) || $config['map'] === []) {
        throw new AppError('Configura almeno un campo restituito dall’API.');
    }
    $map = [];
    foreach ([...ACCOUNT_STATS, ...array_keys(TRACKER_DETAIL_LABELS)] as $field) {
        if (!array_key_exists($field, $config['map'])) {
            continue;
        }
        $path = $config['map'][$field];
        if (!is_string($path) || strlen($path) > 160 || !preg_match('/^[\w-]+(?:\.[\w-]+)*$/D', $path)) {
            throw new AppError('Percorso JSON non valido: ' . $field . '.');
        }
        $map[$field] = $path;
    }
    if ($map === []) {
        throw new AppError('Configura almeno un campo supportato.');
    }
    return compact('endpoint', 'auth', 'cookie', 'map');
}
