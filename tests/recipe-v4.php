<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

function v4check(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
    echo "PASS: $test\n";
}

function v4response(string $html, ?string $path=null, array $cookies=[]): array
{
    return ['body'=>$html,'type'=>'text/html','status'=>200,'headers'=>[],'error'=>null,'limited'=>false,
        'url'=>'https://tracker.example.net'.($path ?? '/'),'cookies'=>$cookies];
}

$directory=sys_get_temp_dir().'/beagletrack-v4-'.bin2hex(random_bytes(6));
mkdir($directory,0700);
putenv('APP_DATA_DIR='.$directory);
putenv('APP_ENCRYPTION_KEY='.base64_encode(random_bytes(32)));
register_shutdown_function(static function () use ($directory): void {
    foreach (glob($directory.'/*') ?: [] as $file) if (is_file($file)) unlink($file);
    rmdir($directory);
});
$db=database();
$origin='https://tracker.example.net';
$profile=['id'=>'profile','method'=>'GET','path'=>'/profile','response_type'=>'html'];
$definition=[
    'version'=>4,
    'identity'=>['id'=>'fixture-v4','name'=>'Fixture v4','origin'=>$origin,'url'=>$origin,'schema'=>4,'type'=>'recipe'],
    'authentication'=>[
        'mode'=>'form',
        'credentials'=>[
            ['id'=>'username','name'=>'User','type'=>'Username','required'=>true,'visible'=>true,'sensitive'=>false],
            ['id'=>'password','name'=>'Password','type'=>'Password','required'=>true,'sensitive'=>true],
            ['id'=>'totp','name'=>'Alternative 2FA Token','type'=>'Alternative 2FA Token','required'=>true,'sensitive'=>true],
        ],
        'steps'=>[
            ['id'=>'login','method'=>'GET','path'=>'/login','response_type'=>'html','success'=>['type'=>'css','expression'=>'form#login']],
            ['id'=>'submit','method'=>'POST','path'=>'/login','response_type'=>'html','body_type'=>'form',
                'hidden'=>['step'=>'login','selector'=>['css'=>'form#login']],
                'body'=>['user'=>'{username}','password'=>'{password}'],'success'=>['type'=>'css','expression'=>'form#otp']],
            ['id'=>'otp','method'=>'POST','path'=>'/otp','response_type'=>'html','body_type'=>'form',
                'hidden'=>['step'=>'submit','selector'=>['css'=>'form#otp']],
                'body'=>['otpkey'=>'{totp}'],'success'=>['type'=>'css','expression'=>'#account']],
        ],
        'verify'=>array_replace($profile,['id'=>'verify','success'=>['all'=>[
            ['type'=>'status','equals'=>200],['type'=>'css','expression'=>'#account'],
        ]]]),
    ],
    'retrieval'=>[$profile],
    'extractions'=>[],
    'normalizations'=>[
        ['id'=>'bytes','operations'=>[['type'=>'trim'],['type'=>'bytes','units'=>'si']]],
        ['id'=>'integer','operations'=>[['type'=>'integer']]],
    ],
    'mapping'=>[],
];
$stats=['uploaded'=>'8.50 GB','downloaded'=>'2 GB','ratio'=>'4.25','buffer'=>'6.5 GB','hit_run'=>'0','bonus'=>'50','seeding'=>'3','leeching'=>'0'];
foreach ($stats as $field=>$value) {
    $definition['extractions'][]=['id'=>$field,'source'=>'profile','method'=>'css','expression'=>'#'.$field];
    $definition['mapping'][$field]=['extraction'=>$field,'required'=>true];
    if (in_array($field,['uploaded','downloaded','buffer'],true)) $definition['mapping'][$field]['normalization']='bytes';
    if (in_array($field,['hit_run','seeding','leeching'],true)) $definition['mapping'][$field]['normalization']='integer';
}
$config=['recipe_v4'=>$definition];
[$name,$entry]=decodeTrackerPreset($definition);
v4check($entry[5]===$config,'BCL v4 conservata senza conversione');
$legacy=['version'=>2,'id'=>'fixture-v2','name'=>'Fixture v2','connector'=>'unit3d','url'=>'https://legacy.example.net',
    'recipe'=>['origin'=>'https://legacy.example.net','auth'=>['mode'=>'bearer'],
        'steps'=>[['id'=>'user','path'=>'/api/user','method'=>'GET']],'fields'=>['uploaded'=>[['path'=>'user.uploaded']]]]];
$broken=['version'=>2,'id'=>'bad','recipe'=>['auth'=>['mode'=>'form']]];
$payload=static fn(array $entries,bool $complete=true): string => json_encode(['version'=>2,'complete'=>$complete,'presets'=>$entries],JSON_THROW_ON_ERROR);
platformConnectorCatalog($db,true,static fn()=>$payload([$legacy,$broken,$definition]));
$options=array_column(catalogOptions($db),null,'id');
v4check(count($options)===2 && $options['fixture-v4']['connector']==='recipe','manifest misto continua con un elemento malformato');
query($db,'UPDATE platform_connector_catalog SET checked_at=0');
platformConnectorCatalog($db,true,static fn()=>null);
v4check(count(catalogOptions($db))===2,'cache preservata su catalogo indisponibile');
$public=saveTracker($db,['name'=>$name,'url'=>$origin,'connector'=>'recipe','preset_id'=>'fixture-v4','connector_config'=>$config,
    'credentials'=>['username'=>'fixture-user','password'=>'fixture-password','totp'=>'771234']],null);
