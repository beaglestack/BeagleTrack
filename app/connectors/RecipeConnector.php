<?php
declare(strict_types=1);

final class RecipeConnector implements MultiRequestTrackerConnector
{
    public function request(array $config, ?string $credential): array
    {
        return $this->buildRequest($config, $config['recipe']['steps'][0], $credential, null);
    }

    private function buildRequest(array $config, array $step, ?string $credential, ?int $accountId): array
    {
        $recipe = $config['recipe'];
        $auth = $recipe['auth'];
        $mode = $auth['mode'];
        $headers = [];
        if ($mode !== 'none') {
            if ($credential === null || $credential === '') throw new AppError('Inserisci la credenziale del tracker.');
            $headers = match ($mode) {
                'bearer' => [bearerHeader($credential)],
                'cookie' => [cookieHeader($auth['name'], $credential)],
                'header' => [$auth['name'] . ': ' . $auth['prefix'] . $credential],
                default => [],
            };
        }
        $query = $step['query'];
        foreach ($query as &$value) {
            if ($value === '{username}') {
                $value = $config['username'] ?? throw new AppError('Inserisci il nome utente del tracker.');
            } elseif ($value === '{account_id}') {
                $value = $accountId ?? throw new AppError('La risposta del tracker non contiene un ID utente valido.');
            }
        }
        unset($value);
        if ($mode === 'query') $query[$auth['name']] = $credential;
        $pairs = [];
        foreach ($query as $key => $value) {
            $pairs[] = rawurlencode($key) . ($value === null ? '' : '=' . rawurlencode((string) $value));
        }
        $url = $recipe['origin'] . $step['path'] . ($pairs === [] ? '' : '?' . implode('&', $pairs));
        if ($mode === 'rpc') {
            return [$url, ['Content-Type: application/json'], json_encode([
                'jsonrpc'=>'2.0', 'method'=>$step['rpc_method'], 'params'=>[$credential], 'id'=>1,
            ], JSON_THROW_ON_ERROR)];
        }
        return [$url, $headers];
    }

