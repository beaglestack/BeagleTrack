<?php
declare(strict_types=1);
require_once __DIR__ . '/common.php';

function bclXml(string $body): DOMDocument
{
    if (str_contains($body, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $body)) {
        throw new ModuleError('Security', 'XML with a DTD, entity declaration or NUL bytes is blocked.');
    }
    $document = new DOMDocument();
    $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
    if (defined('LIBXML_NO_XXE')) $flags |= LIBXML_NO_XXE;
    if ($body === '' || !@$document->loadXML($body, $flags)) throw new ModuleError('Parsing', 'Invalid XML document.');
    return $document;
}

function bclParse(array $record, string $expected): array
{
    if (!in_array($expected, ['auto','json','html','xml','text','ignore'], true)) {
        throw new ModuleError('Configuration', 'Unknown response type.');
    }
    $xml = $expected === 'xml' || ($expected === 'auto' &&
        (preg_match('~(?:/|\+)xml(?:\s*;|$)~i', $record['type']) || preg_match('/\A\s*<\?xml\s/i', $record['body'])));
    if (!$xml) return labParsedResponse($record, $expected);
    try {
        return ['type'=>'xml','data'=>bclXml($record['body']),'error'=>null];
    } catch (ModuleError $error) {
        return ['type'=>'xml','data'=>null,'error'=>$error->getMessage()];
    }
}

function bclPath(mixed $value, string $path): mixed
{
    if ($path === '$' || $path === '') return $value;
    if (str_starts_with($path, '/')) {
        $keys = array_map(static fn($key) => str_replace(['~1','~0'], ['/','~'], $key), explode('/', substr($path,1)));
    } else {
        $keys = explode('.', (string) preg_replace('/^\$\.|^\$/', '', preg_replace('/\[(\d+)\]/', '.$1', $path)));
        if ($keys[0] === '') array_shift($keys);
    }
    foreach ($keys as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) return null;
        $value = $value[$key];
    }
    return $value;
}

function bclRegex(string $expression): string
{
    bclString($expression, 'Regular expression', 250);
    if ($expression === '' || str_contains($expression, '~') || str_contains($expression, '(*')) {
        throw new ModuleError('Extraction', 'Use a nonempty pattern without the ~ delimiter or PCRE control verbs.');
    }
    return '~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)'.$expression.'~u';
}

function bclCaptureRecord(array $capture): array
{
    return [
        'body'=>bclString($capture['raw'] ?? '', 'Response body', LAB_BODY_LIMIT),
        'type'=>bclString($capture['type'] ?? '', 'Response media type', 240),
        'headers'=>bclList($capture['headers'] ?? [], 'Response headers', 100),
        'root'=>bclString($capture['root'] ?? '', 'Response root', 240),
        'status'=>(int)($capture['status'] ?? 0), 'time'=>null, 'limited'=>($capture['truncated'] ?? false), 'error'=>null,
    ];
}

