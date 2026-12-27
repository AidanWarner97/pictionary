CREATE TABLE devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    token CHAR(64) NOT NULL,
    UNIQUE KEY room_token (room_id, token),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO devices (room_id, token) SELECT id, host_token FROM rooms;
INSERT INTO devices (room_id, token)
    SELECT room_id, token FROM players WHERE token IS NOT NULL
    ON DUPLICATE KEY UPDATE token = VALUES(token);

ALTER TABLE players
    ADD COLUMN device_id BIGINT UNSIGNED DEFAULT NULL,
    ADD COLUMN turn_order INT UNSIGNED DEFAULT NULL;
UPDATE players p
    JOIN rooms r ON r.id = p.room_id
    JOIN devices d ON d.room_id = p.room_id AND d.token = COALESCE(p.token, r.host_token)
    SET p.device_id = d.id;
ALTER TABLE players
    MODIFY COLUMN device_id BIGINT UNSIGNED NOT NULL,
    ADD FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE;

ALTER TABLE rooms
    ADD COLUMN handover_pending TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN handover_seconds INT UNSIGNED DEFAULT NULL;

CREATE TABLE transfer_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    player_id BIGINT UNSIGNED NOT NULL,
    target_device_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
    UNIQUE KEY room_player (room_id, player_id),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
    FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
    FOREIGN KEY (target_device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
