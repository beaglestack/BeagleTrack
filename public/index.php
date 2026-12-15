<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80300) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('BeagleTrack requires PHP 8.3 or newer.');
}

require __DIR__ . '/../app/bootstrap.php';

header('Content-Security-Policy: default-src \'none\'; script-src \'self\'; style-src \'self\'; font-src \'self\'; img-src \'self\'; connect-src \'self\'; base-uri \'none\'; form-action \'self\'; frame-ancestors \'none\'');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header_remove('X-Powered-By');

if (!in_array(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), [appUrl(), appUrl('index.php')], true)) {
    http_response_code(404);
    exit;
}
$api = $_GET['api'] ?? null;
$method = $_SERVER['REQUEST_METHOD'];
$db = null;
$error = null;
$admin = null;
$initialized = false;
$theme = 'dark';
$installation = ['version'=>true, 'extensions'=>false, 'storage'=>false];

function jsonResponse($value, int $status = 200): void
{
    $body = json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo $body;
    exit;
}

function localizeTrackerResponse(array $tracker): array
{
    if (isset($tracker['sync_error'])) {
        $tracker['sync_error'] = localizeErrorMessage($tracker['sync_error']);
    }
    return $tracker;
}

function requestId(): int
{
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        throw new AppError('Identificatore tracker non valido.', 400);
    }
    return $id;
}

