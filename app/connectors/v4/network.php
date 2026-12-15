<?php
declare(strict_types=1);
require_once __DIR__ . '/data.php';

// libcurl uses 60 for certificate or peer verification failure. PHP builds expose different aliases.
const BCL_CURL_CERT_ERROR = 60;

function bclBind(mixed $value, array $variables, bool $omit = false): mixed
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $bound = bclBind($item, $variables, $omit);
            if ($omit && $bound === null && is_string($item) && preg_match('/^\{[a-z][a-z0-9_-]*\}$/D', $item)) unset($value[$key]);
            else $value[$key] = $bound;
        }
        return $value;
    }
    if (!is_string($value)) return $value;
    if (preg_match('/^\{([a-z][a-z0-9_-]{0,47})\}$/D', $value, $match)) {
        if (!array_key_exists($match[1],$variables) && !$omit) throw new ModuleError('Configuration', 'A required request variable is missing.');
        return $variables[$match[1]] ?? null;
    }
    return $value;
}

function bclHeaders(array $items, array $variables, bool $anonymous): array
{
    $result = [];
    foreach ($items as $name => $template) {
        if (!is_string($name) || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D',$name)
            || preg_match('/^(?:host|content-length|transfer-encoding|connection|proxy-.*|expect|upgrade|referer|origin|set-cookie|forwarded|x-forwarded-.*)$/i',$name)) {
            throw new ModuleError('Security','A transport-managed header was supplied.');
        }
        if ($anonymous && labSensitive($name)) throw new ModuleError('Security','Authentication headers belong in Authentication.');
        if (labSensitive($name) && (!is_string($template) || !preg_match('/^\{[a-z][a-z0-9_-]{0,47}\}$/D',$template))) {
            throw new ModuleError('Security','Sensitive headers must use variable references.');
        }
        $value = bclString(bclBind($template,$variables), 'Header value', 2048);
        if (preg_match('/[\x00-\x1f\x7f]/',$value)) throw new ModuleError('Security','Invalid control characters in a header.');
        $result[] = $name.': '.$value;
    }
    return $result;
}

function bclRequestPath(mixed $value, array $variables, bool $shape = false): string
{
    $path = bclString($value, 'Endpoint', 1024);
    $path = preg_replace_callback('~(?<=/)\{([a-z][a-z0-9_-]{0,47})\}(?=/|$)~D',static function ($match) use ($variables,$shape) {
        if ($shape) return 'variable';
        $value=$variables[$match[1]] ?? null;
        if ((!is_string($value)&&!is_int($value)) || !preg_match('/\A[A-Za-z0-9_-]{1,120}\z/D',(string)$value)) {
            throw new ModuleError('Security','Endpoint segment variables must be letters, digits, hyphens or underscores.');
        }
        return (string)$value;
    },$path);
    if (!preg_match('~\A/(?!/)[A-Za-z0-9_.\-/%+@,:]*\z~D', str_replace('~','%7E',$path))
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)|%(?![\da-f]{2})|%(?:00|0a|0d|2e|2f|5c)~i',$path)) {
        throw new ModuleError('Security','Endpoint must be an origin-relative path without a query or dot segments.');
    }
    return $path;
}

