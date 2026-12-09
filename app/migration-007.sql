CREATE TABLE platform_language_cache (
    cache_key TEXT PRIMARY KEY,
    checked_at INTEGER NOT NULL,
    revision TEXT,
    data TEXT
);
