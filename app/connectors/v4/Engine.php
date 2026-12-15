<?php
declare(strict_types=1);

require_once __DIR__ . '/Definition.php';

function recipeV4Failure(string $phase, string $step = '', int $status = 422): AppError
{
    return new AppError('Recipe v4 · '.$phase.($step===''?'':' · '.$step),$status);
}

function recipeV4CanResume(array $definition): bool
{
    $auth=$definition['authentication'] ?? [];
    if (empty($auth['steps']) || empty($auth['verify']['success'])) return false;
    $ids=array_column($auth['steps'],'id');
    foreach ($definition['extractions'] ?? [] as $rule) {
        if (in_array($rule['source'] ?? null,$ids,true)) return false;
    }
    foreach ([$auth['verify'],...($definition['retrieval'] ?? [])] as $step) {
        if (in_array($step['hidden']['step'] ?? null,$ids,true)) return false;
    }
    return true;
}

function executeRecipeV4(
    PDO $db, array $definition, array $credentials, ?array $session = null, ?callable $fixture = null
): array {
    $auth=$definition['authentication'] ?? [];
    $resuming=$session!==null && recipeV4CanResume($definition);
    $secrets=new LabSecrets();
    try {
        $credentials=bclCredentials($auth,$credentials,$secrets,!$resuming);
    } catch (ModuleError) {
        throw recipeV4Failure('Credenziali richieste o codice 2FA mancante.');
    }
    $origin=bclOrigin($definition['identity']['origin']);
    $guard=static fn(string $host) => reserveConnectorRequest($db,'recipe',$host,['recipe_v4'=>$definition]);
    $active=$fixture===null ? new LabHttp(['origin'=>$origin,'max_requests'=>20],12,$secrets,true,$guard(...)) : null;
    $anonymous=$fixture===null ? new LabHttp(['origin'=>$origin,'max_requests'=>20],12,$secrets,false,$guard(...)) : null;
    $cookieLines=$resuming ? ($session['cookies'] ?? []) : [];
    $active?->cookieLines($cookieLines);
    $variables=$credentials+($resuming ? ($session['variables'] ?? []) : []);
    $records=[];
    $derived=$resuming ? ($session['variables'] ?? []) : [];
    $verified=false;
    $steps=[];
    foreach ($resuming ? [] : ($auth['steps'] ?? []) as $step) $steps[]=[$step,true];
    if (isset($auth['verify'])) $steps[]=[$auth['verify'],true];
    foreach ($definition['retrieval'] ?? [] as $step) $steps[]=[$step,false];
    $totalDeadline=hrtime(true)+58_000_000_000;
    $last=0;
    foreach ($steps as [$step,$login]) {
        $id=$step['id'];
        $public=!$login && ($step['auth_source'] ?? 'configured')==='none';
        try {
            $request=bclRequest($step,$origin,$auth,$public ? [] : $variables,$records,$secrets,$public);
            // Keep the global rate guard and a single delay clock across authenticated and anonymous legs.
            $request[3]['delay']=max(2100,$request[3]['delay']);
            if ($fixture===null && $last!==0) {
                $wait=$last+$request[3]['delay']*1_000_000-hrtime(true);
                if ($wait>0) usleep((int)ceil($wait/1000));
            }
            $remaining=(int)floor(($totalDeadline-hrtime(true))/1_000_000_000);
            if ($remaining<1) throw recipeV4Failure('Timeout della sequenza.',$id);
            $request[3]['timeout']=min($request[3]['timeout'],$remaining);
            $last=hrtime(true);
            if ($fixture!==null) {
                ConnectorRegistry::checkHost('recipe',endpointHost($request[0]),['recipe_v4'=>$definition],$db);
                $record=$fixture($request,$public,$public?[]:$cookieLines);
                if (!$public) $cookieLines=$record['cookies'] ?? $cookieLines;
            } else {
                $record=($public?$anonymous:$active)->fetch($request);
                $cookieLines=$active->cookieLines();
            }
        } catch (ModuleError) {
            throw recipeV4Failure($login?'Configurazione autenticazione non applicabile.':'Configurazione retrieval non applicabile.',$id);
        }
        $code=(int)$record['status'];
        if ($code===429) {
            backoffConnectorHost($db,endpointHost($origin));
            throw recipeV4Failure('Limite imposto dal tracker.',$id,429);
        }
        if (in_array($code,[401,403],true)) throw recipeV4Failure('Autenticazione rifiutata. Ripeti la verifica.',$id,$code);
        if (($record['errno'] ?? null)===CURLE_OPERATION_TIMEDOUT) throw recipeV4Failure('Timeout della richiesta.',$id);
        if ($code===0) throw recipeV4Failure('Trasporto non riuscito.',$id);
        if ($code>=300 && $code<400) throw recipeV4Failure('Redirect rifiutato o disabilitato.',$id);
        if ($code<200 || $code>=300) throw recipeV4Failure('Retrieval HTTP '.$code.'.',$id);
        if ($record['error']!==null) throw recipeV4Failure('Risposta incompleta o oltre il limite consentito.',$id);
        $parsed=bclParse($record,$step['response_type'] ?? 'auto');
        if ($parsed['error']!==null) throw recipeV4Failure('Parsing della risposta non riuscito.',$id);
        if (is_array($parsed['data'])) $secrets->learnJson($parsed['data']);
        if ($parsed['data'] instanceof Dom\HTMLDocument) {
            foreach ($parsed['data']->querySelectorAll('input[type="hidden" i][value], input[type="password" i][value]') as $input) {
                $value=$input->getAttribute('value');
                if (is_string($value) && strlen($value)>=4) $secrets->add($value);
            }
        }
        foreach ($cookieLines as $cookie) {
            $value=explode("\t",$cookie,7)[6] ?? null;
            if (is_string($value) && strlen($value)>=4) $secrets->add($value);
        }
        try {
            foreach ($step['extract'] ?? [] as $key=>$rule) {
                $value=bclExtract($rule,$record,$variables)['value'];
                if ($value===null) continue;
                if (!is_scalar($value) || strlen((string)$value)>4096) throw recipeV4Failure('Variabile di risposta non valida.',$id);
                $variables[$key]=$value;
                if ($login) $derived[$key]=$value;
                if (($login || labSensitive($key)) && is_string($value) && strlen($value)>=4) $secrets->add($value);
            }
            foreach (['failure','success'] as $kind) {
                if (!isset($step[$kind])) continue;
                [$matches,$evidence]=bclRuleCondition($step[$kind],$record,bclCookieDetails($cookieLines));
                if ($matches===($kind==='failure')) {
                    throw recipeV4Failure($login?'Verifica autenticazione non riuscita.':'Condizione retrieval non soddisfatta.',$id,$login?401:422);
                }
                if ($login && $kind==='success' && $evidence && $id===($auth['verify']['id'] ?? null)) $verified=true;
            }
        } catch (ModuleError) {
            throw recipeV4Failure('Regola di risposta non applicabile.',$id);
        }
        if (($step['response_type'] ?? '')!=='ignore') $records[$id]=['root'=>$step['root'] ?? '']+$record;
    }
    $extractions=array_column($definition['extractions'],null,'id');
    $pipelines=array_column($definition['normalizations'] ?? [],null,'id');
    $fields=$details=$memo=$diagnostics=[];
    foreach ($definition['mapping'] as $field=>$binding) {
        $extract=$binding['extraction'];
        $normalize=$binding['normalization'] ?? '';
        $stage='Estrazione';
        try {
            $rule=$extractions[$extract];
            $input=$memo[$extract] ??= bclExtract($rule,$records[$rule['source'] ?? ''] ?? null,$variables);
            $stage='Normalizzazione';
            $raw=$input['value'];
            $value=$secrets->data($raw)===$raw ? bclNormalize($raw,$pipelines[$normalize]['operations'] ?? [])['value'] : null;
            // Mapping never publishes credentials, cookie values, or extracted authentication variables.
            if ($secrets->data($value)!==$value) $value=null;
            $stage='Mapping';
            $mapped=bclMappedValue($field,$value);
            if ($mapped===null) {
                if (!empty($binding['required'])) throw recipeV4Failure($stage.' · Campo obbligatorio mancante.',$field);
                continue;
            }
            if ($field==='ratio' && $mapped==='Infinity') {
                $fields['ratio']=null;
            } elseif (in_array($field,ACCOUNT_STATS,true)) {
                $fields[$field]=$mapped;
            } else {
                $details[$field]=$mapped;
            }
        } catch (ModuleError|AppError|ValueError|TypeError) {
            if (!empty($binding['required'])) throw recipeV4Failure($stage.' · Campo obbligatorio non disponibile.',$field);
            $diagnostics[$field]=$stage;
        }
    }
    if (!$details && !array_filter($fields,static fn($value)=>$value!==null)) {
        throw recipeV4Failure('Mapping · Nessuna statistica riconosciuta.');
    }
    $saved=null;
    if ($verified && recipeV4CanResume($definition)) {
        $expiry=array_filter(array_column(bclCookieDetails($cookieLines),'expires'),static fn($time)=>$time>time());
        $candidate=['expires'=>min([time()+900,...$expiry]),'cookies'=>$cookieLines,'variables'=>array_diff_key($derived,$credentials)];
        if (count($cookieLines)<=40 && strlen(json_encode($candidate,JSON_THROW_ON_ERROR))<=65536) $saved=$candidate;
    }
    return ['fields'=>$fields+($details?['account_details'=>$details]:[]),'session'=>$saved,'diagnostics'=>$diagnostics];
}

