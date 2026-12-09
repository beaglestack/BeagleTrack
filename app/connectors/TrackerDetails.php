<?php
declare(strict_types=1);

// SPDX-License-Identifier: GPL-3.0-only
// Selected field mappings were adapted by BeagleStack with reference to Yata-Dash on 2026-12-09.
// See THIRD_PARTY_NOTICES.md.
const TRACKER_DETAIL_LABELS = [
    'username'=>'Nome utente', 'joined_on'=>'Data di iscrizione', 'buffer'=>'Buffer', 'seed_size'=>'Dimensione in seed',
    'real_uploaded'=>'Upload reale', 'real_downloaded'=>'Download reale', 'completed'=>'Torrent completati', 'invites'=>'Inviti',
    'seed_obligations'=>'Obblighi di seed', 'average_seed_seconds'=>'Tempo medio di seed (secondi)',
    'total_seed_seconds'=>'Tempo totale di seed (secondi)', 'unread_pm_count'=>'Numero di messaggi non letti',
    'unread_mail'=>'Presenza di messaggi non letti', 'freeleech_tokens'=>'Token freeleech', 'torrent_uploads'=>'Torrent pubblicati',
];

function trackerApiDetails(array $json): array
{
    $aliases = [
        'username' => ['username'], 'joined_on' => ['join_date', 'joined_at', 'created_at'],
        'buffer' => ['buffer'], 'seed_size' => ['seed_size', 'seeding_size', 'seedsize_bytes'],
        'real_uploaded' => ['real_uploaded_bytes', 'real_uploaded'],
        'real_downloaded' => ['real_downloaded_bytes', 'real_downloaded'],
        'completed' => ['completed', 'completed_count', 'snatched'], 'invites' => ['invites'],
        'seed_obligations' => ['seed_obligations', 'need_seed'], 'unread_pm_count' => ['unread_pms', 'unread_private_message_count'],
        'unread_mail' => ['unread_mail', 'unread_messages'],
        'average_seed_seconds' => ['average_seedtime_seconds', 'avg_seed_seconds', 'avg_seedtime'],
        'total_seed_seconds' => ['total_seedtime_seconds', 'total_seed_seconds', 'total_seedtime'],
        'freeleech_tokens' => ['freeleech_tokens', 'fl_tokens'],
        'torrent_uploads' => ['total_uploads', 'uploads_approved'],
    ];
    $details = [];
    foreach ($aliases as $field => $names) {
        foreach ($names as $name) {
            if (isset($json[$name])) {
                $details[$field] = $json[$name];
                break;
            }
        }
    }
    return $details;
}

function normalizeTrackerDetails(array $raw): array
{
    $details = trackerPrivateMessages($raw['unread_pm_count'] ?? null) ?: trackerPrivateMessages($raw['unread_mail'] ?? null);
    foreach ($raw as $field => $value) {
        try {
            $valid = match ($field) {
                'username' => cleanText($value, 100, $field),
                'joined_on' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?:$|[T ])/', $value)
                    && DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10))?->format('Y-m-d') === substr($value, 0, 10)
                    ? substr($value, 0, 10) : null,
                'buffer', 'seed_size', 'real_uploaded', 'real_downloaded' => storedBuffer($field, $value),
                'completed', 'invites', 'seed_obligations', 'freeleech_tokens', 'torrent_uploads',
                'average_seed_seconds', 'total_seed_seconds' => cleanNumber($value, $field),
                default => null,
            };
        } catch (AppError) {
            continue;
        }
        if ($valid !== null) {
            $details[$field] = $valid;
        }
    }
    return $details;
}

function trackerPrivateMessages(mixed $value): array
{
    if (in_array($value, [true, false, 'true', 'false'], true)) {
        return ['unread_mail' => $value === true || $value === 'true'];
    }
    try {
        $count = cleanNumber($value, 'unread_pm_count');
        return $count === null ? [] : ['unread_pm_count' => $count];
    } catch (AppError) {
        return [];
    }
}

function storedBuffer(string $field, mixed $value): int|float|null
{
    if ($field === 'buffer' && (is_int($value) && $value < 0 ||
        is_string($value) && str_starts_with($value, '-'))) {
        $size = cleanNumber(normalizeConnectorVolume(substr((string) $value, 1)), $field);
        return $size === null ? null : -$size;
    }
    return cleanNumber(normalizeConnectorVolume($value), $field);
}
