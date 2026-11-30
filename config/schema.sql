-- CalDAV2ICS Bridge - Database Schema (MySQL 8.0+ / MariaDB 10.6+)
-- Charset: utf8mb4_unicode_ci, Engine: InnoDB

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS caldav_connections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    caldav_url VARCHAR(500) NOT NULL,
    calendar_collection VARCHAR(255) NOT NULL DEFAULT '',
    username_enc TEXT NOT NULL,
    password_enc TEXT NOT NULL,
    feed_token CHAR(64) NOT NULL,
    feed_active TINYINT(1) NOT NULL DEFAULT 1,
    refresh_interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
    last_sync_at DATETIME NULL DEFAULT NULL,
    last_sync_status ENUM('never', 'success', 'error') NOT NULL DEFAULT 'never',
    last_sync_message TEXT NULL,
    last_event_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_ics_etag VARCHAR(64) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_connections_feed_token (feed_token),
    KEY idx_connections_user_id (user_id),
    KEY idx_connections_active (feed_active),
    CONSTRAINT fk_connections_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    connection_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    trigger_type ENUM('cron', 'manual') NOT NULL,
    status ENUM('success', 'error') NOT NULL,
    event_count INT UNSIGNED NOT NULL DEFAULT 0,
    duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
    message TEXT NULL,
    synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sync_logs_conn_date (connection_id, synced_at),
    KEY idx_sync_logs_user_date (user_id, synced_at),
    CONSTRAINT fk_sync_logs_connection
        FOREIGN KEY (connection_id) REFERENCES caldav_connections (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_sync_logs_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bucket_key VARCHAR(191) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at INT UNSIGNED NOT NULL,
    blocked_until INT UNSIGNED NULL DEFAULT NULL,
    UNIQUE KEY uq_rate_limits_bucket (bucket_key),
    KEY idx_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
