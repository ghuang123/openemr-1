## Clinical Co-Pilot Observability

Clinical Co-Pilot can emit metadata-only OpenTelemetry traces directly to Langfuse over OTLP/HTTP.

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

Behavior notes:

- If `COPILOT_LANGFUSE_ENABLED` is unset, tracing auto-enables when both Langfuse keys are present.
- `LANGFUSE_OTEL_ENDPOINT` wins if set.
- Otherwise the endpoint is derived as `LANGFUSE_HOST + /api/public/otel`.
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
