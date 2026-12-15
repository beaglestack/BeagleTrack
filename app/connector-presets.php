<?php
declare(strict_types=1);

function readTrackerPreset(string $file): array
{
    if (is_link($file) || !is_file($file)) {
        throw new AppError('Usa un file JSON nella cartella.');
    }
    $content = @file_get_contents($file, false, null, 0, RECIPE_V4_SIZE + 1);
    if ($content === false || strlen($content) > RECIPE_V4_SIZE) {
        throw new AppError('File preset illeggibile o superiore a 64 KiB.');
    }
    $definition = json_decode($content, true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
    if (($definition['version'] ?? null) !== 4 && strlen($content)>16384) throw new AppError('File legacy superiore a 16 KiB.');
    return decodeTrackerPreset($definition);
}

function validTrackerPresetId(mixed $id): bool
{
    return is_string($id) && $id !== 'custom' && preg_match('/\A[a-z0-9][a-z0-9_-]{0,47}\z/', $id) === 1;
}

function decodeTrackerPreset(mixed $preset): array
{
    if (is_array($preset) && ($preset['version'] ?? null) === 4) {
        $definition = validateRecipeV4($preset);
        $identity = $definition['identity'];
        $url = ($identity['url'] ?? '') ?: $identity['origin'];
        $entry = ['recipe_v4'=>$definition];
        return [$identity['name'],[$identity['id'],'recipe',$identity['acronym'] ?? '',$url,$entry,$entry,null]];
    }
    if (!is_array($preset) || !in_array($preset['version'] ?? null, [1, 2], true)
        || array_diff(array_keys($preset), ['version', 'id', 'name', 'acronym', 'url', 'connector', 'config', 'recipe', 'icon'])) {
        throw new AppError('Formato preset non valido.');
    }
    $name = cleanText($preset['name'] ?? null, 100, 'Nome');
    $id = $preset['id'] ?? null;
    if ($name === null || !validTrackerPresetId($id) || str_contains($id,'_')) {
        throw new AppError('Nome o ID non valido.');
    }
    $acronym = cleanText($preset['acronym'] ?? null, 16, 'Acronimo') ?? '';
    $type = $preset['connector'] ?? null;
    $url = cleanText($preset['url'] ?? null, 1024, 'URL');
    $config = $preset['config'] ?? [];
    if ($url === null || !in_array($type, ['unit3d', 'json', 'catalog-api', 'mam', 'recipe'], true)) {
        throw new AppError('Configura un URL HTTPS e un connettore supportato.');
    }
    $host = endpointHost($url);
    if ($preset['version'] === 2) {
        $icon = $preset['icon'] ?? null;
        if ($icon !== null && (!is_string($icon) || !in_array($icon, [$id . '.png', $id . '.webp'], true))) {
            throw new AppError('Nome icona non valido.');
        }
        $recipeConfig = recipeConnectorConfig(['recipe'=>$preset['recipe'] ?? null]);
        $legacy = match ($type) {
            'unit3d' => ['origin' => 'https://' . $host],
            'catalog-api' => ['profile' => $config['profile'] ?? $id],
            default => [],
        };
        return [$name, [$id, $type, $acronym, $url, $legacy, $recipeConfig, $icon]];
    }
    if ($type === 'recipe' || isset($preset['recipe']) || isset($preset['icon'])) {
        throw new AppError('Ricetta del connettore non valida.');
    }
    $allowed = match ($type) {
        'unit3d', 'mam' => [],
        'json' => ['endpoint', 'auth', 'cookie', 'map'],
        'catalog-api' => ['profile'],
    };
    if (!is_array($config) || array_diff(array_keys($config), $allowed)) {
        throw new AppError('Configurazione del connettore non valida.');
    }
    $config = match ($type) {
        'unit3d' => unit3dConnectorConfig(['origin' => $url]),
        'json' => jsonPresetConfig($config, $host),
        'mam' => $host === MamConnector::HOST ? [] : throw new AppError('Host MAM non valido.'),
        'catalog-api' => catalogPresetProfile($config, $host),
    };
    return [$name, [$id, $type, $acronym, $url, $config]];
}

function jsonPresetConfig(array $config, string $host): array
{
    $config = jsonConnectorConfig($config);
    if (endpointHost($config['endpoint']) !== $host) {
        throw new AppError('Il sito e l’endpoint JSON devono avere lo stesso host.');
    }
    parse_str(parse_url($config['endpoint'], PHP_URL_QUERY) ?? '', $parameters);
    $sensitive = ['apikey', 'api_key', 'api_token', 'token', 'passkey', 'password', 'secret', 'auth', 'mam_id', 'access_token'];
    if (array_intersect(array_map('strtolower', array_keys($parameters)), $sensitive)) {
        throw new AppError('Rimuovi le credenziali dai parametri dell’endpoint.');
    }
    return $config;
}

function readPresetDirectory(string $directory, array $published): array
{
    if (!file_exists($directory) && !is_link($directory)) return [$published, []];
    if (is_link($directory) || !is_dir($directory) || !is_readable($directory)) {
        return [$published, [tr('Impossibile leggere la cartella dei preset.')]];
    }
    $catalog = $published;
    $names = array_fill_keys(array_map('strtolower', array_keys($catalog)), true);
    $ids = array_fill_keys(array_column($catalog, 0), true);
    $errors = [];
    $files = glob($directory . DIRECTORY_SEPARATOR . '*.json') ?: [];
    natcasesort($files);
    foreach ($files as $file) {
        try {
            [$name, $entry] = readTrackerPreset($file);
            $id = $entry[0];
            if (isset($ids[$id]) || isset($names[strtolower($name)])) {
                throw new AppError('ID o nome già in uso.');
            }
            $catalog[$name] = $entry;
            $ids[$id] = $names[strtolower($name)] = true;
        } catch (JsonException) {
            $errors[] = basename($file) . ' · ' . tr('JSON non valido.');
        } catch (AppError $error) {
            $errors[] = basename($file) . ' · ' . localizeErrorMessage($error->getMessage());
        }
    }
    uksort($catalog, 'strnatcasecmp');
    return [$catalog, $errors];
}

function trackerPresets(?PDO $db = null): array
{
    $published = $db === null ? [] : platformConnectorCatalog($db) ?? [];
    $base = realpath(setting('APP_DATA_DIR', DEFAULT_DATA_DIR));
    if ($base === false) return [$published, []];
    return readPresetDirectory($base . DIRECTORY_SEPARATOR . 'connectors.d', $published);
}

function catalogPresetProfile(array $config, string $host): array
{
    $profile = $config['profile'] ?? null;
    if (is_string($profile) && endpointHost(CatalogApiConnector::siteOrigin($profile)) === $host) {
        return ['profile' => $profile];
    }
    throw new AppError('Usa un profilo API del catalogo sul suo host.');
}
