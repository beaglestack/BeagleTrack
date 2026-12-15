<?php
declare(strict_types=1);

require_once __DIR__ . '/session.php';

const RECIPE_V4_SIZE = 65536;
const RECIPE_V4_DEPTH = 48;
const RECIPE_V4_TRANSFORMS = ['legacy_volume','string','integer','float','boolean','date','timestamp','bytes','human_size',
    'ratio','trim','replace','regex_replace','decimal','thousands','upper','lower','null','map','add','subtract','multiply','divide'];
const RECIPE_V4_EXTRACTORS = ['json','css','xpath','xml_xpath','regex','constant','header','variable'];

function isRecipeV4(array $config): bool
{
    return isset($config['recipe_v4']);
}

function recipeConnectorDispatch(mixed $config): array
{
    if (is_array($config) && array_key_exists('recipe_v4', $config)) {
        if (array_keys($config) !== ['recipe_v4']) throw new AppError('Configurazione Recipe v4 non valida.');
        return ['recipe_v4'=>validateRecipeV4($config['recipe_v4'])];
    }
    return recipeConnectorConfig($config);
}

function recipeV4Keys(array $object, array $keys, string $where): void
{
    if (array_diff(array_keys($object), $keys)) throw new ModuleError('Schema', 'Unsupported properties in '.$where.'.');
}

function recipeV4Bindings(mixed $value, bool $bindings = false): void
{
    if (!is_array($value)) return;
    foreach ($value as $key=>$child) {
        if ($bindings && is_string($key) && labSensitive($key)
            && (!is_string($child) || !preg_match('/^\{[a-z][a-z0-9_-]{0,47}\}$/D',$child))) {
            throw new ModuleError('Security','Sensitive request properties require variable references.');
        }
        recipeV4Bindings($child,$bindings || in_array($key,['headers','query','body'],true));
    }
}

function recipeV4Extraction(array $rule): void
{
    recipeV4Keys($rule,['id','name','source','method','expression','attribute','group','separator','multiple','missing','default','value','notes'],'extraction');
    $method=$rule['method'] ?? '';
    if (!in_array($method,RECIPE_V4_EXTRACTORS,true)
        || !in_array($rule['multiple'] ?? 'first',['first','last','all','join','only'],true)
        || !in_array($rule['missing'] ?? 'null',['null','default','error'],true)) {
        throw new ModuleError('Schema','Unsupported extraction options.');
    }
    $expression=bclString($rule['expression'] ?? '','Expression',4096);
    if ($method==='regex' && @preg_match(bclRegex($expression),'')===false) throw new ModuleError('Schema','Invalid regular expression.');
    if ($method==='css' || $method==='xpath') recipeHtmlSelector([$method=>$expression]);
    if (isset($rule['attribute']) && $rule['attribute']!=='' && !preg_match('/^[A-Za-z_][\w:.-]{0,63}$/D',bclString($rule['attribute'],'Attribute',64))) {
        throw new ModuleError('Schema','Invalid extraction attribute.');
    }
}

function recipeV4Condition(mixed $value, int $depth = 0): void
{
    if ($depth>4) throw new ModuleError('Schema','Condition nesting is too deep.');
    $condition=bclObject($value,'Condition');
    if (isset($condition['all']) || isset($condition['any'])) {
        $key=isset($condition['all'])?'all':'any';
        recipeV4Keys($condition,[$key],'condition group');
        $rules=bclList($condition[$key],'Conditions',12);
        if (!$rules) throw new ModuleError('Schema','Condition group must be nonempty.');
        foreach ($rules as $rule) recipeV4Condition($rule,$depth+1);
        return;
    }
    recipeV4Keys($condition,['type','expression','operator','equals'],'condition');
    $type=$condition['type'] ?? '';
    if (!in_array($type,['status','cookie','url','text','header','json','css','xpath','xml_xpath'],true)
        || !in_array($condition['operator'] ?? 'present',['present','absent','equals','contains'],true)) {
        throw new ModuleError('Schema','Invalid response condition.');
    }
    if (in_array($type,['css','xpath'],true)) recipeHtmlSelector([$type=>$condition['expression'] ?? null]);
}

