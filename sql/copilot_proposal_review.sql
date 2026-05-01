-- Clinical Co-Pilot: doctor review decisions for post-visit proposals.
-- Run once on any environment after the initial OpenEMR install.
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS `copilot_proposal_review` (
    `id`                         BIGINT       NOT NULL AUTO_INCREMENT,
    `proposal_id`                VARCHAR(36)  NOT NULL,
    `review_status`              ENUM('accepted', 'edited', 'rejected') NOT NULL,
    `doctor_edited_fields_json`  LONGTEXT         NULL DEFAULT NULL,
    `reviewed_by`                INT          NOT NULL,
    `reviewed_at_utc`            DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_proposal_id` (`proposal_id`),
    INDEX `idx_reviewed_by` (`reviewed_by`),
    INDEX `idx_reviewed_at_utc` (`reviewed_at_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
