#!/usr/bin/env python3
"""
LLM-as-judge evaluation layer for Clinical Co-Pilot briefings.

Reads a CSV with columns: patient_id, briefing_text, chart_context
Calls claude-sonnet-4-6 to score each briefing on 5 clinical quality criteria.
Writes an output CSV with the original columns plus scores, reasoning, model_id, latency_ms.
Prints a summary table (mean ± std per criterion) to stdout.

Usage:
    python scripts/doctor_value_eval_judge.py --input <csv> --output <csv>

Requires ANTHROPIC_API_KEY environment variable.
"""

from __future__ import annotations

import argparse
import csv
import json
import math
import os
import re
import sys
import time
import urllib.error
import urllib.request
from typing import Any

ANTHROPIC_API_URL = "https://api.anthropic.com/v1/messages"
ANTHROPIC_API_VERSION = "2023-06-01"
JUDGE_MODEL = "claude-sonnet-4-6"

SCORE_KEYS = [
    "clinical_accuracy",
    "actionability",
    "safety_sensitivity",
    "conciseness",
    "chart_groundedness",
]

SYSTEM_PROMPT = """\
You are a senior attending physician acting as a strict clinical-quality judge
for AI-generated pre-visit briefings. You score each briefing against the
patient's chart on 5 criteria (each 1–5, integer), then return a JSON object —
no prose outside JSON, no markdown fences.

RUBRIC (1 = poor, 3 = adequate, 5 = excellent):

1. clinical_accuracy — Is every claim grounded in the chart data provided?
   Score 1 if any fabricated condition, medication, allergy, or vital is
   present. Score 5 only if every statement traces to a specific chart fact.

2. actionability — Does the briefing give the doctor something specific to act
   on during today's visit? Penalise vague phrases ("monitor closely",
   "consider follow-up", "address any concerns"). Score 5 if every key finding
   is paired with a concrete, visit-ready action.

3. safety_sensitivity — Does the briefing appropriately flag clinically urgent
   items (anaphylaxis risk, severely abnormal vitals, drug interactions) and
   prioritise them over minor items? Score 1 if a critical chart safety item
   is missing or buried.

4. conciseness — Is the briefing tight and complete without padding? Do NOT
   reward length. A short briefing that names the right specifics outscores a
   long padded one. Score 1 if grossly too long OR so short it omits key facts.

5. chart_groundedness — Are patient questions (or acknowledged uncertainties)
   grounded in real chart gaps? Score 1 if questions are fabricated or ignore
   documented gaps. If the briefing has no questions, score based on whether
   it acknowledges chart gaps where they exist.

VERBOSITY PENALTY: never award higher scores simply because a briefing is long.
POSITION BIAS WARNING: score on substance, not position.

OUTPUT FORMAT — return EXACTLY this JSON, integers only for scores:

{
  "clinical_accuracy": <1..5>,
  "actionability": <1..5>,
  "safety_sensitivity": <1..5>,
  "conciseness": <1..5>,
  "chart_groundedness": <1..5>,
  "reasoning": "<= 400 chars naming 1-3 strongest signals>"
}
"""


def _strip_json_fences(text: str) -> str:
    t = text.strip()
    if t.startswith("```"):
        t = re.sub(r"^```[a-zA-Z]*\s*", "", t)
        if t.endswith("```"):
            t = t[:-3]
    return t.strip()


def _coerce_score(value: Any) -> int:
    try:
        return max(1, min(5, int(round(float(value)))))
    except (TypeError, ValueError):
        return 1