function recipeV4Step(array $step, array $previous, bool $verify): void
{
    recipeV4Keys($step,['id','name','method','path','query','headers','body_type','body','response_type','timeout','delay',
        'redirects','max_redirects','user_agent','root','hidden','extract','success','failure','auth_source',
        'description','authentication_required','notes','purpose','status'],'request');
    $method=$step['method'] ?? 'GET';
    $body=$step['body_type'] ?? 'none';
    if (!in_array($method,$verify ? ['GET','HEAD'] : ['GET','HEAD','POST'],true)
        || !in_array($body,['none','form','json'],true) || ($body!=='none' && $method!=='POST')
        || !in_array($step['response_type'] ?? 'auto',['auto','json','html','xml','text','ignore'],true)
        || !in_array($step['auth_source'] ?? 'configured',['none','configured'],true)) {
        throw new ModuleError('Schema','Invalid request method, body, response type or authentication source.');
    }
    bclRequestPath($step['path'] ?? '/',[],true);
    $query=bclObject($step['query'] ?? [],'Query');
    $headers=bclObject($step['headers'] ?? [],'Headers');
    if (count($query)>32 || count($headers)>24) throw new ModuleError('Schema','Too many request parameters.');
    foreach ($query as $key=>$value) {
        if (!is_string($key) || !preg_match('/^[\w.\[\]-]{1,80}$/D',$key) || (!is_scalar($value) && $value!==null)) {
            throw new ModuleError('Schema','Invalid query parameter.');
        }
    }
    $headerVariables=[];
    foreach ($headers as $value) {
        if (is_string($value) && preg_match('/^\{([a-z][a-z0-9_-]{0,47})\}$/D',$value,$m)) $headerVariables[$m[1]]='fixture';
    }
    bclHeaders($headers,$headerVariables,($step['auth_source'] ?? 'configured')==='none');
    if ($body==='form') bclObject($step['body'] ?? [],'Form body');
    if (isset($step['hidden'])) {
        $hidden=bclObject($step['hidden'],'Hidden form source');
        recipeV4Keys($hidden,['step','selector'],'hidden form source');
        if ($body!=='form' || !in_array($hidden['step'] ?? null,$previous,true)) {
            throw new ModuleError('Schema','Hidden form source must be a preceding request.');
        }
        recipeHtmlSelector($hidden['selector'] ?? null);
    }
    foreach (bclObject($step['extract'] ?? [],'Response variables') as $key=>$rule) {
        if (!bclId($key)) throw new ModuleError('Schema','Invalid response variable ID.');
        recipeV4Extraction(bclObject($rule,'Response extraction'));
    }
    foreach (['success','failure'] as $condition) if (isset($step[$condition])) recipeV4Condition($step[$condition]);
    bclInt($step['timeout'] ?? 12,1,30,'Timeout');
    bclInt($step['delay'] ?? 2100,0,5000,'Delay');
    bclInt($step['max_redirects'] ?? 4,0,6,'Maximum redirects');
    bclString($step['root'] ?? '', 'Response root', 240);
    if (isset($step['redirects']) && !is_bool($step['redirects'])) throw new ModuleError('Schema','Redirect flag must be boolean.');
    foreach (['description','notes','purpose','status'] as $label) {
        if (isset($step[$label])) bclString($step[$label], 'Request '.$label);
    }
    if (isset($step['authentication_required']) && (!is_bool($step['authentication_required'])
        || ($step['authentication_required'] && ($step['auth_source'] ?? 'configured')==='none'))) {
        throw new ModuleError('Schema','Invalid request authentication requirement.');
    }
}

