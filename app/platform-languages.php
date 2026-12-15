<?php
declare(strict_types=1);

const PLATFORM_LANGUAGE_HOST = 'www.beaglestack.com';
const PLATFORM_LANGUAGE_PATH = '/beagletrack/languages/';
const PLATFORM_LANGUAGE_INTERVAL = 60;

function requestPlatformLanguageFile(string $filename): ?string
{
    if (!in_array($filename, ['index.php', 'index.json'], true)
        && (!str_ends_with($filename, '.json') || !validLanguageCode(substr($filename, 0, -5)))) {
        return null;
    }
    return requestPlatformFile(PLATFORM_LANGUAGE_PATH, $filename, LANGUAGE_FILE_LIMIT);
}

function requestPlatformFile(string $directory, string $filename, int $limit, array $parameters = [], int $timeout = 3): ?string
{
    $host = PLATFORM_LANGUAGE_HOST;
    $queryString = $parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    $curl = curl_init('https://' . $host . $directory . $filename . $queryString);
    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS_STR => 'HTTPS', CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RESOLVE => [$host . ':443:' . publicDnsAddress($host)],
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cache-Control: no-cache'], CURLOPT_USERAGENT => BEAGLETRACK_AGENT,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
            if (strlen($body) + strlen($chunk) > $limit) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    return curl_exec($curl) !== false && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 ? $body : null;
}

function platformLanguageCache(PDO $db, string $key): array
{
    return query($db, 'SELECT revision,data FROM platform_language_cache WHERE cache_key=?', [$key])->fetch(PDO::FETCH_ASSOC) ?: [];
}

function claimPlatformLanguageUpdate(PDO $db, string $key): bool
{
    $now = time();
    return query($db, 'INSERT INTO platform_language_cache(cache_key,checked_at) VALUES(?,?)
        ON CONFLICT(cache_key) DO UPDATE SET checked_at=excluded.checked_at
        WHERE platform_language_cache.checked_at<=?', [$key, $now, $now - PLATFORM_LANGUAGE_INTERVAL])->rowCount() > 0;
}

function platformLanguageCatalog(PDO $db, bool $refresh = false, ?callable $transport = null): array
{
    if (setting('APP_LANGUAGE_PLATFORM', '1') === '0') return [];
    if ($refresh && claimPlatformLanguageUpdate($db, 'catalog')) {
        $fetch = $transport ?? requestPlatformLanguageFile(...);
        try {
            foreach (['index.php', 'index.json'] as $filename) {
                $raw = $fetch($filename);
                $manifest = $raw === null ? null : json_decode($raw, true, 6);
                $items = $manifest['languages'] ?? null;
                if (($manifest['version'] ?? null) !== 1 || !is_array($items) || !array_is_list($items) || count($items) > 100) {
                    continue;
                }
                $catalog = [];
                foreach ($items as $item) {
                    $code = $item['code'] ?? null;
                    $label = $item['label'] ?? null;
                    $hash = $item['sha256'] ?? null;
                    if (!is_string($code) || !validLanguageCode($code) || !validLanguageLabel($label)
                        || !is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash) || isset($catalog[$code])) {
                        continue 2;
                    }
                    $catalog[$code] = ['label' => $label, 'sha256' => $hash];
                }
                query($db, 'UPDATE platform_language_cache SET data=? WHERE cache_key=?',
                    [json_encode($catalog, JSON_THROW_ON_ERROR), 'catalog']);
                break;
            }
        } catch (AppError) {
            // Keep the last complete catalog when the platform is unavailable.
        }
    }
    return json_decode(platformLanguageCache($db, 'catalog')['data'] ?? '{}', true, 6) ?: [];
}

function platformLanguagePack(PDO $db, string $code, array $metadata, bool $refresh, ?callable $transport = null): ?array
{
    $key = 'lang:' . $code;
    $cached = platformLanguageCache($db, $key);
    if ($refresh && ($cached['revision'] ?? null) !== $metadata['sha256'] && claimPlatformLanguageUpdate($db, $key)) {
        try {
            $raw = ($transport ?? requestPlatformLanguageFile(...))($code . '.json');
            $pack = $raw !== null && hash_equals($metadata['sha256'], hash('sha256', $raw)) ? decodeLanguage($raw) : null;
            if ($pack !== null) {
                query($db, 'UPDATE platform_language_cache SET revision=?, data=? WHERE cache_key=?',
                    [$metadata['sha256'], json_encode($pack, JSON_THROW_ON_ERROR), $key]);
                return $pack;
            }
        } catch (AppError) {
            // Keep the previously validated file while the platform is unavailable.
        }
        $cached = platformLanguageCache($db, $key);
    }
    return isset($cached['data']) ? decodeLanguage($cached['data']) : null;
}
