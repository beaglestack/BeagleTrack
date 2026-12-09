ALTER TABLE seedbox ADD COLUMN client TEXT NOT NULL DEFAULT 'qbittorrent'
    CHECK (client IN ('qbittorrent', 'transmission', 'deluge'));
ALTER TABLE seedbox ADD COLUMN username TEXT;
