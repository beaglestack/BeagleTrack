<?php
declare(strict_types=1);

const LANGUAGE_FILE_LIMIT = 131072;
const DEFAULT_LANGUAGE = 'en';

function validLanguageCode(string $code): bool
{
    return preg_match('/\A[a-z]{2,3}(?:-[a-zA-Z0-9]{2,8}){0,3}\z/D', $code) === 1;
}

function validLanguageLabel(mixed $label): bool
{
    return is_string($label) && trim($label) !== '' && strlen($label) <= 120;
}

function decodeLanguage(string $json): ?array
{
    $pack = json_decode($json, true, 5);
    if (!is_array($pack) || !validLanguageLabel($pack['label'] ?? null) || !is_array($pack['messages'] ?? null)) {
        return null;
    }
    $messages = array_filter($pack['messages'], static fn($value, $key): bool =>
        is_string($key) && is_string($value) && $value !== '', ARRAY_FILTER_USE_BOTH);
    return ['label' => trim($pack['label']), 'messages' => $messages];
}

function localLanguages(): array
{
    static $languages;
    if ($languages !== null) return $languages;

    $languages = ['it' => ['label' => 'Italiano', 'messages' => []]];
    $data = setting('APP_DATA_DIR', DEFAULT_DATA_DIR);
    foreach ([__DIR__ . '/languages', $data . '/languages'] as $directory) {
        if (!is_dir($directory) || is_link($directory)) continue;
        foreach (glob($directory . '/*.json') ?: [] as $file) {
            $code = pathinfo($file, PATHINFO_FILENAME);
            if (is_link($file) || !is_file($file) || !validLanguageCode($code)) continue;
            $json = @file_get_contents($file, false, null, 0, LANGUAGE_FILE_LIMIT + 1);
            if ($json === false || strlen($json) > LANGUAGE_FILE_LIMIT || !($pack = decodeLanguage($json))) continue;
            $pack['messages'] += $languages[$code]['messages'] ?? [];
            $languages[$code] = $pack;
        }
    }
    return $languages;
}

function availableLanguages(): array
{
    $languages = localLanguages();
    foreach (($GLOBALS['beagletrack_platform_catalog'] ?? []) as $code => $metadata) {
        $languages[$code]['label'] = $metadata['label'];
    }
    return $languages;
}

function currentLanguage(): string
{
    return $GLOBALS['beagletrack_language'] ?? DEFAULT_LANGUAGE;
}

function languageMessages(): array
{
    $active = $GLOBALS['beagletrack_language_pack']['messages'] ?? localLanguages()[currentLanguage()]['messages'] ?? [];
    return $active + (localLanguages()[DEFAULT_LANGUAGE]['messages'] ?? []);
}

function loadLanguage(PDO $db, bool $refresh = false, ?callable $transport = null): void
{
    $GLOBALS['beagletrack_platform_catalog'] = platformLanguageCatalog($db, $refresh, $transport);
    $code = $db->query('SELECT language FROM app_preferences WHERE id=1')->fetchColumn() ?: DEFAULT_LANGUAGE;
    activateLanguage($db, $code, $refresh, $transport);
}

function activateLanguage(PDO $db, string $code, bool $refresh, ?callable $transport = null): void
{
    $local = localLanguages()[$code] ?? null;
    $remote = $GLOBALS['beagletrack_platform_catalog'][$code] ?? null;
    $pack = $remote ? platformLanguagePack($db, $code, $remote, $refresh, $transport) : null;
    if ($pack !== null) $pack['messages'] += $local['messages'] ?? [];
    $GLOBALS['beagletrack_language'] = ($pack !== null || $local !== null) ? $code : DEFAULT_LANGUAGE;
    $GLOBALS['beagletrack_language_pack'] = $pack ?? $local ?? localLanguages()[DEFAULT_LANGUAGE] ?? ['messages'=>[]];
}

function saveLanguage(PDO $db, mixed $code, ?callable $transport = null): void
{
    if (!is_string($code) || !isset(availableLanguages()[$code])) {
        throw new AppError('Lingua non disponibile.');
    }
    activateLanguage($db, $code, true, $transport);
    if (currentLanguage() !== $code) throw new AppError('Il file lingua non è disponibile. Riprova tra poco.', 503);
    query($db, 'INSERT INTO app_preferences(id, language) VALUES(1, ?) ON CONFLICT(id) DO UPDATE SET language=excluded.language', [$code]);
}

function tr(string $message, array $parameters = []): string
{
    return strtr(languageMessages()[$message] ?? $message, $parameters);
}

function localizeErrorMessage(string $message): string
{
    // Recover parameters from connector errors and existing sync_error records.
    $templates = [
        '/\AL’API ha restituito HTTP ([0-9]+)\. Verifica endpoint e credenziale\.\z/u'
            => ['L’API ha restituito HTTP {status}. Verifica endpoint e credenziale.', '{status}'],
        '/\APercorso JSON non valido: ([a-z_]+)\.\z/'
            => ['Percorso JSON non valido: {field}.', '{field}'],
        '/\ATesto non valido: ([^.]+)\.\z/u'
            => ['Testo non valido: {field}.', '{field}'],
        '/\AValore numerico non valido: ([a-z_]+)\.\z/'
            => ['Valore numerico non valido: {field}.', '{field}'],
    ];

    foreach ($templates as $pattern => [$template, $placeholder]) {
        if (preg_match($pattern, $message, $matches)) {
            $value = match ($matches[1]) {
                'stato' => tr('Stato'),
                'host announce' => tr('Host announce'),
                default => $placeholder === '{field}' ? tr($matches[1]) : $matches[1],
            };
            return tr($template, [$placeholder => $value]);
        }
    }

    return tr($message);
}
