<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "OK  $message\n";
}

function rejects(int $status, callable $work): void
{
    try {
        $work();
    } catch (AppError $error) {
        check($error->status === $status, 'Rifiuto HTTP ' . $status);
        return;
    }
    throw new RuntimeException('Atteso rifiuto HTTP ' . $status);
}

$english = localLanguages()['en']['messages'];
$italian = localLanguages()['it']['messages'];
check(array_keys($english) === array_keys($italian), 'English and Italian catalogs have identical keys');
check(currentLanguage() === 'en'
    && localizeErrorMessage('L’API ha restituito HTTP 503. Verifica endpoint e credenziale.')
        === 'The API returned HTTP 503. Check the endpoint and credential.'
    && localizeErrorMessage('Testo non valido: Nome utente.') === 'Invalid text: Username.'
    && localizeErrorMessage('Valore numerico non valido: uploaded.') === 'Invalid numeric value: uploaded.'
    && localizeErrorMessage('Errore interno del connettore.') === 'Internal connector error.',
    'The English default localizes stored and parameterized errors');
$GLOBALS['beagletrack_language_pack'] = ['messages'=>['Richiesta fallita.'=>'Échec de la requête.']];
check(tr('Richiesta fallita.') === 'Échec de la requête.'
    && tr('Sessione scaduta.') === 'Session expired.', 'A partial locale falls back to English');
