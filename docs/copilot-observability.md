## Clinical Co-Pilot Observability

Clinical Co-Pilot can emit metadata-only OpenTelemetry traces directly to Langfuse over OTLP/HTTP.

For the implementation rollout checklist (including explicit happy/sad-path validation), see:

- `docs/COPILOT_OBSERVABILITY_EXECUTION_PLAN.md`

### What Gets Traced

Tracing is intentionally metadata-only. The implementation does not export chart content, prompts, completion text, or physician clarification text.

The current spans are:

- `clinical_copilot.session.issue`
- `clinical_copilot.briefing`
- `clinical_copilot.clarify`
- `clinical_copilot.session.validate`
- `clinical_copilot.evidence.assemble`
- `clinical_copilot.verification.run`
- `clinical_copilot.llm.complete`
- `clinical_copilot.validation.post_generation`
- `clinical_copilot.fallback.build`

Selected attributes include:

- `gen_ai.agent.name`
- `gen_ai.agent.description`
- `gen_ai.operation.name`
- `gen_ai.request.model`
- `gen_ai.response.model`
- `gen_ai.usage.input_tokens`
- `gen_ai.usage.output_tokens`
- `openemr.copilot.request_type`
- `openemr.copilot.verification_status`
- `openemr.copilot.flag_count`
- `openemr.copilot.suggested_question_count`
- `openemr.copilot.used_fallback`
- `openemr.copilot.llm_called`

Each successful briefing or clarification response also includes `trace_metadata.trace_id` so app logs, API clients, and Langfuse can be correlated.

The response `trace_metadata` contract now also carries:

- `trace_schema_version` (current: `1.0.0`)
- `request_type` (`briefing` or `clarify`)
- `copilot_request_id` (unique per request)
- `copilot_workflow_session_id` (stable across same token + user + patient)
- `parent_request_id` (reserved for chained requests)
- `turn_index` (`0` briefing, `1` clarify baseline)
- cache fields when applicable: `cached`, `cache_source_trace_id`

The `confidence_signal` payload now includes `definition_version` and `source` in addition to `score`, `label`, and `rationale`, so downstream analytics can track score-calibration changes over time.

In addition to span attributes/events, the co-pilot now emits native Langfuse
scores (via `POST /api/public/scores`) linked to the same trace id:

- `copilot_confidence` (NUMERIC)
- `copilot_confidence_normalized` (NUMERIC, 0..1)
- `copilot_verification_status` (CATEGORICAL)
- `copilot_used_fallback` (BOOLEAN)
- `copilot_doctor_actionability` (BOOLEAN)
- `copilot_helpfulness_band` (CATEGORICAL)

The Co-Pilot panel trust rail now surfaces trace metadata directly to clinicians/operators:

- model id
- input/output/total tokens
- estimated cost (`cost pending` when pricing is unknown)
- cache path (`fresh generation` vs `cache hit`)
- short trace id fragment for quick join with logs/Langfuse

### Environment Variables

Set these on the `openemr` container:

- `COPILOT_LANGFUSE_ENABLED`
- `LANGFUSE_PUBLIC_KEY`
- `LANGFUSE_SECRET_KEY`
- `LANGFUSE_HOST`
- `LANGFUSE_OTEL_ENDPOINT`
- `COPILOT_OBSERVABILITY_SERVICE_NAME`
- `COPILOT_OBSERVABILITY_ENVIRONMENT`
- `COPILOT_LANGFUSE_TIMEOUT_SECONDS`
- `LANGFUSE_SCORES_ENDPOINT` (optional; defaults to `LANGFUSE_HOST + /api/public/scores`)
- `COPILOT_OTEL_BATCH_SCHEDULE_DELAY_MS`
- `COPILOT_OTEL_BATCH_MAX_QUEUE_SIZE`
- `COPILOT_OTEL_BATCH_MAX_EXPORT_BATCH_SIZE`
- `COPILOT_OTEL_BATCH_EXPORT_TIMEOUT_MS`
- `COPILOT_SESSION_TTL_SECONDS` — Session token lifetime in seconds. Default 900 (15 min), valid range 60–7200. Bumped from 300 in commit `dc0a2ee4a` to support longer in-visit sessions with voice capture.

