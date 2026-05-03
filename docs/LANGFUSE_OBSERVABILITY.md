# Clinical Co-Pilot — Langfuse Observability Guide

This document describes how the Co-Pilot instruments every LLM call and
doctor action, how to read traces in the Langfuse dashboard, and what
Railway environment variables are required.

---

## Railway Environment Variables

Set these in the Railway dashboard → your project → **openemr service** →
**Variables** tab.

### Required

| Variable | Value | Notes |
|---|---|---|
| `ANTHROPIC_API_KEY` | `sk-ant-...` | Your Anthropic key from console.anthropic.com |
| `COPILOT_MODEL` | `claude-sonnet-4-6` | Do not add `anthropic/` prefix |
| `COPILOT_LLM_BASE_URL` | *(empty)* | Must be empty to use Anthropic direct |
| `COPILOT_SESSION_KEY` | 32+ random chars | Generate: `openssl rand -hex 32` |
| `MYSQL_HOST` | Railway MySQL plugin var | |
| `MYSQL_USER` | Railway MySQL plugin var | |
| `MYSQL_PASS` | Railway MySQL plugin var | |
| `MYSQL_DATABASE` | Railway MySQL plugin var | |

### Observability (Langfuse)

| Variable | Value | Notes |
|---|---|---|
| `COPILOT_LANGFUSE_ENABLED` | `1` | Set `0` to disable tracing |
| `LANGFUSE_PUBLIC_KEY` | `pk-lf-...` | From Langfuse → Settings → API Keys |
| `LANGFUSE_SECRET_KEY` | `sk-lf-...` | From Langfuse → Settings → API Keys |
| `LANGFUSE_HOST` | `https://cloud.langfuse.com` | Or your self-hosted URL |

### Optional

| Variable | Value | Notes |
|---|---|---|
| `COPILOT_VOICE_SCRIBE_ENABLED` | `1` | Enables in-visit STT + insight rail |
| `COPILOT_SESSION_TTL_SECONDS` | `3600` | Token TTL (60–7200) |
| `COPILOT_CHART_TOKEN_BUDGET` | `8000` | Max chart tokens per LLM call |
| `OE_USER` | `admin` | OpenEMR admin username |
| `OE_PASS` | `pass` | OpenEMR admin password |

---

## How Langfuse Cost Works (and Why Manual Config Was Needed)

**Langfuse does not connect to the Anthropic API.** It has no access to your
`ANTHROPIC_API_KEY`. Cost display works via a static model price registry that
Langfuse's team maintains internally. For models not yet in that registry (like
`claude-sonnet-4-6`, which is new to the Claude 4 family), Langfuse showed $0
even though tokens were counted correctly.

**This is now fixed in code.** The co-pilot sets three OTel span attributes that
Langfuse reads to bypass its registry:

| Attribute | Value |
|---|---|
| `usage.total_cost` | Full cost in USD (input + output) |
| `usage.input_cost` | Input tokens × $3/M |
| `usage.output_cost` | Output tokens × $15/M |

These are set on every `clinical_copilot.llm.complete` span. Cost should appear
in Langfuse **without** any dashboard configuration.

---

## One-Time Langfuse Dashboard Setup

### 1. Add model pricing (optional — belt-and-suspenders)

The code now injects cost directly via span attributes (see above), so the
model registry entry is no longer required. You can add it anyway as a fallback:

Langfuse → **Settings → Models → Add model**

| Field | Value |
|---|---|
| Name | `claude-sonnet-4-6` |
| Input price | `3.00` per 1M tokens |
| Output price | `15.00` per 1M tokens |
| Unit | `TOKENS` |
| Match pattern | `claude-sonnet-4-6` |

### 2. Verify keys are correct

Langfuse → Settings → API Keys — copy `pk-lf-...` and `sk-lf-...` into
Railway Variables. The Anthropic API key does **not** go in Langfuse; it
goes in Railway only.

---

## Trace Structure by Phase

### Phase 1 — Pre-Briefing

No LLM call. Evidence is assembled from the OpenEMR database synchronously
when the panel opens. Nothing is emitted to Langfuse.

### Phase 2 — Briefing

**Trace name:** `clinical_copilot.briefing`
**Filter:** `openemr.copilot.request_type = briefing`

```
clinical_copilot.briefing                  ← KIND_INTERNAL (outer)
  └─ clinical_copilot.llm.complete         ← KIND_CLIENT  (Anthropic call)
```

