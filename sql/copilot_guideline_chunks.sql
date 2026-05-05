-- Clinical Co-Pilot W2 — Stage 2 RAG corpus (BM25 candidate set).
--
-- Stores ~50 chunks of 500–800 tokens each from public clinical guidelines
-- (ADA, USPSTF, JNC8, GOLD, GINA). The `metadata` column carries
-- ClinicalQueryNormalizer-expanded tokens and per-chunk BM25 stats so the
-- retriever can hot-load without re-tokenizing.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS. Safe to re-run.

CREATE TABLE IF NOT EXISTS copilot_guideline_chunks (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chunk_text      TEXT             NOT NULL,
    source_doc      VARCHAR(255)     NOT NULL,
    page_or_section VARCHAR(64)      NOT NULL,
    metadata        JSON             NULL,
    created_at      TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_source (source_doc),
    INDEX idx_recent (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
