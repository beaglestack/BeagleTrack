ALTER TABLE trackers ADD COLUMN account_details TEXT NOT NULL DEFAULT '{}';
ALTER TABLE trackers ADD COLUMN announce_hosts TEXT;
ALTER TABLE trackers ADD COLUMN last_success_at INTEGER;

UPDATE trackers SET last_success_at=(
    SELECT MAX(recorded_at) FROM snapshots WHERE snapshots.tracker_id=trackers.id AND source='sync'
);

CREATE TABLE seedbox (
    id INTEGER PRIMARY KEY CHECK(id=1),
    origin TEXT NOT NULL,
    secret TEXT NOT NULL
);
