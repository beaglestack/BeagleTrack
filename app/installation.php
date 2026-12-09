<?php
declare(strict_types=1);

function installationChecks(): array
{
    $extensions = ['curl', 'json', 'PDO', 'pdo_sqlite', 'session', 'sodium', 'sqlite3', 'filter'];
    $available = array_filter($extensions, extension_loaded(...));
    return [
        'version'=>PHP_VERSION_ID >= 80300,
        'extensions'=>count($available) === count($extensions) && defined('PASSWORD_ARGON2ID') && defined('CURLOPT_PROTOCOLS_STR'),
        'storage'=>privateStorageReady(),
    ];
}

function insideDirectory(string $path, string $directory): bool
{
    $normalize = static fn(string $value): string => rtrim(str_replace('\\', '/', $value), '/') . '/';
    return str_starts_with(strtolower($normalize($path)), strtolower($normalize($directory)));
}

function privateStorageReady(): bool
{
    if (strtolower(PHP_SAPI) === 'cli') {
        $documentRoot = realpath(__DIR__ . '/../public');
    } else {
        $root = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $documentRoot = $root === '' ? false : realpath($root);
    }
    $public = realpath(__DIR__ . '/../public');
    $directory = realpath(setting('APP_DATA_DIR', DEFAULT_DATA_DIR));
    if ($documentRoot === false || $public === false || $directory === false || !is_dir($directory) || !is_writable($directory)
        || insideDirectory($directory, $documentRoot) || insideDirectory($directory, $public)
        || insideDirectory(__DIR__, $documentRoot)) return false;
    if (PHP_OS_FAMILY !== 'Windows' && (fileperms($directory) & 0002) !== 0) return false;

    $secrets = $directory . DIRECTORY_SEPARATOR . 'secrets';
    if (is_link($secrets) || (file_exists($secrets) && !is_dir($secrets))) return false;
    $sessions = $directory . DIRECTORY_SEPARATOR . 'sessions';
    if (is_link($sessions) || (file_exists($sessions) && (!is_dir($sessions) || !is_writable($sessions)
        || (PHP_OS_FAMILY !== 'Windows' && (fileperms($sessions) & 0077) !== 0)))) return false;
    $config = getenv('APP_CONFIG_FILE');
    if (is_string($config) && $config !== '') {
        $actual = realpath($config);
        if ($actual === false || insideDirectory($actual, $documentRoot) || insideDirectory($actual, $public)) return false;
    }
    return true;
}

function privateSessionDirectory(): string
{
    $directory = rtrim(setting('APP_DATA_DIR', DEFAULT_DATA_DIR), '/\\') . '/sessions';
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Cannot initialize private session storage.');
    }
    return $directory;
}

function installationSecretPath(string $file): string
{
    return rtrim(setting('APP_DATA_DIR', DEFAULT_DATA_DIR), '/\\') . '/secrets/' . $file;
}

function readInstallationSecret(string $file): string
{
    $path = installationSecretPath($file);
    if (is_link(dirname($path)) || is_link($path)) throw new RuntimeException('Invalid installation secret path.');
    if (!file_exists($path)) return '';
    $handle = @fopen($path, 'rb');
    if ($handle === false) throw new RuntimeException('Cannot read the installation secret.');
    try {
        if (!flock($handle, LOCK_SH)) throw new RuntimeException('Cannot read the installation secret.');
        return trim(stream_get_contents($handle, 256) ?: '');
    } finally {
        fclose($handle);
    }
}

function createInstallationSecret(string $file, callable $generate): string
{
    $path = installationSecretPath($file);
    $directory = dirname($path);
    $mask = umask(0077);
    try {
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create private installation storage.');
        }
        if (is_link($directory) || is_link($path)) throw new RuntimeException('Invalid installation secret path.');
        $handle = @fopen($path, 'c+b');
        if ($handle === false) throw new RuntimeException('Cannot open private installation storage.');
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('Cannot lock private installation storage.');
            $stored = stream_get_contents($handle, 256);
            if ($stored !== false && $stored !== '') return trim($stored);
            $value = $generate();
            if (fwrite($handle, $value) !== strlen($value) || !fflush($handle)) {
                ftruncate($handle, 0);
                throw new RuntimeException('Cannot write the installation secret.');
            }
            return $value;
        } finally {
            fclose($handle);
        }
    } finally {
        umask($mask);
    }
}

function prepareEncryptionKey(PDO $db): void
{
    if (setting('APP_ENCRYPTION_KEY') === '' && readInstallationSecret('encryption.key') === '') {
        if (adminExists($db) || $db->query('SELECT 1 FROM trackers WHERE secret IS NOT NULL LIMIT 1')->fetchColumn()
            || $db->query('SELECT 1 FROM seedbox LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('Restore the original encryption key before reopening this installation.');
        }
        createInstallationSecret('encryption.key', static fn(): string => base64_encode(random_bytes(32)));
    }
    encryptionKey();
}
