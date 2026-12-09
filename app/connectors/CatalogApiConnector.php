<?php
declare(strict_types=1);

// SPDX-License-Identifier: GPL-3.0-only
// BeagleStack adapted API request patterns and field mappings from Yata-Dash on 2026-12-09.
// See THIRD_PARTY_NOTICES.md for the upstream contributors, sources and license.
final class CatalogApiConnector implements MultiRequestTrackerConnector
{
    public static function apiOrigin(string $profile): string
    {
        return $profile === 'btn' ? 'https://api.broadcasthe.net' : self::siteOrigin($profile);
    }

    public static function siteOrigin(string $profile): string
    {
        return match ($profile) {
            'animebytes' => 'https://animebytes.tv',
            'anthelion' => 'https://anthelion.me',
            'btn' => 'https://broadcasthe.net',
            'gazellegames' => 'https://gazellegames.net',
            'hawkeuno' => 'https://hawke.uno',
            'nebulance' => 'https://nebulance.io',
            'orpheus' => 'https://orpheus.network',
            'redacted' => 'https://redacted.sh',
            'retroflix' => 'https://retroflix.net',
            'speedapp' => 'https://speedapp.io',
            default => throw new AppError('Seleziona un tracker con API dal catalogo.'),
        };
    }

    public function request(array $config, ?string $credential): array
    {
        $profile = $config['profile'];
        $origin = self::apiOrigin($profile);
        $bearer = bearerHeader($credential);
        return match ($profile) {
            'animebytes' => [$origin . '/api/stats/personal', [$bearer]],
            'hawkeuno' => [$origin . '/api/profile', [$bearer]],
            'retroflix', 'speedapp' => [$origin . '/api/me', [$bearer]],
            'anthelion', 'nebulance' => [$origin . '/api.php?' . http_build_query([
                'action' => 'user', 'method' => 'getuserinfo', 'type' => 'username',
                'user' => $config['username'], 'api_key' => $credential,
            ], '', '&', PHP_QUERY_RFC3986), []],
            'redacted' => [$origin . '/ajax.php?action=index', ['Authorization: ' . $credential]],
            'orpheus' => [$origin . '/ajax.php?action=index', ['Authorization: token ' . $credential]],
            'gazellegames' => [$origin . '/api.php?request=quick_user', ['X-API-Key: ' . $credential]],
            'btn' => [$origin . '/', ['Content-Type: application/json'], json_encode([
                'jsonrpc' => '2.0', 'method' => 'userInfo', 'params' => [$credential], 'id' => 1,
            ], JSON_THROW_ON_ERROR)],
        };
    }

