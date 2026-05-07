# Clinical Co-Pilot — MVP production image
#
# Base: openemr/openemr:latest (8.0 stable, fully pre-compiled)
# Strategy: COPY only our modified files on top of the pre-built image.
# No npm, no gulp — the base image ships compiled assets.
# We DO run composer install (incrementally) because the Co-Pilot adds
# packages (OpenTelemetry exporter-otlp for Langfuse) that are not in the
# base image's vendor/. Composer reads our composer.lock and only fetches
# the missing packages on top of the base image's existing vendor/, keeping
# the build small (~30s).
# Our copilot-start.sh replaces openemr.sh at startup to avoid the
# ccdaservice chmod crash and handle stateless Railway deploys.
#
# Required env vars at runtime (set in Railway dashboard):
#   MYSQL_HOST          — Railway MySQL plugin: ${{MYSQLHOST}}
#   MYSQL_USER          — Railway MySQL plugin: ${{MYSQLUSER}}
#   MYSQL_PASS          — Railway MySQL plugin: ${{MYSQLPASSWORD}}
#   MYSQL_DATABASE      — Railway MySQL plugin: ${{MYSQLDATABASE}}
#   ANTHROPIC_API_KEY   — Anthropic API key (https://console.anthropic.com)
#   COPILOT_SESSION_KEY — Random secret, min 32 chars
#   OE_USER             — OpenEMR admin username (default: admin)
#   OE_PASS             — OpenEMR admin password (default: pass)

# Pinned to the exact digest tested against. To upgrade: pull the new tag,
# get the new digest with `docker inspect openemr/openemr:latest --format '{{index .RepoDigests 0}}'`,
# run ./scripts/validate-dockerfile.sh --fix to catch any new base-image files that need COPYing,
# then update this line.
FROM openemr/openemr@sha256:1d8073d3acfc15b53e771f264b84c0be41a0f0c998f413af39811e1c2e5d8061

# ── Install Co-Pilot composer dependencies on top of base image vendor/ ─────
# Adds open-telemetry/exporter-otlp and its transitive deps (used by
# LangfuseObservabilityFactory). Without this, the factory falls back to
# NullObservabilityService and no traces are emitted.
#
# IMPORTANT: we use `composer require` (additive) rather than `composer
# install` (lockfile-enforcing). `composer install --no-dev` would REMOVE
# dev packages that the base image's runtime still depends on, breaking
# OpenEMR. `composer require` only ADDS the named packages and their
# transitive deps, leaves the rest of vendor/ alone, and regenerates the
# autoloader.
RUN cd /var/www/localhost/htdocs/openemr && \
    composer require --no-interaction --no-scripts --update-with-all-dependencies \
      "open-telemetry/api:^1" \
      "open-telemetry/exporter-otlp:^1" \
      "open-telemetry/sdk:^1" \
      "open-telemetry/sem-conv:^1"

# ── ClinicalCoPilot source ────────────────────────────────────────────────────
COPY src/ClinicalCoPilot/ /var/www/localhost/htdocs/openemr/src/ClinicalCoPilot/

# ── PatientService: our branch adds touchRecentPatientList ───────────────────
COPY src/Services/PatientService.php \
     /var/www/localhost/htdocs/openemr/src/Services/PatientService.php

# ── CSRF parity with demographics / in-page AJAX (custom image must ship our token helpers) ─
COPY src/Common/Csrf/CsrfUtils.php \
     /var/www/localhost/htdocs/openemr/src/Common/Csrf/CsrfUtils.php

# NOTE: SessionWrapperFactory.php is intentionally NOT COPYed — master's version
# removed `getWrapper()` which the base image's `interface/globals.php:237` still
# calls, and shipping the new one fatals every page load. Instead, W2 code that
# needs the session pid reads `$_SESSION['pid']` directly inline (see
# clinical_copilot_ajax.php case 'list_sources').

# NOTE: CryptoGen.php is intentionally NOT COPYed — master's signature changed
# (encryptStandard now takes KeySource enum instead of customPassword + string),
# which is incompatible with the base image's CryptoInterface and causes a
# fatal LSP violation on every page load. The encryptForDatabase /
# decryptFromDatabase methods our code depended on must be added via copilot
# code refactor to use the base image's older API instead. Tracked separately.

# ── OAuth2 scope for copilot REST API ────────────────────────────────────────
COPY src/Common/Auth/OpenIDConnect/Entities/ServerScopeListEntity.php \
     /var/www/localhost/htdocs/openemr/src/Common/Auth/OpenIDConnect/Entities/ServerScopeListEntity.php

# ── AJAX entry point ──────────────────────────────────────────────────────────
COPY interface/patient_file/summary/clinical_copilot_ajax.php \
     /var/www/localhost/htdocs/openemr/interface/patient_file/summary/clinical_copilot_ajax.php
COPY library/ajax/track_events.php \
     /var/www/localhost/htdocs/openemr/library/ajax/track_events.php
# Overlay upload.php so document upload uses the new CsrfUtils API correctly
# and verifies CSRF against a properly-bootstrapped session. See file header
# for root-cause notes.
COPY library/ajax/upload.php \
     /var/www/localhost/htdocs/openemr/library/ajax/upload.php