function recipeV4Fingerprint(array $config): string
{
    return hash('sha256',json_encode($config,JSON_THROW_ON_ERROR));
}

function loadRecipeV4Session(PDO $db, int $id, array $config): ?array
{
    $packet=query($db,'SELECT state FROM recipe_sessions WHERE tracker_id=? AND binding=? AND expires>?',[
        $id,recipeV4Fingerprint($config),time(),
    ])->fetchColumn();
    if (!is_string($packet)) return null;
    try {
        return json_decode(decryptSecret($packet),true,12,JSON_THROW_ON_ERROR);
    } catch (AppError|JsonException) {
        return null;
    }
}

function storeRecipeV4Session(PDO $db, int $id, array $config, ?array $session): void
{
    if ($session===null) {
        query($db,'DELETE FROM recipe_sessions WHERE tracker_id=?',[$id]);
        return;
    }
    query($db,'INSERT INTO recipe_sessions(tracker_id,binding,expires,state) VALUES(?,?,?,?)
        ON CONFLICT(tracker_id) DO UPDATE SET binding=excluded.binding,expires=excluded.expires,state=excluded.state',[
        $id,recipeV4Fingerprint($config),$session['expires'],encryptSecret(json_encode($session,JSON_THROW_ON_ERROR)),
    ]);
}
