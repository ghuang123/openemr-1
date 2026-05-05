-- Clinical Co-Pilot W2: extraction cache (D14 — "extract once, never pay again").
-- Keyed by (pdf_hash, prompt_version, doc_type); cache hit returns persisted JSON
-- without an Anthropic API call.
-- Bumping prompt_version cleanly invalidates all entries.
-- Run once on any environment after the initial OpenEMR install.
-- Safe to re-run: uses CREATE TABLE IF NOT EXISTS.

CREATE TABLE IF NOT EXISTS copilot_extracted_facts (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pdf_hash        CHAR(64)        NOT NULL,
    prompt_version  VARCHAR(32)     NOT NULL,
    doc_type        VARCHAR(32)     NOT NULL,
    document_id     BIGINT UNSIGNED NOT NULL,
    pid             INT UNSIGNED    NOT NULL DEFAULT 0,
    extracted_json  LONGTEXT        NOT NULL,
    model_id        VARCHAR(64)     NOT NULL,
    input_tokens    INT UNSIGNED    NOT NULL DEFAULT 0,
    output_tokens   INT UNSIGNED    NOT NULL DEFAULT 0,
    cost_usd        DECIMAL(10, 6)  NOT NULL DEFAULT 0,
    fact_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    has_ambiguity   TINYINT(1)      NOT NULL DEFAULT 0,
    extracted_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unq_extraction (pdf_hash, prompt_version, doc_type),
    INDEX idx_pid    (pid, extracted_at),
    INDEX idx_doc    (document_id),
    INDEX idx_recent (extracted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