function bclRequest(array $step, string $origin, array $auth, array $variables, array $records, LabSecrets $secrets, bool $anonymous): array
{
    $path = bclRequestPath($step['path'] ?? '/', $variables);
    $method = $step['method'] ?? 'GET';
    if (!in_array($method,['GET','HEAD','POST'],true)) throw new ModuleError('Configuration','Supported methods are GET, HEAD and explicit POST.');
    $query = bclObject($step['query'] ?? [],'Query parameters');
    foreach ($query as $name => $value) {
        if (labSensitive((string)$name) && ($anonymous || !is_string($value) || !preg_match('/^\{[a-z][a-z0-9_-]{0,47}\}$/D',$value))) {
            throw new ModuleError('Security','Sensitive query parameters must use variables in Authentication.');
        }
    }
    $query = bclBind($query,$variables);
    $headers = bclHeaders(bclObject($step['headers'] ?? [],'Headers'),$variables,$anonymous);
    $mode = $anonymous ? 'none' : ($auth['mode'] ?? 'none');
    if (in_array($mode, ['bearer','header','query','cookie','basic','rpc'], true)) {
        $credential = static function (string $key) use ($auth,$variables): string {
            $name = $auth[$key] ?? $key;
            $value = $variables[$name] ?? null;
            if (!is_string($value) || $value === '') throw new ModuleError('Authentication', 'Enter the requested test credentials.');
            return $value;
        };
        if ($mode === 'basic') {
            $encoded = base64_encode($credential('username').':'.$credential('password'));
            $secrets->add($encoded);
            $headers[] = 'Authorization: Basic '.$encoded;
        } elseif ($mode === 'bearer') {
            $headers[] = bearerHeader($credential('credential'));
        } elseif ($mode === 'cookie') {
            $headers[] = cookieHeader(bclAuthKey($auth),$credential('credential'));
        } elseif ($mode === 'query') {
            $query[bclAuthKey($auth)] = $credential('credential');
        } elseif ($mode === 'header') {
            $name = bclAuthKey($auth);
            if (!in_array(strtolower($name), ['authorization','x-api-key','x-auth-token','api-key'], true)) {
                throw new ModuleError('Security','Use an authentication header from the supported set or a request header variable.');
            }
            $headers[] = $name.': '.(($auth['prefix'] ?? '') === 'token ' ? 'token ' : '').$credential('credential');
        }
    }
    $bodyType = $step['body_type'] ?? 'none';
    $body = null;
    if ($bodyType !== 'none' || $mode === 'rpc') {
        if ($method !== 'POST') throw new ModuleError('Configuration','A request body requires POST.');
        $configured = $step['body'] ?? [];
        if ($bodyType === 'form') {
            $form = ['fields'=>bclObject($configured,'Form fields')];
            if (!empty($step['hidden'])) $form['hidden'] = bclObject($step['hidden'],'Hidden form source');
            $documents = [];
            if (isset($form['hidden'])) {
                $source = $records[$form['hidden']['step'] ?? ''] ?? null;
                if (!$source) throw new ModuleError('Authentication','Capture the configured form-source step first.');
                $documents[$form['hidden']['step']] = bclParse($source,'html')['data'];
            }
            $expanded = bclBind($form['fields'],$variables,true);
            $form['fields'] = array_map('bclScalarText',$expanded);
            // The form helper copies hidden fields before applying explicit overrides.
            $body = labFormBody($form,$documents,$secrets);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif ($bodyType === 'json' || $mode === 'rpc') {
            if ($mode === 'rpc') {
                if (($auth['rpc_method'] ?? 'userInfo') !== 'userInfo') throw new ModuleError('Security','Only the supported read-only userInfo RPC is available.');
                $configured = ['jsonrpc'=>'2.0','id'=>1,'method'=>'userInfo','params'=>[]];
            }
            $payload = bclBind($configured,$variables);
            if ($mode === 'rpc') $payload['params'][] = $credential('credential');
            $body = json_encode($payload,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } else {
            throw new ModuleError('Configuration','Supported body types are None, URL-encoded form and JSON.');
        }
    }
    if (strlen($body ?? '') > 65536) throw new ModuleError('Security','Request body exceeds 64 KiB.');
    $url = $origin.$path.($query ? '?'.http_build_query($query,'','&',PHP_QUERY_RFC3986) : '');
    if (strlen($url)>4096) throw new ModuleError('Security','Request URL exceeds the supported size.');
    $agent = bclString($step['user_agent'] ?? 'BeagleTrack-Connector-Lab/2.0','User-Agent',180);
    if (preg_match('/[\x00-\x1f\x7f]/',$agent)) throw new ModuleError('Security','Invalid User-Agent.');
    return [$url,$headers,$body,[
        'method'=>$method,'timeout'=>bclInt($step['timeout'] ?? 12,1,30,'Timeout'),
        'delay'=>bclInt($step['delay'] ?? 2100,0,5000,'Request delay'),
        'redirects'=>($step['redirects'] ?? false) === true,
        'max_redirects'=>bclInt($step['max_redirects'] ?? 4,0,6,'Maximum redirects'),
        'user_agent'=>$agent,'transport_only'=>true,
    ]];
}

function bclAuthKey(array $auth): string
{
    $key = $auth['name'] ?? '';
    if (!is_string($key) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D',$key)) {
        throw new ModuleError('Authentication','Enter a valid authentication parameter name.');
    }
    return $key;
}
