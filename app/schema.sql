CREATE TABLE admins (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    username TEXT NOT NULL,
    password_hash TEXT NOT NULL
);
CREATE TABLE trackers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    acronym TEXT,
    url TEXT,
    category TEXT,
    status TEXT,
    username TEXT,
    joined_on TEXT,
    user_class TEXT,
    uploaded INTEGER,
    downloaded INTEGER,
    ratio REAL,
    bonus REAL,
    seeding INTEGER,
    leeching INTEGER,
    hit_run INTEGER,
    irc_server TEXT,
    irc_port INTEGER,
    irc_channel TEXT,
    notes TEXT,
    connector TEXT NOT NULL DEFAULT 'manual',
    connector_config TEXT NOT NULL DEFAULT '{}',
    secret TEXT,
    last_sync INTEGER,
    sync_status TEXT,
    sync_error TEXT,
    next_sync INTEGER NOT NULL DEFAULT 0,
    revision INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tracker_id INTEGER NOT NULL REFERENCES trackers(id) ON DELETE CASCADE,
    recorded_at INTEGER NOT NULL,
    source TEXT NOT NULL CHECK (source IN ('manual', 'sync')),
    uploaded INTEGER,
    downloaded INTEGER,
    ratio REAL,
    bonus REAL,
    seeding INTEGER,
    leeching INTEGER,
    hit_run INTEGER
);
CREATE INDEX snapshots_tracker_time ON snapshots (tracker_id, recorded_at, id);
CREATE TABLE rate_limits (
    scope TEXT PRIMARY KEY,
    started INTEGER NOT NULL,
    attempts INTEGER NOT NULL
);
