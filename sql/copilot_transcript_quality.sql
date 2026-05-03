-- Clinical Co-Pilot: STT quality scoring table
-- Stores a similarity score between the original STT output and the
-- doctor-corrected transcript for each correction event. This gives
-- a per-session quality signal queryable as:
--   SELECT AVG(similarity_score) FROM copilot_transcript_quality;
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS
CREATE TABLE IF NOT EXISTS `copilot_transcript_quality` (
    `id`                  BIGINT       NOT NULL AUTO_INCREMENT,
    `session_id`          VARCHAR(36)  NOT NULL,
    `correction_event_id` BIGINT       NOT NULL,
    `original_length`     INT          NOT NULL DEFAULT 0,
    `corrected_length`    INT          NOT NULL DEFAULT 0,
    `similarity_score`    DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
    `created_at_utc`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_correction_event` (`correction_event_id`),
    INDEX `idx_session_id` (`session_id`),
    CONSTRAINT `fk_quality_event`
        FOREIGN KEY (`correction_event_id`) REFERENCES `copilot_transcript_event` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
