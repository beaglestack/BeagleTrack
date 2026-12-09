<?php
declare(strict_types=1);

require_once __DIR__ . '/connectors/TrackerConnector.php';
require_once __DIR__ . '/connectors/TrackerDetails.php';
require_once __DIR__ . '/connectors/Volume.php';
require_once __DIR__ . '/connectors/JsonConnector.php';
require_once __DIR__ . '/connectors/MamConnector.php';
require_once __DIR__ . '/connectors/Unit3dConnector.php';
require_once __DIR__ . '/connectors/CatalogApiConnector.php';
require_once __DIR__ . '/connectors/RecipeConnector.php';
require_once __DIR__ . '/connectors/HttpClient.php';
require_once __DIR__ . '/connectors/ConnectorRegistry.php';

function fetchConnectorStats(PDO $db, string $type, TrackerConnector $connector, array $config, ?string $credential, callable $transport): array
{
    $fetch = static fn(array $request): array => fetchConnectorResponse($db, $type, $config, $request, $transport);
    $raw = $connector instanceof MultiRequestTrackerConnector
        ? $connector->retrieve($config, $credential, $fetch)
        : $connector->read($fetch($connector->request($config, $credential)), $config);
    $fields = [];
    foreach (array_intersect_key($raw, array_flip(ACCOUNT_STATS)) as $field => $value) {
        $validated = $field === 'user_class' ? cleanText($value, 80, $field) : cleanNumber($value, $field);
        if ($validated !== null) {
            $fields[$field] = $validated;
        }
    }
    $details = normalizeTrackerDetails($raw['account_details'] ?? []);
    if ($fields === [] && $details === []) {
        throw new AppError('Nessuna statistica riconosciuta nella risposta.');
    }
    if ($details !== []) {
        $fields['account_details'] = $details;
    }
    return $fields;
}

