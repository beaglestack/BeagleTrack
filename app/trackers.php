<?php
declare(strict_types=1);

const STAT_FIELDS = ['uploaded', 'downloaded', 'ratio', 'bonus', 'seeding', 'leeching', 'hit_run'];
const ACCOUNT_STATS = [...STAT_FIELDS, 'user_class'];
const TEXT_FIELDS = [
    'name' => 100, 'acronym' => 16, 'url' => 1024, 'category' => 80, 'username' => 100,
    'joined_on' => 10, 'user_class' => 80, 'irc_server' => 255, 'irc_channel' => 80, 'notes' => 4000,
];
const STATUS_OPTIONS = ['active' => 'Attivo', 'vip' => 'VIP', 'approved' => 'Approvato', 'inactive' => 'Inattivo', 'suspended' => 'Sospeso'];

function cleanText(mixed $value, int $max, string $field): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || strlen($value) > $max * 4 || !preg_match('/\A.{0,' . $max . '}\z/su', $value)
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
        throw new AppError('Testo non valido: ' . $field . '.');
    }
    return trim($value) ?: (trim($value) === '0' ? '0' : null);
}

function cleanNumber(mixed $value, string $field): int|float|null
{
    if ($value === null || $value === '') {
        return null;
    }
    $decimal = in_array($field, ['ratio', 'bonus'], true);
    if ((!is_string($value) && !is_int($value) && !is_float($value))
        || (is_string($value) && !preg_match($decimal ? '/^\d+(?:\.\d+)?$/D' : '/^\d+$/D', $value))
        || !is_numeric($value) || !is_finite((float) $value) || $value < 0
        || $value > ($field === 'irc_port' ? 65535 : 9007199254740991)
        || (!$decimal && floor((float) $value) !== (float) $value) || ($field === 'irc_port' && (int) $value === 0)) {
        throw new AppError('Valore numerico non valido: ' . $field . '.');
    }
    return $decimal ? (float) $value : (int) $value;
}

function cleanTracker(array $input): array
{
    $row = [];
    foreach (TEXT_FIELDS as $field => $limit) {
        $row[$field] = cleanText($input[$field] ?? null, $limit, $field);
    }
    if ($row['name'] === null) {
        throw new AppError('Inserisci il nome del tracker.');
    }
    if ($row['url'] !== null && (!filter_var($row['url'], FILTER_VALIDATE_URL) ||
        !in_array(strtolower(parse_url($row['url'], PHP_URL_SCHEME) ?? ''), ['http', 'https'], true) ||
        parse_url($row['url'], PHP_URL_USER) !== null || str_contains($row['url'], chr(92)))) {
        throw new AppError('Inserisci un URL del sito HTTP o HTTPS valido.');
    }
    if ($row['joined_on'] !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['joined_on'])
        || DateTimeImmutable::createFromFormat('!Y-m-d', $row['joined_on'])?->format('Y-m-d') !== $row['joined_on'])) {
        throw new AppError('Data di iscrizione non valida.');
    }
    $row['status'] = cleanText($input['status'] ?? null, 16, 'stato');
    if ($row['status'] !== null && !isset(STATUS_OPTIONS[$row['status']])) {
        throw new AppError('Stato del tracker non valido.');
    }
    foreach ([...STAT_FIELDS, 'irc_port'] as $field) {
        $row[$field] = cleanNumber($input[$field] ?? null, $field);
    }
    $row['announce_hosts'] = cleanAnnounceHosts($input['announce_hosts'] ?? null);
    $config = $input['connector_config'] ?? [];
    $endpoint = is_array($config) ? ($config['endpoint'] ?? null) : null;
    $row['connector'] = $input['connector'] ?? (is_string($endpoint) && trim($endpoint) !== '' ? 'json' : 'manual');
    $row['connector_config'] = json_encode(connectorConfig($row['connector'], $config), JSON_THROW_ON_ERROR);
    return $row;
}

function cleanAnnounceHosts(mixed $value): ?string
{
    $text = cleanText($value, 512, 'host announce');
    if ($text === null) {
        return null;
    }
    $hosts = array_unique(array_map('trim', explode(',', strtolower($text))));
    foreach ($hosts as $host) {
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z][a-z0-9-]*\z/D', $host)
            || str_contains($host, '..')) {
            throw new AppError('Per gli host announce inserisci solo nomi DNS separati da virgola.');
        }
    }
    return implode(', ', $hosts);
}

function record(PDO $db, int $id): array
{
    $row = query($db, 'SELECT * FROM trackers WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new AppError('Tracker non trovato.', 404);
    }
    return $row;
}

