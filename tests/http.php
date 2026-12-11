<?php
declare(strict_types=1);

// Run against a fresh instance, with no administrator login attempts in the last 15 minutes.
$base = rtrim($argv[1] ?? '', '/');
$user = $argv[2] ?? '';
$password = rtrim(fgets(STDIN) ?: '', "\r\n");
if ($base === '' || $user === '' || $password === '') {
    fwrite(STDERR, "Uso: php tests/http.php <URL di prova> <utente> (password da stdin)\n");
    exit(2);
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "OK  $message\n";
}

$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15]);

function http(string $path, int $status, ?string $body = null, array $headers = []): array
{
    global $curl, $base;
    curl_setopt_array($curl, [CURLOPT_URL => $base . $path, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    } else {
        curl_setopt($curl, CURLOPT_HTTPGET, true);
    }
    $res = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($res === false || $code !== $status) {
        throw new RuntimeException($path . ': atteso ' . $status . ', ricevuto ' . $code . ' ' . curl_error($curl));
    }
    return str_split_at($res, curl_getinfo($curl, CURLINFO_HEADER_SIZE));
}

function str_split_at(string $value, int $offset): array
{
    return [substr($value, 0, $offset), substr($value, $offset)];
}

function csrf(string $html): string
{
    if (!preg_match('/<meta name="csrf-token" content="([a-f0-9]{64})"/', $html, $match)) {
        throw new RuntimeException('Token CSRF assente.');
    }
    return $match[1];
}

[, $health] = http('/?api=health', 200);
expect(json_decode($health, true)['ok'] === true, 'Healthcheck');
$setupHeaders = '';
if (($argv[3] ?? '') === '--setup') {
    [$setupHeaders, $page] = http('/', 200);
    expect(str_contains($page, 'value="setup"') && str_contains($page, 'name="password_confirmation"')
        && !str_contains($page, 'name="email"') && !str_contains($page, 'name="setup_token"') && str_contains($page, '<html lang="en"')
        && preg_match('/^Set-Cookie: beagletrack(?:_[a-z0-9]{8,24})?_setup=/mi', $setupHeaders) === 1,
        'Modulo e sessione di prima configurazione');
    $setup = ['action' => 'setup', 'csrf' => csrf($page), 'username' => $user,
        'password' => $password, 'password_confirmation' => $password];
    http('/', 403, http_build_query(['csrf' => 'invalid'] + $setup));
    [, $mismatch] = http('/', 422, http_build_query(['password_confirmation' => 'different'] + $setup));
    expect(str_contains($mismatch, 'Passwords do not match.'), 'Conferma password non corrispondente respinta');
    http('/', 303, http_build_query($setup));
    [, $page] = http('/', 200);
    expect(!str_contains($page, 'value="setup"'), 'Registrazione disattivata dopo il primo amministratore');
    http('/', 409, http_build_query(['csrf' => csrf($page)] + $setup));
    $path = rtrim(parse_url($base, PHP_URL_PATH) ?: '', '/') . '/';
    expect(str_contains($page, 'src="' . $path . 'assets/beagle.svg"')
        && stripos($setupHeaders, 'path=' . $path) !== false, 'Asset e cookie seguono il percorso di installazione');
}
[$headers, $html] = http('/', 200);
expect(stripos($setupHeaders . $headers, 'HttpOnly') !== false && stripos($setupHeaders . $headers, 'SameSite=Strict') !== false
    && stripos($headers, 'Content-Security-Policy:') !== false && str_contains($html, 'Sign in to BeagleTrack'),
    'Login e intestazioni di sicurezza');
[, $unauthorized] = http('/?api=trackers', 401);
expect(json_decode($unauthorized, true) === ['error'=>'Sign in to continue.'], 'Unauthenticated API response defaults to English');
http('/?api=export', 401);
http('/?api=test-connection', 401, '{}', ['Content-Type: application/json']);
http('/?api=seedbox-config', 401);
http('/?api=seedbox-summary', 401);
http('/?api=due-availability', 401);
http('/?api=news', 401);
http('/beagletrack.sqlite', 404);
http('/app/schema.sql', 404);
http('/secrets/beagletrack.ini', 404);
http('/.git/config', 404);
$token = csrf($html);
$login = ['action' => 'login', 'username' => $user, 'password' => $password, 'csrf' => $token];
[, $invalidSession] = http('/', 403, http_build_query(['csrf' => 'errato'] + $login));
expect(str_contains($invalidSession, 'Invalid session or request. Reload the page.'), 'The HTTP session error is shown in English');
$wrong = http_build_query(['password' => 'test errato'] + $login);
http('/', 401, $wrong);
http('/', 303, http_build_query($login));
[, $html] = http('/', 200);
$newToken = csrf($html);
expect($newToken !== $token && str_contains($html, 'Welcome to BeagleTrack') && str_contains($html, 'Add your first tracker'),
    'Rotazione token e dashboard di benvenuto in inglese');
$headers = ['Content-Type: application/json', 'X-CSRF-Token: ' . $newToken];
[, $invalidJson] = http('/?api=theme', 400, '{', $headers);
expect(json_decode($invalidJson, true) === ['error'=>'Invalid JSON document.'], 'Invalid JSON preserves the API error response');

$invalidAnnounceHosts = json_encode(['name'=>'Localization fixture', 'announce_hosts'=>['invalid-type']], JSON_THROW_ON_ERROR);
[, $englishValidation] = http('/?api=create', 422, $invalidAnnounceHosts, $headers);
expect(json_decode($englishValidation, true, 512, JSON_THROW_ON_ERROR) === ['error'=>'Invalid text: Announce hosts.'],
    'The API returns the English validation message to the frontend with a string error field');

$connector = ['name'=>'Localization fixture', 'connector'=>'json', 'connector_config'=>[
    'endpoint'=>'https://example.org/api', 'auth'=>'bearer', 'map'=>['uploaded'=>'bad path'],
]];
[, $invalidPath] = http('/?api=test-connection', 422, json_encode($connector), $headers);
expect(json_decode($invalidPath, true) === ['error'=>'Invalid JSON path: uploaded.'], 'Connector errors retain the JSON field in English');

$connector['connector_config']['map']['uploaded'] = 'uploaded';
[, $created] = http('/?api=create', 201, json_encode($connector), $headers);
$fixtureId = json_decode($created, true)['id'];
[, $failedSync] = http('/?api=sync&id=' . $fixtureId, 200, '{}', $headers);
$sync = json_decode($failedSync, true);
expect($sync['sync_status'] === 'error' && $sync['sync_error'] === 'Enter a valid bearer token.',
    'Sync returns a localized string with the existing API shape and status');

http('/?api=theme', 200, '{"theme":"light"}', $headers);
[, $englishAfterTheme] = http('/', 200);
expect(str_contains($englishAfterTheme, '<html lang="en" data-theme="light">'), 'Il primo salvataggio del tema conserva la lingua predefinita');
http('/', 403, http_build_query(['action'=>'language', 'csrf'=>'invalid', 'language'=>'en']));
http('/', 303, http_build_query(['action'=>'language', 'csrf'=>$newToken, 'language'=>'en']));
[, $english] = http('/', 200);
expect(str_contains($english, '<html lang="en"') && str_contains($english, 'My trackers'), 'Lingua applicata alla dashboard');
http('/', 303, http_build_query(['action'=>'language', 'csrf'=>$newToken, 'language'=>'it']));
[, $italian] = http('/', 200);
expect(str_contains($italian, '<html lang="it"') && str_contains($italian, 'Aggiungi il primo tracker'), 'Italiano disponibile nelle impostazioni');
[, $italianValidation] = http('/?api=create', 422, $invalidAnnounceHosts, $headers);
expect(json_decode($italianValidation, true, 512, JSON_THROW_ON_ERROR) === ['error'=>'Testo non valido: Host di announce.'],
    'The same API validation error reaches the frontend in Italian with the same status and JSON shape');
[, $italianDetail] = http('/?api=tracker-detail&id=' . $fixtureId, 200);
[, $italianTrackers] = http('/?api=trackers', 200);
$italianRows = array_column(json_decode($italianTrackers, true), null, 'id');
$italianError = 'Inserisci un token Bearer valido.';
expect(json_decode($italianDetail, true)['tracker']['sync_error'] === $italianError
    && $italianRows[$fixtureId]['sync_error'] === $italianError, 'Previously stored sync errors follow the selected language in detail and list');
http('/?api=delete&id=' . $fixtureId, 200, json_encode(['revision'=>$sync['revision']]), $headers);
[, $newsItalian] = http('/?page=news', 200);
expect(str_contains($newsItalian, '<html lang="it"') && str_contains($newsItalian, 'lang="en" aria-label="News"')
    && str_contains($newsItalian, 'Load more news'), 'News in inglese anche con interfaccia italiana');
http('/?page=settings', 403, http_build_query(['action'=>'theme', 'csrf'=>'invalid', 'theme'=>'light']));
http('/?page=settings', 422, http_build_query(['action'=>'theme', 'csrf'=>$newToken, 'theme'=>'invalid']));
http('/?page=settings', 303, http_build_query(['action'=>'theme', 'csrf'=>$newToken, 'theme'=>'system']));
[, $settings] = http('/?page=settings', 200);
expect(str_contains($settings, '<html lang="it" data-theme="system">')
    && str_contains($settings, 'media="(prefers-color-scheme: light)"'), 'Tema salvato senza modificare la lingua');
http('/?api=news&before[]=1', 400);
http('/?api=test-connection', 403, '{"connector":"manual"}', ['Content-Type: application/json']);
http('/?api=test-connection', 409, '{"connector":"manual"}', $headers);

$seedbox = ['origin' => 'http://192.168.10.5:8080', 'api_key' => 'qbt_' . str_repeat('a', 28)];
$seedboxJson = json_encode($seedbox, JSON_THROW_ON_ERROR);
http('/?api=seedbox-config', 403, $seedboxJson, ['Content-Type: application/json']);
[, $savedSeedbox] = http('/?api=seedbox-config', 200, $seedboxJson, $headers);
[, $readSeedbox] = http('/?api=seedbox-config', 200);
expect(json_decode($savedSeedbox, true) === ['origin' => $seedbox['origin'], 'client' => 'qbittorrent', 'username' => null]
    && $savedSeedbox === $readSeedbox,
    'Configurazione web SeedBox con CSRF e chiave esclusa dalla risposta');
http('/?api=seedbox-config', 200, '{"remove":true}', $headers);
[, $summary] = http('/?api=seedbox-summary', 200);
expect(json_decode($summary, true) === ['configured' => false], 'Dashboard SeedBox senza configurazione');

$fixture = ['name' => "O'Brien <img src=x onerror=alert(1)>", 'uploaded' => 1048576, 'downloaded' => 524288];
$body = json_encode($fixture, JSON_THROW_ON_ERROR);
http('/?api=create', 403, $body, ['Content-Type: application/json', 'X-CSRF-Token: ' . $token]);
[, $json] = http('/?api=create', 201, $body, $headers);
$row = json_decode($json, true);
expect($row['name'] === $fixture['name'] && $row['uploaded'] === 1048576, 'Creazione autenticata con apostrofo e caratteri HTML memorizzati come testo');
$id = $row['id'];
[, $json] = http('/?api=history&id=' . $id, 200);
expect(count(json_decode($json, true)) === 1, 'Storico dopo inserimento manuale');
$fixture['downloaded'] = 0;
[, $json] = http('/?api=update&id=' . $id, 200, json_encode($fixture + ['revision' => $row['revision']]), $headers);
$row = json_decode($json, true);
expect($row['downloaded'] === 0, 'Aggiornamento e valori zero');
[, $trackersBeforeSettings] = http('/?api=trackers', 200);
[, $historyBeforeSettings] = http('/?api=history&id=' . $id, 200);
http('/?api=seedbox-config', 200, $seedboxJson, $headers);
http('/?api=theme', 403, '{"theme":"light"}', ['Content-Type: application/json']);
[, $themeSaved] = http('/?api=theme', 200, '{"theme":"light"}', $headers);
expect(json_decode($themeSaved, true) === ['theme'=>'light'], 'Il tema si salva con una richiesta indipendente');
http('/?api=language', 200, '{"language":"en"}', $headers);
[, $seedboxAfterSettings] = http('/?api=seedbox-config', 200);
[, $settings] = http('/?page=settings', 200);
expect($seedboxAfterSettings === $savedSeedbox && str_contains($settings, '<html lang="en" data-theme="light">')
    && str_contains($settings, 'value="' . $seedbox['origin'] . '"') && !str_contains($settings, $seedbox['api_key']),
    'Lingua, tema e SeedBox sono indipendenti e il segreto non appare nel modulo');
http('/?api=seedbox-config', 200, '{"remove":true}', $headers);
[, $settingsAfterDisconnect] = http('/?page=settings', 200);
[, $trackersAfterSettings] = http('/?api=trackers', 200);
[, $historyAfterSettings] = http('/?api=history&id=' . $id, 200);
expect(str_contains($settingsAfterDisconnect, '<html lang="en" data-theme="light">')
    && $trackersBeforeSettings === $trackersAfterSettings && $historyBeforeSettings === $historyAfterSettings,
    'Tema, lingua e SeedBox non cambiano tracker o storico; lo scollegamento mantiene le preferenze');
http('/?api=language', 200, '{"language":"it"}', $headers);
http('/?api=sync&id=' . $id, 409, '{}', $headers);
[, $export] = http('/?api=export', 200);
[, $result] = http('/?api=import', 200, $export, $headers);
expect(json_decode($result, true)['count'] === count(json_decode($export, true)['trackers']), 'Export e import tramite HTTP');
[, $result] = http('/?api=trackers', 200);
$matches = array_values(array_filter(json_decode($result, true), static fn(array $item) => $item['id'] === $id));
http('/?api=delete&id=' . $id, 200, json_encode(['revision' => $matches[0]['revision']]), $headers);
http('/?api=history&id=' . $id, 404);
http('/', 303, http_build_query(['action' => 'logout', 'csrf' => $newToken]));
http('/?api=trackers', 401);
[, $html] = http('/', 200);
$wrong = http_build_query(['password' => 'test errato', 'csrf' => csrf($html)] + $login);
for ($i = 0; $i < 8; $i++) {
    http('/', 401, $wrong);
}
http('/', 429, $wrong);
expect(true, 'Logout, accesso revocato e blocco dopo otto tentativi');
