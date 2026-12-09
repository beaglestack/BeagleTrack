ALTER TABLE trackers ADD COLUMN availability TEXT
    CHECK (availability IS NULL OR availability IN ('online', 'offline'));
ALTER TABLE trackers ADD COLUMN availability_checked_at INTEGER;

CREATE TABLE app_preferences (
    id INTEGER PRIMARY KEY CHECK(id=1),
    language TEXT NOT NULL DEFAULT 'it'
);