function validateRecipeV4(mixed $definition): array
{
    try {
        $definition=bclObject($definition,'Recipe v4');
        recipeV4Keys($definition,['version','identity','authentication','retrieval','extractions','normalizations','mapping'],'Recipe v4');
        if (($definition['version'] ?? null)!==4 || strlen(json_encode($definition, JSON_THROW_ON_ERROR)) > RECIPE_V4_SIZE) {
            throw new ModuleError('Schema','Expected Recipe v4 of up to 64 KiB.');
        }
        $identity=bclObject($definition['identity'] ?? [],'Identity');
        recipeV4Keys($identity,['id','name','origin','url','alternatives','schema','type','acronym','tracker_type','description','notes'],'identity');
        bclIdentity($identity);
        if ($identity['id']==='custom') throw new ModuleError('Schema','Reserved preset ID.');
        cleanText($identity['name'],100,'Nome');
        cleanText($identity['acronym'] ?? null,16,'Acronimo');
        $auth=bclObject($definition['authentication'] ?? [],'Authentication');
        recipeV4Keys($auth,['mode','name','prefix','credential','username','password','rpc_method','credentials','steps','verify'],'authentication');
        $mode=$auth['mode'] ?? 'none';
        if (!in_array($mode,['none','bearer','header','query','cookie','basic','form','json','rpc','multi'],true)) {
            throw new ModuleError('Schema','Unsupported authentication mode.');
        }
        if (in_array($mode,['header','query','cookie'],true)) bclAuthKey($auth);
        if (isset($auth['prefix']) && !in_array($auth['prefix'],['','token '],true)) throw new ModuleError('Schema','Invalid header prefix.');
        if (isset($auth['rpc_method']) && $auth['rpc_method']!=='userInfo') throw new ModuleError('Schema','Unsupported RPC method.');
        $fields=bclUniqueItems($auth['credentials'] ?? [],'Credentials',20);
        foreach ($fields as $field) {
            recipeV4Keys($field,['id','name','type','required','visible','sensitive'],'credential');
            foreach (['required','visible','sensitive'] as $flag) {
                if (isset($field[$flag]) && !is_bool($field[$flag])) throw new ModuleError('Schema','Invalid credential flag.');
            }
            bclString($field['name'] ?? $field['id'],'Credential name',100);
            bclString($field['type'] ?? 'Custom Field','Credential type',60);
        }
        $required=match ($mode) {
            'basic'=>[$auth['username'] ?? 'username',$auth['password'] ?? 'password'],
            'bearer','header','query','cookie','rpc'=>[$auth['credential'] ?? 'credential'],
            default=>[],
        };
        foreach ($required as $id) {
            if (!bclId($id) || !isset($fields[$id])) throw new ModuleError('Schema','Declare the authentication credential in credentials.');
        }
        $authSteps=bclUniqueItems($auth['steps'] ?? [],'Authentication steps',8);
        $requests=bclUniqueItems($definition['retrieval'] ?? [],'Retrieval steps',12);
        $previous=[];
        foreach ($authSteps as $step) {
            recipeV4Step($step,$previous,false);
            $previous[]=$step['id'];
        }
        if (isset($auth['verify'])) {
            $verify=bclObject($auth['verify'],'Verification');
            if (!bclId($verify['id'] ?? null) || in_array($verify['id'],$previous,true)) throw new ModuleError('Schema','Duplicate verification ID.');
            recipeV4Step($verify,$previous,true);
            $previous[]=$verify['id'];
        }
        foreach ($requests as $step) {
            if (in_array($step['id'],$previous,true)) throw new ModuleError('Schema','Duplicate request ID.');
            recipeV4Step($step,$previous,false);
            $previous[]=$step['id'];
        }
        if (!$previous) throw new ModuleError('Schema','A Recipe must contain a request.');
        $extractions=bclUniqueItems($definition['extractions'] ?? [],'Extractions',50);
        foreach ($extractions as $rule) {
            recipeV4Extraction($rule);
            if (!in_array($rule['method'],['constant','variable'],true) && !in_array($rule['source'] ?? null,$previous,true)) {
                throw new ModuleError('Schema','Extraction source is not declared.');
            }
        }
        $pipelines=bclUniqueItems($definition['normalizations'] ?? [],'Normalizations',50);
        foreach ($pipelines as $pipeline) {
            recipeV4Keys($pipeline,['id','name','operations'],'normalization');
            foreach (bclList($pipeline['operations'] ?? [],'Operations',24) as $operation) {
                $operation=bclObject($operation,'Operation');
                recipeV4Keys($operation,['type','value','format','units','search','values'],'operation');
                if (!in_array($operation['type'] ?? null,RECIPE_V4_TRANSFORMS,true)) {
                    throw new ModuleError('Schema','Unsupported transformation.');
                }
            }
        }
        $mapping=bclObject($definition['mapping'] ?? [],'Mapping');
        if (!$mapping) throw new ModuleError('Schema','Add at least one mapping.');
        foreach ($mapping as $field=>$binding) {
            $binding=bclObject($binding,'Mapping binding');
            recipeV4Keys($binding,['extraction','normalization','required'],'mapping');
            if (!in_array($field,[...ACCOUNT_STATS,...array_keys(TRACKER_DETAIL_LABELS)],true)
                || !is_string($binding['extraction'] ?? null) || !isset($extractions[$binding['extraction']])
                || (!empty($binding['normalization']) && (!is_string($binding['normalization']) || !isset($pipelines[$binding['normalization']])))
                || (isset($binding['required']) && !is_bool($binding['required']))) {
                throw new ModuleError('Schema','Mapping refers to an invalid field, extraction or normalization.');
            }
        }
        recipeV4Bindings($definition);
        return $definition;
    } catch (ModuleError|JsonException|TypeError $error) {
        throw new AppError('Recipe v4 · ' . $error->getMessage());
    }
}

