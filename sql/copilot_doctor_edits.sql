-- Clinical Co-Pilot: doctor edit-deltas captured on the briefing surface.
--
-- This table records the closed-loop signal: what the AI proposed (ai_draft)
-- vs. what the doctor actually accepted/edited/discarded (doctor_final).
-- Mirrors the encryption-at-rest pattern used by copilot_chart_audit.
--
-- Both ai_draft and doctor_final are AES-256-CBC encrypted JSON blobs
-- (never plaintext PHI). doctor_final is NULL when outcome = 'discarded'.
--
-- Levenshtein distance is computed server-side at capture time, capped
-- at 32KB inputs (above which we skip and store NULL for the metric).
--
-- Run once on any environment after the initial OpenEMR install.
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS `copilot_doctor_edits` (
    `edit_id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `draft_id`          CHAR(36)        NOT NULL,
    `trace_id`          CHAR(32)        NOT NULL,
    `workflow_session`  CHAR(32)        DEFAULT NULL,
    `surface`           ENUM('clinician_action','clarify_answer','briefing_bullet','post_visit_proposal_field') NOT NULL,
    `field_path`        VARCHAR(120)    NOT NULL,
    `ai_draft`          MEDIUMBLOB      NOT NULL,
    `doctor_final`      MEDIUMBLOB      DEFAULT NULL,
    `outcome`           ENUM('accepted_unedited','accepted_edited','discarded') NOT NULL,
    `levenshtein`       INT             DEFAULT NULL,
    `prompt_version`    VARCHAR(40)     DEFAULT NULL,
    `model_id`          VARCHAR(80)     DEFAULT NULL,
    `user_id`           INT             NOT NULL,
    `pid`               INT             NOT NULL,
    `created_at`        DATETIME(3)     NOT NULL,
    PRIMARY KEY (`edit_id`),
    INDEX `idx_trace`           (`trace_id`),
    INDEX `idx_user_pid_time`   (`user_id`, `pid`, `created_at`),
    INDEX `idx_draft`           (`draft_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
