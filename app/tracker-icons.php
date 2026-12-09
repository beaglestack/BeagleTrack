<?php
declare(strict_types=1);

function trackerIconType(string $icon, string $body): ?string
{
    $info = @getimagesizefromstring($body);
    $expected = str_ends_with($icon, '.png') ? 'image/png' : 'image/webp';
    return ($info['mime'] ?? null) === $expected && $info[0] <= 512 && $info[1] <= 512 ? $expected : null;
}

function trackerIcon(PDO $db, mixed $icon, ?callable $transport = null): array
{
    if (!is_string($icon) || !preg_match('/\A[a-z0-9][a-z0-9-]{0,47}\.(?:png|webp)\z/', $icon)
        || !in_array($icon, array_column(catalogOptions($db), 'icon'), true)) {
        throw new AppError('Icona non disponibile.', 404);
    }

    $dir = rtrim(setting('APP_DATA_DIR', DEFAULT_DATA_DIR), '/\\') . '/icon-cache';
    if (!is_dir($dir)) @mkdir($dir, 0750);
    if (is_link($dir) || !is_dir($dir)) throw new AppError('Icona non disponibile.', 404);
    $file = $dir . DIRECTORY_SEPARATOR . $icon;
    if (is_link($file)) throw new AppError('Icona non disponibile.', 404);
    $cached = is_file($file) ? @file_get_contents($file, false, null, 0, 262145) : false;
    $mime = is_string($cached) && strlen($cached) <= 262144 ? trackerIconType($icon, $cached) : null;
    if ($mime !== null && filemtime($file) > time() - 21600) return [$mime, $cached];

    if (takeRate($db, 'tracker-icon:' . $icon, 1, 300)) {
        try {
            $body = $transport ? $transport($icon) : requestPlatformFile(PLATFORM_CONNECTOR_PATH . 'icons/', $icon, 262144);
            $type = is_string($body) && strlen($body) <= 262144 ? trackerIconType($icon, $body) : null;
            if ($type !== null) {
                $temporary = @tempnam($dir, 'icon-');
                if ($temporary !== false) {
                    if (@file_put_contents($temporary, $body) !== strlen($body) || !@rename($temporary, $file)) {
                        @unlink($temporary);
                    }
                }
                return [$type, $body];
            }
        } catch (AppError) {
            // A platform outage does not remove a previously validated icon.
        }
    }
    if ($mime !== null) return [$mime, $cached];
    throw new AppError('Icona non disponibile.', 404);
}
