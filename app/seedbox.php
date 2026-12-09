<?php
declare(strict_types=1);

function seedboxOrigin(mixed $value): string
{
    $url = is_string($value) ? trim($value) : '';
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || !in_array($parts['path'] ?? '', ['', '/'], true) || str_contains($url, chr(92))) {
        throw new AppError('Inserisci l’indirizzo della WebUI senza percorsi, per esempio http://192.168.1.20:8080.');
    }
    $host = strtolower($parts['host'] ?? '');
    $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) {
        throw new AppError('Porta SeedBox non valida.');
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $packed = inet_pton($host);
        $private = ord($packed[0]) === 10
            || (ord($packed[0]) === 172 && (ord($packed[1]) & 240) === 16)
            || (ord($packed[0]) === 192 && ord($packed[1]) === 168);
        if (!$private && ($parts['scheme'] !== 'https' || !publicIp($host))) {
            throw new AppError('La SeedBox richiede un IPv4 LAN privato oppure un’origine HTTPS pubblica.');
        }
    } else {
        endpointHost('https://' . $host);
        if ($parts['scheme'] !== 'https') {
            throw new AppError('Per HTTP usa l’indirizzo IPv4 privato della SeedBox.');
        }
    }
    $defaultPort = $parts['scheme'] === 'https' ? 443 : 80;
    return $parts['scheme'] . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
}

function configuredSeedboxOrigin(mixed $value): string
{
    $origin = seedboxOrigin($value);
    $restrictedOrigins = array_filter(array_map('trim', explode(',', setting('APP_ALLOWED_SEEDBOX_ORIGINS'))));
    if ($restrictedOrigins !== [] && !in_array($origin, array_map('seedboxOrigin', $restrictedOrigins), true)) {
        throw new AppError('Questa installazione limita gli indirizzi SeedBox. Usa un indirizzo autorizzato.', 403);
    }
    return $origin;
}

function seedboxStatus(PDO $db): array
{
    return $db->query('SELECT origin, client, username FROM seedbox WHERE id=1')->fetch(PDO::FETCH_ASSOC)
        ?: ['origin' => null, 'client' => 'qbittorrent', 'username' => null];
}

function saveSeedbox(PDO $db, array $input): array
{
    if (($input['remove'] ?? false) === true) {
        $db->exec('DELETE FROM seedbox WHERE id=1');
        return seedboxStatus($db);
    }
    $origin = configuredSeedboxOrigin($input['origin'] ?? null);
    $client = $input['client'] ?? 'qbittorrent';
    if (!in_array($client, ['qbittorrent', 'transmission', 'deluge'], true)) {
        throw new AppError('Seleziona un client SeedBox supportato.');
    }
    $username = $client === 'transmission' ? cleanText($input['username'] ?? null, 100, 'Nome utente RPC') : null;
    if ($username !== null && str_contains($username, ':')) {
        throw new AppError('Il nome utente RPC non può contenere due punti.');
    }
    return atomic($db, function () use ($db, $input, $origin, $client, $username): array {
        $row = $db->query('SELECT * FROM seedbox WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $key = $input['api_key'] ?? '';
        if ($key === '' && $row && $row['origin'] === $origin && $row['client'] === $client && $row['username'] === $username) {
            return seedboxStatus($db);
        }
        if (!is_string($key) || strlen($key) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $key) || !preg_match('//u', $key)) {
            throw new AppError('Credenziale SeedBox non valida.');
        }
        if ($client === 'qbittorrent' && !preg_match('/\Aqbt_[A-Za-z0-9]{28}\z/D', $key)) {
            throw new AppError('Inserisci la chiave API della WebUI qBittorrent 5.2 o successiva.');
        }
        if ($client === 'deluge' && $key === '') {
            throw new AppError('Inserisci la password della WebUI Deluge.');
        }
        if ($client === 'transmission' && (($username === null) !== ($key === ''))) {
            throw new AppError('Inserisci sia nome utente sia password RPC, oppure lascia entrambi vuoti.');
        }
        query($db, 'INSERT INTO seedbox (id,origin,secret,client,username) VALUES (1,?,?,?,?)
            ON CONFLICT(id) DO UPDATE SET origin=excluded.origin,secret=excluded.secret,client=excluded.client,username=excluded.username',
            [$origin, encryptSecret($key), $client, $username]);
        return seedboxStatus($db);
    });
}