Behavior notes:

- Tracing is enabled only when `COPILOT_LANGFUSE_ENABLED=1` (or `true/yes/on`).
- `LANGFUSE_OTEL_ENDPOINT` wins if set.
- Otherwise the endpoint is derived as `LANGFUSE_HOST + /api/public/otel/v1/traces`.
- If `LANGFUSE_HOST` is unset, the default host is `https://cloud.langfuse.com`.
- When configuration is missing or invalid, the co-pilot falls back to a no-op observability service.

### Example Config

Langfuse Cloud:

```env
COPILOT_LANGFUSE_ENABLED=1
LANGFUSE_HOST=https://cloud.langfuse.com
LANGFUSE_PUBLIC_KEY=pk-lf-...
LANGFUSE_SECRET_KEY=sk-lf-...
COPILOT_OBSERVABILITY_SERVICE_NAME=openemr-clinical-copilot
COPILOT_OBSERVABILITY_ENVIRONMENT=production
COPILOT_LANGFUSE_TIMEOUT_SECONDS=5
```

Other postures use the same env shape; only `LANGFUSE_HOST` changes:

```env
# US regular Cloud (synthetic data only)
LANGFUSE_HOST=https://us.cloud.langfuse.com

# HIPAA tier (real PHI under signed BAA — Pro $199/mo or Enterprise plan)
LANGFUSE_HOST=https://hipaa.cloud.langfuse.com

# Self-host (compose at docker/development-easy/docker-compose.langfuse.yml,
# air-gapped or no-cloud-allowed environments only)
LANGFUSE_HOST=http://langfuse-web:3000
```

If your deployment uses a custom ingest URL, set `LANGFUSE_OTEL_ENDPOINT` directly instead of `LANGFUSE_HOST`.

### Local Verification

Development compose already passes the Langfuse variables through to the `openemr` container.

Basic syntax and test verification:

```sh
docker compose -f docker/development-easy/docker-compose.yml exec openemr sh -lc \
  'cd /var/www/localhost/htdocs/openemr && \
   php -l src/ClinicalCoPilot/Service/CoPilotService.php && \
   php -l src/ClinicalCoPilot/Observability/OpenTelemetryObservabilityService.php && \
   ./vendor/bin/phpunit --configuration phpunit.xml tests/Tests/Isolated/ClinicalCoPilot/OpenTelemetryObservabilityServiceTest.php'
```

Smoke test the AJAX session endpoint:

```sh
docker compose -f docker/development-easy/docker-compose.yml exec openemr sh -lc \
  'curl -s -c /tmp/cp.cookies http://localhost/interface/login/login.php?site=default >/tmp/cp.login.html && \
   token=$(grep -o "csrf_token_form[^>]*value=\"[^\"]*" /tmp/cp.login.html | sed "s/.*value=\"//") && \
   curl -s -b /tmp/cp.cookies -c /tmp/cp.cookies \
     -d "new_login_session_management=1&authProvider=Default&authUser=admin&clearPass=pass&languageChoice=1&csrf_token_form=${token}" \
     http://localhost/interface/main/main_screen.php?auth=login >/tmp/cp.postlogin.html && \
   page_csrf=$(curl -s -b /tmp/cp.cookies "http://localhost/interface/patient_file/summary/demographics.php?set_pid=1" | grep -o "csrf_token_form: '\''[^'\'']*'\''" | head -n1 | sed "s/.*'\''//; s/'\''$//") && \
   curl -s -b /tmp/cp.cookies \
     -d "action=session&pid=1&csrf_token_form=${page_csrf}" \
     http://localhost/interface/patient_file/summary/clinical_copilot_ajax.php'
```

To verify export in Langfuse:

1. Configure the Langfuse credentials and host or OTLP endpoint.
2. Trigger a session, briefing, or clarify request.
3. Confirm a trace appears in Langfuse with the root span named `clinical_copilot.briefing` or `clinical_copilot.clarify`.
4. Confirm the returned `trace_metadata.trace_id` matches the trace ID shown in Langfuse.
5. Confirm native scores exist for that trace (`copilot_confidence`, `copilot_verification_status`, `copilot_used_fallback`, `copilot_doctor_actionability`).
