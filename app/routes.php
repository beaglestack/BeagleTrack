<?php
declare(strict_types=1);

function applicationBase(): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    if (!preg_match('#\A/((?:[A-Za-z0-9][A-Za-z0-9._~-]*/)*)(?:index\.php)?\z#D', $script, $matches)) {
        return '/';
    }
    return '/' . $matches[1];
}

function appUrl(string $path = ''): string
{
    return applicationBase() . $path;
}