function recipeV4CredentialFields(array $definition): array
{
    return $definition['authentication']['credentials'] ?? [];
}

function recipeV4CredentialUsage(array $definition): array
{
    $auth = $definition['authentication'] ?? [];
    $requests = [...($auth['steps'] ?? []), $auth['verify'] ?? [], ...($definition['retrieval'] ?? [])];
    $usage = [];
    foreach (recipeV4CredentialFields($definition) as $field) {
        $id = $field['id'];
        $type = strtolower(trim($field['type'] ?? ''));
        $legacyOtpId = in_array($id, ['totp', 'otp', 'otpkey'], true);
        $persistentSecondFactor = $type === 'persistent 2fa token';
        if ($type === 'alternative 2fa token') {
            $alternative = $oneTime = false;
            foreach ($requests as $request) {
                foreach (['body', 'query', 'headers'] as $section) {
                    if (!is_array($request[$section] ?? null)) continue;
                    foreach ($request[$section] as $name => $template) {
                        if ($template !== '{' . $id . '}') continue;
                        $parameter = preg_replace('/[^a-z0-9]/', '', strtolower((string) $name));
                        $alternative = $alternative || in_array($parameter, ['alt2fatoken', 'alternative2fatoken'], true);
                        $oneTime = $oneTime || in_array($parameter, ['code', 'otp', 'otpkey', 'otpcode', 'totp', 'totpcode', '2facode'], true);
                    }
                }
            }
            // Older BCL migrations used this type for ordinary {totp} fields too.
            $persistentSecondFactor = !$oneTime && (!$legacyOtpId || $alternative);
        }
        $usage[$id] = $persistentSecondFactor ? 'persistent-2fa'
            : ($legacyOtpId || preg_match('/2fa|totp|one.time|otp/i', $type) ? 'temporary' : 'persistent');
    }
    return $usage;
}

function recipeConnectorCredentialUsage(array $config): array
{
    return isRecipeV4($config) ? recipeV4CredentialUsage($config['recipe_v4']) : [];
}

function decodeRecipeV4Credentials(?string $secret): array
{
    return $secret === null ? [] : json_decode($secret,true,8,JSON_THROW_ON_ERROR);
}

function recipeV4Submitted(array $definition, array $input, array $existing, bool $require): array
{
    $values=$input['credentials'] ?? [];
    if (!is_array($values) || count($values)>20 || array_diff(array_keys($values),array_column(recipeV4CredentialFields($definition),'id'))) {
        throw new AppError('Campi delle credenziali Recipe v4 non validi.');
    }
    foreach ($values as $key=>$value) {
        if (!is_string($value) || strlen($value)>4096 || preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new AppError('Credenziale Recipe v4 non valida.');
        }
        if ($value!=='') $existing[$key]=$value;
    }
    try {
        $existing=bclCredentials($definition['authentication'], $existing, new LabSecrets(), $require);
    } catch (ModuleError $error) {
        throw new AppError('Recipe v4 · '.$error->getMessage());
    }
    if (!$require) {
        // One-time codes are only accepted for the current foreground request.
        $existing = array_diff_key($existing, array_filter(recipeV4CredentialUsage($definition),
            static fn(string $usage): bool => $usage === 'temporary'));
    }
    return $existing;
}
