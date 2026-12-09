-- The MySQL entrypoint selects MYSQL_DATABASE before running this file.
-- Tables are created once, when the database volume is first initialized.

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(24) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  rank_tier TINYINT UNSIGNED NOT NULL DEFAULT 1,
  points INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  CONSTRAINT chk_users_rank CHECK (rank_tier BETWEEN 1 AND 10),
  CONSTRAINT chk_users_points CHECK (points BETWEEN 0 AND 500)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_api_tokens_hash (token_hash),
  KEY idx_api_tokens_user (user_id),
  KEY idx_api_tokens_expires (expires_at),
  CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS matches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  bot_level TINYINT UNSIGNED NOT NULL,
  player_color ENUM('white','black') NOT NULL,
  time_control ENUM('untimed','10m','3m') NOT NULL,
  increment_seconds TINYINT UNSIGNED NOT NULL DEFAULT 0,
  result ENUM('win','loss','draw') NOT NULL,
  end_reason ENUM('checkmate','resign','stalemate','draw','timeout') NOT NULL,
  points_delta INT NOT NULL DEFAULT 0,
  rank_before TINYINT UNSIGNED NOT NULL,
  rank_after TINYINT UNSIGNED NOT NULL,
  pgn MEDIUMTEXT NOT NULL,
  moves_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_matches_user_created (user_id, created_at),
  CONSTRAINT fk_matches_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT chk_matches_bot CHECK (bot_level BETWEEN 1 AND 10),
  CONSTRAINT chk_matches_rank_before CHECK (rank_before BETWEEN 1 AND 10),
  CONSTRAINT chk_matches_rank_after CHECK (rank_after BETWEEN 1 AND 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
