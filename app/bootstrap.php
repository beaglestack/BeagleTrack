<?php
declare(strict_types=1);

const BEAGLETRACK_VERSION = 'v1.5.0';
const BEAGLETRACK_AGENT = 'BeagleTrack/' . BEAGLETRACK_VERSION;
const DEFAULT_DATA_DIR = '/var/lib/beagletrack';
const BEAGLETRACK_SCHEMA_VERSION = 10;

require_once __DIR__ . '/admin-setup.php';
require_once __DIR__ . '/trackers.php';
require_once __DIR__ . '/seedbox.php';
require_once __DIR__ . '/seedbox-clients.php';
require_once __DIR__ . '/connectors.php';
require_once __DIR__ . '/connector-presets.php';
require_once __DIR__ . '/localization.php';
require_once __DIR__ . '/platform-languages.php';
require_once __DIR__ . '/platform-connectors.php';
require_once __DIR__ . '/tracker-icons.php';
require_once __DIR__ . '/tracker-availability.php';
require_once __DIR__ . '/news.php';
require_once __DIR__ . '/routes.php';
require_once __DIR__ . '/installation.php';

final class AppError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function setting(string $key, string $default = ''): string
{
    $value = getenv($key);
    if ($value !== false) {
        return $value;
    }

    static $config = null;
    if ($config === null) {
        $path = getenv('APP_CONFIG_FILE');
        if ($path === false || $path === '') {
            $path = rtrim(getenv('APP_DATA_DIR') ?: DEFAULT_DATA_DIR, '/\\') . '/secrets/beagletrack.ini';
        }
        $config = file_exists($path) ? @parse_ini_file($path, false, INI_SCANNER_RAW) : [];
        if ($config === false) {
            $config = null;
            throw new RuntimeException('Unable to read the native BeagleTrack configuration.');
        }
    }

    return $config[$key] ?? $default;
}

function database(): PDO
{
    $directory = realpath(setting('APP_DATA_DIR', DEFAULT_DATA_DIR));
    $public = realpath(__DIR__ . '/../public');
    if ($directory === false || $public === false) {
        throw new RuntimeException('Invalid application or data directory.');
    }
    $relative = str_replace('\\', '/', $directory);
    $web = str_replace('\\', '/', $public);
    if (str_starts_with(strtolower($relative . '/'), strtolower($web . '/'))) {
        throw new RuntimeException('Invalid data directory.');
    }
    $file = $directory . DIRECTORY_SEPARATOR . 'beagletrack.sqlite';
    if (is_link($file)) {
        throw new RuntimeException('Invalid database file.');
    }
    // SQLite files inherit the shared group from the setgid data directory.
    $previousMask = umask(0007);
    try {
        $db = new PDO('sqlite:' . $file);
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, $file);
            $mode = fileperms($file);
            if ($mode === false || (($mode & 0777) !== 0660 && !chmod($file, 0660))) {
                throw new RuntimeException('Unable to set shared permissions on the native BeagleTrack database.');
            }
        }
        $db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON');
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
        if ($version < BEAGLETRACK_SCHEMA_VERSION) {
            if ($version === 0) {
                $db->query('PRAGMA journal_mode=WAL')->fetchColumn();
            }
            atomic($db, function () use ($db): void {
                $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
                if ($version === 0) {
                    $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
                    $version = 1;
                }
                if ($version === 1) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-002.sql'));
                    $version = 2;
                }
                if ($version === 2) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-003.sql'));
                    $version = 3;
                }
                if ($version === 3) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-004.sql'));
                    $version = 4;
                }
                if ($version === 4) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-005.sql'));
                    $version = 5;
                }
                if ($version === 5) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-006.sql'));
                    $version = 6;
                }
                if ($version === 6) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-007.sql'));
                    $version = 7;
                }
                if ($version === 7) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-008.sql'));
                    $version = 8;
                }
                if ($version === 8) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-009.sql'));
                    $db->exec('PRAGMA user_version=9');
                    $version = 9;
                }
                if ($version === 9) {
                    $db->exec(file_get_contents(__DIR__ . '/migration-010.sql'));
                    $db->exec('PRAGMA user_version=10');
                }
            });
        }
        return $db;
    } finally {
        umask($previousMask);
    }
}

function query(PDO $db, string $sql, array $parameters = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($parameters);
    return $stmt;
}

function atomic(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $exception) {
        $db->exec('ROLLBACK');
        throw $exception;
    }
}