    public function retrieve(array $config, ?string $credential, callable $fetch): array
    {
        $payloads = [];
        $id = null;
        foreach ($config['recipe']['steps'] as $index => $step) {
            if ($index > 0) usleep(2100000);
            $raw = $fetch($this->buildRequest($config, $step, $credential, $id));
            $payload = $this->payload($raw, $step);
            $payloads[$step['id']] = $payload;
            if ($step['account_id'] !== null) {
                $id = filter_var(recipePathValue($payload, $step['account_id']), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($id === false) throw new AppError('La risposta del tracker non contiene un ID utente valido.');
            }
        }
        return $this->readFields($payloads, $config['recipe']['fields']);
    }

    public function read(array $json, array $config): array
    {
        $step = $config['recipe']['steps'][0];
        return $this->readFields([$step['id'] => $this->payload($json, $step)], $config['recipe']['fields']);
    }

    private function payload(array $raw, array $step): array
    {
        if (!empty($raw['error']) || ($raw['success'] ?? null) === false || ($raw['status'] ?? null) === 'error') {
            throw new AppError('Il tracker ha segnalato un errore API.');
        }
        foreach ($step['expect'] as $path => $value) {
            if (recipePathValue($raw, $path) !== $value) throw new AppError('Risposta API del tracker non valida.');
        }
        $payload = $step['root'] === null ? $raw : recipePathValue($raw, $step['root']);
        if ($step['allow_unwrapped']) $payload = is_array($payload) ? $payload + $raw : $raw;
        if (!is_array($payload)) throw new AppError('La risposta API non contiene il riepilogo previsto.');
        return $payload;
    }

    private function readFields(array $payloads, array $fields): array
    {
        $values = [];
        foreach ($fields as $field => $rules) {
            foreach ($rules as $rule) {
                $value = $this->fieldValue($payloads, $rule);
                if ($value === null || $value === '') continue;
                if ($field === 'ratio' && in_array($value, ['∞', 'Infinity'], true)) break;
                if ($field === 'bonus' && is_string($value)
                    && preg_match('/\A\d{1,3}(?:[\x{00A0}\x{202F}]\d{3})+(?:\.\d+)?\z/u', $value)) {
                    $value = str_replace(["\u{202F}", "\u{00A0}"], '', $value);
                }
                if (in_array($field, ACCOUNT_STATS, true)) {
                    try {
                        $value = $field === 'user_class' ? cleanText($value, 80, $field) : cleanNumber($value, $field);
                    } catch (AppError) {
                        continue;
                    }
                }
                if ($value === null) continue;
                $values[$field] = $value;
                break;
            }
        }
        $stats = array_intersect_key($values, array_flip(ACCOUNT_STATS));
        return $stats + ['account_details' => array_diff_key($values, $stats)];
    }

    private function fieldValue(array $payloads, array $rule): mixed
    {
        if (isset($rule['sum'])) {
            $sum = 0;
            foreach ($rule['sum'] as $index => $path) {
                $value = recipePathValue($payloads, $path);
                if ($value === null && isset($rule['zero_if'][$index])
                    && in_array(recipePathValue($payloads, $rule['zero_if'][$index]), [0, '0'], true)) $value = 0;
                if ($rule['format'] === 'volume') $value = normalizeConnectorVolume($value);
                if (!is_numeric($value) || !is_finite((float) $value) || $value < 0) return null;
                $sum += $value;
            }
            return $sum;
        }
        $value = recipePathValue($payloads, $rule['path']);
        return $rule['format'] === 'volume' ? normalizeConnectorVolume($value) : $value;
    }
}

function recipePathValue(array $values, string $path): mixed
{
    foreach (explode('.', $path) as $key) {
        if (!is_array($values)) return null;
        $values = $values[$key] ?? null;
    }
    return $values;
}

function validRecipePath(mixed $path): bool
{
    return is_string($path) && strlen($path) <= 160 && preg_match('/\A[\w-]+(?:\.[\w-]+)*\z/D', $path) === 1;
}

function recipeConnectorConfig(mixed $config): array
{
    $recipe = is_array($config) ? ($config['recipe'] ?? null) : null;
    if (!is_array($recipe) || array_diff(array_keys($recipe), ['origin', 'auth', 'steps', 'fields'])
        || !is_string($recipe['origin'] ?? null) || strlen($recipe['origin']) > 1024) {
        throw new AppError('Definizione del connettore non valida.');
    }
    $host = endpointHost($recipe['origin']);
    if ($recipe['origin'] !== 'https://' . $host) throw new AppError('Origine della ricetta non valida.');
    $auth = $recipe['auth'] ?? null;
    $mode = $auth['mode'] ?? null;
    if (!is_array($auth) || !in_array($mode, ['none', 'bearer', 'header', 'cookie', 'query', 'rpc'], true)
        || array_diff(array_keys($auth), ['mode', 'name', 'prefix'])) throw new AppError('Autenticazione ricetta non valida.');
    $name = $auth['name'] ?? '';
    $prefix = $auth['prefix'] ?? '';
    if (!is_string($name) || !is_string($prefix)
        || (in_array($mode, ['header','cookie','query'], true) && !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $name))
        || ($mode === 'header' && !in_array(strtolower($name), ['authorization', 'x-api-key'], true))
        || !in_array($prefix, ['', 'token '], true)) throw new AppError('Parametro di autenticazione non valido.');
    $steps = $recipe['steps'] ?? [];
    if (!is_array($steps) || !array_is_list($steps) || count($steps) < 1 || count($steps) > 2
        || ($mode === 'rpc' && count($steps) !== 1)) throw new AppError('Sequenza richieste non valida.');
    $normalized = [];
    $usesUsername = false;
    foreach ($steps as $step) {
        if (!is_array($step) || array_diff(array_keys($step), ['id','method','path','query','expect','root','allow_unwrapped','account_id','rpc_method'])
            || !is_string($step['id'] ?? null) || !preg_match('/\A[a-z][a-z0-9_]{0,20}\z/', $step['id'])
            || isset($normalized[$step['id']]) || !is_string($step['path'] ?? null)
            || !preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]*\z~D', $step['path'])
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $step['path']) || strlen($step['path']) > 512) {
            throw new AppError('Percorso richieste non valido.');
        }
        $query = $step['query'] ?? [];
        $expect = $step['expect'] ?? [];
        if (!is_array($query) || !is_array($expect) || count($query) > 12 || count($expect) > 8) {
            throw new AppError('Parametri richieste non validi.');
        }
        foreach ($query as $key => $value) {
            if (!is_string($key) || !preg_match('/\A[\w-]{1,48}\z/D', $key) || ($value !== null && (!is_string($value) || strlen($value) > 160))
                || in_array(strtolower($key), ['apikey','api_key','api_token','token','passkey','password','secret','auth','mam_id','access_token'], true)) {
                throw new AppError('Parametro query non valido. Usa la sezione autenticazione per le credenziali.');
            }
            $usesUsername = $usesUsername || $value === '{username}';
        }
        foreach ($expect as $path => $value) {
            if (!validRecipePath($path) || !(is_bool($value) || is_int($value) || is_string($value))) throw new AppError('Controllo risposta non valido.');
        }
        foreach (['root','account_id'] as $key) {
            if (isset($step[$key]) && !validRecipePath($step[$key])) throw new AppError('Percorso risposta non valido.');
        }
        $method = $step['rpc_method'] ?? null;
        $httpMethod = $mode === 'rpc' ? 'POST' : 'GET';
        if (($step['method'] ?? $httpMethod) !== $httpMethod || ($mode === 'rpc' && $method !== 'userInfo')) {
            throw new AppError('Metodo HTTP o RPC di lettura non supportato.');
        }
        $normalized[$step['id']] = ['id'=>$step['id'], 'method'=>$httpMethod, 'path'=>$step['path'], 'query'=>$query, 'expect'=>$expect,
            'root'=>$step['root'] ?? null, 'allow_unwrapped'=>($step['allow_unwrapped'] ?? false) === true,
            'account_id'=>$step['account_id'] ?? null, 'rpc_method'=>$method];
    }
    $fields = $recipe['fields'] ?? null;
    if (!is_array($fields) || !$fields || array_diff(array_keys($fields), [...ACCOUNT_STATS, ...array_keys(TRACKER_DETAIL_LABELS)])) {
        throw new AppError('Mappatura statistica non valida.');
    }
    foreach ($fields as $field => $rules) {
        if (!is_array($rules) || !array_is_list($rules) || !$rules || count($rules) > 10) throw new AppError('Regola statistica non valida.');
        foreach ($rules as $index => $rule) {
            if (!is_array($rule) || array_diff(array_keys($rule), ['path','sum','zero_if','format'])
                || (isset($rule['path']) === isset($rule['sum']))) throw new AppError('Regola statistica non valida.');
            $paths = $rule['sum'] ?? [$rule['path']];
            $zeroIf = $rule['zero_if'] ?? [];
            if (!is_array($paths) || !array_is_list($paths) || !$paths || count($paths) > 10
                || !is_array($zeroIf) || !array_is_list($zeroIf) || count($zeroIf) > count($paths)) throw new AppError('Percorsi statistiche non validi.');
            foreach ([...$paths, ...$zeroIf] as $path) {
                if (!validRecipePath($path) || !isset($normalized[explode('.', $path, 2)[0]])) throw new AppError('Percorso statistica non valido.');
            }
            $format = $rule['format'] ?? 'raw';
            if (!in_array($format, ['raw','volume'], true)) throw new AppError('Formato statistica non valido.');
            $fields[$field][$index]['format'] = $format;
        }
    }
    $result = ['recipe'=>['origin'=>$recipe['origin'], 'auth'=>compact('mode','name','prefix'),
        'steps'=>array_values($normalized), 'fields'=>$fields]];
    if ($usesUsername) $result['username'] = cleanText($config['username'] ?? null, 100, 'Nome utente');
    return $result;
}
