ALTER TABLE admins ADD COLUMN email TEXT;
CREATE TABLE admin_setup (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    code_hash TEXT NOT NULL,
    expires_at INTEGER NOT NULL
);