function publicTracker(array $row): array
{
    $row['has_secret'] = $row['secret'] !== null;
    $row['account_details'] = json_decode($row['account_details'], false, 16, JSON_THROW_ON_ERROR);
    if ($row['connector'] === 'recipe') {
        $config = json_decode($row['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
        $row['credential_usage'] = (object) recipeConnectorCredentialUsage($config);
    }
    $row['connector_config'] = json_decode($row['connector_config'], false, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
    unset($row['secret'], $row['next_sync']);
    return $row;
}

function writeTracker(PDO $db, ?int $id, array $row): int
{
    $fields = array_keys($row);
    if ($id === null) {
        query($db, 'INSERT INTO trackers (' . implode(',', $fields) . ') VALUES ('
            . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
        return (int) $db->lastInsertId();
    }
    $assignments = implode(',', array_map(static fn(string $field): string => $field . '=?', $fields));
    query($db, 'UPDATE trackers SET ' . $assignments . ', revision=revision+1 WHERE id=?', [...array_values($row), $id]);
    return $id;
}

function snapshot(PDO $db, int $id, array $stats, string $source, ?int $time = null, bool $deduplicate = false): void
{
    $fields = implode(',', STAT_FIELDS);
    $values = array_map(static fn(string $field) => $stats[$field] ?? null, STAT_FIELDS);
    $parameters = [$id, $time ?? time(), $source, ...$values];
    $placeholders = implode(',', array_fill(0, count($parameters), '?'));
    $sql = "INSERT INTO snapshots (tracker_id, recorded_at, source, $fields) SELECT $placeholders";
    if ($deduplicate) {
        $match = implode(' AND ', array_map(static fn(string $field): string => $field . ' IS ?', STAT_FIELDS));
        $sql .= ' WHERE NOT EXISTS (SELECT 1 FROM snapshots WHERE tracker_id=? AND recorded_at=? AND source=? AND ' . $match . ')';
        $parameters = [...$parameters, ...$parameters];
    }
    query($db, $sql, $parameters);
}

function submittedCredential(array $input): string
{
    $secret = $input['credential'] ?? '';
    if (!is_string($secret) || strlen($secret) > 4096 || ($secret !== '' && !preg_match('/^[\x21-\x7E]+$/D', $secret))) {
        throw new AppError('Credenziale non valida.');
    }
    return $secret;
}

function savedConnectorSecret(?array $row, string $type, array $config): ?string
{
    if ($row === null || $row['connector'] !== $type || $row['secret'] === null) {
        return null;
    }
    $previous = json_decode($row['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
    if ($type === 'recipe') {
        return sameRecipeBinding($previous, $config) && ($previous['username'] ?? null) === ($config['username'] ?? null)
            ? $row['secret'] : null;
    }
    unset($previous['map'], $config['map']);
    return $previous === $config ? $row['secret'] : null;
}

function saveTracker(PDO $db, array $input, ?int $id): array
{
    return atomic($db, function () use ($db, $input, $id): array {
        $old = $id !== null ? requirePublishedTracker($db, record($db, $id)) : null;
        if ($old !== null && ($input['revision'] ?? null) !== $old['revision']) {
            throw new AppError('Il tracker è cambiato. Chiudi e riapri la modifica.', 409);
        }
        $row = cleanTracker($input + ['announce_hosts' => $old['announce_hosts'] ?? null]);
        if ($old === null) {
            $row['preset_id'] = validateTrackerPreset($db, $input, $row);
        }
        if ($old !== null && $row['url'] !== $old['url']) {
            $row += ['availability' => null, 'availability_checked_at' => null];
        }
        $changed = $old === null || $old['connector'] !== $row['connector'] || $old['connector_config'] !== $row['connector_config'];
        $secret = submittedCredential($input);
        $recipeConfig = $row['connector'] === 'recipe' ? json_decode($row['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR) : null;
        $v4 = $recipeConfig !== null && isRecipeV4($recipeConfig);
        if ($recipeConfig !== null && array_key_exists('username', $recipeConfig) && $recipeConfig['username'] === null) {
            throw new AppError('Inserisci il nome utente del tracker.');
        }
        if ($old !== null && $old['preset_id'] !== null && $row['connector'] === 'recipe' && $changed) {
            validateTrackerPreset($db, ['preset_id'=>$old['preset_id']], $row);
            $saved = json_decode($old['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
            if (!$v4 && ($old['connector'] !== 'recipe' || !sameRecipeBinding($saved, $recipeConfig))
                && $recipeConfig['recipe']['auth']['mode'] !== 'none' && $secret === '') {
                throw new AppError('Inserisci la credenziale per confermare la nuova definizione.');
            }
        }
        $changedCredentials = $secret !== '' || ($input['clear_credential'] ?? false) === true;
        if ($v4 && ($input['clear_credential'] ?? false) !== true) {
            $previous = savedConnectorSecret($old,$row['connector'],$recipeConfig);
            $savedValues = decodeRecipeV4Credentials(decryptSecret($previous));
            $nextValues = recipeV4Submitted($recipeConfig['recipe_v4'],$input,$savedValues,false);
            $changedCredentials = $nextValues !== $savedValues;
            $row['secret'] = $changedCredentials ? ($nextValues ? encryptSecret(json_encode($nextValues,JSON_THROW_ON_ERROR)) : null) : $previous;
        } elseif ($row['connector'] === 'manual' || ($input['clear_credential'] ?? false) === true) {
            $row['secret'] = null;
        } elseif ($secret !== '') {
            $row['secret'] = encryptSecret($secret);
        } else {
            $config = json_decode($row['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
            $row['secret'] = savedConnectorSecret($old, $row['connector'], $config);
        }
        if ($changed || $changedCredentials) {
            $row += ['last_sync' => null, 'last_success_at' => null, 'sync_status' => null, 'sync_error' => null,
                'next_sync' => 0, 'account_details' => '{}'];
        }
        $id = writeTracker($db, $id, $row);
        if ($changed || $changedCredentials) query($db,'DELETE FROM recipe_sessions WHERE tracker_id=?',[$id]);
        $stats = array_intersect_key($row, array_flip(STAT_FIELDS));
        $hasStats = count(array_filter($stats, static fn($value): bool => $value !== null)) > 0;
        if (($old !== null && $stats !== array_intersect_key($old, $stats)) || ($old === null && $hasStats)) {
            snapshot($db, $id, $row, 'manual');
        }
        return publicTracker(record($db, $id));
    });
}

function exportData(PDO $db): array
{
    return atomic($db, function () use ($db): array {
        $trackers = $db->query('SELECT * FROM trackers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return ['format' => 'beagletrack', 'version' => 1, 'trackers' => array_map(static function (array $row) use ($db): array {
            $config = publicTracker($row)['connector_config'];
            $data = array_intersect_key($row, array_flip([...array_keys(TEXT_FIELDS), ...STAT_FIELDS, 'status', 'irc_port', 'connector', 'announce_hosts', 'preset_id']));
            $data['connector_config'] = $config;
            $data['history'] = query($db, 'SELECT recorded_at,source,' . implode(',', STAT_FIELDS)
                . ' FROM snapshots WHERE tracker_id=? ORDER BY recorded_at,id', [$row['id']])->fetchAll(PDO::FETCH_ASSOC);
            return $data;
        }, $trackers)];
    });
}

function importData(PDO $db, array $data): int
{
    if (($data['format'] ?? null) !== 'beagletrack' || ($data['version'] ?? null) !== 1 ||
        !is_array($data['trackers'] ?? null) || !array_is_list($data['trackers']) || count($data['trackers']) > 1000) {
        throw new AppError('Formato di importazione BeagleTrack non valido.');
    }
    return atomic($db, function () use ($db, $data): int {
        foreach ($data['trackers'] as $input) {
            if (!is_array($input)) {
                throw new AppError('Tracker di importazione non valido.');
            }
            $row = cleanTracker($input);
            $old = query($db, 'SELECT * FROM trackers WHERE name=? COLLATE NOCASE AND coalesce(acronym,\'\')=? COLLATE NOCASE ORDER BY id LIMIT 1',
                [$row['name'], $row['acronym'] ?? ''])->fetch(PDO::FETCH_ASSOC);
            if (!$old && isset($input['preset_id'])) {
                if (!validTrackerPresetId($input['preset_id'])) throw new AppError('Identificatore preset non valido.');
                $row['preset_id'] = $input['preset_id'];
            }
            if ($old && !array_key_exists('announce_hosts', $input)) {
                $row['announce_hosts'] = $old['announce_hosts'];
            }
            if ($old && $row['url'] !== $old['url']) {
                $row += ['availability' => null, 'availability_checked_at' => null];
            }
            if ($old && ($row['connector'] !== $old['connector'] || $row['connector_config'] !== $old['connector_config'])) {
                $row += ['secret' => null, 'last_sync' => null, 'last_success_at' => null, 'sync_status' => null, 'sync_error' => null,
                    'next_sync' => 0, 'account_details' => '{}'];
                query($db,'DELETE FROM recipe_sessions WHERE tracker_id=?',[$old['id']]);
            }
            $id = writeTracker($db, $old ? $old['id'] : null, $row);
            $history = $input['history'] ?? [];
            if (!is_array($history) || !array_is_list($history)) {
                throw new AppError('Storico di importazione non valido.');
            }
            foreach ($history as $point) {
                if (!is_array($point) || !is_int($point['recorded_at'] ?? null) || $point['recorded_at'] < 0
                    || $point['recorded_at'] > time() || !in_array($point['source'] ?? null, ['manual', 'sync'], true)) {
                    throw new AppError('Campione storico non valido.');
                }
                $stats = [];
                foreach (STAT_FIELDS as $field) {
                    $stats[$field] = cleanNumber($point[$field] ?? null, $field);
                }
                snapshot($db, $id, $stats, $point['source'], $point['recorded_at'], true);
            }
            if ($history === [] && array_filter(array_intersect_key($row, array_flip(STAT_FIELDS)), static fn($value) => $value !== null)) {
                $stats = array_intersect_key($row, array_flip(STAT_FIELDS));
                if (!$old || $stats !== array_intersect_key($old, $stats)) {
                    snapshot($db, $id, $row, 'manual');
                }
            }
        }
        return count($data['trackers']);
    });
}