    public function retrieve(array $config, ?string $credential, callable $fetch): array
    {
        $request = $this->request($config, $credential);
        $first = $fetch($request);
        $profile = $config['profile'];
        if (!in_array($profile, ['redacted', 'orpheus', 'gazellegames'], true)) {
            return $this->read($first, $config);
        }

        $account = $this->response($first);
        $id = filter_var($account['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new AppError('La risposta API non contiene un ID utente valido.');
        }
        $origin = self::apiOrigin($profile);
        $path = $profile === 'gazellegames' ? '/api.php?request=user_stats_ratio' : '/ajax.php?action=user&id=' . $id;
        // Each request uses the shared per-host limits.
        usleep(2100000);
        $second = $fetch([$origin . $path, $request[1]]);
        $second['account_index'] = $account;
        return $this->read($second, $config);
    }

    public function read(array $json, array $config): array
    {
        $profile = $config['profile'];
        if (!empty($json['error']) || ($profile === 'animebytes' && ($json['success'] ?? null) !== true)) {
            throw new AppError('Il tracker ha segnalato un errore API.');
        }
        $payload = match ($profile) {
            'anthelion', 'nebulance', 'redacted', 'orpheus', 'gazellegames' => $this->response($json),
            'hawkeuno' => $json['data'] ?? [],
            'btn' => $json['result'] ?? [],
            default => $json,
        };
        if (!is_array($payload)) {
            throw new AppError('La risposta API ha un formato inatteso.');
        }
        if (isset($json['account_index'])) {
            $payload['account_index'] = $json['account_index'];
        }

        $paths = match ($profile) {
            'animebytes' => ['uploaded'=>'upload.account', 'downloaded'=>'download.account', 'user_class'=>'class',
                'bonus'=>'yen.current', 'hit_run'=>'hnrs.active', 'seeding'=>'tracker.seeding', 'leeching'=>'tracker.leeching',
                'completed'=>'tracker.snatched', 'seed_size'=>'tracker.seed_size', 'torrent_uploads'=>'torrents.uploaded'],
            'anthelion', 'nebulance' => ['uploaded'=>'Uploaded', 'downloaded'=>'Downloaded', 'user_class'=>'Class',
                'seeding'=>'SeedCount', 'hit_run'=>'HnR', 'bonus'=>'Orbs', 'username'=>'Username', 'joined_on'=>'JoinDate',
                'completed'=>'Snatched', 'invites'=>'Invites', 'seed_size'=>'SeedSize', 'unread_mail'=>'UnreadMail',
                'torrent_uploads'=>'Uploads'],
            'btn' => ['uploaded'=>'Upload', 'downloaded'=>'Download', 'user_class'=>'Class', 'bonus'=>'Bonus',
                'hit_run'=>'HnR', 'username'=>'Username', 'invites'=>'Invites'],
            'hawkeuno' => ['uploaded'=>'uploaded', 'downloaded'=>'downloaded', 'ratio'=>'ratio', 'user_class'=>'group',
                'seeding'=>'active_seeds', 'leeching'=>'active_leeches', 'hit_run'=>'hit_and_runs', 'bonus'=>'hunos',
                'username'=>'username', 'joined_on'=>'member_since', 'buffer'=>'buffer'],
            'retroflix' => ['uploaded'=>'uploaded', 'downloaded'=>'downloaded', 'ratio'=>'ratio', 'bonus'=>'seed_bonus',
                'hit_run'=>'hit_and_run_count', 'username'=>'username', 'joined_on'=>'created_at',
                'completed'=>'snatched_count', 'invites'=>'invites', 'unread_pm_count'=>'unread_private_message_count'],
            'speedapp' => ['uploaded'=>'uploaded', 'downloaded'=>'downloaded', 'bonus'=>'credits', 'seeding'=>'seeding_count',
                'hit_run'=>'hit_and_run_count', 'username'=>'username', 'joined_on'=>'created_at', 'completed'=>'snatch_count',
                'seed_size'=>'seeding_size', 'invites'=>'invites', 'seed_obligations'=>'need_seed', 'freeleech_tokens'=>'free_leech_tokens',
                'unread_pm_count'=>'unread_private_message_count'],
            'redacted', 'orpheus' => ['uploaded'=>'stats.uploaded', 'downloaded'=>'stats.downloaded', 'ratio'=>'stats.ratio',
                'user_class'=>'personal.class', 'seeding'=>'community.seeding', 'leeching'=>'community.leeching',
                'username'=>'username', 'joined_on'=>'stats.joinedDate', 'buffer'=>'stats.buffer', 'completed'=>'community.snatched',
                'torrent_uploads'=>'community.uploaded'],
            'gazellegames' => ['uploaded'=>'uploaded', 'downloaded'=>'downloaded', 'ratio'=>'ratio', 'buffer'=>'buffer',
                'username'=>'account_index.username', 'user_class'=>'account_index.userstats.class'],
        };
        $values = [];
        foreach ($paths as $field => $path) {
            $value = $payload;
            foreach (explode('.', $path) as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if ($value !== null) {
                $values[$field] = $value;
            }
        }
        foreach (['uploaded', 'downloaded'] as $field) {
            if (isset($values[$field])) {
                $values[$field] = normalizeConnectorVolume($values[$field]);
            }
        }
        if (isset($values['ratio']) && in_array($values['ratio'], ['∞', 'Infinity'], true)) {
            unset($values['ratio']);
        }
        $stats = array_intersect_key($values, array_flip(ACCOUNT_STATS));
        $stats['account_details'] = array_diff_key($values, $stats);
        return $stats;
    }

    private function response(array $json): array
    {
        if (($json['status'] ?? null) !== 'success' || !is_array($json['response'] ?? null)) {
            throw new AppError('Il tracker ha restituito una risposta API non valida.');
        }
        return $json['response'];
    }
}

function catalogApiConfig(mixed $config): array
{
    $profile = is_array($config) ? ($config['profile'] ?? null) : null;
    if (!is_string($profile)) {
        throw new AppError('Seleziona un tracker con API dal catalogo.');
    }
    CatalogApiConnector::apiOrigin($profile);
    $validated = ['profile' => $profile];
    if (in_array($profile, ['anthelion', 'nebulance'], true)) {
        $validated['username'] = cleanText($config['username'] ?? null, 100, 'Nome utente')
            ?? throw new AppError('Inserisci il nome utente del tracker.');
    }
    return $validated;
}
