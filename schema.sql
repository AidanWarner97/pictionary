CREATE TABLE rooms (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code CHAR(8) NOT NULL UNIQUE,
    host_token CHAR(64) NOT NULL,
    mode ENUM('timed', 'manual') NOT NULL,
    seconds_per_turn INT UNSIGNED NOT NULL,
    turns_per_player INT UNSIGNED NOT NULL,
    phase ENUM('lobby', 'choosing', 'drawing', 'between', 'finished') NOT NULL DEFAULT 'lobby',
    turn_index INT UNSIGNED NOT NULL DEFAULT 0,
    turn_winner_id BIGINT UNSIGNED DEFAULT NULL,
    handover_pending TINYINT(1) NOT NULL DEFAULT 0,
    handover_seconds INT UNSIGNED DEFAULT NULL,
    answer VARCHAR(160) DEFAULT NULL,
    deadline DATETIME(6) DEFAULT NULL,
    canvas_version INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_active_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX room_activity (last_active_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    token CHAR(64) NOT NULL,
    UNIQUE KEY room_token (room_id, token),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE players (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(60) NOT NULL,
    token CHAR(64) DEFAULT NULL,
    score INT UNSIGNED NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    device_id BIGINT UNSIGNED NOT NULL,
    turn_order INT UNSIGNED DEFAULT NULL,
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
    FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE strokes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    turn_index INT UNSIGNED NOT NULL,
    data JSON NOT NULL,
    INDEX room_turn (room_id, turn_index, id),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE rate_limits (
    client_key CHAR(64) NOT NULL,
    bucket INT UNSIGNED NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    PRIMARY KEY (client_key, bucket)
) ENGINE=InnoDB;
