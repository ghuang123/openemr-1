-- Clinical Co-Pilot: session recording persistence tables (Phase 1)
-- Run once on any environment after the initial OpenEMR install.
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS `copilot_session` (
    `id`                   VARCHAR(36)  NOT NULL,
    `pid`                  INT          NOT NULL,
    `user_id`              INT          NOT NULL,
    `workflow_session_id`  VARCHAR(64)  NOT NULL DEFAULT '',
    `started_at_utc`       DATETIME     NOT NULL,
    `ended_at_utc`         DATETIME         NULL DEFAULT NULL,
    `mode`                 ENUM('transient', 'persisted') NOT NULL DEFAULT 'transient',
    `status`               ENUM('active', 'completed', 'abandoned') NOT NULL DEFAULT 'active',
    `created_at_utc`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at_utc`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_pid`                  (`pid`),
    INDEX `idx_workflow_session_id`  (`workflow_session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `copilot_transcript_event` (
    `id`                   BIGINT       NOT NULL AUTO_INCREMENT,
    `session_id`           VARCHAR(36)  NOT NULL,
    `event_type`           ENUM('interim', 'final', 'injected_test') NOT NULL,
    `content`              TEXT         NOT NULL,
    `source_timestamp_utc` DATETIME     NOT NULL,
    `chunk_seq`            INT          NOT NULL DEFAULT 0,
    `created_at_utc`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_session_id`           (`session_id`),
    CONSTRAINT `fk_transcript_session`
        FOREIGN KEY (`session_id`) REFERENCES `copilot_session` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
