-- W2 eval-only schema slice.
--
-- The full OpenEMR schema is intentionally not loaded in the PR eval gate;
-- these tables are the minimal deterministic subset needed by the W2
-- ingestion/retrieval tests and fixture seeds. All data loaded with this
-- schema must be synthetic or demo-only.

CREATE TABLE IF NOT EXISTS patient_data (
    pid          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pubpid       VARCHAR(64)      NULL,
    fname        VARCHAR(255)     NULL,
    lname        VARCHAR(255)     NULL,
    DOB          DATE             NULL,
    sex          VARCHAR(32)      NULL,
    providerID   BIGINT UNSIGNED  NULL,
    date         DATETIME         NULL,
    INDEX idx_pubpid (pubpid),
    INDEX idx_name (lname, fname)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS categories (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(255) NOT NULL,
    value       VARCHAR(255) NULL,
    parent      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    aco_spec    VARCHAR(63) NULL,
    UNIQUE KEY unq_category_parent_name (parent, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS documents (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    foreign_id  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    name        VARCHAR(255)    NULL,
    mimetype    VARCHAR(255)    NULL,
    url         VARCHAR(512)    NULL,
    hash        CHAR(64)        NULL,
    size        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    date        DATETIME        NULL,
    docdate     DATE            NULL,
    notes       TEXT            NULL,
    deleted     TINYINT(1)      NOT NULL DEFAULT 0,
    INDEX idx_documents_patient (foreign_id, deleted),
    INDEX idx_documents_hash (hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS categories_to_documents (
    category_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (category_id, document_id),
    INDEX idx_document_category (document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS form_observation (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    date         DATETIME        NULL,
    pid          BIGINT UNSIGNED NOT NULL DEFAULT 0,
    encounter    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    user         VARCHAR(255)    NULL,
    groupname    VARCHAR(255)    NULL,
    authorized   TINYINT(1)      NOT NULL DEFAULT 1,
    activity     TINYINT(1)      NOT NULL DEFAULT 1,
    observation  TEXT            NULL,
    code         VARCHAR(255)    NULL,
    description  TEXT            NULL,
    table_code   VARCHAR(64)     NULL,
    INDEX idx_observation_patient (pid, date),
    INDEX idx_observation_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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
    INDEX idx_pid (pid, extracted_at),
    INDEX idx_doc (document_id),
    INDEX idx_recent (extracted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS copilot_guideline_chunks (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chunk_text      TEXT         NOT NULL,
    source_doc      VARCHAR(255) NOT NULL,
    page_or_section VARCHAR(64)  NOT NULL,
    metadata        JSON         NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_source (source_doc),
    INDEX idx_recent (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS copilot_eval_outcomes (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id          VARCHAR(64)  NOT NULL,
    case_id         VARCHAR(128) NOT NULL,
    category        VARCHAR(64)  NOT NULL,
    overall_passed  TINYINT(1)   NOT NULL DEFAULT 0,
    rubrics_json    JSON         NOT NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_eval_run (run_id),
    INDEX idx_eval_case (case_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
