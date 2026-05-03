-- Clinical Co-Pilot: live visit query feedback + persistence upgrades.
-- Run after copilot_session.sql and copilot_voice_scribe.sql.
-- Safe to re-run: CREATE TABLE IF NOT EXISTS + enum ALTER.

-- Ensure the transcript event enum includes the live-query audit row.
ALTER TABLE `copilot_transcript_event`
    MODIFY `event_type` ENUM(
        'interim',
        'final',
        'injected_test',
        'insight_generated',
        'audio_chunk_transcribed',
        'transcript_correction',
        'live_query'
    ) NOT NULL;

CREATE TABLE IF NOT EXISTS `copilot_live_query_review` (
    `id`                 BIGINT       NOT NULL AUTO_INCREMENT,
    `live_query_event_id` BIGINT      NOT NULL,
    `session_id`         VARCHAR(36)  NOT NULL,
    `pid`                INT          NOT NULL,
    `review_status`      ENUM('up', 'down') NULL DEFAULT NULL,
    `review_reason`      VARCHAR(64)      NULL DEFAULT NULL,
    `review_note`        MEDIUMTEXT       NULL DEFAULT NULL,
    `reviewed_by`        INT              NULL DEFAULT NULL,
    `reviewed_at_utc`    DATETIME         NULL DEFAULT NULL,
    `created_at_utc`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at_utc`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_live_query_event_id` (`live_query_event_id`),
    INDEX `idx_live_query_review_session` (`session_id`),
    CONSTRAINT `fk_live_query_review_event`
        FOREIGN KEY (`live_query_event_id`) REFERENCES `copilot_transcript_event` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `copilot_session_feedback` (
    `id`                 BIGINT       NOT NULL AUTO_INCREMENT,
    `session_id`         VARCHAR(36)  NOT NULL,
    `pid`                INT          NOT NULL,
    `feedback_note`      MEDIUMTEXT       NULL DEFAULT NULL,
    `reviewed_by`        INT              NULL DEFAULT NULL,
    `created_at_utc`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at_utc`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_session_feedback_session` (`session_id`),
    INDEX `idx_session_feedback_pid` (`pid`),
    CONSTRAINT `fk_session_feedback_session`
        FOREIGN KEY (`session_id`) REFERENCES `copilot_session` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
