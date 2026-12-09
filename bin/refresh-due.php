<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

try {
    $db = database();
    if (!in_array('--dry-run', $argv, true)) platformConnectorCatalog($db, true);
    $ids = dueTrackerIds($db);
    if (in_array('--dry-run', $argv, true)) {
        fwrite(STDOUT, count($ids) . " tracker da aggiornare.\n");
        exit;
    }

    foreach ($ids as $index => $id) {
        if ($index > 0) {
            usleep(2100000);
        }
        try {
            $tracker = synchronize($db, (int) $id, onlyDue: true);
            if ($tracker['sync_status'] === 'error') {
                fwrite(STDERR, "Sincronizzazione fallita per il tracker #$id.\n");
            }
        } catch (AppError $error) {
            if (!in_array($error->status, [404, 409, 410, 429], true)) {
                fwrite(STDERR, "Impossibile aggiornare il tracker #$id.\n");
            }
        }
    }
    foreach (dueAvailabilityIds($db) as $id) {
        try {
            refreshTrackerAvailability($db, (int) $id);
        } catch (AppError $error) {
            if (!in_array($error->status, [404, 410], true)) throw $error;
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Impossibile avviare la sincronizzazione BeagleTrack.\n");
    exit(1);
}