function fetchConnectorResponse(PDO $db, string $type, array $config, array $request, callable $transport): array
{
    [$url, $headers] = $request;
    $host = endpointHost($url);
    ConnectorRegistry::checkHost($type, $host, $config, $db);
    atomic($db, function () use ($db, $host): void {
        if (!takeRate($db, 'api-minute:' . $host, 6, 60)) {
            throw new AppError('Limite di sei richieste al minuto per host raggiunto.');
        }
        if (!takeRate($db, 'api-spacing:' . $host, 1, 2)) {
            throw new AppError('Attendi almeno due secondi tra richieste allo stesso host.');
        }
    });
    try {
        return isset($request[2]) ? $transport($url, $host, $headers, $request[2]) : $transport($url, $host, $headers);
    } catch (AppError $error) {
        if ($error->status === 429) {
            query($db, 'INSERT INTO rate_limits VALUES (?, ?, 6) ON CONFLICT(scope)
                DO UPDATE SET started=excluded.started,attempts=excluded.attempts', ['api-minute:' . $host, time() + 240]);
        }
        throw $error;
    }
}

function testTrackerConnection(PDO $db, array $input, ?int $id = null, ?callable $transport = null): array
{
    $type = $input['connector'] ?? null;
    $config = (array) connectorConfig($type, $input['connector_config'] ?? []);
    $savedConfig = $config;
    $connector = ConnectorRegistry::adapter($type);
    $row = $id === null ? null : requirePublishedTracker($db, record($db, $id));
    if ($row === null) {
        validateTrackerPreset($db, $input, ['url'=>$input['url'] ?? null, 'connector'=>$type,
            'connector_config'=>json_encode($config, JSON_THROW_ON_ERROR)]);
    }
    if ($row !== null && ($input['revision'] ?? null) !== $row['revision']) {
        throw new AppError('Il tracker è cambiato. Chiudi e riapri la modifica.', 409);
    }
    $submitted = submittedCredential($input);
    if ($row !== null && $type === 'recipe' && $submitted === '') {
        $config = effectiveTrackerRecipe($db, $row, $config);
    }
    $credential = match (true) {
        ($input['clear_credential'] ?? false) === true => null,
        $submitted !== '' => $submitted,
        default => decryptSecret(savedConnectorSecret($row, $type, $savedConfig)),
    };
    $fields = fetchConnectorStats($db, $type, $connector, $config, $credential, $transport ?? requestJson(...));
    $details = $fields['account_details'] ?? [];
    unset($fields['account_details']);
    return ['ok' => true, 'fields_count' => count($fields) + count($details)];
}

function dueTrackerIds(PDO $db, ?int $now = null): array
{
    $now ??= time();
    $rows = query($db, "SELECT id,preset_id FROM trackers WHERE connector<>'manual' AND next_sync<=?
        AND (last_sync IS NULL OR last_sync<=?) ORDER BY coalesce(last_sync,0), id", [$now, $now - 1800])->fetchAll(PDO::FETCH_ASSOC);
    return array_column(publishedTrackerRows($db, $rows), 'id');
}

function synchronize(PDO $db, int $id, ?callable $transport = null, bool $onlyDue = false): array
{
    // Reserve timestamps before network I/O. Other requests can read or edit while a connector runs.
    [$row, $config, $connector] = atomic($db, function () use ($db, $id, $onlyDue): array {
        $row = requirePublishedTracker($db, record($db, $id));
        if ($onlyDue && ($row['last_sync'] ?? 0) > time() - 1800) {
            throw new AppError('Tracker già aggiornato.', 409);
        }
        $connector = ConnectorRegistry::adapter($row['connector']);
        if ((int) $row['next_sync'] > time()) {
            throw new AppError('Attendi almeno 60 secondi tra due tentativi per tracker.', 429);
        }
        $config = json_decode($row['connector_config'], true, 16, JSON_THROW_ON_ERROR);
        query($db, 'UPDATE trackers SET next_sync=?, revision=revision+1 WHERE id=?', [time() + 60, $id]);
        $row['revision']++;
        return [$row, $config, $connector];
    });
    $transport ??= requestJson(...);
    $fields = [];
    $result = ['last_sync' => time(), 'sync_status' => 'ok', 'sync_error' => null];
    try {
        if ($row['connector'] === 'recipe') $config = effectiveTrackerRecipe($db, $row, $config);
        $fields = fetchConnectorStats($db, $row['connector'], $connector, $config, decryptSecret($row['secret']), $transport);
        // Keep the displayed ratio coherent when both counters are authoritative.
        if (isset($fields['uploaded'], $fields['downloaded']) && !isset($fields['ratio'])) {
            $fields['ratio'] = null;
        }
    } catch (AppError $error) {
        $fields = [];
        $result['sync_status'] = 'error';
        $result['sync_error'] = $error->getMessage();
        if ($error->status === 429) {
            $result['next_sync'] = time() + 300;
        }
    } catch (Throwable $error) {
        error_log('BeagleTrack: errore interno del connettore (' . $error::class . ')');
        $fields = [];
        $result['sync_status'] = 'error';
        $result['sync_error'] = 'Errore interno del connettore.';
    }
    $result['last_sync'] = time();
    return atomic($db, function () use ($db, $id, $row, $fields, $result): array {
        $current = record($db, $id);
        if ($current['revision'] !== $row['revision']) {
            throw new AppError('Il tracker è cambiato durante la sincronizzazione.', 409);
        }
        if ($result['sync_status'] === 'ok') {
            $previous = json_decode($current['account_details'], true, 16, JSON_THROW_ON_ERROR);
            unset($previous['unread_pm_count'], $previous['unread_mail']);
            $fields['account_details'] = json_encode((object) (($fields['account_details'] ?? []) + $previous), JSON_THROW_ON_ERROR);
            $result['last_success_at'] = $result['last_sync'];
        }
        writeTracker($db, $id, $fields + $result);
        $updated = record($db, $id);
        if ($result['sync_status'] === 'ok') {
            snapshot($db, $id, $updated, 'sync', $result['last_sync']);
        }
        return publicTracker($updated);
    });
}
