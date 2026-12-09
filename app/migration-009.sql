ALTER TABLE app_preferences ADD COLUMN theme TEXT NOT NULL DEFAULT 'dark'
    CHECK (theme IN ('light', 'dark', 'system'));
