<?php
declare(strict_types=1);

final class ConnectorRegistry
{
    /** @return array<string,array{label:string, adapter:?class-string<TrackerConnector>, config:?string, fixedHost:?string}> */
    public static function definitions(): array
    {
        return [
            'manual' => ['label' => 'Inserimento manuale', 'adapter' => null, 'config' => null, 'fixedHost' => null],
            'mam' => ['label' => 'MyAnonaMouse (sessione API)', 'adapter' => MamConnector::class, 'config' => null,
                'fixedHost' => MamConnector::HOST],
            'json' => ['label' => 'API JSON documentata', 'adapter' => JsonConnector::class, 'config' => 'jsonConnectorConfig',
                'fixedHost' => null],
            'unit3d' => ['label' => 'UNIT3D (API utente)', 'adapter' => Unit3dConnector::class, 'config' => 'unit3dConnectorConfig',
                'fixedHost' => null],
            'catalog-api' => ['label' => 'API del catalogo', 'adapter' => CatalogApiConnector::class, 'config' => 'catalogApiConfig',
                'fixedHost' => null],
            'recipe' => ['label' => 'Definizione del tracker', 'adapter' => RecipeConnector::class, 'config' => 'recipeConnectorDispatch',
                'fixedHost' => null],
        ];
    }

    public static function definition(mixed $type): array
    {
        if (!is_string($type) || !isset(self::definitions()[$type])) {
            throw new AppError('Connettore sconosciuto.');
        }
        return self::definitions()[$type];
    }

    public static function adapter(string $type): TrackerConnector
    {
        $class = self::definition($type)['adapter'];
        if ($class === null) {
            throw new AppError('Questo tracker è configurato per l’inserimento manuale.', 409);
        }
        return new $class();
    }

    public static function checkHost(string $type, string $host, array $config = [], ?PDO $db = null): void
    {
        $fixedHost = match ($type) {
            'catalog-api' => endpointHost(CatalogApiConnector::apiOrigin($config['profile'])),
            'recipe' => endpointHost($config['recipe_v4']['identity']['origin'] ?? $config['recipe']['origin']),
            default => self::definition($type)['fixedHost'],
        };
        if ($fixedHost !== null) {
            if ($host !== $fixedHost) {
                throw new AppError('Host API non valido per questo connettore.');
            }
            if ($type !== 'recipe') return;
        }

        $allowed = array_filter(array_map('trim', explode(',', strtolower(setting('APP_ALLOWED_API_HOSTS')))));
        if ($allowed === [] || in_array($host, $allowed, true)) {
            return;
        }

        if ($db !== null) {
            foreach (platformConnectorCatalog($db) ?? [] as $entry) {
                if ($entry[1] === $type && parse_url($entry[3], PHP_URL_HOST) === $host) return;
                if ($type === 'recipe' && parse_url($entry[5]['recipe_v4']['identity']['origin'] ?? $entry[5]['recipe']['origin'] ?? '', PHP_URL_HOST) === $host) return;
            }
        }
        throw new AppError('L’host API personalizzato è bloccato dalla lista opzionale del server.', 403);
    }
}

function connectorConfig(mixed $type, mixed $config): array|object
{
    $validator = ConnectorRegistry::definition($type)['config'];
    return $validator === null ? (object) [] : $validator($config);
}