function bclExtract(array $rule, ?array $record, array $variables = []): array
{
    $method = $rule['method'] ?? '';
    $expression = bclString($rule['expression'] ?? '', 'Expression', 4096);
    $values = [];
    if ($method === 'constant') {
        $values = [$rule['value'] ?? $expression];
    } elseif ($method === 'variable') {
        if (array_key_exists($expression, $variables)) $values = [$variables[$expression]];
    } elseif ($record === null) {
        throw new ModuleError('Extraction', 'Select a captured response or an offline fixture.');
    } elseif ($method === 'header') {
        foreach ($record['headers'] as $header) {
            if (is_array($header) && is_string($header[0] ?? null) && strcasecmp($header[0], $expression) === 0) $values[] = $header[1] ?? null;
        }
    } elseif ($method === 'regex') {
        $subject = substr($record['body'], 0, 65536);
        $pattern=bclRegex($expression);
        $group=bclInt($rule['group'] ?? 0,0,30,'Capture group');
        $offset=0;
        for ($count=0;$count<100&&$offset<=strlen($subject);$count++) {
            $matched=@preg_match($pattern,$subject,$match,PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL,$offset);
            if ($matched===false) throw new ModuleError('Extraction','Invalid or overly expensive regular expression.');
            if (!$matched) break;
            if (isset($match[$group][0])) $values[]=$match[$group][0];
            $offset=$match[0][1]+strlen($match[0][0]);
            if ($match[0][0]==='') {
                do { $offset++; } while (isset($subject[$offset]) && (ord($subject[$offset])&0xc0)===0x80);
            }
        }
    } elseif ($method === 'json') {
        $parsed = bclParse($record, 'json');
        if ($parsed['error']) throw new ModuleError('Parsing', $parsed['error']);
        $root = $record['root'] ?? '';
        $target = $root ? bclPath($parsed['data'],$root) : $parsed['data'];
        $value = bclPath($target, $expression);
        if ($value !== null) $values = is_array($value) && array_is_list($value) ? array_slice($value, 0, 100) : [$value];
    } elseif (in_array($method, ['css','xpath','xml_xpath'], true)) {
        $parsed = bclParse($record, $method === 'xml_xpath' ? 'xml' : 'html');
        if ($parsed['error']) throw new ModuleError('Parsing', $parsed['error']);
        $document = $parsed['data'];
        try {
            $nodes = match ($method) {
                'css'=>$document->querySelectorAll($expression),
                'xpath'=>@(new Dom\XPath($document))->query($expression),
                'xml_xpath'=>@(new DOMXPath($document))->query($expression),
            };
        } catch (DOMException|ValueError) {
            throw new ModuleError('Extraction', 'Invalid CSS or XPath selector.');
        }
        if ($nodes === false) throw new ModuleError('Extraction', 'XPath must select nodes.');
        foreach ($nodes as $node) {
            $attribute = $rule['attribute'] ?? '';
            if ($attribute !== '') {
                if (($node instanceof DOMElement || $node instanceof Dom\Element) && $node->hasAttribute($attribute)) {
                    $values[] = $node->getAttribute($attribute);
                }
            } else {
                $values[] = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            }
            if (count($values) >= 100) break;
        }
    } else {
        throw new ModuleError('Extraction', 'Unsupported extraction method.');
    }
    $count = count($values);
    $mode = $rule['multiple'] ?? 'first';
    if (!in_array($mode, ['first','last','all','join','only'], true)) throw new ModuleError('Extraction', 'Unsupported match handling.');
    if ($count === 0 && ($rule['missing'] ?? 'null') === 'error') throw new ModuleError('Extraction', 'No value matched.');
    if ($mode === 'only' && $count > 1) throw new ModuleError('Extraction', 'More than one value matched.');
    $value = match (true) {
        $count === 0 => ($rule['missing'] ?? '') === 'default' ? ($rule['default'] ?? null) : null,
        $mode === 'all' => $values,
        $mode === 'last' => $values[$count-1],
        $mode === 'join' => implode(bclString($rule['separator'] ?? ', ', 'Separator', 50), array_map('bclScalarText', $values)),
        default => $values[0],
    };
    return ['value'=>$value,'original'=>$values[0] ?? null,'type'=>get_debug_type($value),'count'=>$count,'status'=>$count ? 'Passed' : 'Warning'];
}

function bclScalarText(mixed $value): string
{
    if (!is_scalar($value) && $value !== null) throw new ModuleError('Normalization', 'A scalar value is required.');
    return (string) $value;
}

function bclNumber(mixed $value): int|float
{
    if (!is_numeric($value) || !is_finite((float)$value) || abs((float)$value) > 9007199254740991) {
        throw new ModuleError('Normalization', 'Invalid number or overflow.');
    }
    return $value + 0;
}

function bclBytes(mixed $value, string $policy): int
{
    if (is_numeric($value)) {
        $bytes = bclNumber($value);
    } else {
        if (!preg_match('/\A\s*(-?\d+(?:\.\d+)?)\s*(B|[KMGTPE]i?B)\s*\z/iD', bclScalarText($value), $match)) {
            throw new ModuleError('Normalization', 'Unknown storage size or unit.');
        }
        $unit = strtoupper($match[2]);
        $exponent = $unit === 'B' ? 0 : strpos(' KMGTPE', $unit[0]);
        $base = strlen($unit) === 3 ? 1024 : match ($policy) {
            'si'=>1000, 'legacy-binary'=>1024,
            default=>$exponent === 0 ? 1 : throw new ModuleError('Normalization', 'Select SI or legacy binary for KB, MB, GB and similar labels.'),
        };
        $bytes = bclNumber((float)$match[1] * $base ** $exponent);
    }
    return (int) round($bytes);
}

