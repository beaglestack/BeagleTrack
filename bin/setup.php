<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

try {
    if (($argv[1] ?? '') !== 'token') throw new RuntimeException('Usage: php bin/setup.php token');
    if (in_array(false, installationChecks(), true)) {
        throw new RuntimeException('PHP requirements or private storage checks failed.');
    }
    if (adminExists(database())) throw new RuntimeException('The administrator has already been created.');
    fwrite(STDOUT, createInstallationSecret('setup.token', static fn(): string => bin2hex(random_bytes(32))) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