function takeRate(PDO $db, string $scope, int $max, int $window): bool
{
    $now = time();
    $change = query($db, 'INSERT INTO rate_limits VALUES (:scope, :now, 1)
        ON CONFLICT(scope) DO UPDATE SET
            started = CASE WHEN started <= CAST(:cutoff AS INTEGER) THEN excluded.started ELSE started END,
            attempts = CASE WHEN started <= CAST(:cutoff AS INTEGER) THEN 1 ELSE attempts + 1 END
        WHERE started <= CAST(:cutoff AS INTEGER) OR attempts < CAST(:maximum AS INTEGER)', [
        'scope' => $scope, 'now' => $now, 'cutoff' => $now - $window, 'maximum' => $max,
    ]);
    return $change->rowCount() > 0;
}

function encryptionKey(): string
{
    $encoded = setting('APP_ENCRYPTION_KEY') ?: readInstallationSecret('encryption.key');
    $key = base64_decode($encoded, true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('APP_ENCRYPTION_KEY must contain 32 bytes encoded in Base64.');
    }
    return $key;
}

function encryptSecret(string $secret): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, encryptionKey()));
}

function decryptSecret(?string $encoded): ?string
{
    if ($encoded === null) {
        return null;
    }
    $packet = base64_decode($encoded, true);
    $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if ($packet === false || strlen($packet) < $length + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        throw new AppError('Credenziale cifrata non valida.');
    }
    $value = sodium_crypto_secretbox_open(substr($packet, $length), substr($packet, 0, $length), encryptionKey());
    if ($value === false) {
        throw new AppError('Impossibile decifrare la credenziale.');
    }
    return $value;
}

function beginSession(bool $setup): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '28800');
    $namespace = setting('APP_SESSION_NAMESPACE');
    if ($namespace !== '' && !preg_match('/\A[a-z0-9]{8,24}\z/', $namespace)) {
        throw new RuntimeException('Invalid session namespace.');
    }
    session_name('beagletrack' . ($namespace === '' ? '' : '_' . $namespace) . ($setup ? '_setup' : ''));
    $policy = setting('APP_COOKIE_SECURE', 'auto');
    $secure = $policy === 'auto' ? in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true) : $policy !== '0';
    if (!@session_start(['save_handler'=>'files', 'save_path'=>privateSessionDirectory(), 'cookie_httponly'=>true, 'cookie_secure'=>$secure,
        'cookie_samesite'=>'Strict', 'cookie_path'=>applicationBase()])) {
        throw new RuntimeException('Could not open private session storage.');
    }
    $now = time();
    if (isset($_SESSION['admin']) && ($now - $_SESSION['seen'] > 3600 || $now - $_SESSION['issued'] > 28800)) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (isset($_SESSION['admin'])) {
        $_SESSION['seen'] = $now;
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function endSession(): void
{
    $_SESSION = [];
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 86400, 'path' => $cookie['path'],
        'secure' => $cookie['secure'], 'httponly' => true, 'samesite' => 'Strict']);
    session_destroy();
}

function checkCsrf(mixed $received): void
{
    if (!is_string($received) || !hash_equals($_SESSION['csrf'], $received)) {
        throw new AppError('Sessione o richiesta non valida. Ricarica la pagina.', 403);
    }
}

function login(PDO $db, mixed $username, mixed $password): bool
{
    // One account. Rate-limit globally, without trusting client-supplied proxy headers.
    if (!takeRate($db, 'login', 8, 900)) {
        throw new AppError('Troppi tentativi. Riprova tra qualche minuto.', 429);
    }
    $admin = $db->query('SELECT * FROM admins WHERE id=1')->fetch();
    if (!$admin || !is_string($password) || strlen($password) > 1024) {
        return false;
    }
    $matches = password_verify($password, $admin['password_hash']);
    if (!$matches || !is_string($username) || !hash_equals($admin['username'], trim($username))) {
        return false;
    }
    if (password_needs_rehash($admin['password_hash'], PASSWORD_ARGON2ID)) {
        query($db, 'UPDATE admins SET password_hash=? WHERE id=1', [password_hash($password, PASSWORD_ARGON2ID)]);
    }
    query($db, "DELETE FROM rate_limits WHERE scope='login'");
    session_regenerate_id(true);
    $_SESSION = ['admin' => $admin['username'], 'seen' => time(), 'issued' => time(), 'csrf' => bin2hex(random_bytes(32))];
    return true;
}

function requireSize(int $maximum): void
{
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maximum) {
        throw new AppError('Dimensione della richiesta eccessiva.', 413);
    }
}