function bclDate(string $value, string $format): DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
    if (!$date || $date->format($format) !== $value) throw new ModuleError('Normalization', 'Invalid date for the selected format.');
    return $date;
}

function bclTransform(mixed $value, array $operation): mixed
{
    $type = $operation['type'] ?? null;
    if ($type === 'null') return $value === null || $value === '' ? ($operation['value'] ?? null) : $value;
    if ($value === null) return null;
    if ($type === 'map') {
        $lookup = bclObject($operation['values'] ?? [], 'Value mapping');
        $key = bclScalarText($value);
        return array_key_exists($key,$lookup) ? $lookup[$key] : $value;
    }
    $arg = $operation['value'] ?? null;
    return match ($type) {
        'legacy_volume'=>normalizeConnectorVolume($value),
        'string'=>bclScalarText($value),
        'integer'=>floor((float)bclNumber($value)) === (float)bclNumber($value) ? (int)$value
            : throw new ModuleError('Normalization', 'The value is not an integer.'),
        'float'=>(float)bclNumber($value),
        'boolean'=>filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw new ModuleError('Normalization', 'Invalid boolean.'),
        'date'=>bclDate(bclScalarText($value), (string)($operation['format'] ?? 'Y-m-d'))->format('Y-m-d'),
        'timestamp'=>bclDate(bclScalarText($value), (string)($operation['format'] ?? 'Y-m-d'))->getTimestamp(),
        'bytes'=>bclBytes($value, (string)($operation['units'] ?? 'strict')),
        'human_size'=>number_format(bclNumber($value) / 1024 ** ($power = bclInt($arg ?? 3, 0, 5, 'Unit power')), 2, '.', '').' '.['B','KiB','MiB','GiB','TiB','PiB'][$power],
        'ratio'=>in_array(strtolower(trim(bclScalarText($value))), ['∞','infinity','unlimited','inf'], true)
            ? 'Infinity' : bclNumber($value),
        'trim'=>trim(bclScalarText($value)),
        'replace'=>str_replace(bclString($operation['search'] ?? '', 'Search', 250), bclString(bclScalarText($arg),'Replacement',128), bclString(bclScalarText($value),'Input',65536)),
        'regex_replace'=>@preg_replace(bclRegex((string)($operation['search'] ?? '')), bclString(bclScalarText($arg),'Replacement',128), substr(bclScalarText($value),0,65536),500)
            ?? throw new ModuleError('Normalization','Regular expression replacement failed.'),
        'decimal'=>str_replace(bclString($arg ?? ',', 'Decimal separator', 8), '.', bclScalarText($value)),
        'thousands'=>str_replace(bclString($arg ?? ',', 'Thousands separator', 8), '', bclScalarText($value)),
        'upper'=>mb_strtoupper(bclScalarText($value)),
        'lower'=>mb_strtolower(bclScalarText($value)),
        'add'=>bclNumber(bclNumber($value)+bclNumber($arg)),
        'subtract'=>bclNumber(bclNumber($value)-bclNumber($arg)),
        'multiply'=>bclNumber(bclNumber($value)*bclNumber($arg)),
        'divide'=>bclNumber($arg) == 0 ? throw new ModuleError('Normalization','Division by zero.') : bclNumber(bclNumber($value)/bclNumber($arg)),
        default=>throw new ModuleError('Normalization', 'Unsupported transformation.'),
    };
}

function bclNormalize(mixed $value, mixed $operations): array
{
    $stages = [];
    foreach (bclList($operations, 'Transformations', 24) as $operation) {
        $operation = bclObject($operation, 'Transformation');
        $value = bclTransform($value, $operation);
        if (is_string($value) && strlen($value) > LAB_BODY_LIMIT) throw new ModuleError('Normalization', 'Transformation output exceeds size limit.');
        $stages[] = ['type'=>$operation['type'],'value'=>$value];
    }
    return ['value'=>$value,'type'=>get_debug_type($value),'stages'=>$stages];
}

function bclMappedValue(string $field, mixed $value): mixed
{
    if ($value === null || $value === '') return null;
    if ($field === 'ratio' && in_array($value, ['Infinity','∞'], true)) return 'Infinity';
    if ($field === 'user_class') return cleanText($value, 80, $field);
    if (in_array($field, ACCOUNT_STATS, true)) return cleanNumber($value, $field);
    return normalizeTrackerDetails([$field=>$value])[$field] ?? null;
}
