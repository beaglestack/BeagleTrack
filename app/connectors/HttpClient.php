<?php
declare(strict_types=1);

function bearerHeader(?string $value): string
{
    if ($value === null || !preg_match('~^[a-zA-Z0-9._+/=-]+$~D', $value)) {
        throw new AppError('Inserisci un token Bearer valido.');
    }
    return 'Authorization: Bearer ' . $value;
}

function cookieHeader(string $name, ?string $value): string
{
    if ($value === null || !preg_match('/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]+$/D', $value)) {
        throw new AppError('Inserisci il solo valore del cookie di sessione.');
    }
    return 'Cookie: ' . $name . '=' . $value;
}

function endpointHost(string $url): string
{
    $parts = parse_url($url);
    $host = strtolower($parts['host'] ?? '');
    if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || ($parts['port'] ?? 443) !== 443 || str_contains($url, chr(92))
        || strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D', $host)) {
        throw new AppError('L’API richiede un nome DNS pubblico e HTTPS sulla porta 443.');
    }
    return $host;
}

function publicIp(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
        return false;
    }
    if (str_contains($ip, ':')) {
        $packed = inet_pton($ip);
        return (ord($packed[0]) & 0xE0) === 0x20
            && !str_starts_with($packed, hex2bin('2002'))
            && !str_starts_with($packed, hex2bin('20010000'));
    }
    return ord(inet_pton($ip)[0]) < 224;
}

function publicDnsAddress(string $host): string
{
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $ips = array_values(array_filter(array_map(static fn(array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records ?: [])));
    if (!$ips) {
        throw new AppError('Impossibile risolvere l’host API.', 502);
    }
    foreach ($ips as $ip) {
        if (!publicIp($ip)) {
            throw new AppError('La risoluzione DNS contiene un indirizzo non pubblico.');
        }
    }
    // Prefer IPv4 where both families are available.
    foreach ($ips as $ip) {
        if (!str_contains($ip, ':')) {
            return $ip;
        }
    }
    return '[' . $ips[0] . ']';
}

function requestJson(string $url, string $host, array $headers, ?string $body = null): array
{
    $ip = publicDnsAddress($host);
    $response = '';
    $curl = curl_init($url);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS_STR => 'HTTPS',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RESOLVE => [$host . ':443:' . $ip],
        CURLOPT_USERAGENT => BEAGLETRACK_AGENT,
        CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > 262144) {
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $result = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($result === false) {
        throw new AppError('Connessione API fallita, scaduta o risposta troppo grande.');
    }
    if ($code === 429) {
        throw new AppError('Limite imposto dal tracker. Riprova tra almeno cinque minuti.', 429);
    }
    if ($code !== 200) {
        throw new AppError('L’API ha restituito HTTP ' . (int) $code . '. Verifica endpoint e credenziale.');
    }
    try {
        $json = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new AppError('L’API non ha restituito JSON valido.');
    }
    if (!is_array($json)) {
        throw new AppError('La risposta JSON non contiene statistiche.');
    }
    return $json;
}
