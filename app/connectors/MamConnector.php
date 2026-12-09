<?php
declare(strict_types=1);

// SPDX-License-Identifier: GPL-3.0-only
// Account mappings were adapted by BeagleStack with reference to Yata-Dash on 2026-12-09.
// See THIRD_PARTY_NOTICES.md.
final class MamConnector implements TrackerConnector
{
    public const HOST = 'www.myanonamouse.net';

    public function request(array $config, ?string $credential): array
    {
        return ['https://' . self::HOST . '/jsonLoad.php?snatch_summary&notif=true', [cookieHeader('mam_id', $credential)]];
    }

    public function read(array $json, array $config): array
    {
        if (!isset($json['uploaded_bytes'], $json['downloaded_bytes'])) {
            throw new AppError('Risposta MAM senza contatori in byte. Verifica la sessione API.');
        }
        $stats = ['uploaded' => $json['uploaded_bytes'], 'downloaded' => $json['downloaded_bytes']];
        if (isset($json['classname'])) {
            $stats['user_class'] = $json['classname'];
        }
        if (is_numeric($json['ratio'] ?? null)) {
            $stats['ratio'] = $json['ratio'];
        }
        $summary = is_array($json['snatch_summary'] ?? null) ? $json['snatch_summary'] : [];
        $stats += ['bonus' => $json['seedbonus'] ?? null, 'leeching' => $summary['leeching']['count'] ?? null,
            'hit_run' => $summary['inactHnr']['count'] ?? null];
        $details = trackerApiDetails($json) + trackerPrivateMessages($json['notifs']['pms'] ?? null);
        $details += ['freeleech_tokens' => $json['wedges'] ?? null];
        $groups = ['sSat', 'seedHnr', 'seedUnsat'];
        foreach (['count' => 'seeding', 'size' => 'seed_size'] as $field => $stat) {
            $values = array_map(static function (string $group) use ($summary, $field): mixed {
                $value = $summary[$group][$field] ?? null;
                if ($field === 'size' && $value === null && in_array($summary[$group]['count'] ?? null, [0, '0'], true)) {
                    return 0;
                }
                return normalizeConnectorVolume($value);
            }, $groups);
            if (array_all($values, static fn($value): bool => is_numeric($value) && is_finite((float) $value) && $value >= 0)) {
                if ($stat === 'seeding') $stats[$stat] = array_sum($values);
                else $details[$stat] = array_sum($values);
            }
        }
        $stats['account_details'] = $details;
        return $stats;
    }
}