function seedboxHttp(string $origin, string $path, array $headers, ?array $payload, int $limit): array
{
    $parts = parse_url($origin);
    $host = $parts['host'];
    $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
    $response = '';
    $responseHeaders = [];
    $handle = curl_init($origin . $path);
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $options = [
        CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
        CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS', CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
        CURLOPT_USERAGENT => BEAGLETRACK_AGENT,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
            $parts = explode(':', $line, 2);
            $name = strtolower($parts[0]);
            if (isset($parts[1]) && in_array($name, ['x-transmission-session-id', 'x-transmission-rpc-version', 'set-cookie'], true)) {
                $responseHeaders[$name][] = trim($parts[1]);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, $limit): int {
            if (strlen($response) + strlen($chunk) > $limit) return 0;
            $response .= $chunk;
            return strlen($chunk);
        },
    ];
    if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . publicDnsAddress($host)];
    }
    curl_setopt_array($handle, $options);
    if (curl_exec($handle) === false) {
        throw new AppError('Connessione alla SeedBox fallita, scaduta o risposta troppo grande.', 502);
    }
    return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $responseHeaders, json_decode($response, true, 32)];
}

function seedboxHttpJson(int $status, mixed $data): array
{
    if ($status !== 200) {
        throw new AppError(tr('La WebUI ha risposto con HTTP {status}. Verifica indirizzo e credenziali.',
            ['{status}'=>(string) $status]), 502);
    }
    if (!is_array($data)) {
        throw new AppError('La WebUI non ha restituito una risposta JSON compatibile.', 502);
    }
    return $data;
}

function requestSeedbox(string $origin, string $credential, bool $summary, string $client = 'qbittorrent', ?string $username = null): array
{
    $http = static fn(string $path, array $headers, ?array $payload = null, int $limit = 8388608): array =>
        seedboxHttp($origin, $path, $headers, $payload, $limit);
    if ($client === 'transmission') return transmissionSeedbox($http, $credential, $username, $summary);
    if ($client === 'deluge') return delugeSeedbox($http, $credential, $summary);
    [$status, , $data] = $http($summary ? '/api/v2/transfer/info' : '/api/v2/sync/maindata?rid=0',
        [bearerHeader($credential)], null, $summary ? 65536 : 8388608);
    return seedboxHttpJson($status, $data);
}

function seedboxHost(mixed $url): ?string
{
    $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
    return is_string($host) && $host !== '' ? rtrim(strtolower($host), '.') : null;
}

function seedboxMetric(mixed $value, bool $decimal = false): int|float|null
{
    if (!is_int($value) && !is_float($value) && !is_numeric($value)) {
        return null;
    }
    $number = (float) $value;
    if (!is_finite($number) || $number < 0 || $number > 9007199254740991) {
        return null;
    }
    return $decimal ? $number : (int) $number;
}

function seedboxTrackerIndex(array $trackers): array
{
    $byHost = $labels = [];
    foreach ($trackers as $tracker) {
        $id = (int) ($tracker['id'] ?? 0);
        $labels[$id] = $tracker['name'] ?? '';
        $site = seedboxHost($tracker['url'] ?? null);
        $hosts = array_filter(array_map('trim', explode(',', $tracker['announce_hosts'] ?? '')));
        if ($site !== null) $hosts[] = preg_replace('/^www\./', '', $site);
        foreach (array_unique($hosts) as $host) $byHost[$host][$id] = true;
    }
    return [$byHost, $labels];
}

function seedboxHostMatches(?string $host, array $byHost): array
{
    $ids = [];
    while ($host !== null) {
        $ids += $byHost[$host] ?? [];
        $dot = strpos($host, '.');
        $host = $dot === false ? null : substr($host, $dot + 1);
    }
    return $ids;
}

