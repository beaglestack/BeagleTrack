<?php
declare(strict_types=1);

function trackerProbeOrigin(?string $url): ?array
{
    $parts = $url === null ? false : parse_url($url);
    if (!$parts || !isset($parts['host'], $parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) return null;
    $scheme = strtolower($parts['scheme']);
    $port = ['http' => 80, 'https' => 443][$scheme] ?? null;
    if ($port === null || ($parts['port'] ?? $port) !== $port) return null;
    try {
        $host = endpointHost('https://' . $parts['host']);
    } catch (AppError) {
        return null;
    }
    return [$scheme . '://' . $host . '/', $host, $port];
}

function probeTrackerAvailability(string $origin, string $host, int $port): ?string
{
    try {
        $ip = publicDnsAddress($host);
    } catch (AppError $error) {
        // An address rejected by outbound validation is unverified.
        return $error->status === 502 ? 'offline' : null;
    }
    $curl = curl_init($origin);
    curl_setopt_array($curl, [
        CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],
        CURLOPT_USERAGENT => BEAGLETRACK_AGENT,
    ]);
    $result = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return $result !== false && $status >= 200 && $status < 500 ? 'online' : 'offline';
}

function dueAvailabilityIds(PDO $db): array
{
    $rows = query($db, 'SELECT id,preset_id FROM trackers WHERE url IS NOT NULL AND COALESCE(availability_checked_at,0)<=CAST(? AS INTEGER)
        ORDER BY COALESCE(availability_checked_at,0),id', [time() - 1800])->fetchAll(PDO::FETCH_ASSOC);
    return array_slice(array_column(publishedTrackerRows($db, $rows), 'id'), 0, 20);
}

function refreshTrackerAvailability(PDO $db, int $id, ?callable $probe = null): array
{
    $row = requirePublishedTracker($db, record($db, $id));
    $now = time();
    $reserved = query($db, 'UPDATE trackers SET availability_checked_at=? WHERE id=? AND url IS ?
        AND COALESCE(availability_checked_at,0)<=CAST(? AS INTEGER)', [$now, $id, $row['url'], $now - 1800]);
    if ($reserved->rowCount()) {
        $destination = trackerProbeOrigin($row['url']);
        $result = $destination === null ? null : ($probe ?? probeTrackerAvailability(...))(...$destination);
        query($db, 'UPDATE trackers SET availability=? WHERE id=? AND url IS ? AND availability_checked_at=?',
            [$result, $id, $row['url'], $now]);
    }
    $latest = record($db, $id);
    return array_intersect_key($latest, array_flip(['id', 'url', 'availability', 'availability_checked_at']));
}
