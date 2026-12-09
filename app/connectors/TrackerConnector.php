<?php
declare(strict_types=1);

interface TrackerConnector
{
    /** Return HTTPS URL, vetted request headers, and an optional JSON body. */
    public function request(array $config, ?string $credential): array;

    /** Return recognized fields with their original values. */
    public function read(array $json, array $config): array;
}

interface MultiRequestTrackerConnector extends TrackerConnector
{
    public function retrieve(array $config, ?string $credential, callable $fetch): array;
}