function jsonInput(): array
{
    $limit = 8 * 1024 * 1024;
    requireSize($limit);
    if (!preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
        throw new AppError('Invia i dati in formato JSON.', 415);
    }
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($body === false || strlen($body) > $limit) {
        throw new AppError('Dimensione della richiesta eccessiva.', 413);
    }
    try {
        $input = json_decode($body, true, RECIPE_V4_DEPTH+3, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new AppError('Documento JSON non valido.', 400);
    }
    if (!is_array($input)) {
        throw new AppError('Documento JSON non valido.', 400);
    }
    return $input;
}

function saveTheme(PDO $db, $theme): string
{
    if (!in_array($theme, ['light', 'dark', 'system'], true)) throw new AppError('Tema non valido.');
    query($db, "INSERT INTO app_preferences(id, language, theme) VALUES(1, ?, ?) ON CONFLICT(id) DO UPDATE SET theme=excluded.theme",
        [DEFAULT_LANGUAGE, $theme]);
    return $theme;
}

try {
    $installation = installationChecks();
    if (in_array(false, $installation, true)) {
        if ($api !== null) jsonResponse(['ok'=>false], 503);
        http_response_code(503);
        require __DIR__ . '/../app/view.php';
        exit;
    }
    $db = database();
    if ($api === 'health' && $method === 'GET') {
        if (adminExists($db)) encryptionKey();
        jsonResponse(['ok' => true]);
    }
    $initialized = adminExists($db);
    $theme = $db->query('SELECT theme FROM app_preferences WHERE id=1')->fetchColumn() ?: 'dark';
    beginSession(!$initialized && $api === null);
    $admin = $_SESSION['admin'] ?? null;
    $refreshLanguages = $admin !== null && $api === null && $method === 'GET';
    if ($refreshLanguages) session_write_close();
    loadLanguage($db, $refreshLanguages);
    if ($refreshLanguages) platformConnectorCatalog($db, true);
    if ($api !== null) {
        if ($admin === null) {
            throw new AppError('Accedi per continuare.', 401);
        }
        if ($method === 'POST') {
            checkCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        }
        session_write_close();
        if ($method === 'POST' && in_array($api, ['sync', 'sync-due', 'test-connection', 'tracker-availability', 'create'], true)) {
            platformConnectorCatalog($db, true);
        }
        switch ([$method, $api]) {
            case ['GET', 'trackers']:
                platformConnectorCatalog($db, true);
                $rows = $db->query('SELECT * FROM trackers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
                $icons = array_column(catalogOptions($db), 'icon', 'id');
                jsonResponse(array_map(static fn(array $row): array => localizeTrackerResponse(publicTracker($row))
                    + ['icon'=>$icons[$row['preset_id'] ?? ''] ?? null], publishedTrackerRows($db, $rows)));
            case ['GET', 'tracker-presets']:
                platformConnectorCatalog($db, true);
                jsonResponse(catalogOptions($db));
            case ['POST', 'tracker-catalog-refresh']:
                platformConnectorCatalog($db,true,diagnostics:$diagnostics,interval:15);
                jsonResponse(['presets'=>catalogOptions($db),'status'=>$diagnostics,'local_errors'=>trackerPresets($db)[1]]);
            case ['POST', 'decode-tracker-preset']:
                [$name,$entry]=decodeTrackerPreset(jsonInput());
                [$presetId,$type,$acronym,$url,$legacy]=$entry;
                $config=$entry[5] ?? $legacy;
                if (isset($entry[5])) $type='recipe';
                jsonResponse(['id'=>$presetId,'name'=>$name,'connector'=>$type,'acronym'=>$acronym,
                    'url'=>$url,'config'=>(object)$config,'managed'=>false,
                    'credential_usage'=>(object) recipeConnectorCredentialUsage($config)]);
            case ['GET', 'tracker-icon']:
                [$mime, $body] = trackerIcon($db, $_GET['name'] ?? null);
                header('Content-Type: ' . $mime);
                header('Cache-Control: private, max-age=300');
                echo $body;
                exit;
            case ['GET', 'tracker-detail']:
                $id = requestId();
                $tracker = publicTracker(requirePublishedTracker($db, record($db, $id)));
                $history = query($db, 'SELECT * FROM snapshots WHERE tracker_id=? ORDER BY recorded_at DESC,id DESC LIMIT 10', [$id])
                    ->fetchAll(PDO::FETCH_ASSOC);
                jsonResponse(['tracker' => localizeTrackerResponse($tracker), 'history' => $history]);
            case ['GET', 'tracker-seedbox']:
                jsonResponse(seedboxData($db, requirePublishedTracker($db, record($db, requestId()))));
            case ['GET', 'seedbox-config']:
                jsonResponse(seedboxStatus($db));
            case ['GET', 'news']:
                $before = isset($_GET['before']) ? requestNewsCursor($_GET['before']) : null;
                jsonResponse(newsPage($before));
            case ['GET', 'seedbox-summary']:
                jsonResponse(seedboxSummary($db));
            case ['GET', 'seedbox']:
                jsonResponse(seedboxData($db, browser: ($_GET['view'] ?? null) === 'torrents'));
            case ['GET', 'due-trackers']:
                jsonResponse(dueTrackerIds($db));
            case ['GET', 'due-availability']:
                jsonResponse(dueAvailabilityIds($db));
            case ['GET', 'history']:
                $id = requestId();
                requirePublishedTracker($db, record($db, $id));
                $points = query($db, 'SELECT * FROM snapshots WHERE tracker_id=? ORDER BY recorded_at DESC,id DESC LIMIT 1000',
                    [$id])->fetchAll(PDO::FETCH_ASSOC);
                jsonResponse(array_reverse($points));
            case ['GET', 'export']:
                $export = exportData($db);
                header('Content-Disposition: attachment; filename="beagletrack.json"');
                jsonResponse($export);
            case ['POST', 'create']:
                jsonResponse(localizeTrackerResponse(saveTracker($db, jsonInput(), null)), 201);
            case ['POST', 'update']:
                jsonResponse(localizeTrackerResponse(saveTracker($db, jsonInput(), requestId())));
            case ['POST', 'delete']:
                $change = query($db, 'DELETE FROM trackers WHERE id=? AND revision=?', [requestId(), jsonInput()['revision'] ?? -1]);
                if ($change->rowCount() === 0) {
                    throw new AppError('Il tracker non esiste più o è stato modificato.', 409);
                }
                jsonResponse(['ok' => true]);
            case ['POST', 'sync']:
                $input=isset($_SERVER['CONTENT_TYPE']) && $_SERVER['CONTENT_TYPE']!=='' ? jsonInput() : [];
                jsonResponse(localizeTrackerResponse(synchronize($db,requestId(),input:$input)));
            case ['POST', 'sync-due']:
                jsonResponse(localizeTrackerResponse(synchronize($db, requestId(), onlyDue: true)));
            case ['POST', 'tracker-availability']:
                jsonResponse(refreshTrackerAvailability($db, requestId()));
            case ['POST', 'seedbox-config']:
                jsonResponse(saveSeedbox($db, jsonInput()));
            case ['POST', 'theme']:
                jsonResponse(['theme'=>saveTheme($db, jsonInput()['theme'] ?? null)]);
            case ['POST', 'language']:
                saveLanguage($db, jsonInput()['language'] ?? null);
                jsonResponse(['language'=>currentLanguage()]);
            case ['POST', 'test-connection']:
                jsonResponse(testTrackerConnection($db, jsonInput(), isset($_GET['id']) ? requestId() : null));
            case ['POST', 'import']:
                jsonResponse(['count' => importData($db, jsonInput())]);
            default:
                throw new AppError('Operazione non disponibile.', 404);
        }
    }
    if ($method === 'POST') {
        requireSize(8192);
        checkCsrf($_POST['csrf'] ?? null);
        if ($admin !== null && ($_POST['action'] ?? '') === 'language') {
            saveLanguage($db, $_POST['language'] ?? null);
            header('Location: ' . appUrl('?page=settings#language-settings'), true, 303);
            exit;
        }
        if ($admin !== null && ($_POST['action'] ?? '') === 'theme') {
            saveTheme($db, $_POST['theme'] ?? null);
            header('Location: ' . appUrl('?page=settings#theme-settings'), true, 303);
            exit;
        }
        if ($admin !== null && ($_POST['action'] ?? '') === 'logout') {
            endSession();
            header('Location: ' . appUrl(), true, 303);
            exit;
        }
        if ($initialized && $admin === null && ($_POST['action'] ?? '') === 'login') {
            if (login($db, $_POST['username'] ?? null, $_POST['password'] ?? null)) {
                header('Location: ' . appUrl(), true, 303);
                exit;
            }
            throw new AppError('Nome utente o password non validi.', 401);
        }
        if (($_POST['action'] ?? '') === 'setup') {
            if ($initialized) {
                throw new AppError('L’amministratore è già configurato.', 409);
            }
            if (!takeRate($db, 'setup', 8, 900)) {
                throw new AppError('Troppi tentativi di configurazione. Riprova tra qualche minuto.', 429);
            }
            createInitialAdmin($db, $_POST['username'] ?? null, $_POST['password'] ?? null,
                $_POST['password_confirmation'] ?? null);
            endSession();
            header('Location: ' . appUrl('?setup=complete'), true, 303);
            exit;
        }
        throw new AppError('Operazione non disponibile.', 405);
    }
    if ($method !== 'GET') {
        throw new AppError('Metodo non consentito.', 405);
    }
} catch (AppError $exception) {
    $error = localizeErrorMessage($exception->getMessage());
    if ($api !== null) {
        jsonResponse(['error' => $error], $exception->status);
    }
    http_response_code($exception->status);
} catch (Throwable $exception) {
    error_log('BeagleTrack: ' . $exception::class . ' in ' . basename($exception->getFile()) . ':' . $exception->getLine());
    $error = tr('Servizio temporaneamente non disponibile.');
    if ($api !== null) {
        jsonResponse(['error' => $error], 500);
    }
    http_response_code(500);
}

require __DIR__ . '/../app/view.php';
