-- Clinical Co-Pilot: answer helpfulness review rows (Phase D.1)
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS `copilot_answer_review` (
    `id`             BIGINT       NOT NULL AUTO_INCREMENT,
    `trace_id`       CHAR(32)     NOT NULL,
    `pid`            INT          NOT NULL,
    `user_id`        INT          NOT NULL,
    `outcome`        ENUM('helpful', 'not_helpful') NOT NULL,
    `created_at_utc` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at_utc` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_trace_user` (`trace_id`, `user_id`),
    INDEX `idx_trace_id` (`trace_id`),
    INDEX `idx_pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
