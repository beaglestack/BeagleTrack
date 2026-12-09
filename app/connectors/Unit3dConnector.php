<?php
declare(strict_types=1);

// SPDX-License-Identifier: GPL-3.0-only
// Account mappings were adapted by BeagleStack with reference to Yata-Dash on 2026-12-09.
// See THIRD_PARTY_NOTICES.md.
final class Unit3dConnector implements TrackerConnector
{
    public function request(array $config, ?string $credential): array
    {
        return [$config['origin'] . '/api/user', [bearerHeader($credential)]];
    }

    public function read(array $json, array $config): array
    {
        if (($json['success'] ?? null) === false || ($json['status'] ?? null) === 'error'
            || !empty($json['error'])) {
            throw new AppError('L’API UNIT3D ha segnalato un errore.');
        }
        if (isset($json['data']) && is_array($json['data'])) {
            $json = $json['data'] + $json;
        }

        $mapping = [
            'uploaded' => ['uploaded_bytes', 'uploaded'],
            'downloaded' => ['downloaded_bytes', 'downloaded'],
            'ratio' => ['ratio'],
            'bonus' => ['seedbonus', 'bonus_points'],
            'seeding' => ['seeding'],
            'leeching' => ['leeching'],
            'hit_run' => ['hit_and_runs'],
            'user_class' => ['group'],
        ];
        $stats = [];
        foreach ($mapping as $field => $names) {
            foreach ($names as $name) {
                if (!isset($json[$name])) {
                    continue;
                }
                $value = $json[$name];
                if ($name === 'uploaded' || $name === 'downloaded') {
                    $value = normalizeConnectorVolume($value);
                }
                if ($field === 'bonus' && is_string($value)
                    && preg_match('/\A\d{1,3}(?:[\x{00A0}\x{202F}]\d{3})+(?:\.\d+)?\z/u', $value)) {
                    $value = str_replace(["\u{202F}", "\u{00A0}"], '', $value);
                }
                if ($field === 'ratio' && in_array($value, ['∞', 'Infinity'], true)) {
                    break; // The current public API derives infinity from the reported byte counters.
                }
                try {
                    $valid = $field === 'user_class' ? cleanText($value, 80, $field) : cleanNumber($value, $field);
                } catch (AppError) {
                    continue;
                }
                if ($valid !== null) {
                    $stats[$field] = $valid;
                    break;
                }
            }
        }
        $stats['account_details'] = trackerApiDetails($json);
        return $stats;
    }
}

function unit3dConnectorConfig(mixed $config): array
{
    $origin = is_array($config) ? ($config['origin'] ?? null) : null;
    if (!is_string($origin) || strlen($origin) > 1024) {
        throw new AppError('Inserisci l’indirizzo HTTPS del tracker UNIT3D.');
    }
    $origin = trim($origin);
    $host = endpointHost($origin);
    $parts = parse_url($origin);
    if (!in_array($parts['path'] ?? '', ['', '/'], true) || array_key_exists('query', $parts)) {
        throw new AppError('Inserisci solo l’origine HTTPS del tracker UNIT3D, senza percorsi o parametri.');
    }
    return ['origin' => 'https://' . $host];
}