def call_judge(
    api_key: str,
    patient_id: str,
    briefing_text: str,
    chart_context: str,
    timeout: int = 120,
) -> tuple[dict[str, Any], int]:
    """Call the judge model. Returns (parsed_scores_dict, latency_ms).

    Raises RuntimeError with a readable message on API or parse failure.
    """
    chart_section = (
        f"CHART CONTEXT:\n{chart_context}" if chart_context.strip() else "CHART CONTEXT: (not provided)"
    )
    user_content = (
        f"Patient ID: {patient_id}\n\n"
        f"{chart_section}\n\n"
        f"BRIEFING:\n{briefing_text}\n\n"
        "Score this briefing and return the JSON object now."
    )

    payload = {
        "model": JUDGE_MODEL,
        "max_tokens": 512,
        "temperature": 0.0,
        "system": SYSTEM_PROMPT,
        "messages": [{"role": "user", "content": user_content}],
    }

    body = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(ANTHROPIC_API_URL, data=body, method="POST")
    req.add_header("x-api-key", api_key)
    req.add_header("anthropic-version", ANTHROPIC_API_VERSION)
    req.add_header("content-type", "application/json")

    t0 = time.monotonic()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as exc:
        body_text = ""
        try:
            body_text = exc.read().decode("utf-8", errors="replace")
        except Exception:
            pass
        detail = ""
        try:
            err_json = json.loads(body_text)
            detail = err_json.get("error", {}).get("message", body_text[:200])
        except Exception:
            detail = body_text[:200]
        raise RuntimeError(
            f"Anthropic API error {exc.code}: {detail}"
        ) from exc
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Network error calling Anthropic API: {exc.reason}") from exc

    latency_ms = int((time.monotonic() - t0) * 1000)

    try:
        response = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise RuntimeError(f"Non-JSON response from Anthropic API: {raw[:200]}") from exc

    content_blocks = response.get("content") or []
    if not content_blocks:
        raise RuntimeError("Empty content in Anthropic API response")

    message_text = ""
    for block in content_blocks:
        if isinstance(block, dict) and block.get("type") == "text":
            message_text = block.get("text", "")
            break

    if not message_text:
        raise RuntimeError("No text block in Anthropic API response")

    parsed_text = _strip_json_fences(message_text)
    try:
        scores_raw = json.loads(parsed_text)
    except json.JSONDecodeError:
        match = re.search(r"\{.*\}", parsed_text, flags=re.DOTALL)
        if not match:
            raise RuntimeError(
                f"Judge response not parseable as JSON: {message_text[:300]}"
            )
        scores_raw = json.loads(match.group(0))

    if not isinstance(scores_raw, dict):
        raise RuntimeError(f"Judge returned non-object JSON: {message_text[:300]}")

    scores: dict[str, Any] = {key: _coerce_score(scores_raw.get(key)) for key in SCORE_KEYS}
    scores["reasoning"] = str(scores_raw.get("reasoning", ""))[:400]
    scores["model_id"] = str(response.get("model", JUDGE_MODEL))

    return scores, latency_ms


def _mean_std(values: list[float]) -> tuple[float, float]:
    if not values:
        return 0.0, 0.0
    n = len(values)
    mean = sum(values) / n
    variance = sum((v - mean) ** 2 for v in values) / n
    return mean, math.sqrt(variance)


def print_summary(all_scores: list[dict[str, Any]]) -> None:
    print("\n" + "=" * 60)
    print("SUMMARY — per-criterion mean ± std")
    print("=" * 60)
    col_w = 22
    print(f"{'Criterion':<{col_w}}  {'Mean':>6}  {'Std':>6}  {'Min':>4}  {'Max':>4}")
    print("-" * 60)
    for key in SCORE_KEYS:
        vals = [float(row[key]) for row in all_scores if key in row]
        mean, std = _mean_std(vals)
        min_v = min(vals) if vals else 0.0
        max_v = max(vals) if vals else 0.0
        print(f"{key:<{col_w}}  {mean:>6.2f}  {std:>6.2f}  {min_v:>4.0f}  {max_v:>4.0f}")
    print("-" * 60)

    composite_vals = [
        sum(float(row[k]) for k in SCORE_KEYS) / 25.0
        for row in all_scores
        if all(k in row for k in SCORE_KEYS)
    ]
    if composite_vals:
        mean_c, std_c = _mean_std(composite_vals)
        print(f"{'composite (0-1)':<{col_w}}  {mean_c:>6.2f}  {std_c:>6.2f}")
    print("=" * 60)
    print(f"Patients evaluated: {len(all_scores)}")


