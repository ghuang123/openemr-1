-- Clinical Co-Pilot: audit log for AI-driven chart writes.
-- Stores three event types: proposal (AI output), approval (doctor decision), write (actual DB commit).
-- before_value and after_value columns hold AES-256 encrypted JSON blobs (never plaintext PHI).
-- Run once on any environment after the initial OpenEMR install.
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS copilot_chart_audit (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_type      ENUM('proposal','approval','write') NOT NULL,
    user_id         INT NOT NULL,
    agent_id        VARCHAR(64),
    agent_version   VARCHAR(32),
    prompt_version  VARCHAR(32),
    pid             INT NOT NULL,
    section         VARCHAR(64) NOT NULL,
    field           VARCHAR(128),
    before_value    TEXT,
    after_value     TEXT,
    approval_action ENUM('approved','rejected','modified'),
    parent_event_id BIGINT UNSIGNED,
    trace_id        VARCHAR(128),
    proposal_id     VARCHAR(64),
    outcome         ENUM('success','failure') NOT NULL,
    failure_reason  VARCHAR(512),
    created_at      DATETIME(3) NOT NULL,
    INDEX idx_pid_created (pid, created_at),
    INDEX idx_user_created (user_id, created_at),
    INDEX idx_trace (trace_id),
    INDEX idx_proposal (proposal_id)
) ENGINE=InnoDB;
