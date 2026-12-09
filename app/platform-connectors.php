<?php
declare(strict_types=1);

const PLATFORM_CONNECTOR_PATH = '/beagletrack/connectors/';

function platformConnectorCatalog(PDO $db, bool $refresh = false, ?callable $transport = null): ?array
{
    if ($refresh && query($db, 'INSERT INTO platform_connector_catalog(id,checked_at) VALUES(1,?)
        ON CONFLICT(id) DO UPDATE SET checked_at=excluded.checked_at
        WHERE platform_connector_catalog.checked_at<=?', [time(), time() - 60])->rowCount() > 0) {
        try {
            $raw = $transport ? $transport() : requestPlatformFile(PLATFORM_CONNECTOR_PATH, 'index.php', 1048576);
            $manifest = $raw === null ? null : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            $items = $manifest['presets'] ?? null;
            if (($manifest['version'] ?? null) === 1 && is_array($items) && array_is_list($items) && count($items) <= 500) {
                $catalog = $ids = $names = [];
                foreach ($items as $item) {
                    [$name, $entry] = decodeTrackerPreset($item);
                    $id = $entry[0];
                    $key = strtolower($name);
                    if (isset($ids[$id]) || isset($names[$key])) {
                        throw new AppError('Il catalogo remoto contiene duplicati.');
                    }
                    $ids[$id] = $names[$key] = true;
                    $catalog[$name] = $entry;
                }
                query($db, 'UPDATE platform_connector_catalog SET data=? WHERE id=1',
                    [json_encode($catalog, JSON_THROW_ON_ERROR)]);
            }
        } catch (AppError | JsonException) {
            // Only a complete, validated catalog can withdraw a preset.
        }
    }
    $stored = $db->query('SELECT data FROM platform_connector_catalog WHERE id=1')->fetchColumn();
    return is_string($stored) ? json_decode($stored, true, 16, JSON_THROW_ON_ERROR) : null;
}

function publishedTrackerRows(PDO $db, array $rows): array
{
    $catalog = platformConnectorCatalog($db);
    if ($catalog === null) return $rows;

    $published = array_fill_keys(array_column($catalog, 0), true);
    return array_values(array_filter($rows, static fn(array $row): bool =>
        $row['preset_id'] === null || isset($published[$row['preset_id']])));
}

function requirePublishedTracker(PDO $db, array $row): array
{
    if (publishedTrackerRows($db, [$row]) === []) {
        throw new AppError('Il preset di questo tracker è stato ritirato.', 410);
    }
    return $row;
}

function catalogOptions(PDO $db, bool $preferRecipes = true): array
{
    $official = platformConnectorCatalog($db) ?? [];
    $managed = array_fill_keys(array_column($official, 0), true);
    $options = [];
    foreach (trackerPresets($db)[0] as $name => $entry) {
        [$id, $type, $acronym, $url, $config] = $entry;
        $recipe = $entry[5] ?? null;
        $icon = $entry[6] ?? null;
        if ($preferRecipes && $recipe !== null) {
            $type = 'recipe';
            $config = $recipe;
        }
        $options[] = ['id'=>$id, 'name'=>$name, 'connector'=>$type, 'acronym'=>$acronym, 'url'=>$url,
            'config'=>(object) $config, 'managed'=>isset($managed[$id]), 'icon'=>$icon];
    }
    return $options;
}

function validateTrackerPreset(PDO $db, array $input, array $row): ?string
{
    $id = $input['preset_id'] ?? null;
    if ($id === null || $id === '') return null;
    if (!validTrackerPresetId($id)) throw new AppError('Identificatore preset non valido.');

    foreach (catalogOptions($db, $row['connector'] === 'recipe') as $preset) {
        if ($preset['id'] !== $id || !$preset['managed']) continue;
        $config = json_decode($row['connector_config'], true, 16, JSON_THROW_ON_ERROR);
        $presetConfig = (array) $preset['config'];
        if (in_array($row['connector'], ['catalog-api', 'recipe'], true)) {
            unset($config['username'], $presetConfig['username']);
        }
        if ($row['url'] !== $preset['url'] || $row['connector'] !== $preset['connector']
            || $config != $presetConfig) {
            break;
        }
        return $id;
    }
    throw new AppError('Il preset è cambiato o è stato ritirato. Riapri Aggiungi tracker.', 409);
}

function sameRecipeBinding(array $saved, array $published): bool
{
    return ($saved['recipe']['origin'] ?? null) === ($published['recipe']['origin'] ?? null)
        && ($saved['recipe']['auth'] ?? null) === ($published['recipe']['auth'] ?? null)
        && array_key_exists('username', $saved) === array_key_exists('username', $published);
}

function effectiveTrackerRecipe(PDO $db, array $row, array $saved): array
{
    if ($row['preset_id'] === null) return $saved;
    foreach (catalogOptions($db) as $option) {
        if ($option['id'] !== $row['preset_id'] || $option['connector'] !== 'recipe') continue;
        $published = (array) $option['config'];
        if (!sameRecipeBinding($saved, $published)) break;
        if (array_key_exists('username', $saved)) $published['username'] = $saved['username'];
        return $published;
    }
    throw new AppError('La connessione è cambiata. Apri Modifica tracker per confermare la nuova definizione.', 409);
}
