<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

function readPassword(): string
{
    $interactive = stream_isatty(STDIN) && PHP_OS_FAMILY !== 'Windows';
    if (!$interactive) {
        return rtrim(fgets(STDIN, 1026) ?: '', "\r\n");
    }
    fwrite(STDERR, 'Password amministratore (almeno 8 caratteri): ');
    system('stty -echo', $status);
    if ($status !== 0) {
        throw new RuntimeException('Impossibile disattivare l’eco del terminale.');
    }
    try {
        return rtrim(fgets(STDIN, 1026) ?: '', "\r\n");
    } finally {
        system('stty echo');
        fwrite(STDERR, PHP_EOL);
    }
}

try {
    umask(0077);
    $mode = $argv[1] ?? '';
    if ($mode === 'init') {
        $db = database();
        if (adminExists($db)) {
            throw new AppError('L’amministratore è già configurato.', 409);
        }
        prepareEncryptionKey($db);
        createInitialAdmin($db, $argv[2] ?? '', $argv[3] ?? null, readPassword());
        fwrite(STDOUT, "Amministratore configurato.\n");
        exit;
    }
    if ($mode === 'backup' && isset($argv[2])) {
        $db = database();
        query($db, 'VACUUM INTO ?', [$argv[2]]);
        fwrite(STDOUT, "Backup SQLite completato.\n");
        exit;
    }
    if ($mode === 'restore' && !stream_isatty(STDIN)) {
        encryptionKey();
        $temporary = tempnam(sys_get_temp_dir(), 'beagle-restore-');
        if ($temporary === false) {
            throw new RuntimeException('Impossibile preparare il ripristino.');
        }
        try {
            $file = fopen($temporary, 'wb');
            stream_copy_to_stream(STDIN, $file);
            fclose($file);
            $backup = new SQLite3($temporary, SQLITE3_OPEN_READONLY);
            $backup->enableExceptions(true);
            if ($backup->querySingle('PRAGMA integrity_check') !== 'ok'
                || !in_array($backup->querySingle('PRAGMA user_version'), range(1, BEAGLETRACK_SCHEMA_VERSION), true)
                || $backup->querySingle("SELECT count(*) FROM sqlite_master WHERE type='table' AND name IN ('admins','trackers','snapshots','rate_limits')") !== 4) {
                throw new RuntimeException('Backup incompatibile o danneggiato.');
            }
            $db = database();
            $db = null;
            $target = new SQLite3(rtrim(setting('APP_DATA_DIR', DEFAULT_DATA_DIR), '/\\') . '/beagletrack.sqlite');
            $target->enableExceptions(true);
            $target->busyTimeout(5000);
            if (!$backup->backup($target)) {
                throw new RuntimeException('Ripristino SQLite fallito.');
            }
            $target->close();
            $backup->close();
            fwrite(STDOUT, "Ripristino SQLite completato.\n");
        } finally {
            if (isset($backup)) {
                unset($backup);
            }
            unlink($temporary);
        }
        exit;
    }
    throw new RuntimeException('Uso: php bin/admin.php init <utente> [email] | backup <file> | restore < backup.sqlite');
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