$id=$public['id'];
$stored=record($db,$id);
v4check(!str_contains($stored['secret'],'fixture-password')
    && !isset(decodeRecipeV4Credentials(decryptSecret($stored['secret']))['totp'])
    && $public['credential_usage']->totp==='temporary'
    && !str_contains(json_encode(exportData($db),JSON_THROW_ON_ERROR),'fixture-password'),'credential map cifrata, OTP effimero, export privo di segreti');
$typedTotp=$definition;
$typedTotp['authentication']['credentials'][2]['type']='TOTP';
v4check(recipeV4CredentialUsage($typedTotp)['totp']==='temporary','tipo TOTP esplicito temporaneo');
$html='<main id="account">';
foreach ($stats as $field=>$value) $html.='<span id="'.$field.'">'.$value.'</span>';
$html.='</main>';
$jar=["#HttpOnly_tracker.example.net\tFALSE\t/\tTRUE\t0\tbclfixture\tsynthetic-session"];
$sequence=[];
$transport=static function (array $request,bool $anonymous,array $cookies) use (&$sequence,$html,$jar): array {
    $path=parse_url($request[0],PHP_URL_PATH);
    $method=$request[3]['method'];
    $sequence[]=$method.' '.$path;
    if ($path==='/login' && $method==='GET') return v4response('<form id="login"><input type="hidden" name="csrf" value="local-csrf"></form>',$path);
    if ($path==='/login') {
        parse_str($request[2],$body);
        v4check($body===['csrf'=>'local-csrf','user'=>'fixture-user','password'=>'fixture-password'],'POST con CSRF del form');
        return v4response('<form id="otp"><input type="hidden" name="challenge" value="local-challenge"></form>',$path);
    }
    if ($path==='/otp') {
        parse_str($request[2],$body);
        v4check($body===['challenge'=>'local-challenge','otpkey'=>'771234'],'passaggio 2FA con campi hidden');
        return v4response($html,$path,$jar);
    }
    v4check(!$anonymous && $cookies===$jar,'cookie jar disponibile durante verifica e retrieval');
    return v4response($html,$path,$jar);
};
$updated=synchronize($db,$id,$transport,input:['credentials'=>['totp'=>'771234']]);
v4check($updated['sync_status']==='ok' && $updated['uploaded']===8500000000 && $updated['downloaded']===2000000000
    && $updated['ratio']===4.25 && $updated['hit_run']===0 && $updated['bonus']==50 && $updated['seeding']===3
    && $updated['leeching']===0 && $updated['account_details']->buffer===6500000000,
    'otto metriche aggiornate e normalizzate');
v4check($sequence===['GET /login','POST /login','POST /otp','GET /profile','GET /profile'],'una richiesta per step, non per campo');
$session=query($db,'SELECT state FROM recipe_sessions WHERE tracker_id=?',[$id])->fetchColumn();
v4check(is_string($session) && !str_contains($session,'synthetic-session'),'stato sessione cifrato per tracker');
$sequence=[];
query($db,'UPDATE trackers SET next_sync=0 WHERE id=?',[$id]);
$updated=synchronize($db,$id,$transport);
v4check($updated['sync_status']==='ok' && $sequence===['GET /profile','GET /profile'],'sessione riusata dopo la verifica');
query($db,'UPDATE trackers SET next_sync=0 WHERE id=?',[$id]);
$expired=synchronize($db,$id,static fn()=>array_replace(v4response('signed out'),['status'=>401]));
v4check($expired['sync_status']==='error' && $expired['uploaded']===8500000000
    && loadRecipeV4Session($db,$id,$config)===null,'sessione scaduta rimossa senza perdere statistiche');

$alternate=$definition;
$alternate['identity']['id']='fixture-alt';
$alternate['identity']['name']='Fixture alternate token';
$alternate['authentication']['steps'][2]['body']=['alt2FAToken'=>'{totp}'];
$alternateConfig=['recipe_v4'=>$alternate];
v4check(recipeV4CredentialUsage($alternate)['totp']==='persistent-2fa','token alternativo BCL riconosciuto anche con ID legacy');
$alternateTracker=saveTracker($db,['name'=>$alternate['identity']['name'],'url'=>$origin,'connector'=>'recipe',
    'connector_config'=>$alternateConfig,
    'credentials'=>['username'=>'fixture-user','password'=>'fixture-password','totp'=>'synthetic-alternate-credential']],null);
