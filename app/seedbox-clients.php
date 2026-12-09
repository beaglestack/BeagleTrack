<?php
declare(strict_types=1);

function transmissionSeedbox(callable $http, string $password, ?string $username, bool $summary): array
{
    $headers = $username === null ? [] : ['Authorization: Basic ' . base64_encode($username . ':' . $password)];
    $modern = false;
    $call = static function (string $method, array $legacy = [], array $current = []) use ($http, &$headers, &$modern): array {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $payload = $modern
                ? ['jsonrpc'=>'2.0', 'id'=>1, 'method'=>str_replace('-', '_', $method), 'params'=>(object) $current]
                : ['method'=>$method, 'arguments'=>(object) $legacy, 'tag'=>1];
            [$status, $received, $body] = $http('/transmission/rpc', $headers, $payload, $method === 'torrent-get' ? 8388608 : 65536);
            if ($status !== 409) {
                $response = seedboxHttpJson($status, $body);
                $result = (($response['result'] ?? null) === 'success') ? ($response['arguments'] ?? null) : ($response['result'] ?? null);
                if (!is_array($result)) throw new AppError('Transmission non ha restituito le statistiche RPC.', 502);
                return $result;
            }
            $session = $received['x-transmission-session-id'][0] ?? '';
            if (!preg_match('/\A[\x21-\x7e]{1,256}\z/D', $session)) break;
            $headers = array_values(array_filter($headers, static fn(string $header): bool => !str_starts_with($header, 'X-Transmission-Session-Id:')));
            $headers[] = 'X-Transmission-Session-Id: ' . $session;
            $version = $received['x-transmission-rpc-version'][0] ?? '';
            $modern = preg_match('/\A\d+\.\d+\.\d+\z/', $version) && version_compare($version, '6.0.0', '>=');
        }
        throw new AppError('Impossibile iniziare la sessione RPC Transmission.', 502);
    };

    $stats = $call('session-stats');
    $current = $stats['current_stats'] ?? $stats['current-stats'] ?? [];
    $state = [
        'up_info_speed'=>$stats['upload_speed'] ?? $stats['uploadSpeed'] ?? null,
        'dl_info_speed'=>$stats['download_speed'] ?? $stats['downloadSpeed'] ?? null,
        'up_info_data'=>$current['uploaded_bytes'] ?? $current['uploadedBytes'] ?? null,
        'dl_info_data'=>$current['downloaded_bytes'] ?? $current['downloadedBytes'] ?? null,
    ];
    if ($summary) return $state;
    $legacy = ['name', 'status', 'error', 'percentDone', 'totalSize', 'rateUpload', 'rateDownload', 'uploadRatio', 'trackers'];
    $current = ['name', 'status', 'error', 'percent_done', 'total_size', 'rate_upload', 'rate_download', 'upload_ratio', 'trackers'];
    $result = $call('torrent-get', ['fields'=>$legacy], ['fields'=>$current]);
    $torrents = $result['torrents'] ?? null;
    if (!is_array($torrents)) throw new AppError('Transmission non ha restituito l’elenco dei torrent.', 502);
    $overview = ['server_state'=>$state, 'torrents'=>[], 'trackers'=>[]];
    foreach ($torrents as $i => $torrent) {
        if (!is_array($torrent)) continue;
        $id = 'transmission-' . $i;
        $status = (int) ($torrent['error'] ?? 0) !== 0 ? 'error' : match ($torrent['status'] ?? null) {
            0 => 'stoppedDL', 1, 2 => 'checkingDL', 3 => 'queuedDL', 4 => 'downloading',
            5 => 'queuedUP', 6 => 'uploading', default => 'unknown',
        };
        $overview['torrents'][$id] = ['name'=>$torrent['name'] ?? null, 'state'=>$status,
            'progress'=>$torrent['percent_done'] ?? $torrent['percentDone'] ?? null,
            'size'=>$torrent['total_size'] ?? $torrent['totalSize'] ?? null,
            'upspeed'=>$torrent['rate_upload'] ?? $torrent['rateUpload'] ?? null,
            'dlspeed'=>$torrent['rate_download'] ?? $torrent['rateDownload'] ?? null,
            'ratio'=>$torrent['upload_ratio'] ?? $torrent['uploadRatio'] ?? null];
        foreach (is_array($torrent['trackers'] ?? null) ? $torrent['trackers'] : [] as $tracker) {
            if (is_string($tracker['announce'] ?? null)) $overview['trackers'][$tracker['announce']][] = $id;
        }
    }
    return $overview;
}

