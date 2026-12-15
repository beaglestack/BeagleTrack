<?php
declare(strict_types=1);

const PLATFORM_CONNECTOR_PATH = '/beagletrack/connectors/';
const PLATFORM_CONNECTOR_LIMIT = 8388608;
const PLATFORM_CONNECTOR_COUNT = 1000;

function platformConnectorCatalog(PDO $db, bool $refresh = false, ?callable $transport = null, ?array &$diagnostics = null, int $interval = 60): ?array
{
    $diagnostics=['checked'=>false,'cached'=>false,'invalid'=>0,'error'=>false];
    if ($refresh && query($db, 'INSERT INTO platform_connector_catalog(id,checked_at) VALUES(1,?)
        ON CONFLICT(id) DO UPDATE SET checked_at=excluded.checked_at
        WHERE platform_connector_catalog.checked_at<=?', [time(), time() - $interval])->rowCount() > 0) {
        $diagnostics['checked']=true;
        try {
            $raw=$transport ? $transport() : requestPlatformFile(PLATFORM_CONNECTOR_PATH,'index.php',PLATFORM_CONNECTOR_LIMIT,['schema'=>4],8);
            if (!is_string($raw) || strlen($raw)>PLATFORM_CONNECTOR_LIMIT) throw new AppError('Catalogo remoto non disponibile.');
            $manifest=json_decode($raw,true,RECIPE_V4_DEPTH+3,JSON_THROW_ON_ERROR);
            $items=$manifest['presets'] ?? null;
            $version=$manifest['version'] ?? null;
            if (!in_array($version,[1,2],true) || !is_array($items) || !array_is_list($items)
                || count($items)>($version===1 ? 500 : PLATFORM_CONNECTOR_COUNT)
                || ($version===2 && !is_bool($manifest['complete'] ?? null))) {
                throw new AppError('Manifest catalogo non valido.');
            }
            $catalog=$ids=$names=[];
            foreach ($items as $item) {
                try {
                    $limit=($item['version'] ?? null)===4 ? RECIPE_V4_SIZE : 16384;
                    if (strlen(json_encode($item,JSON_THROW_ON_ERROR))>$limit) throw new AppError('Preset troppo grande.');
                    [$name,$entry]=decodeTrackerPreset($item);
                    if (isset($ids[$entry[0]]) || isset($names[strtolower($name)])) throw new AppError('Preset duplicato.');
                    $ids[$entry[0]]=$names[strtolower($name)]=true;
                    $catalog[$name]=$entry;
                } catch (AppError|JsonException|TypeError|ValueError) {
                    $diagnostics['invalid']++;
                }
            }
            $remoteInvalid=$manifest['rejected'] ?? 0;
            if ($version===2 && is_int($remoteInvalid) && $remoteInvalid>0 && $remoteInvalid<=10000) {
                $diagnostics['invalid']+=$remoteInvalid;
            }
            if ($diagnostics['invalid']>0 || ($version===2 && !$manifest['complete'])) {
                foreach (readPlatformConnectorCache($db) ?? [] as $name=>$entry) {
                    if (isset($ids[$entry[0]]) || isset($names[strtolower($name)])) continue;
                    $ids[$entry[0]]=$names[strtolower($name)]=true;
                    $catalog[$name]=$entry;
                }
                $diagnostics['cached']=true;
            }
            if ($catalog || !$diagnostics['cached']) {
                query($db,'UPDATE platform_connector_catalog SET data=? WHERE id=1',[json_encode($catalog,JSON_THROW_ON_ERROR)]);
            }
            if ($diagnostics['invalid']) error_log('BeagleTrack: catalog rejected '.$diagnostics['invalid'].' entries.');
        } catch (AppError|JsonException|TypeError|ValueError) {
            $diagnostics['cached']=$diagnostics['error']=true;
            error_log('BeagleTrack: catalog unavailable or manifest invalid.');
        }
    }
    return readPlatformConnectorCache($db);
}

function readPlatformConnectorCache(PDO $db): ?array
{
    $stored=$db->query('SELECT data FROM platform_connector_catalog WHERE id=1')->fetchColumn();
    return is_string($stored) ? json_decode($stored,true,RECIPE_V4_DEPTH+3,JSON_THROW_ON_ERROR) : null;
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
            'config'=>(object) $config, 'managed'=>isset($managed[$id]), 'icon'=>$icon,
            'credential_usage'=>(object) recipeConnectorCredentialUsage($config)];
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
        $config = json_decode($row['connector_config'], true, RECIPE_V4_DEPTH, JSON_THROW_ON_ERROR);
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
    if (isRecipeV4($saved) || isRecipeV4($published)) return $saved === $published;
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
