<?php
declare(strict_types=1);
require_once __DIR__ . '/RecipeHtml.php';
require_once __DIR__ . '/LabResponse.php';
require_once __DIR__ . '/LabExecution.php';

final class ModuleError extends RuntimeException
{
    public function __construct(public readonly string $category, string $message)
    {
        parent::__construct($message);
    }
}

function bclId(mixed $id): bool
{
    return is_string($id) && preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/D', $id) === 1;
}

function bclObject(mixed $value, string $label): array
{
    if (!is_array($value) || ($value && array_is_list($value))) throw new ModuleError('Configuration', "$label must be an object.");
    return $value;
}

function bclList(mixed $value, string $label, int $max = 24): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
        throw new ModuleError('Configuration', "$label must be a list with up to $max entries.");
    }
    return $value;
}

function bclInt(mixed $value, int $min, int $max, string $label): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>$min,'max_range'=>$max]]);
    if ($number === false || is_bool($value)) throw new ModuleError('Configuration', "$label must be between $min and $max.");
    return $number;
}

function bclString(mixed $value, string $label, int $max = 4096): string
{
    if (!is_string($value) || strlen($value) > $max || str_contains($value, "\0")) {
        throw new ModuleError('Configuration', "$label must be text of up to $max bytes.");
    }
    return $value;
}

function bclOrigin(string $url): string
{
    try {
        $origin = 'https://' . endpointHost($url);
    } catch (AppError) {
        throw new ModuleError('Security', 'Use a public HTTPS hostname on port 443.');
    }
    if ($origin !== rtrim($url,'/')) throw new ModuleError('Configuration', 'Base URL must contain only the HTTPS origin.');
    return $origin;
}

function bclIdentity(array $identity): array
{
    $name = trim(bclString($identity['name'] ?? '', 'Connector name', 100));
    if ($name === '' || !bclId($identity['id'] ?? null)) throw new ModuleError('Configuration', 'Enter a connector name and a valid ID.');
    $origin = bclOrigin(bclString($identity['origin'] ?? '', 'Base URL', 1024));
    foreach ([$identity['url'] ?? $origin, ...bclList($identity['alternatives'] ?? [], 'Alternative URLs', 10)] as $url) {
        try {
            endpointHost(bclString($url ?: $origin, 'Site URL', 1024));
            if (str_contains($url,'?')) throw new AppError('Query URL');
        } catch (AppError) {
            throw new ModuleError('Configuration', 'Site and alternative URLs must be public HTTPS URLs without queries.');
        }
    }
    return ['id'=>$identity['id'],'origin'=>$origin,'name'=>$name];
}

function bclUniqueItems(mixed $items, string $label, int $max = 24): array
{
    $result = [];
    foreach (bclList($items, $label, $max) as $item) {
        $item = bclObject($item, $label);
        $id = $item['id'] ?? null;
        if (!bclId($id) || isset($result[$id])) throw new ModuleError('Configuration', "$label needs unique IDs.");
        $result[$id] = $item;
    }
    return $result;
}