function delugeSeedbox(callable $http, string $password, bool $summary): array
{
    $call = static function (string $method, array $params = [], array $headers = [], int $limit = 65536) use ($http): array {
        [$status, $received, $body] = $http('/json', $headers, ['method'=>$method, 'params'=>$params, 'id'=>1], $limit);
        $response = seedboxHttpJson($status, $body);
        if (!empty($response['error'])) throw new AppError('La WebUI Deluge ha rifiutato la richiesta.', 502);
        return [$response['result'] ?? null, $received];
    };

    [$loggedIn, $responseHeaders] = $call('auth.login', [$password]);
    $headers = [];
    foreach ($responseHeaders['set-cookie'] ?? [] as $cookie) {
        if (preg_match('/\A_session_id=([a-zA-Z0-9._%+=-]{1,512})(?:;|$)/', $cookie, $match)) {
            $headers = [cookieHeader('_session_id', $match[1])];
            break;
        }
    }
    if (!$loggedIn || !$headers) throw new AppError('Accesso alla WebUI Deluge fallito. Verifica la password.', 502);

    try {
        if ($summary) {
            [$stats] = $call('core.get_session_status', [['payload_upload_rate', 'payload_download_rate']], $headers);
            return ['up_info_speed'=>$stats['payload_upload_rate'] ?? null, 'dl_info_speed'=>$stats['payload_download_rate'] ?? null];
        }
        [$data] = $call('web.update_ui', [[
            'name', 'state', 'progress', 'total_size', 'upload_payload_rate', 'download_payload_rate', 'ratio', 'trackers',
        ], (object) []], $headers, 8388608);
        if (($data['connected'] ?? null) !== true || !is_array($data['torrents'] ?? null)) {
            throw new AppError('Collega la WebUI Deluge al suo demone prima di leggere i torrent.', 502);
        }
    } finally {
        try {
            $call('auth.delete_session', [], $headers);
        } catch (AppError) {
            // Deluge expires sessions for which logout fails.
        }
    }

    $stats = $data['stats'] ?? [];
    $overview = ['server_state'=>['up_info_speed'=>$stats['upload_rate'] ?? null,
        'dl_info_speed'=>$stats['download_rate'] ?? null, 'free_space_on_disk'=>$stats['free_space'] ?? null],
        'torrents'=>[], 'trackers'=>[]];
    foreach ($data['torrents'] as $id => $torrent) {
        if (!is_array($torrent)) continue;
        $status = match ($torrent['state'] ?? null) {
            'Seeding' => 'uploading', 'Downloading' => 'downloading', 'Paused' => 'pausedDL', 'Error' => 'error',
            'Queued' => seedboxMetric($torrent['progress'] ?? null, true) === 100.0 ? 'queuedUP' : 'queuedDL',
            'Checking' => 'checkingDL', 'Moving' => 'moving', default => 'unknown',
        };
        $progress = seedboxMetric($torrent['progress'] ?? null, true);
        $overview['torrents'][$id] = ['name'=>$torrent['name'] ?? null, 'state'=>$status,
            'progress'=>$progress === null ? null : $progress / 100, 'size'=>$torrent['total_size'] ?? null,
            'upspeed'=>$torrent['upload_payload_rate'] ?? null, 'dlspeed'=>$torrent['download_payload_rate'] ?? null,
            'ratio'=>$torrent['ratio'] ?? null];
        foreach (is_array($torrent['trackers'] ?? null) ? $torrent['trackers'] : [] as $tracker) {
            if (is_string($tracker['url'] ?? null)) $overview['trackers'][$tracker['url']][] = $id;
        }
    }
    return $overview;
}