$alternateId=$alternateTracker['id'];
$encrypted=record($db,$alternateId)['secret'];
v4check($alternateTracker['credential_usage']->totp==='persistent-2fa'
    && !str_contains($encrypted,'synthetic-alternate-credential')
    && decodeRecipeV4Credentials(decryptSecret($encrypted))['totp']==='synthetic-alternate-credential'
    && !str_contains(json_encode(exportData($db),JSON_THROW_ON_ERROR),'synthetic-alternate-credential'),
    'token alternativo cifrato nel database ed escluso dall’export');
$alternateTransport=static function (array $request,bool $anonymous,array $cookies) use ($transport,$html,$jar,&$sequence): array {
    if (parse_url($request[0],PHP_URL_PATH)!=='/otp') return $transport($request,$anonymous,$cookies);
    $sequence[]='POST /otp';
    parse_str($request[2],$body);
    v4check($body===['challenge'=>'local-challenge','alt2FAToken'=>'synthetic-alternate-credential'],'sincronizzazione usa il token alternativo salvato');
    return v4response($html,'/otp',$jar);
};
$alternateTracker=synchronize($db,$alternateId,$alternateTransport,onlyDue:true);
v4check($alternateTracker['sync_status']==='ok' && $alternateTracker['ratio']===4.25,'sincronizzazione automatica senza reinserire il token');
query($db,'UPDATE recipe_sessions SET expires=? WHERE tracker_id=?',[time()-1,$alternateId]);
query($db,'UPDATE trackers SET next_sync=0,last_sync=0 WHERE id=?',[$alternateId]);
$sequence=[];
$alternateTracker=synchronize($db,$alternateId,$alternateTransport,onlyDue:true);
v4check($alternateTracker['sync_status']==='ok' && $alternateTracker['ratio']===4.25
    && $sequence===['GET /login','POST /login','POST /otp','GET /profile','GET /profile'],
    'sessione scaduta: nuovo login automatico con il token persistente salvato');
query($db,'UPDATE trackers SET next_sync=0,last_sync=0 WHERE id=?',[$alternateId]);
$rejectedSession=synchronize($db,$alternateId,static fn()=>array_replace(v4response('signed out'),['status'=>401]),onlyDue:true);
v4check($rejectedSession['sync_status']==='error' && $rejectedSession['ratio']===4.25
    && loadRecipeV4Session($db,$alternateId,$alternateConfig)===null,'sessione revocata: elimina la cache e conserva le statistiche');
query($db,'UPDATE trackers SET next_sync=0,last_sync=0 WHERE id=?',[$alternateId]);
$sequence=[];
$recovered=synchronize($db,$alternateId,$alternateTransport,onlyDue:true);
v4check($recovered['sync_status']==='ok' && in_array('POST /otp',$sequence,true),
    'la sincronizzazione programmata successiva riautentica con il token salvato dopo una revoca');
$bad=$definition;
$bad['authentication']['steps'][1]['body']['password']='fixture literal prohibited';
try { validateRecipeV4($bad); throw new LogicException('Expected validation failure'); } catch (AppError) {}
$bad=$definition;
$bad['retrieval'][0]['path']='//127.0.0.1/secret';
try { validateRecipeV4($bad); throw new LogicException('Expected SSRF validation failure'); } catch (AppError) {}
try { ConnectorRegistry::checkHost('recipe','other.example.net',$config,$db); throw new LogicException('Expected host failure'); } catch (AppError) {}
v4check(true,'schema rifiuta segreto letterale, path SSRF e host estraneo alla Recipe');

$credentials=['username'=>'fixture-user','password'=>'fixture-password','totp'=>'771234'];
foreach ([
    'Timeout della richiesta'=>['status'=>0,'errno'=>CURLE_OPERATION_TIMEDOUT,'error'=>'fixture'],
    'Retrieval HTTP 502'=>['status'=>502],
    'Autenticazione rifiutata'=>['status'=>403],
    'Verifica autenticazione non riuscita'=>[],
] as $expected=>$failure) {
    try {
        executeRecipeV4($db,$definition,$credentials,null,static fn()=>array_replace(v4response('bad response'),$failure));
        throw new LogicException('Expected request failure');
    } catch (AppError $error) {
        v4check(str_contains($error->getMessage(),$expected) && !str_contains($error->getMessage(),'fixture-password'),$expected);
    }
}

$badField=$definition;
$badField['extractions'][0]['expression']='#not-present';
try {
    executeRecipeV4($db,$badField,$credentials,null,$transport);
    throw new LogicException('Expected missing field failure');
} catch (AppError $error) {
    v4check(str_contains($error->getMessage(),'Campo obbligatorio'),'required field and missing HTML selector');
}
$badTransform=$definition;
$badTransform['normalizations'][0]['operations'][]=['type'=>'divide','value'=>0];
try {
    executeRecipeV4($db,$badTransform,$credentials,null,$transport);
    throw new LogicException('Expected normalization failure');
} catch (AppError $error) {
    v4check(str_contains($error->getMessage(),'Normalizzazione'),'normalization failure diagnosed');
}
