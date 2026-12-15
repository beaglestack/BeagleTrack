<?php
declare(strict_types=1);
require_once __DIR__ . '/network.php';

function bclCredentials(array $auth, array $provided, LabSecrets $secrets, bool $require): array
{
    $result = [];
    foreach (bclUniqueItems($auth['credentials'] ?? [], 'Credential fields', 20) as $id=>$field) {
        $value = $provided[$id] ?? '';
        if ($value === '') {
            if ($require && ($field['required'] ?? false)) throw new ModuleError('Authentication', "The $id test field is required.");
            continue;
        }
        $value = bclString($value,'Credential',4096);
        if (preg_match('/[\x00-\x1f\x7f]/',$value)) throw new ModuleError('Authentication','Credential contains control characters.');
        $result[$id] = $value;
        $secrets->add($value);
    }
    return $result;
}

function bclRuleCondition(array $condition, array $record, array $cookies, int $depth = 0): array
{
    if ($depth > 4) throw new ModuleError('Authentication','Condition nesting is too deep.');
    if (isset($condition['all']) || isset($condition['any'])) {
        $all = isset($condition['all']);
        $matches = $strong = [];
        foreach (bclList($condition[$all?'all':'any'], 'Conditions', 12) as $item) {
            [$pass,$evidence] = bclRuleCondition(bclObject($item,'Condition'),$record,$cookies,$depth+1);
            $matches[] = $pass;
            $strong[] = $pass && $evidence;
        }
        if (!$matches) throw new ModuleError('Authentication','A condition group cannot be empty.');
        return [$all ? !in_array(false,$matches,true) : in_array(true,$matches,true), in_array(true,$strong,true)];
    }
    $kind = $condition['type'] ?? null;
    $key = bclString($condition['expression'] ?? '', 'Condition expression', 400);
    $expected = $condition['equals'] ?? null;
    $value = match ($kind) {
        'status'=>$record['status'],
        'url'=>parse_url($record['url'] ?? '', PHP_URL_PATH),
        'cookie'=>in_array($key,array_column($cookies,'name'),true) ?: null,
        'text'=>$key !== '' && str_contains($record['body'],$key) ?: null,
        'json','css','xpath','xml_xpath','header'=>bclExtract(['method'=>$kind,'expression'=>$key],$record)['value'],
        default=>throw new ModuleError('Authentication','Unsupported condition.'),
    };
    $operator = $condition['operator'] ?? (array_key_exists('equals',$condition) ? 'equals' : 'present');
    $passed = match ($operator) {
        'equals'=>$value === $expected,
        'present'=>$value !== null,
        'absent'=>$value === null,
        'contains'=>is_string($value) && is_string($expected) && $expected !== '' && str_contains($value,$expected),
        default=>throw new ModuleError('Authentication','Unsupported condition operator.'),
    };
    return [$passed,in_array($kind,['json','css','xpath','xml_xpath','text','url','header'],true)];
}

function bclCookieDetails(array $lines): array
{
    $cookies = [];
    foreach ($lines as $line) {
        $parts = explode("\t",$line,7);
        if (count($parts) !== 7) continue;
        $cookies[] = ['name'=>$parts[5], 'expires'=>(int)$parts[4]];
    }
    return $cookies;
}
