<?php
declare(strict_types=1);

function requestNewsCursor(mixed $value): int
{
    $cursor = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : false;
    if ($cursor === false) throw new AppError('Invalid news page.', 400);
    return $cursor;
}

function newsPage(?int $before, ?callable $transport = null): array
{
    try {
        $raw = $transport ? $transport($before) : requestPlatformFile(
            '/beagletrack/news/', 'index.php', 1048576, $before === null ? [] : ['before'=>$before]
        );
        $page = $raw === null ? null : json_decode($raw, true, 6);
        $items = $page['items'] ?? null;
        if (($page['version'] ?? null) !== 1 || !is_array($items) || !array_is_list($items) || count($items) > 12
            || !array_key_exists('next', $page)) throw new RuntimeException();

        $articles = [];
        $lastId = $before;
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            $date = $item['published_at'] ?? null;
            $title = $item['title'] ?? null;
            $body = $item['body'] ?? null;
            if (!is_int($id) || $id < 1 || ($lastId !== null && $id >= $lastId)
                || !is_string($date) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $date)
                || ($timestamp = strtotime($date)) === false || gmdate('Y-m-d\TH:i:s\Z', $timestamp) !== $date
                || !is_string($title) || trim($title) === '' || strlen($title) > 300
                || !is_string($body) || trim($body) === '' || strlen($body) > 12000) throw new RuntimeException();
            $articles[] = ['id'=>$id, 'title'=>$title, 'body'=>$body, 'published_at'=>$date];
            $lastId = $id;
        }
        if ($page['next'] !== null && ($articles === [] || $page['next'] !== $lastId)) throw new RuntimeException();
        return ['items'=>$articles, 'next'=>$page['next']];
    } catch (RuntimeException) {
        throw new AppError('News is temporarily unavailable.', 503);
    }
}
