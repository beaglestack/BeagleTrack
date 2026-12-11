<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

function readPassword(string $prompt): string
{
    $interactive = stream_isatty(STDIN) && PHP_OS_FAMILY !== 'Windows';
    if (!$interactive) {
        return rtrim(fgets(STDIN, 1026) ?: '', "\r\n");
    }
    fwrite(STDERR, $prompt);
    system('stty -echo', $status);
    if ($status !== 0) {
        throw new RuntimeException('Could not disable terminal echo.');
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
        if ($argc !== 3) {
            throw new AppError('Usage: php bin/admin.php init <username>');
        }
        $db = database();
        if (adminExists($db)) {
            throw new AppError('L’amministratore è già configurato.', 409);
        }
        $password = readPassword('Administrator password (at least 8 characters): ');
        createInitialAdmin($db, $argv[2], $password, readPassword('Confirm administrator password: '));
        fwrite(STDOUT, "Administrator configured.\n");
        exit;
    }
    if ($mode === 'backup' && isset($argv[2])) {
        $db = database();
        query($db, 'VACUUM INTO ?', [$argv[2]]);
        fwrite(STDOUT, "SQLite backup completed.\n");
        exit;
    }
    if ($mode === 'restore' && !stream_isatty(STDIN)) {
        encryptionKey();
        $temporary = tempnam(sys_get_temp_dir(), 'beagle-restore-');
        if ($temporary === false) {
            throw new RuntimeException('Could not prepare the restore.');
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
                throw new RuntimeException('Incompatible or damaged backup.');
            }
            $db = database();
            $db = null;
            $target = new SQLite3(rtrim(setting('APP_DATA_DIR', DEFAULT_DATA_DIR), '/\\') . '/beagletrack.sqlite');
            $target->enableExceptions(true);
            $target->busyTimeout(5000);
            if (!$backup->backup($target)) {
                throw new RuntimeException('SQLite restore failed.');
            }
            $target->close();
            $backup->close();
            fwrite(STDOUT, "SQLite restore completed.\n");
        } finally {
            if (isset($backup)) {
                unset($backup);
            }
            unlink($temporary);
        }
        exit;
    }
    throw new RuntimeException('Usage: php bin/admin.php init <username> | backup <file> | restore < backup.sqlite');
} catch (Throwable $exception) {
    fwrite(STDERR, localizeErrorMessage($exception->getMessage()) . PHP_EOL);
    exit(1);
}
