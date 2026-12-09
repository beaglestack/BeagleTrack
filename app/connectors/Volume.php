<?php
declare(strict_types=1);

function normalizeConnectorVolume(mixed $value): mixed
{
    if (!is_string($value) || !preg_match('/\A\h*(\d+(?:[.,]\d+)?)\h*(B|KiB|MiB|GiB|TiB|PiB)\h*\z/u', $value, $parts)) {
        return $value;
    }
    $units = ['B' => 0, 'KiB' => 1, 'MiB' => 2, 'GiB' => 3, 'TiB' => 4, 'PiB' => 5];
    return round((float) str_replace(',', '.', $parts[1]) * 1024 ** $units[$parts[2]]);
}