| Attribute | Description |
|---|---|
| `gen_ai.request.model` | Model sent (`claude-sonnet-4-6`) |
| `gen_ai.usage.input_tokens` | Tokens in — on inner span only |
| `gen_ai.usage.output_tokens` | Tokens out — on inner span only |
| `openemr.copilot.estimated_cost_usd` | Tokens × price (deterministic) |
| `openemr.copilot.briefing.evidence_items` | Chart facts assembled |

Cost inference reads the `clinical_copilot.llm.complete` span (KIND_CLIENT).
Token attributes are intentionally only on the inner span to avoid double-counting.

### Phase 3 — In-Visit Insight Generation

**Trace name:** `clinical_copilot.voice_scribe.insight`
**Filter:** `openemr.copilot.request_type = insight_generation`
**Cadence:** fires every 60 seconds during an active session.

| Attribute | Description |
|---|---|
| `gen_ai.usage.*` | Token counts (set directly on this span) |
| `openemr.copilot.insight.generated_count` | Valid chart-triggerable insights returned |

Insights are chart-triggers only. If no chart entry can be created from the
transcript, the LLM returns `{"insights": []}` and nothing is persisted.

### Phase 4 — Insight Review (Accept / Edit / Dismiss)

**Trace name:** `clinical_copilot.voice_scribe.insight_review`
**Filter:** `openemr.copilot.request_type = insight_review`

One trace per doctor action.

| Score name | Value range | Meaning |
|---|---|---|
| `copilot_doctor_edit_outcome` | 1.0 / 0.5 / 0.0 | accepted / edited / dismissed |
| `copilot_doctor_edit_distance` | integer | Levenshtein distance of doctor's edit |
| `copilot_insight_chart_write` | 1.0 / 0.0 | Chart write committed / failed |

`copilot_insight_chart_write` is only emitted when `review_status` is
`accepted` or `edited` and the insight has a `chart_target`.

### Phase 5 — Post-Visit Summary

**Trace name:** `clinical_copilot.post_visit`
**Filter:** `openemr.copilot.request_type = post_visit_summary`

```
clinical_copilot.post_visit                ← KIND_INTERNAL
  └─ clinical_copilot.llm.complete         ← KIND_CLIENT
```

| Attribute | Description |
|---|---|
| `gen_ai.usage.*` | Token counts |
| `openemr.copilot.post_visit.accepted_insights_count` | In-visit insights fed into prompt |

---

## Useful Dashboard Queries

| Goal | Filter |
|---|---|
| All briefing traces | `openemr.copilot.request_type = briefing` |
| Sessions with insights | `openemr.copilot.insight.generated_count > 0` |
| All chart writes from insights | Score `copilot_insight_chart_write` exists |
| Doctor accept/edit/dismiss ratio | Score `copilot_doctor_edit_outcome` — group by value |
| Edit magnitude | Score `copilot_doctor_edit_distance` — histogram |
| Cost per session | Group by session, sum `estimated_cost_usd` |
| Failed chart writes | Score `copilot_insight_chart_write = 0` |

---

## How Cost Flows Through the System

1. `AnthropicClient` receives `usage.input_tokens` and `usage.output_tokens`
   from the Anthropic API response.
2. It normalises the model ID: `claude-sonnet-4.6` → `claude-sonnet-4-6`
   (dots → dashes, strips `anthropic/` prefix) so Langfuse can match it
   against the pricing entry you configured.
3. It calculates `costUsd` deterministically: `(input × $3 + output × $15) / 1M`.
4. The inner `clinical_copilot.llm.complete` span (KIND_CLIENT) carries
   `gen_ai.usage.input_tokens`, `gen_ai.usage.output_tokens`, and both
   `gen_ai.request.model` / `gen_ai.response.model`.
5. Langfuse sees a KIND_CLIENT span with token attributes and a matching
   model name → auto-calculates and displays cost.

The outer wrapper spans carry only the model name, not token counts, to
prevent Langfuse from treating them as a second generation and double-counting.

---

## Deploying Updates to Railway

The Railway CLI is occasionally rate-limited on the OAuth token refresh
endpoint (HTTP 429). When that happens:

1. Push to the `gracehuang` GitLab remote:
   ```bash
   git push gracehuang feature/clinical-copilot-mvp-clean
   ```
2. If Railway has auto-deploy configured for that remote, the deploy starts
   automatically. Otherwise, go to Railway dashboard → service → **Deploy**
   and select the latest commit manually.

The Railway dashboard uses browser session auth and is not affected by the
CLI rate limit.
