-- Existing rooms get seven days from this migration before they can expire.
SET time_zone = '+00:00';

ALTER TABLE rooms
    ADD COLUMN last_active_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD INDEX room_activity (last_active_at);