function normalizeSeedbox(array $data, ?array $tracker = null, ?array $catalog = null): array
{
    [$byHost, $labels] = seedboxTrackerIndex($tracker === null ? ($catalog ?? []) : [$tracker]);
    $trackedHashes = [];
    foreach (($data['trackers'] ?? []) as $announce => $hashes) {
        if (!is_array($hashes)) continue;
        $matches = seedboxHostMatches(seedboxHost($announce), $byHost);
        if ($matches === []) continue;
        foreach ($hashes as $hash) {
            if (is_string($hash)) $trackedHashes[$hash] = ($trackedHashes[$hash] ?? []) + $matches;
        }
    }
    $totals = ['total' => 0, 'seeding' => 0, 'downloading' => 0, 'paused' => 0, 'errors' => 0];
    $rows = [];
    foreach (($data['torrents'] ?? []) as $hash => $torrent) {
        if (!is_array($torrent) || !is_string($torrent['name'] ?? null)) continue;
        $matches = ($trackedHashes[$hash] ?? []) + seedboxHostMatches(seedboxHost($torrent['tracker'] ?? null), $byHost);
        if ($tracker !== null && $matches === []) continue;
        $state = is_string($torrent['state'] ?? null) && preg_match('/\A[a-zA-Z]{1,32}\z/D', $torrent['state'])
            ? $torrent['state'] : '';
        $totals['total']++;
        $group = match ($state) {
            'uploading', 'stalledUP', 'queuedUP', 'forcedUP' => 'seeding',
            'downloading', 'stalledDL', 'queuedDL', 'forcedDL', 'metaDL', 'forcedMetaDL' => 'downloading',
            'pausedUP', 'pausedDL', 'stoppedUP', 'stoppedDL' => 'paused',
            'error', 'missingFiles' => 'errors',
            default => null,
        };
        if ($group !== null) $totals[$group]++;
        if ($catalog !== null || count($rows) < 500) {
            $progress = seedboxMetric($torrent['progress'] ?? null, true);
            $rows[] = ['name' => substr($torrent['name'], 0, 1000), 'state' => $state,
                'progress' => $progress !== null && $progress <= 1 ? $progress : null,
                'size' => seedboxMetric($torrent['size'] ?? null), 'upload_speed' => seedboxMetric($torrent['upspeed'] ?? null),
                'download_speed' => seedboxMetric($torrent['dlspeed'] ?? null), 'ratio' => seedboxMetric($torrent['ratio'] ?? null, true),
                'tracker_ids' => array_keys($matches)];
        }
    }
    $state = [];
    foreach (['dl_info_speed', 'up_info_speed', 'dl_info_data', 'up_info_data', 'free_space_on_disk', 'global_ratio'] as $field) {
        $state[$field] = seedboxMetric($data['server_state'][$field] ?? null, $field === 'global_ratio');
    }
    return ['totals' => $totals, 'state' => $tracker === null ? $state : [], 'torrents' => $rows,
        'trackers' => $catalog === null ? [] : array_map(
            static fn(int $id): array => ['id'=>$id, 'name'=>$labels[$id]], array_keys($labels))];
}

function fetchSeedbox(PDO $db, bool $summary, ?callable $transport = null): ?array
{
    $row = $db->query('SELECT * FROM seedbox WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $origin = configuredSeedboxOrigin($row['origin']);
    if (!takeRate($db, 'seedbox', 6, 60)) {
        throw new AppError('Attendi prima di aggiornare di nuovo la SeedBox.', 429);
    }
    return ($transport ?? requestSeedbox(...))($origin, decryptSecret($row['secret']) ?? '', $summary, $row['client'], $row['username']);
}

function seedboxSummary(PDO $db, ?callable $transport = null): array
{
    $data = fetchSeedbox($db, true, $transport);
    if ($data === null) return ['configured' => false];

    $upload = seedboxMetric($data['up_info_speed'] ?? null);
    $download = seedboxMetric($data['dl_info_speed'] ?? null);
    if ($upload === null || $download === null) {
        throw new AppError('La WebUI non ha restituito le velocità di trasferimento.', 502);
    }
    return ['configured' => true, 'upload_speed' => $upload, 'download_speed' => $download];
}

function seedboxData(PDO $db, ?array $tracker = null, ?callable $transport = null, bool $browser = false): array
{
    $data = fetchSeedbox($db, false, $transport);
    if ($data === null) return ['configured' => false];
    if (!is_array($data['server_state'] ?? null) || (isset($data['torrents']) && !is_array($data['torrents']))) {
        throw new AppError('La WebUI non ha restituito un riepilogo qBittorrent compatibile.', 502);
    }
    $catalog = $browser ? publishedTrackerRows($db, $db->query(
        'SELECT id,name,url,announce_hosts,preset_id FROM trackers ORDER BY name COLLATE NOCASE,id')->fetchAll(PDO::FETCH_ASSOC)) : null;
    return ['configured' => true] + normalizeSeedbox($data, $tracker, $catalog);
}