# ── OAuth2 login: AuthorizationController.php (overlay master's version) ─────
# The base image ships a pre-refactor AuthorizationController.php that calls
# CsrfUtils::collectCsrfToken('oauth2', $session) — old (subject, session) arg
# order. The fork's CsrfUtils now expects (session, subject), so the OAuth
# provider login form throws a TypeError on every submit. Master's version of
# this controller already uses the new arg order and is compatible with the
# fork's broadened signature. Same overlay pattern as upload.php / track_events.
COPY src/RestControllers/AuthorizationController.php \
     /var/www/localhost/htdocs/openemr/src/RestControllers/AuthorizationController.php

# ── Patient finder parity with local ─────────────────────────────────────────
COPY interface/main/finder/dynamic_finder.php \
     /var/www/localhost/htdocs/openemr/interface/main/finder/dynamic_finder.php

# ── Twig panel template ───────────────────────────────────────────────────────
COPY templates/patient/copilot/ \
     /var/www/localhost/htdocs/openemr/templates/patient/copilot/

# ── Co-Pilot front-end JS (sources sub-panel; needs csrf_token_form fix) ──────
COPY public/copilot/js/ \
     /var/www/localhost/htdocs/openemr/public/copilot/js/

# ── Co-Pilot CSS (referenced from panel.html.twig line 15; without this the sources panel renders unstyled) ─
COPY public/copilot/css/ \
     /var/www/localhost/htdocs/openemr/public/copilot/css/

# ── W2 JSON Schemas (IntakeExtractor + SchemaLoader load these from /schemas/<doc_type>.json) ─
COPY schemas/ \
     /var/www/localhost/htdocs/openemr/schemas/

# ── Demo fixture PDFs (six personas; copied to OpenEMR documents dir at boot) ─
# SourcesService computes SHA-256 from disk; without these the available:false
# regression returns even though the DB seed inserts the rows.
COPY tests/eval/fixtures/demo/p3*.pdf /copilot-fixtures/

# ── Twig template: preference card inline (removes duplicate html/head tags) ──
COPY templates/patient/card/preference_card_inline.html.twig \
     /var/www/localhost/htdocs/openemr/templates/patient/card/preference_card_inline.html.twig

# ── Patched demographics page (loads the copilot panel) ───────────────────────
COPY interface/patient_file/summary/demographics.php \
     /var/www/localhost/htdocs/openemr/interface/patient_file/summary/demographics.php

# ── REST routes: copilot route file + standard route registry ────────────────
COPY apis/routes/copilot.inc.php \
     /var/www/localhost/htdocs/openemr/apis/routes/copilot.inc.php
COPY apis/routes/_rest_routes_standard.inc.php \
     /var/www/localhost/htdocs/openemr/apis/routes/_rest_routes_standard.inc.php

# ── Railway startup wrapper ───────────────────────────────────────────────────
# Writes sqlconf.php from env vars on every boot (stateless container model),
# imports the OpenEMR schema on first boot, then starts Apache directly.
COPY docker/copilot-start.sh /copilot-start.sh
RUN chmod +x /copilot-start.sh

# ── Synthea demo seed ────────────────────────────────────────────────────────
# 30 patients sampled from MITRE Synthea (Apache 2.0). Loaded by
# ensure_synthea_demo_data() in copilot-start.sh on every boot (idempotent).
COPY docker/synthea-seed.sql /synthea-seed.sql

# ── Copilot DB schema migrations (applied idempotently on every boot) ─────────
# The W2 demo seed (V8a) is loaded conditionally by copilot-start.sh after the
# schema migrations — see the V8a-seed block in that script. INSERT IGNORE /
# ON DUPLICATE KEY semantics make it safe to load on every container boot.
COPY sql/copilot_session.sql \
     sql/copilot_voice_scribe.sql \
     sql/copilot_chart_audit.sql \
     sql/copilot_proposal_review.sql \
     sql/copilot_doctor_edits.sql \
     sql/copilot_transcript_quality.sql \
     sql/copilot_live_query_feedback.sql \
     sql/copilot_extracted_facts.sql \
     /copilot-sql/

# ── W2 demo data (V8a seed + V8f guideline corpus; idempotent INSERT IGNORE) ──
COPY sql/seed_copilot_demo_data.sql \
     sql/copilot_guideline_chunks.sql \
     sql/seed_copilot_guidelines.sql \
     /copilot-sql/

# ── Verification script ───────────────────────────────────────────────────────
# Confirms chart DB writes land in the right tables.
# Run with: docker compose exec openemr php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php
#           railway run php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php
COPY scripts/verify_chart_writes.php /var/www/localhost/htdocs/openemr/scripts/verify_chart_writes.php

# ── Default env (override at runtime via Railway dashboard) ───────────────────
ENV COPILOT_LLM_BASE_URL="" \
    COPILOT_MODEL="claude-sonnet-4-6" \
    COPILOT_LANGFUSE_ENABLED=0 \
    COPILOT_OBSERVABILITY_SERVICE_NAME=openemr-clinical-copilot \
    COPILOT_OBSERVABILITY_ENVIRONMENT=production \
    OE_USER=admin \
    OE_PASS=pass

ENTRYPOINT ["/copilot-start.sh"]