unset($GLOBALS['beagletrack_language_pack']);

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'beagletrack-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
putenv('APP_DATA_DIR=' . $directory);
putenv('APP_ENCRYPTION_KEY=' . base64_encode(random_bytes(32)));
putenv('APP_ALLOWED_API_HOSTS=example.org');
try {
    $db = database();
    check($db->query('SELECT count(*) FROM trackers')->fetchColumn() === 0
        && $db->query('SELECT count(*) FROM admins')->fetchColumn() === 0, 'Schema iniziale senza tracker o amministratori precaricati');
    check(database()->query('PRAGMA user_version')->fetchColumn() === BEAGLETRACK_SCHEMA_VERSION, 'Seconda apertura con migrazione invariata');
    $item = ['id'=>19, 'title'=>'News di prova', 'body'=>'<img src=x>', 'published_at'=>'2026-01-01T10:00:00Z'];
    $feed = static fn(array $items, ?int $next): string => json_encode(['version'=>1, 'items'=>$items, 'next'=>$next], JSON_THROW_ON_ERROR);
    check(newsPage(20, static fn(int $before) => $before === 20 ? $feed([$item], 19) : null) === ['items'=>[$item], 'next'=>19],
        'Le news inoltrano il cursore e conservano il testo come dato');
    rejects(400, static fn() => requestNewsCursor(['20']));
    rejects(503, static fn() => newsPage(19, static fn() => $feed([$item], null)));
    rejects(503, static fn() => newsPage(null, static fn() => $feed([$item], 20)));
    loadLanguage($db);
    check(currentLanguage() === 'en' && tr('Impostazioni') === 'Settings' && tr('Voce senza traduzione') === 'Voce senza traduzione',
        'Inglese predefinito fin dal primo avvio');
    rejects(422, static fn() => saveLanguage($db, '../invalid'));
    saveLanguage($db, 'it');
    putenv('APP_LANGUAGE_PLATFORM=1');
    $central = json_encode(['label'=>'Français', 'messages'=>['I miei tracker'=>'Mes trackers']], JSON_THROW_ON_ERROR);
    $manifest = static fn(string $pack): string => json_encode(['version'=>1, 'languages'=>[
        ['code'=>'fr', 'label'=>'Français', 'sha256'=>hash('sha256', $pack)],
    ]], JSON_THROW_ON_ERROR);
    $requests = [];
    $remote = static function (string $file) use (&$requests, &$central, $manifest): ?string {
        $requests[] = $file;
        return match ($file) {
            'index.php' => $manifest($central), 'fr.json' => $central, default => null,
        };
    };
    loadLanguage($db, true, $remote);
    check($requests === ['index.php'] && availableLanguages()['fr']['label'] === 'Français',
        'Il menu scopre i file remoti senza scaricare tutte le lingue');
    saveLanguage($db, 'fr', $remote);
    check($requests === ['index.php', 'fr.json'] && currentLanguage() === 'fr' && tr('I miei tracker') === 'Mes trackers',
        'La selezione scarica il file remoto verificando la revisione');
    $central = json_encode(['label'=>'Français', 'messages'=>['I miei tracker'=>'Mes sources']], JSON_THROW_ON_ERROR);
    query($db, 'UPDATE platform_language_cache SET checked_at=0');
    loadLanguage($db, true, $remote);
    check(tr('I miei tracker') === 'Mes sources', 'Il file selezionato si aggiorna automaticamente');
    query($db, 'UPDATE platform_language_cache SET checked_at=0');
    loadLanguage($db, true, static fn() => null);
    check(currentLanguage() === 'fr' && tr('I miei tracker') === 'Mes sources', 'Catalogo e traduzione conservati durante un guasto');
    query($db, 'UPDATE platform_language_cache SET checked_at=0');
    loadLanguage($db, true, static fn(string $file): string => $file === 'index.php' ? $manifest('wrong revision') :
        '{"label":"Français","messages":{"I miei tracker":"Invalide"}}');
    check(tr('I miei tracker') === 'Mes sources', 'Un file remoto con revisione errata non sostituisce la copia valida');
    putenv('APP_LANGUAGE_PLATFORM=0');
    loadLanguage($db);
    saveLanguage($db, 'it');
    check(trackerProbeOrigin('http://127.0.0.1/secret') === null
        && trackerProbeOrigin('https://example.org:8080/') === null, 'Verifica tracker limitata a host DNS e porte standard');
    $probeTracker = saveTracker($db, ['name'=>'Disponibilità demo', 'url'=>'https://example.org/path?key=private'], null);
    $probeId = $probeTracker['id'];
    check(in_array($probeId, dueAvailabilityIds($db), true), 'Tracker in attesa di verifica');
    $probeRow = refreshTrackerAvailability($db, $probeId, static function ($origin, $host, $port): string {
        check([$origin, $host, $port] === ['https://example.org/', 'example.org', 443], 'HEAD solo all’origine senza credenziali');
        return 'online';
    });
    check($probeRow['availability'] === 'online' && record($db, $probeId)['last_sync'] === null
        && !in_array($probeId, dueAvailabilityIds($db), true), 'Stato web separato dal sync e conservato per 30 minuti');
    refreshTrackerAvailability($db, $probeId, static fn() => throw new RuntimeException('Contatto extra'));
    saveTracker($db, ['name'=>'Disponibilità demo', 'url'=>'https://other.example.org/', 'revision'=>$probeTracker['revision']], $probeId);
    check(record($db, $probeId)['availability'] === null
        && refreshTrackerAvailability($db, $probeId, static fn() => 'offline')['availability'] === 'offline',
        'Una modifica all’indirizzo invalida lo stato precedente');
    query($db, 'DELETE FROM trackers WHERE id=?', [$probeId]);
    check(takeRate($db, 'test', 2, 60) && takeRate($db, 'test', 2, 60) && !takeRate($db, 'test', 2, 60), 'Rate limiting atomico');
    query($db, "UPDATE rate_limits SET started=0 WHERE scope='test'");
    check(takeRate($db, 'test', 2, 60), 'Scadenza della finestra di rate limiting');

    $password = 'test-password-' . bin2hex(random_bytes(4));
    $hash = password_hash($password, PASSWORD_ARGON2ID);
    check(password_get_info($hash)['algoName'] === 'argon2id' && password_verify($password, $hash), 'Argon2id');
    $secret = bin2hex(random_bytes(16));
    $packet = encryptSecret($secret);
    check($packet !== $secret && $packet !== encryptSecret($secret) && decryptSecret($packet) === $secret, 'Cifratura autenticata con nonce casuale');
    rejects(422, static fn() => decryptSecret(base64_encode(str_repeat('x', 64))));

    $fixture = [
        'name' => '<b>Fixture</b>', 'uploaded' => 1000, 'downloaded' => 250, 'ratio' => 4.25,
        'credential' => $secret, 'connector_config' => [
            'endpoint' => 'https://example.org/account', 'auth' => 'bearer',
            'map' => ['uploaded' => 'account.up', 'downloaded' => 'account.down', 'user_class' => 'account.class',
                'unread_pm_count' => 'account.unread'],
        ],
    ];
    $row = saveTracker($db, $fixture, null);
    $id = $row['id'];
    check($row['connector'] === 'json' && $row['uploaded'] === 1000 && $row['ratio'] === 4.25 && !array_key_exists('secret', $row)
        && $row['has_secret'] && $db->query('SELECT count(*) FROM snapshots')->fetchColumn() === 1,
        'Creazione, storico manuale e segreto omesso dalla risposta');
    rejects(422, static fn() => saveTracker($db, ['name' => 'invalid', 'url' => 'javascript:alert(1)'], null));
    rejects(422, static fn() => saveTracker($db, ['name' => 'invalid', 'joined_on' => '2025-02-31'], null));
    rejects(409, static fn() => saveTracker($db, $fixture + ['revision' => 999], $id));

    $updated = synchronize($db, $id, static function (string $url, string $host, array $headers) use ($secret): array {
        check($url === 'https://example.org/account' && $host === 'example.org' && $headers === ['Authorization: Bearer ' . $secret],
            'Richiesta al connettore con credenziale corretta');
        return ['account' => ['up' => 12345, 'down' => 42, 'class' => 'Fixture class', 'unread' => 2]];
    });
    check($updated['sync_status'] === 'ok' && $updated['uploaded'] === 12345 && $updated['ratio'] === null
        && $updated['user_class'] === 'Fixture class' && $updated['account_details']->unread_pm_count === 2
        && $db->query('SELECT count(*) FROM snapshots')->fetchColumn() === 2,
        'Sincronizzazione e storico ufficiale');
    rejects(429, static fn() => synchronize($db, $id, static fn() => []));
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$id]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $failed = synchronize($db, $id, static fn() => throw new AppError('Timeout simulato.'));
    check($failed['sync_status'] === 'error' && $failed['sync_error'] === 'Timeout simulato.'
        && $failed['uploaded'] === 12345 && $failed['account_details']->unread_pm_count === 2
        && $db->query('SELECT count(*) FROM snapshots')->fetchColumn() === 2,
        'Conservazione dell’ultimo dato valido in caso di errore');
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$id]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    rejects(409, static fn() => synchronize($db, $id, static function () use ($db, $id): array {
        writeTracker($db, $id, ['uploaded' => 9]);
        return ['account' => ['up' => 400]];
    }));
    check(record($db, $id)['uploaded'] === 9, 'La sincronizzazione non sovrascrive una modifica concorrente');

    $mam = new MamConnector();
    [$url, $headers] = $mam->request([], 'dedicated-session-id');
    check($url === 'https://www.myanonamouse.net/jsonLoad.php?snatch_summary&notif=true' && $headers === ['Cookie: mam_id=dedicated-session-id']
        && $mam->read(['uploaded_bytes' => 100, 'downloaded_bytes' => 40, 'ratio' => '2.5'], [])['ratio'] === '2.5',
        'Connettore MAM con risposta di test');
    rejects(422, static fn() => $mam->read(['error' => 'Unauthorized'], []));
    $mamDetails = $mam->read(['uploaded_bytes'=>100, 'downloaded_bytes'=>40, 'notifs'=>['pms'=>2], 'wedges'=>3,
        'snatch_summary'=>['sSat'=>['count'=>12, 'size'=>300], 'seedHnr'=>['count'=>0], 'seedUnsat'=>['count'=>1, 'size'=>20]]], []);
    check($mamDetails['seeding'] === 13 && normalizeTrackerDetails($mamDetails['account_details'])
        == ['unread_pm_count'=>2, 'seed_size'=>320, 'freeleech_tokens'=>3], 'MAM legge messaggi, token e riepilogo torrent');
    check(normalizeTrackerDetails(['unread_mail'=>'0']) === ['unread_pm_count'=>0]
        && normalizeTrackerDetails(['unread_pm_count'=>true]) === ['unread_mail'=>true], 'Messaggi distinti fra zero e indicatore booleano');

    $export = json_encode(exportData($db), JSON_THROW_ON_ERROR);
    check(!str_contains($export, $secret) && !str_contains($export, $packet), 'Export senza credenziali');
    $document = json_decode($export, true, flags: JSON_THROW_ON_ERROR);
    check(importData($db, $document) === 1 && $db->query('SELECT count(*) FROM snapshots')->fetchColumn() === 2,
        'Reimportazione senza duplicazione dello storico');
    $document['trackers'][] = ['name' => 'Rollback check'];
    $document['trackers'][] = ['name' => ''];
    rejects(422, static fn() => importData($db, $document));
    check($db->query('SELECT count(*) FROM trackers')->fetchColumn() === 1, 'Importazione atomica');
    query($db, 'DELETE FROM trackers WHERE id=?', [$id]);
    check($db->query('SELECT count(*) FROM snapshots')->fetchColumn() === 0, 'Eliminazione con cascata dello storico');

    foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '224.0.0.1', '::1', '::ffff:127.0.0.1',
        'fd00::1', 'fe80::1', '2002:7f00:1::1', '2001:0000::1'] as $ip) {
        check(!publicIp($ip), 'Filtro indirizzo non pubblico ' . $ip);
    }
    check(publicIp('8.8.8.8') && publicIp('2001:4860:4860::8888'), 'Accettazione IPv4 e IPv6 pubblici');
    foreach (['https://127.0.0.1', 'https://localhost', 'https://example.org:8080', 'http://example.org',
        'https://example.org@127.0.0.1', 'file:///etc/passwd'] as $endpoint) {
        rejects(422, static fn() => endpointHost($endpoint));
    }
    $unapproved = $fixture;
    $unapproved['connector_config']['endpoint'] = 'https://example.net/account';
    $row = saveTracker($db, $unapproved, null);
    $result = synchronize($db, $row['id'], static function (): array {
        throw new LogicException('La richiesta non doveva essere inviata.');
    });
    check($result['sync_error'] === 'L’host API personalizzato è bloccato dalla lista opzionale del server.', 'Allowlist verificata prima del trasporto');
    $unit3d = saveTracker($db, [
        'name' => 'UNIT3D fixture', 'connector' => 'json', 'credential' => $secret,
        'connector_config' => ['endpoint' => 'https://example.org/api/user', 'auth' => 'bearer', 'map' => ['ratio' => 'ratio']],
    ], null);
    $config = (array) $unit3d['connector_config'];
    $config['map'] = ['ratio' => 'ratio', 'uploaded' => 'uploaded', 'downloaded' => 'downloaded'];
    $unit3d = saveTracker($db, [
        'name' => $unit3d['name'], 'revision' => $unit3d['revision'], 'connector' => 'json', 'connector_config' => $config,
    ], $unit3d['id']);
    $unit3dId = $unit3d['id'];
    check($unit3d['has_secret'], 'La modifica dei percorsi JSON conserva il token');
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $volumes = synchronize($db, $unit3dId, static function (string $url, string $host, array $headers) use ($secret): array {
        check($headers === ['Authorization: Bearer ' . $secret], 'La sincronizzazione usa il token già salvato');
        return ['uploaded' => "1.25\u{00A0}TiB", 'downloaded' => '512,5 GiB', 'ratio' => '2.50'];
    });
    $point = query($db, 'SELECT * FROM snapshots WHERE tracker_id=? ORDER BY id DESC LIMIT 1', [$unit3dId])->fetch();
    check($volumes['sync_status'] === 'ok' && $volumes['uploaded'] === 1374389534720
        && $volumes['downloaded'] === 550292684800 && $volumes['ratio'] === 2.5
        && $point['uploaded'] === $volumes['uploaded'] && $point['downloaded'] === $volumes['downloaded'],
        'Volumi UNIT3D convertiti in byte e registrati nello storico');
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$unit3dId]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $zero = synchronize($db, $unit3dId, static fn() => ['uploaded' => '50 GiB', 'downloaded' => '0 B', 'ratio' => '∞']);
    check($zero['sync_status'] === 'ok' && $zero['downloaded'] === 0 && $zero['ratio'] === null,
        'UNIT3D con download zero e ratio infinita');
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$unit3dId]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $invalid = synchronize($db, $unit3dId, static fn() => ['uploaded' => '500 Mbps', 'downloaded' => '0 B']);
    check($invalid['sync_status'] === 'error' && $invalid['uploaded'] === $zero['uploaded'],
        'Unità sconosciute non sovrascrivono il dato valido');
    $config['endpoint'] = 'https://example.net/api/user';
    $changed = saveTracker($db, [
        'name' => $unit3d['name'], 'revision' => $invalid['revision'], 'connector' => 'json', 'connector_config' => $config,
    ], $unit3dId);
    check(!$changed['has_secret'], 'Il cambio di endpoint rimuove il token precedente');
    rejects(422, static fn() => connectorConfig('unit3d', ['origin' => 'https://example.org/api/user']));
    rejects(422, static fn() => connectorConfig('unit3d', ['origin' => 'https://example.org/?credential=test']));
    $profile = [
        'name' => 'UNIT3D native', 'connector' => 'unit3d', 'credential' => $secret,
        'connector_config' => ['origin' => 'https://EXAMPLE.ORG:443/'],
    ];
    $native = saveTracker($db, $profile, null);
    $nativeId = $native['id'];
    check($native['connector_config']->origin === 'https://example.org', 'Origine UNIT3D canonica');
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $native = synchronize($db, $nativeId, static function (string $url, string $host, array $headers) use ($secret): array {
        check($url === 'https://example.org/api/user' && $host === 'example.org'
            && $headers === ['Authorization: Bearer ' . $secret], 'Endpoint e Bearer UNIT3D');
        return ['data' => ['uploaded_bytes' => '1073741825', 'uploaded' => '1 GiB', 'downloaded' => '512 MiB',
            'ratio' => '2', 'seedbonus' => "1\u{202F}200", 'seeding' => 3, 'leeching' => 0,
            'hit_and_runs' => 0, 'group' => 'Test group']];
    });
    check($native['sync_status'] === 'ok' && $native['uploaded'] === 1073741825 && $native['downloaded'] === 536870912
        && $native['ratio'] === 2.0 && $native['bonus'] === 1200.0 && $native['seeding'] === 3 && $native['leeching'] === 0
        && $native['hit_run'] === 0 && $native['user_class'] === 'Test group', 'Stato UNIT3D avvolto con byte grezzi, IEC e zero');
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$nativeId]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $partial = synchronize($db, $nativeId, static fn() => ['uploaded' => 'unavailable', 'seeding' => 4]);
    check($partial['sync_status'] === 'ok' && $partial['uploaded'] === $native['uploaded'] && $partial['seeding'] === 4,
        'Risposta UNIT3D parziale conserva gli altri dati');
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$nativeId]);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    $failedNative = synchronize($db, $nativeId, static fn() => ['error' => 'Unauthorized']);
    check($failedNative['sync_status'] === 'error' && $failedNative['uploaded'] === $native['uploaded']
        && $failedNative['seeding'] === 4, 'Risposta UNIT3D senza statistiche conserva i dati');
    $document = exportData($db);
    $nativeConfig = array_values(array_filter($document['trackers'], static fn($tracker) => $tracker['connector'] === 'unit3d'))[0];
    check($nativeConfig['connector_config']->origin === 'https://example.org' && !array_key_exists('secret', $nativeConfig),
        'Profilo UNIT3D esportato senza credenziale');
    $denyInput = $profile;
    $denyInput['connector_config']['origin'] = 'https://example.net';
    $blocked = saveTracker($db, $denyInput, null);
    $blocked = synchronize($db, $blocked['id'], static fn() => throw new LogicException('Contatto inatteso'));
    check($blocked['sync_error'] === 'L’host API personalizzato è bloccato dalla lista opzionale del server.', 'UNIT3D usa la stessa allowlist');
    check(platformConnectorCatalog($db, true, static fn() => null) === null && catalogOptions($db) === [],
        'Prima installazione con piattaforma irraggiungibile: nessun preset incluso');
    rejects(403, static fn() => ConnectorRegistry::checkHost('unit3d', 'seedpool.org', [], $db));
    $centralDefinition = ['version'=>1, 'id'=>'seedpool', 'name'=>'SeedPool', 'connector'=>'unit3d',
        'url'=>'https://seedpool.org', 'acronym'=>'SP'];
    $centralResponse = static fn(array $items): string => json_encode(['version'=>1, 'presets'=>$items], JSON_THROW_ON_ERROR);
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([$centralDefinition]));
    $seedPool = [
        'name' => 'SeedPool test', 'connector' => 'unit3d', 'credential' => $secret,
        'connector_config' => ['origin' => 'https://seedpool.org'],
    ];
    $snapshotCount = (int) $db->query('SELECT count(*) FROM snapshots')->fetchColumn();
    $trackerCount = (int) $db->query('SELECT count(*) FROM trackers')->fetchColumn();
    $check = testTrackerConnection($db, $seedPool, null, static function ($url, $host, $headers) use ($secret): array {
        check($url === 'https://seedpool.org/api/user' && $host === 'seedpool.org'
            && $headers === ['Authorization: Bearer ' . $secret], 'SeedPool ammesso con lista server restrittiva');
        return ['uploaded' => '1 GiB', 'downloaded' => '1 GiB', 'ratio' => '1'];
    });
    check($check === ['ok' => true, 'fields_count' => 3] && (int) $db->query('SELECT count(*) FROM trackers')->fetchColumn() === $trackerCount
        && (int) $db->query('SELECT count(*) FROM snapshots')->fetchColumn() === $snapshotCount,
        'Test connessione senza registrare account o snapshot');
    $savedSeedPool = saveTracker($db, $seedPool, null);
    unset($seedPool['credential']);
    $seedPool['revision'] = $savedSeedPool['revision'];
    $beforeTest = record($db, $savedSeedPool['id']);
    query($db, "DELETE FROM rate_limits WHERE scope LIKE 'api-%'");
    testTrackerConnection($db, $seedPool, $savedSeedPool['id'], static function ($url, $host, $headers) use ($secret): array {
        check($headers === ['Authorization: Bearer ' . $secret], 'Test usa la credenziale salvata solo nella stessa configurazione');
        return ['ratio' => 2];
    });
    check(record($db, $savedSeedPool['id']) === $beforeTest, 'Il test non modifica lo stato della sincronizzazione salvata');
    $changedHost = $seedPool;
    $changedHost['connector_config']['origin'] = 'https://example.net';
    rejects(422, static fn() => testTrackerConnection($db, $changedHost, $savedSeedPool['id'],
        static fn() => throw new LogicException('La vecchia credenziale non deve essere inviata')));
    putenv('APP_ALLOWED_API_HOSTS=');
    $testCustomHost = testTrackerConnection($db, [
        'connector' => 'unit3d', 'credential' => $secret, 'connector_config' => ['origin' => 'https://example.net'],
    ], null, static fn() => ['ratio' => 2]);
    check($testCustomHost['ok'], 'Gli host configurati sono ammessi senza una lista opzionale');
    rejects(422, static fn() => createInitialAdmin($db, 'testadmin', $password, 'different'));
    createInitialAdmin($db, 'testadmin', $password, $password);
    $admin = $db->query('SELECT * FROM admins')->fetch(PDO::FETCH_ASSOC);
    check($admin['email'] === null && password_get_info($admin['password_hash'])['algoName'] === 'argon2id'
        && password_verify($password, $admin['password_hash']), 'Nessuna email richiesta e password Argon2id');
    rejects(409, static fn() => createInitialAdmin($db, 'altro', $password, $password));
    check($db->query('SELECT count(*) FROM admins')->fetchColumn() === 1, 'Un solo amministratore iniziale');
    $extra = normalizeTrackerDetails(trackerApiDetails([
        'uploaded' => '99 GiB', 'real_uploaded' => '5 GiB', 'buffer' => '-1 GiB', 'seeding_size' => '8 GiB',
        'join_date' => '2025-11-05T05:30:22Z', 'unread_pms' => 0, 'need_seed' => 2,
    ]));
    check($extra['real_uploaded'] === 5368709120 && $extra['buffer'] === -1073741824 && $extra['seed_size'] === 8589934592
        && $extra['unread_pm_count'] === 0 && $extra['seed_obligations'] === 2 && $extra['joined_on'] === '2025-11-05',
        'Dettagli tracker tipizzati e contatori distinti');
    $now = time();
    query($db, 'UPDATE trackers SET last_sync=?, next_sync=0 WHERE id=?', [$now - 1700, $nativeId]);
    check(!in_array($nativeId, dueTrackerIds($db, $now), true), 'Tracker non ancora in scadenza');
    rejects(409, static fn() => synchronize($db, $nativeId, static fn() => [], true));
    query($db, 'UPDATE trackers SET last_sync=?, next_sync=0 WHERE id=?', [$now - 1800, $nativeId]);
    check(in_array($nativeId, dueTrackerIds($db, $now), true), 'Tracker in scadenza a 30 minuti');

    $profileApi = new CatalogApiConnector();
    $hawke = catalogApiConfig(['profile' => 'hawkeuno']);
    check($profileApi->request($hawke, 'fixture-key') === ['https://hawke.uno/api/profile', ['Authorization: Bearer fixture-key']]
        && $profileApi->read(['data' => ['uploaded' => '2 GiB', 'downloaded' => 1024, 'active_seeds' => 0]], $hawke)['uploaded'] === 2147483648.0,
        'Hawke-uno usa il proprio endpoint e legge i contatori');
    $neb = catalogApiConfig(['profile' => 'nebulance', 'username' => 'utente & esempio']);
    parse_str(parse_url($profileApi->request($neb, 'fixture-key')[0], PHP_URL_QUERY), $query);
    check($query['user'] === 'utente & esempio' && $query['api_key'] === 'fixture-key'
        && $profileApi->read(['status'=>'success', 'response'=>['Uploaded'=>10, 'IRCKey'=>'private']], $neb)
            === ['uploaded'=>10, 'account_details'=>[]], 'Nebulance codifica i parametri e scarta i campi riservati');
    rejects(422, static fn() => catalogApiConfig(['profile' => 'anthelion']));
    rejects(422, static fn() => catalogApiConfig(['profile' => 'peergarden']));
    rejects(422, static fn() => ConnectorRegistry::checkHost('catalog-api', 'example.org', ['profile' => 'btn']));
    $btn = $profileApi->request(['profile' => 'btn'], 'fixture-key');
    check($btn[0] === 'https://api.broadcasthe.net/' && json_decode($btn[2], true)['params'] === ['fixture-key'],
        'BroadcastTheNet usa JSON-RPC sul solo host API associato');
    foreach ([
        'animebytes' => ['success'=>true, 'upload'=>['account'=>100]],
        'anthelion' => ['status'=>'success', 'response'=>['Uploaded'=>100]],
        'btn' => ['result'=>['Upload'=>100]],
        'redacted' => ['status'=>'success', 'response'=>['stats'=>['uploaded'=>100]]],
        'gazellegames' => ['status'=>'success', 'response'=>['uploaded'=>100]],
        'retroflix' => ['uploaded'=>100],
        'speedapp' => ['uploaded'=>100],
    ] as $profile => $response) {
        check($profileApi->read($response, ['profile' => $profile])['uploaded'] === 100,
            'Contatore del profilo ' . $profile);
    }
    $routes = [];
    $gazelle = fetchConnectorStats($db, 'catalog-api', $profileApi, ['profile' => 'orpheus'], 'fixture-key',
        static function ($url, $host, $headers) use (&$routes): array {
            $routes[] = $url;
            check($host === 'orpheus.network' && $headers === ['Authorization: token fixture-key'],
                'Autenticazione Orpheus vincolata al suo host');
            return ['status' => 'success', 'response' => count($routes) === 1 ? ['id' => 42]
                : ['username' => 'fixture', 'stats' => ['uploaded' => 100, 'downloaded' => 10, 'ratio' => '10']]];
        });
    check($routes === ['https://orpheus.network/ajax.php?action=index', 'https://orpheus.network/ajax.php?action=user&id=42']
        && $gazelle['downloaded'] === 10 && $gazelle['ratio'] === 10.0, 'Gazelle recupera ID e statistiche in due richieste');

    $origin = 'http://192.168.10.5:8080';
    putenv('APP_ALLOWED_SEEDBOX_ORIGINS=');
    check(seedboxSummary($db, static fn() => throw new RuntimeException('Contatto imprevisto')) === ['configured' => false],
        'Riepilogo SeedBox senza connessione se non configurata');
    $apiKey = 'qbt_' . str_repeat('a', 28);
    foreach (['http://169.254.169.254', 'http://127.0.0.1', 'http://192.168.10.5/admin', 'http://user@192.168.10.5'] as $invalid) {
        rejects(422, static fn() => saveSeedbox($db, ['origin' => $invalid, 'api_key' => $apiKey]));
    }
    $config = saveSeedbox($db, ['origin' => $origin, 'api_key' => $apiKey]);
    check($config === ['origin' => $origin, 'client' => 'qbittorrent', 'username' => null]
        && $db->query('SELECT secret FROM seedbox')->fetchColumn() !== $apiKey, 'SeedBox configurabile senza variabile server e con chiave cifrata');
    putenv('APP_ALLOWED_SEEDBOX_ORIGINS=' . $origin);
    rejects(403, static fn() => saveSeedbox($db, ['origin' => 'http://192.168.10.6:8080', 'api_key' => $apiKey]));
    putenv('APP_ALLOWED_SEEDBOX_ORIGINS=');
    $fixtureBox = ['server_state' => ['global_ratio' => '1.2', 'dl_info_speed' => 0, 'up_info_speed' => ['secret' => $apiKey]],
        'trackers' => ['https://announce.example.org/private-passkey/announce' => ['track-one'],
            'https://other.example.net/announce' => ['track-two']],
        'torrents' => ['track-one' => ['name' => 'Demo One', 'state' => 'uploading', 'size' => 100,
            'tracker' => 'https://announce.example.org/private-passkey/announce'],
            'track-two' => ['name' => 'Demo Two', 'state' => 'downloading', 'size' => 200]]];
    $local = seedboxData($db, ['url' => 'https://example.org'], static function ($url, $key) use ($origin, $apiKey, $fixtureBox): array {
        check($url === $origin && $key === $apiKey, 'La chiave SeedBox resta vincolata al client configurato');
        return $fixtureBox;
    });
    $summary = seedboxSummary($db, static function ($url, $key, $summary) use ($origin, $apiKey): array {
        check($url === $origin && $key === $apiKey && $summary, 'La dashboard richiede le sole velocità del client configurato');
        return ['up_info_speed' => 0, 'dl_info_speed' => 1024, 'private_field' => $apiKey];
    });
    check($summary === ['configured' => true, 'upload_speed' => 0, 'download_speed' => 1024],
        'Riepilogo SeedBox con velocità zero e senza campi riservati');
    rejects(502, static fn() => seedboxSummary($db, static fn() => ['up_info_speed' => -1]));
    check($local['totals']['total'] === 1 && $local['totals']['seeding'] === 1 && $local['torrents'][0]['name'] === 'Demo One'
        && !str_contains(json_encode($local), 'private-passkey'), 'Torrent associati al tracker senza esporre announce o passkey');
    $overview = normalizeSeedbox($fixtureBox);
    check($overview['totals']['total'] === 2 && $overview['state']['dl_info_speed'] === 0
        && $overview['state']['up_info_speed'] === null && $overview['state']['global_ratio'] === 1.2,
        'Metriche locali SeedBox tipizzate e separate dai dati del tracker');

    foreach ([false, true] as $modern) {
        $transmission = transmissionSeedbox(static function ($path, $headers, $payload) use ($modern): array {
            check($path === '/transmission/rpc' && in_array('Authorization: Basic ' . base64_encode('user:password'), $headers, true),
                'Autenticazione RPC Transmission sul percorso previsto');
            if (!in_array('X-Transmission-Session-Id: fixture-session', $headers, true)) {
                $responseHeaders = ['x-transmission-session-id'=>['fixture-session']];
                if ($modern) $responseHeaders['x-transmission-rpc-version'] = ['6.0.0'];
                return [409, $responseHeaders, null];
            }
            $method = $payload['method'];
            $result = match ($method) {
                'session_stats' => ['upload_speed'=>0, 'download_speed'=>1000],
                'session-stats' => ['uploadSpeed'=>0, 'downloadSpeed'=>1000],
                'torrent_get', 'torrent-get' => ['torrents'=>[['name'=>'Trasmissione', 'status'=>6, 'trackers'=>[
                    ['announce'=>'https://announce.example.org/credential/announce'],
                ]]]],
            };
            return [200, [], $modern ? ['result'=>$result] : ['result'=>'success', 'arguments'=>$result]];
        }, 'password', 'user', false);
        $transmission = normalizeSeedbox($transmission, ['url'=>'https://example.org']);
        check($transmission['totals']['seeding'] === 1 && !str_contains(json_encode($transmission), 'credential'),
            'Torrent Transmission associato al tracker senza passkey');
    }

    $methods = [];
    $deluge = delugeSeedbox(static function ($path, $headers, $payload) use (&$methods): array {
        check($path === '/json', 'Percorso WebUI Deluge');
        $methods[] = $payload['method'];
        if ($payload['method'] === 'auth.login') {
            return [200, ['set-cookie'=>['_session_id=test-session; Path=/']], ['result'=>true]];
        }
        check($headers === ['Cookie: _session_id=test-session'], 'Sessione Deluge sul solo client selezionato');
        $result = $payload['method'] === 'web.update_ui'
            ? ['connected'=>true, 'stats'=>['upload_rate'=>1, 'download_rate'=>2], 'torrents'=>['hash'=>[
                'name'=>'Torrent Deluge', 'state'=>'Downloading', 'progress'=>50, 'trackers'=>[['url'=>'https://example.org/announce']],
            ]]] : null;
        return [200, [], ['result'=>$result]];
    }, 'password', false);
    check($methods === ['auth.login', 'web.update_ui', 'auth.delete_session']
        && normalizeSeedbox($deluge, ['url'=>'https://example.org'])['torrents'][0]['progress'] === 0.5,
        'Deluge gestisce la sessione e normalizza lo stato dei torrent');
    $savedTransmission = saveSeedbox($db, ['origin'=>$origin, 'client'=>'transmission', 'username'=>'seedbox-user', 'api_key'=>'rpc-password']);
    check($savedTransmission['client'] === 'transmission' && !str_contains(json_encode($savedTransmission), 'rpc-password'),
        'Configurazione Transmission senza password nella risposta');
    rejects(422, static fn() => saveSeedbox($db, ['origin'=>$origin, 'client'=>'deluge']));

    $presetDirectory = $directory . DIRECTORY_SEPARATOR . 'connectors.d';
    mkdir($presetDirectory);
    $preset = ['version'=>1, 'id'=>'fixture-json', 'name'=>'Fixture JSON', 'connector'=>'json', 'url'=>'https://example.org',
        'config'=>['endpoint'=>'https://example.org/account', 'auth'=>'bearer', 'map'=>['unread_pm_count'=>'account.inbox']]];
    file_put_contents($presetDirectory . '/01-valid.json', json_encode($preset));
    file_put_contents($presetDirectory . '/02-duplicate.json', json_encode($preset));
    file_put_contents($presetDirectory . '/03-broken.json', '{');
    [$presets, $errors] = trackerPresets();
    check(count($errors) === 2 && $presets['Fixture JSON'][0] === 'fixture-json'
        && (new JsonConnector())->read(['account'=>['inbox'=>4]], $presets['Fixture JSON'][4])['account_details']['unread_pm_count'] === 4,
        'Preset JSON caricato anche in presenza di file duplicati o malformati');

    check(isset(trackerPresets($db)[0]['SeedPool']) && !isset(trackerPresets($db)[0]['Aither'])
        && isset(trackerPresets($db)[0]['Fixture JSON']), 'Catalogo pubblicato autorevole per gli ufficiali, preset locale disponibile');
    $managed = saveTracker($db, ['name'=>'SeedPool', 'url'=>'https://seedpool.org', 'connector'=>'unit3d',
        'connector_config'=>['origin'=>'https://seedpool.org'], 'preset_id'=>'seedpool', 'uploaded'=>123,
        'credential'=>'seedpool-fixture'], null);
    $managedId = $managed['id'];
    check($managed['preset_id'] === 'seedpool' && in_array($managedId, dueTrackerIds($db), true), 'Account collegato al suo preset');
    rejects(409, static fn() => saveTracker($db, ['name'=>'SeedPool', 'url'=>'https://example.org', 'connector'=>'unit3d',
        'connector_config'=>['origin'=>'https://example.org'], 'preset_id'=>'seedpool'], null));
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    check(isset(platformConnectorCatalog($db, true, static fn() => '{"version":1,"presets":[{}]}')['SeedPool']),
        'Un elenco remoto non valido non ritira i preset attivi');
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([]));
    check(!isset(trackerPresets($db)[0]['SeedPool']) && !in_array($managedId, dueTrackerIds($db), true)
        && !in_array($managedId, dueAvailabilityIds($db), true)
        && publishedTrackerRows($db, [record($db, $managedId)]) === [],
        'Il ritiro toglie il preset, nasconde l’account e disabilita gli aggiornamenti');
    rejects(410, static fn() => synchronize($db, $managedId, static fn() => throw new RuntimeException('Contatto extra')));
    rejects(410, static fn() => refreshTrackerAvailability($db, $managedId, static fn() => throw new RuntimeException('Contatto extra')));
    check($db->query('SELECT count(*) FROM snapshots WHERE tracker_id=' . (int) $managedId)->fetchColumn() === 1
        && decryptSecret(record($db, $managedId)['secret']) === 'seedpool-fixture', 'Il ritiro conserva credenziale e storico');
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([$centralDefinition]));
    check(publishedTrackerRows($db, [record($db, $managedId)])[0]['id'] === $managedId,
        'La ripubblicazione ripristina lo stesso account');

    $source = array_replace($centralDefinition, ['version'=>2, 'icon'=>'seedpool.png', 'recipe'=>[
        'origin'=>'https://seedpool.org', 'auth'=>['mode'=>'bearer'],
        'steps'=>[['id'=>'user', 'path'=>'/api/user', 'root'=>'data', 'method'=>'GET']],
        'fields'=>['uploaded'=>[['path'=>'user.uploaded_bytes']], 'downloaded'=>[['path'=>'user.downloaded_bytes']]],
    ]]);
    $mam = ['version'=>2, 'id'=>'myanonamouse', 'name'=>'MyAnonaMouse', 'connector'=>'mam', 'url'=>'https://www.myanonamouse.net',
        'recipe'=>['origin'=>'https://www.myanonamouse.net', 'auth'=>['mode'=>'cookie', 'name'=>'mam_id'],
            'steps'=>[['id'=>'user', 'path'=>'/jsonLoad.php', 'method'=>'GET', 'query'=>['snatch_summary'=>null, 'notif'=>'true']]],
            'fields'=>['username'=>[['path'=>'user.username']]]]];
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([$source, $mam]));
    $options = array_column(catalogOptions($db), null, 'id');
    check(array_keys($options) === ['fixture-json', 'myanonamouse', 'seedpool'],
        'La lista contiene i due preset pubblicati e il solo preset locale');
    $option = $options['seedpool'];
    check($option['connector'] === 'recipe' && $option['icon'] === 'seedpool.png', 'Il catalogo espone la ricetta e la sua icona');
    $recipeTracker = saveTracker($db, ['name'=>'SeedPool recipe', 'url'=>$option['url'], 'connector'=>'recipe',
        'connector_config'=>(array) $option['config'], 'preset_id'=>'seedpool', 'credential'=>'synthetic-recipe-key'], null);
    $sameHost = $source;
    $sameHost['recipe']['steps'][0]['path'] = '/fixture-profile';
    $sameHost['recipe']['fields']['uploaded'] = [['path'=>'user.credited']];
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([$sameHost]));
    $syncedRecipe = synchronize($db, $recipeTracker['id'], static function ($url, $host, $headers): array {
        check($url === 'https://seedpool.org/fixture-profile' && $headers === ['Authorization: Bearer synthetic-recipe-key'],
            'Un aggiornamento dei parametri sullo stesso host usa la ricetta aggiornata');
        return ['data'=>['credited'=>111,'downloaded_bytes'=>4]];
    });
    check($syncedRecipe['uploaded'] === 111, 'Mapping aggiornato senza cambiare la credenziale');
    $newHost = $sameHost;
    $newHost['recipe']['origin'] = 'https://api.example.net';
    query($db, 'UPDATE platform_connector_catalog SET checked_at=0');
    platformConnectorCatalog($db, true, static fn() => $centralResponse([$newHost]));
    query($db, 'UPDATE trackers SET next_sync=0 WHERE id=?', [$recipeTracker['id']]);
    $changedRecipe = synchronize($db, $recipeTracker['id'], static fn() => throw new RuntimeException('Contatto extra'));
    check($changedRecipe['sync_status'] === 'error' && str_contains($changedRecipe['sync_error'], 'connessione è cambiata'),
        'Un nuovo host non riceve la credenziale salvata');

    $mamDefinition = (array) $options['myanonamouse']['config'];
    $engine = new RecipeConnector();
    check($engine->request($mamDefinition, 'synthetic-cookie')[0] === 'https://www.myanonamouse.net/jsonLoad.php?snatch_summary&notif=true',
        'La ricetta MAM preserva il parametro senza valore e l’endpoint notifiche');
    $btnDefinition = recipeConnectorConfig(['recipe'=>[
        'origin'=>'https://api.broadcasthe.net', 'auth'=>['mode'=>'rpc'],
        'steps'=>[['id'=>'user', 'path'=>'/', 'method'=>'POST', 'root'=>'result', 'rpc_method'=>'userInfo']],
        'fields'=>['uploaded'=>[['path'=>'user.Upload']]],
    ]]);
    check(json_decode($engine->request($btnDefinition, 'synthetic-rpc-key')[2], true)['method'] === 'userInfo',
        'La ricetta BroadcastTheNet usa il metodo di sola lettura previsto');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR9sAAAAASUVORK5CYII=');
    [$iconType, $iconBody] = trackerIcon($db, 'seedpool.png', static fn() => $png);
    check($iconType === 'image/png' && trackerIcon($db, 'seedpool.png', static fn() => null)[1] === $iconBody,
        'Icona PNG validata e servita anche dalla cache');
    rejects(404, static fn() => trackerIcon($db, '../seedpool.png'));

    $many = ['server_state'=>[], 'torrents'=>array_fill(0, 501, ['name'=>'Unassociated'])];
    $many['torrents']['last'] = ['name'=>'Last tracker torrent', 'tracker'=>'https://tracker.example.net/secret-passkey'];
    $torrentCatalog = normalizeSeedbox($many, catalog: [['id'=>15,'name'=>'Fixture Tracker','url'=>'https://example.net']]);
    check(count($torrentCatalog['torrents']) === 502 && $torrentCatalog['torrents'][501]['tracker_ids'] === [15]
        && !str_contains(json_encode($torrentCatalog), 'secret-passkey'), 'Il filtro può includere torrent oltre i primi 500 senza esporre announce');
    echo "Tutti i test applicativi superati.\n";
} finally {
    $db = null;
    if (isset($presetDirectory)) {
        foreach (glob($presetDirectory . '/*.json') as $file) unlink($file);
        rmdir($presetDirectory);
    }
    if (is_dir($directory . '/icon-cache')) {
        unlink($directory . '/icon-cache/seedpool.png');
        rmdir($directory . '/icon-cache');
    }
    foreach (glob($directory . DIRECTORY_SEPARATOR . 'beagletrack.sqlite*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}
