CREATE TABLE IF NOT EXISTS recipe_sessions (
    tracker_id INTEGER PRIMARY KEY REFERENCES trackers(id) ON DELETE CASCADE,
    binding TEXT NOT NULL,
    expires INTEGER NOT NULL,
    state TEXT NOT NULL
);
