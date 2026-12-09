ALTER TABLE trackers ADD COLUMN preset_id TEXT;
CREATE TABLE platform_connector_catalog (
    id INTEGER PRIMARY KEY CHECK(id=1),
    checked_at INTEGER NOT NULL,
    data TEXT
);