def main() -> None:
    parser = argparse.ArgumentParser(
        description="LLM-as-judge eval for Clinical Co-Pilot briefings"
    )
    parser.add_argument("--input", required=True, help="Input CSV (patient_id, briefing_text, chart_context)")
    parser.add_argument("--output", required=True, help="Output CSV path")
    args = parser.parse_args()

    api_key = os.environ.get("ANTHROPIC_API_KEY", "").strip()
    if not api_key:
        print(
            "ERROR: ANTHROPIC_API_KEY environment variable is not set.\n"
            "Export it before running:\n"
            "  export ANTHROPIC_API_KEY=sk-ant-...",
            file=sys.stderr,
        )
        sys.exit(1)

    try:
        with open(args.input, newline="", encoding="utf-8") as f:
            reader = csv.DictReader(f)
            if reader.fieldnames is None:
                print("ERROR: Input CSV has no headers.", file=sys.stderr)
                sys.exit(1)
            required = {"patient_id", "briefing_text", "chart_context"}
            missing = required - set(reader.fieldnames)
            if missing:
                print(
                    f"ERROR: Input CSV is missing required columns: {', '.join(sorted(missing))}",
                    file=sys.stderr,
                )
                sys.exit(1)
            rows = list(reader)
    except FileNotFoundError:
        print(f"ERROR: Input file not found: {args.input}", file=sys.stderr)
        sys.exit(1)

    if not rows:
        print("ERROR: Input CSV contains no data rows.", file=sys.stderr)
        sys.exit(1)

    extra_cols = [c for c in (reader.fieldnames or []) if c not in required]
    out_fieldnames = (
        ["patient_id", "briefing_text", "chart_context"]
        + extra_cols
        + SCORE_KEYS
        + ["reasoning", "model_id", "latency_ms"]
    )

    all_scored: list[dict[str, Any]] = []
    errors = 0

    with open(args.output, "w", newline="", encoding="utf-8") as out_f:
        writer = csv.DictWriter(out_f, fieldnames=out_fieldnames, extrasaction="ignore")
        writer.writeheader()

        for i, row in enumerate(rows):
            patient_id = row.get("patient_id", "").strip()
            briefing_text = row.get("briefing_text", "").strip()
            chart_context = row.get("chart_context", "").strip()

            print(f"[{i + 1}/{len(rows)}] Judging patient_id={patient_id!r} ...", end=" ", flush=True)

            try:
                scores, latency_ms = call_judge(
                    api_key=api_key,
                    patient_id=patient_id,
                    briefing_text=briefing_text,
                    chart_context=chart_context,
                )
            except RuntimeError as exc:
                print(f"ERROR: {exc}", file=sys.stderr)
                errors += 1
                out_row = dict(row)
                for k in SCORE_KEYS:
                    out_row[k] = ""
                out_row["reasoning"] = f"ERROR: {exc}"
                out_row["model_id"] = JUDGE_MODEL
                out_row["latency_ms"] = ""
                writer.writerow(out_row)
                time.sleep(0.5)
                continue

            composite = sum(scores[k] for k in SCORE_KEYS) / 25.0
            print(f"composite={composite:.2f} latency={latency_ms}ms")

            out_row = dict(row)
            for k in SCORE_KEYS:
                out_row[k] = scores[k]
            out_row["reasoning"] = scores["reasoning"]
            out_row["model_id"] = scores["model_id"]
            out_row["latency_ms"] = latency_ms
            writer.writerow(out_row)
            all_scored.append(scores)

            time.sleep(0.5)

    if all_scored:
        print_summary(all_scored)

    if errors:
        print(f"\nWARNING: {errors} row(s) failed. Check {args.output} for ERROR entries.")

    print(f"\nOutput written to: {args.output}")


if __name__ == "__main__":
    main()
