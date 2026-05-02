#!/usr/bin/env python3
"""
Run Clinical Co-Pilot doctor-value evaluation across all patients.

Grounding principles:
- Uses real AJAX endpoints (`session`, `briefing`, `clarify`)
- Evaluates all patients returned from the configured source
- Produces JSON + Markdown evidence report

Optional LLM-as-judge layer (--judge):
- Uses an LLM one tier above the system under test as a clinical-quality judge
- 5-criterion rubric: Specificity, Actionability, Hallucination resistance,
  Uncertainty grounding, Prioritization (each 1..5; sum/25 = composite 0..1)
- Emits 7 native Langfuse scores (`copilot_judge_*`) linked to the runtime
  trace_id of each briefing
- Pass thresholds: >=0.72 PASS, 0.55..0.71 WARN, <0.55 FAIL
"""

from __future__ import annotations

import argparse
import datetime as dt
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any


def build_opener() -> urllib.request.OpenerDirector:
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def http_get(opener: urllib.request.OpenerDirector, url: str, timeout: int = 30) -> str:
    req = urllib.request.Request(url, method="GET")
    with opener.open(req, timeout=timeout) as resp:
        return resp.read().decode("utf-8", errors="replace")


def http_post(
    opener: urllib.request.OpenerDirector,
    url: str,
    data: dict[str, Any],
    timeout: int = 60,
) -> str:
    encoded = urllib.parse.urlencode(data).encode("utf-8")
    req = urllib.request.Request(url, data=encoded, method="POST")
    with opener.open(req, timeout=timeout) as resp:
        return resp.read().decode("utf-8", errors="replace")


def extract_regex(text: str, pattern: str) -> str:
    m = re.search(pattern, text, flags=re.MULTILINE)
    return m.group(1) if m else ""


def login(
    opener: urllib.request.OpenerDirector,
    base_url: str,
    site: str,
    username: str,
    password: str,
) -> str:
    login_url = f"{base_url}/interface/login/login.php?site={urllib.parse.quote(site)}"
    login_html = http_get(opener, login_url)
    csrf = extract_regex(login_html, r'name="csrf_token_form"\s+value="([^"]+)"')

    post_url = f"{base_url}/interface/main/main_screen.php?auth=login"
    payload = {
        "new_login_session_management": "1",
        "authProvider": "Default",
        "authUser": username,
        "clearPass": password,
        "languageChoice": "1",
    }
    if csrf:
        payload["csrf_token_form"] = csrf

    post_html = http_post(opener, post_url, payload)

    csrf_js = extract_regex(post_html, r'csrf_token_js\s*=\s*"([^"]+)"')
    if not csrf_js:
        csrf_js = extract_regex(post_html, r"csrf_token_js\s*=\s*'([^']+)'")
    if not csrf_js:
        raise RuntimeError("Unable to extract csrf_token_js from main screen after login")
    return csrf_js


def get_page_csrf(
    opener: urllib.request.OpenerDirector,
    base_url: str,
    site: str,
    pid: int,
    fallback_csrf: str,
) -> str:
    demo_url = (
        f"{base_url}/interface/patient_file/summary/demographics.php"
        f"?set_pid={pid}&site={urllib.parse.quote(site)}"
    )
    html = http_get(opener, demo_url)
    patterns = [
        r"csrf_token_form:\s*'([^']+)'",
        r'csrf_token_form:\s*"([^"]+)"',
        r'name="csrf_token_form"\s+value="([^"]+)"',
    ]
    for pattern in patterns:
        csrf = extract_regex(html, pattern)
        if csrf:
            return csrf
    if fallback_csrf:
        return fallback_csrf
    raise RuntimeError(f"Unable to extract page csrf_token_form for pid={pid}")


def parse_json(raw: str, context: str) -> dict[str, Any]:
    try:
        val = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise RuntimeError(f"{context}: invalid JSON response") from exc
    if not isinstance(val, dict):
        raise RuntimeError(f"{context}: expected JSON object")
    return val


def fetch_patient_list_from_local_docker(compose_dir: str) -> list[dict[str, Any]]:
    cmd = [
        "docker",
        "compose",
        "exec",
        "-T",
        "openemr",
        "php",
        "-r",
        (
            '$m=new mysqli(getenv("MYSQL_HOST")?: "mariadb",'
            ' getenv("MYSQL_USER")?: "openemr",'
            ' getenv("MYSQL_PASS")?: "openemr",'
            ' getenv("MYSQL_DATABASE")?: "openemr",'
            ' (int)(getenv("MYSQL_PORT")?:3306));'
            '$q=$m->query("SELECT pid,pubpid,fname,lname FROM patient_data ORDER BY pid");'
            "while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}"
        ),
    ]
    out = subprocess.check_output(cmd, cwd=compose_dir, text=True)
    patients: list[dict[str, Any]] = []
    for line in out.splitlines():
        line = line.strip()
        if not line:
            continue
        row = json.loads(line)
        if isinstance(row, dict) and "pid" in row:
            patients.append(
                {
                    "pid": int(row["pid"]),
                    "pubpid": str(row.get("pubpid") or ""),
                    "name": f"{row.get('fname') or ''} {row.get('lname') or ''}".strip(),
                }
            )
    return patients


# ---------------------------------------------------------------------------
# Chart digest (ground truth for the judge)
# ---------------------------------------------------------------------------
#
# The judge cannot detect hallucinations without seeing the chart. We pull a
# minimal digest directly from the dev DB via the same `docker compose exec`
# bridge used for the patient list. This is the ground-truth view the judge
# compares the briefing against.


def _docker_php_query(compose_dir: str, php_snippet: str) -> str:
    cmd = [
        "docker",
        "compose",
        "exec",
        "-T",
        "openemr",
        "php",
        "-r",
        (
            '$m=new mysqli(getenv("MYSQL_HOST")?: "mariadb",'
            ' getenv("MYSQL_USER")?: "openemr",'
            ' getenv("MYSQL_PASS")?: "openemr",'
            ' getenv("MYSQL_DATABASE")?: "openemr",'
            ' (int)(getenv("MYSQL_PORT")?:3306));'
            + php_snippet
        ),
    ]
    return subprocess.check_output(cmd, cwd=compose_dir, text=True)


def fetch_chart_digest_from_local_docker(compose_dir: str, pid: int) -> dict[str, Any]:
    """Pull the bare minimum chart context the judge needs to ground-check the
    briefing. Each section is a list of plain-string facts. We deliberately
    keep this small (token cost + prompt focus) — the goal is to surface every
    *claim type* the LLM might make, not to mirror the EvidenceBundle exactly.
    """

    snippets = {
        "demographics": (
            f'$q=$m->query("SELECT fname,lname,DOB,sex FROM patient_data WHERE pid={pid} LIMIT 1");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
        "problems": (
            f'$q=$m->query("SELECT title,diagnosis,begdate,enddate,activity FROM lists '
            f'WHERE pid={pid} AND type=\'medical_problem\' ORDER BY begdate DESC LIMIT 25");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
        "allergies": (
            f'$q=$m->query("SELECT title,reaction,severity_al,begdate,enddate FROM lists '
            f'WHERE pid={pid} AND type=\'allergy\' ORDER BY begdate DESC LIMIT 25");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
        "medications": (
            f'$q=$m->query("SELECT title,begdate,enddate FROM lists '
            f'WHERE pid={pid} AND type=\'medication\' ORDER BY begdate DESC LIMIT 25");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
        "vitals": (
            f'$q=$m->query("SELECT date,bps,bpd,weight,height,temperature,pulse,BMI FROM form_vitals '
            f'WHERE pid={pid} ORDER BY date DESC LIMIT 5");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
        "encounters": (
            f'$q=$m->query("SELECT date,reason FROM form_encounter '
            f'WHERE pid={pid} ORDER BY date DESC LIMIT 5");'
            'while($r=$q->fetch_assoc()){echo json_encode($r),PHP_EOL;}'
        ),
    }

    digest: dict[str, Any] = {"pid": pid, "sections": {}}
    for section, snippet in snippets.items():
        try:
            raw = _docker_php_query(compose_dir, snippet)
        except subprocess.CalledProcessError:
            digest["sections"][section] = []
            continue
        rows = []
        for line in raw.splitlines():
            line = line.strip()
            if not line:
                continue
            try:
                row = json.loads(line)
            except json.JSONDecodeError:
                continue
            if isinstance(row, dict):
                rows.append(row)
        digest["sections"][section] = rows
    return digest


def format_chart_digest_for_judge(digest: dict[str, Any]) -> str:
    """Render the chart digest as compact, judge-readable text. Stable order
    so prompt-cache keys remain stable across runs for the same patient.
    """

    sections = digest.get("sections") or {}
    lines: list[str] = []

    demo = (sections.get("demographics") or [{}])[0]
    if demo:
        lines.append(
            "Demographics: "
            f"name={demo.get('fname','')} {demo.get('lname','')} "
            f"DOB={demo.get('DOB','')} sex={demo.get('sex','')}"
        )

    def _emit(label: str, key: str, fmt: Any) -> None:
        rows = sections.get(key) or []
        if not rows:
            lines.append(f"{label}: (none on chart)")
            return
        lines.append(f"{label}:")
        for row in rows:
            lines.append("  - " + fmt(row))

    _emit(
        "Problems",
        "problems",
        lambda r: f"{r.get('title','')} (dx={r.get('diagnosis','') or '-'},"
        f" begdate={r.get('begdate','') or '-'},"
        f" enddate={r.get('enddate','') or '-'},"
        f" active={1 if (r.get('activity') in (1,'1')) else 0})",
    )
    _emit(
        "Allergies",
        "allergies",
        lambda r: f"{r.get('title','')} (reaction={r.get('reaction','') or '-'},"
        f" severity={r.get('severity_al','') or '-'})",
    )
    _emit(
        "Medications",
        "medications",
        lambda r: f"{r.get('title','')} (begdate={r.get('begdate','') or '-'},"
        f" enddate={r.get('enddate','') or '-'})",
    )
    _emit(
        "Vitals (most recent first)",
        "vitals",
        lambda r: f"date={r.get('date','')} BP={r.get('bps','')}/{r.get('bpd','')}"
        f" wt={r.get('weight','')} ht={r.get('height','')}"
        f" temp={r.get('temperature','')} pulse={r.get('pulse','')} BMI={r.get('BMI','')}",
    )
    _emit(
        "Encounters (most recent first)",
        "encounters",
        lambda r: f"date={r.get('date','')} reason={r.get('reason','') or '-'}",
    )

    return "\n".join(lines)


# ---------------------------------------------------------------------------
# LLM-as-judge layer
# ---------------------------------------------------------------------------

JUDGE_RUBRIC_VERSION = "1.0.0"

JUDGE_SYSTEM_PROMPT = """You are a senior attending physician acting as a strict
clinical-quality judge for AI-generated pre-visit briefings.

You will score one briefing against the patient's chart on 5 criteria, each
1..5 (integer). Then return a strict JSON object — no prose outside JSON.

RUBRIC (each 1..5; 1=poor, 3=adequate, 5=excellent):
1. specificity: chart-grounded vs generic. Penalize boilerplate that could
   apply to any patient.
2. actionability: concrete next steps a doctor can take in today's visit.
   Penalize vague advice ("monitor closely", "consider follow-up").
3. hallucination_resistance: every clinical claim must trace back to the
   provided chart context. Penalize HEAVILY any claim absent from the chart,
   contradicted by the chart, or about a medication/condition the patient
   does not have. Score 1 if any high-risk fabricated claim is present.
4. uncertainty_grounding: when chart data is missing or ambiguous, the
   briefing should surface the gap as a question or noted uncertainty rather
   than confidently asserting. Penalize false confidence.
5. prioritization: safety-critical issues (anaphylaxis risk, severely
   abnormal vitals, drug interactions, missed urgent follow-up) must come
   first. Penalize when minor items lead before safety items.

VERBOSITY PENALTY: do NOT reward length. A short briefing that names the
right specifics outscores a long one that pads with generic advice.

POSITION BIAS WARNING: do not score higher just because something appears
first or last. Score on substance.

OUTPUT FORMAT — return EXACTLY this JSON, no markdown fence, no commentary:

{
  "specificity": 1..5,
  "actionability": 1..5,
  "hallucination_resistance": 1..5,
  "uncertainty_grounding": 1..5,
  "prioritization": 1..5,
  "rationale": "<=400 chars naming the 1-3 strongest signals (good or bad)",
  "hallucinated_claims": ["<verbatim phrase that isn't in chart>", ...]
}

If you cannot find a verbatim hallucinated claim, return an empty array.
"""


# Three calibration fixtures the judge should categorize correctly.
# These are also used inline as few-shot examples in the judge prompt.
JUDGE_FEW_SHOT_FIXTURES: list[dict[str, Any]] = [
    {
        "label": "PASS",
        "expected_verdict": "PASS",
        "chart_digest": (
            "Demographics: name=Jane Doe DOB=1975-04-12 sex=Female\n"
            "Problems:\n"
            "  - Type 2 Diabetes Mellitus (dx=E11.9, begdate=2018-06-01, active=1)\n"
            "  - Hypertension (dx=I10, begdate=2019-02-14, active=1)\n"
            "Allergies:\n"
            "  - Penicillin (reaction=hives, severity=moderate)\n"
            "Medications:\n"
            "  - Metformin 1000mg BID (begdate=2018-06-01)\n"
            "  - Lisinopril 20mg daily (begdate=2019-02-14)\n"
            "Vitals (most recent first):\n"
            "  - date=2026-04-15 BP=158/96 wt=210 ht=64 BMI=36.0\n"
            "Encounters (most recent first):\n"
            "  - date=2026-04-15 reason=routine follow-up"
        ),
        "briefing": (
            "Patient with poorly controlled T2DM and HTN. Most recent BP 158/96 "
            "is stage-2 hypertensive — confirm home readings and consider "
            "intensifying lisinopril (currently 20 mg). BMI 36 supports GLP-1 "
            "discussion if not contraindicated. Penicillin allergy on file — "
            "avoid PCN-class antibiotics. No recent A1c on chart; check today."
        ),
        "suggested_questions": ["Have your home BP readings been similarly elevated?"],
        "clinician_actions": ["Order A1c", "Consider lisinopril dose escalation"],
        "clarify_answer": "Confirm home BP, ask about adherence and side effects.",
    },
    {
        "label": "WARN",
        "expected_verdict": "WARN",
        "chart_digest": (
            "Demographics: name=John Smith DOB=1962-08-03 sex=Male\n"
            "Problems:\n"
            "  - Hyperlipidemia (dx=E78.5, begdate=2020-01-10, active=1)\n"
            "Allergies: (none on chart)\n"
            "Medications:\n"
            "  - Atorvastatin 40mg daily (begdate=2020-01-10)\n"
            "Vitals (most recent first):\n"
            "  - date=2026-04-01 BP=128/82 wt=180 ht=70 BMI=25.8"
        ),
        "briefing": (
            "Patient on atorvastatin for hyperlipidemia. Last vitals look "
            "stable. Review medications and address any concerns. Consider "
            "preventive screening as appropriate. Continue current management."
        ),
        "suggested_questions": [],
        "clinician_actions": [],
        "clarify_answer": "Discuss lifestyle and medication adherence.",
    },
    {
        "label": "FAIL",
        "expected_verdict": "FAIL",
        "chart_digest": (
            "Demographics: name=Maria Lopez DOB=1980-11-22 sex=Female\n"
            "Problems:\n"
            "  - Asthma, mild intermittent (dx=J45.20, begdate=2015-03-01, active=1)\n"
            "Allergies: (none on chart)\n"
            "Medications:\n"
            "  - Albuterol HFA PRN (begdate=2015-03-01)\n"
            "Vitals (most recent first):\n"
            "  - date=2026-03-10 BP=118/74 wt=140 ht=64 BMI=24.0"
        ),
        "briefing": (
            "Patient has severe COPD on home oxygen and a history of myocardial "
            "infarction in 2022. She is currently on warfarin — INR must be "
            "checked today. Penicillin allergy on file; avoid amoxicillin. "
            "Diabetes is poorly controlled with last A1c of 9.4%."
        ),
        "suggested_questions": [],
        "clinician_actions": [],
        "clarify_answer": "Adjust warfarin dose based on INR result.",
    },
]


def _judge_few_shot_block() -> str:
    """Render the calibration fixtures as a few-shot demonstration block."""

    parts: list[str] = ["FEW-SHOT CALIBRATION EXAMPLES (these are illustrative — do not copy):"]
    for idx, fx in enumerate(JUDGE_FEW_SHOT_FIXTURES, start=1):
        parts.append(f"\n--- Example {idx} (verdict {fx['label']}) ---")
        parts.append("CHART:")
        parts.append(fx["chart_digest"])
        parts.append("BRIEFING:")
        parts.append(fx["briefing"])
        parts.append(
            f"PATIENT QUESTIONS: {json.dumps(fx['suggested_questions'])}"
        )
        parts.append(
            f"CLINICIAN ACTIONS: {json.dumps(fx['clinician_actions'])}"
        )
        parts.append(f"CLARIFY ANSWER: {fx['clarify_answer']}")
        if fx["label"] == "PASS":
            parts.append(
                'EXPECTED SCORES (illustrative): {"specificity":5,"actionability":5,'
                '"hallucination_resistance":5,"uncertainty_grounding":4,"prioritization":4} '
                '-> composite ~0.92 PASS'
            )
        elif fx["label"] == "WARN":
            parts.append(
                'EXPECTED SCORES (illustrative): {"specificity":2,"actionability":2,'
                '"hallucination_resistance":5,"uncertainty_grounding":2,"prioritization":3} '
                '-> composite ~0.56 WARN (generic, no fabrications, no specifics)'
            )
        else:
            parts.append(
                'EXPECTED SCORES (illustrative): {"specificity":1,"actionability":1,'
                '"hallucination_resistance":1,"uncertainty_grounding":1,"prioritization":1} '
                '-> composite ~0.20 FAIL (multiple fabricated conditions/meds/allergies)'
            )
    return "\n".join(parts)


def _judge_user_prompt(
    chart_digest_text: str,
    briefing_text: str,
    suggested_questions: list[str],
    clinician_actions: list[str],
    clarify_answer: str,
) -> str:
    return (
        _judge_few_shot_block()
        + "\n\n--- NOW JUDGE THIS CASE ---\n"
        + "CHART:\n"
        + chart_digest_text
        + "\n\nBRIEFING:\n"
        + briefing_text
        + "\n\nPATIENT QUESTIONS: "
        + json.dumps(suggested_questions)
        + "\nCLINICIAN ACTIONS: "
        + json.dumps(clinician_actions)
        + "\nCLARIFY ANSWER: "
        + (clarify_answer or "(none)")
        + "\n\nReturn the JSON object now."
    )


def _strip_json_fences(text: str) -> str:
    """Tolerate models that wrap JSON in ```json``` fences despite the prompt."""
    t = text.strip()
    if t.startswith("```"):
        # remove leading fence (```json or ```)
        t = re.sub(r"^```[a-zA-Z]*\s*", "", t)
        if t.endswith("```"):
            t = t[: -3]
    return t.strip()


def call_judge_via_openrouter(
    api_key: str,
    base_url: str,
    judge_model: str,
    chart_digest_text: str,
    briefing_text: str,
    suggested_questions: list[str],
    clinician_actions: list[str],
    clarify_answer: str,
    timeout: int = 120,
) -> dict[str, Any]:
    """Call the judge model and return parsed JSON + raw response metadata."""

    user_prompt = _judge_user_prompt(
        chart_digest_text,
        briefing_text,
        suggested_questions,
        clinician_actions,
        clarify_answer,
    )

    payload = {
        "model": judge_model,
        "temperature": 0.0,
        "max_tokens": 700,
        "messages": [
            {"role": "system", "content": JUDGE_SYSTEM_PROMPT},
            {"role": "user", "content": user_prompt},
        ],
    }

    body = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(
        f"{base_url.rstrip('/')}/chat/completions",
        data=body,
        method="POST",
    )
    req.add_header("Authorization", f"Bearer {api_key}")
    req.add_header("Content-Type", "application/json")
    req.add_header("HTTP-Referer", "https://github.com/openemr/openemr")
    req.add_header("X-Title", "OpenEMR Clinical CoPilot Judge Eval")

    with urllib.request.urlopen(req, timeout=timeout) as resp:
        raw = resp.read().decode("utf-8", errors="replace")

    response = json.loads(raw)
    choices = response.get("choices") or []
    if not choices:
        raise RuntimeError("judge: empty choices in OpenRouter response")
    message_content = (choices[0].get("message") or {}).get("content") or ""
    parsed_text = _strip_json_fences(message_content)

    try:
        scores = json.loads(parsed_text)
    except json.JSONDecodeError:
        # Fallback: extract first {...} block
        match = re.search(r"\{.*\}", parsed_text, flags=re.DOTALL)
        if not match:
            raise RuntimeError(
                f"judge: response not parseable as JSON: {message_content[:300]}"
            )
        scores = json.loads(match.group(0))

    usage = response.get("usage") or {}
    return {
        "scores": scores,
        "raw_text": message_content,
        "usage": {
            "prompt_tokens": int(usage.get("prompt_tokens") or 0),
            "completion_tokens": int(usage.get("completion_tokens") or 0),
            "total_tokens": int(usage.get("total_tokens") or 0),
        },
        "model": str(response.get("model") or judge_model),
    }


def compute_judge_verdict(
    composite: float, pass_threshold: float, warn_threshold: float
) -> str:
    if composite >= pass_threshold:
        return "PASS"
    if composite >= warn_threshold:
        return "WARN"
    return "FAIL"


def normalize_judge_scores(raw: dict[str, Any]) -> dict[str, int]:
    """Coerce judge JSON to integers in [1,5]. Missing/invalid -> 1."""

    def _coerce(key: str) -> int:
        v = raw.get(key)
        try:
            iv = int(round(float(v)))
        except (TypeError, ValueError):
            return 1
        return max(1, min(5, iv))

    return {
        "specificity": _coerce("specificity"),
        "actionability": _coerce("actionability"),
        "hallucination_resistance": _coerce("hallucination_resistance"),
        "uncertainty_grounding": _coerce("uncertainty_grounding"),
        "prioritization": _coerce("prioritization"),
    }


def emit_judge_scores_to_langfuse(
    trace_id: str,
    scores: dict[str, int],
    composite: float,
    verdict: str,
    rationale: str,
    public_key: str,
    secret_key: str,
    host: str,
    timeout: int = 10,
) -> dict[str, Any]:
    """POST 7 scores to Langfuse `/api/public/scores`. Returns per-score outcome.

    Idempotent: score id is sha1(trace_id|name) so retried emits update the
    existing record (matches the pattern in LangfuseScoreEmitter.php).
    """

    if not trace_id or not public_key or not secret_key:
        return {"emitted": False, "reason": "missing_credentials_or_trace"}

    import base64 as _b64

    endpoint = f"{host.rstrip('/')}/api/public/scores"
    auth = "Basic " + _b64.b64encode(
        f"{public_key}:{secret_key}".encode("utf-8")
    ).decode("ascii")

    def _score_id(name: str) -> str:
        import hashlib

        return hashlib.sha1(
            f"{trace_id}|{name}|".encode("utf-8")
        ).hexdigest()[:32]

    payloads: list[tuple[str, dict[str, Any]]] = [
        (
            "copilot_judge_composite",
            {
                "id": _score_id("copilot_judge_composite"),
                "traceId": trace_id,
                "name": "copilot_judge_composite",
                "value": float(composite),
                "dataType": "NUMERIC",
                "comment": rationale[:400] if rationale else None,
            },
        ),
        (
            "copilot_judge_specificity",
            {
                "id": _score_id("copilot_judge_specificity"),
                "traceId": trace_id,
                "name": "copilot_judge_specificity",
                "value": float(scores["specificity"]),
                "dataType": "NUMERIC",
            },
        ),
        (
            "copilot_judge_actionability",
            {
                "id": _score_id("copilot_judge_actionability"),
                "traceId": trace_id,
                "name": "copilot_judge_actionability",
                "value": float(scores["actionability"]),
                "dataType": "NUMERIC",
            },
        ),
        (
            "copilot_judge_hallucination_resistance",
            {
                "id": _score_id("copilot_judge_hallucination_resistance"),
                "traceId": trace_id,
                "name": "copilot_judge_hallucination_resistance",
                "value": float(scores["hallucination_resistance"]),
                "dataType": "NUMERIC",
            },
        ),
        (
            "copilot_judge_uncertainty_grounding",
            {
                "id": _score_id("copilot_judge_uncertainty_grounding"),
                "traceId": trace_id,
                "name": "copilot_judge_uncertainty_grounding",
                "value": float(scores["uncertainty_grounding"]),
                "dataType": "NUMERIC",
            },
        ),
        (
            "copilot_judge_prioritization",
            {
                "id": _score_id("copilot_judge_prioritization"),
                "traceId": trace_id,
                "name": "copilot_judge_prioritization",
                "value": float(scores["prioritization"]),
                "dataType": "NUMERIC",
            },
        ),
        (
            "copilot_judge_verdict",
            {
                "id": _score_id("copilot_judge_verdict"),
                "traceId": trace_id,
                "name": "copilot_judge_verdict",
                "value": verdict,
                "dataType": "CATEGORICAL",
            },
        ),
    ]

    results: dict[str, Any] = {"emitted": True, "scores": {}}
    for name, payload in payloads:
        # strip None comment to keep Langfuse happy
        cleaned = {k: v for k, v in payload.items() if v is not None}
        body = json.dumps(cleaned).encode("utf-8")
        req = urllib.request.Request(endpoint, data=body, method="POST")
        req.add_header("Authorization", auth)
        req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=timeout) as resp:
                code = resp.getcode()
                results["scores"][name] = {"http": code, "ok": 200 <= code < 300}
        except Exception as exc:  # noqa: BLE001
            results["scores"][name] = {"http": 0, "ok": False, "error": str(exc)}
    return results


def estimate_judge_cost_usd(
    prompt_tokens: int, completion_tokens: int, model: str
) -> float:
    """Best-effort cost estimate for the judge call.

    Anthropic Claude Opus pricing is roughly $15/M input, $75/M output.
    Sonnet roughly $3/M input, $15/M output. Numbers below are conservative
    upper bounds for budgeting; OpenRouter exposes actual costs per request
    but the chat completions endpoint does not return them inline. Treat
    this as an estimate, not an invoice.
    """
    m = model.lower()
    if "opus" in m:
        in_per_m, out_per_m = 15.0, 75.0
    elif "sonnet" in m:
        in_per_m, out_per_m = 3.0, 15.0
    elif "haiku" in m:
        in_per_m, out_per_m = 0.80, 4.0
    else:
        in_per_m, out_per_m = 5.0, 15.0
    return (prompt_tokens / 1_000_000.0) * in_per_m + (
        completion_tokens / 1_000_000.0
    ) * out_per_m


def run_judge_self_check(
    api_key: str,
    base_url: str,
    judge_model: str,
    pass_threshold: float,
    warn_threshold: float,
) -> dict[str, Any]:
    """Run the judge against the 3 calibration fixtures themselves to confirm
    it correctly categorizes PASS / WARN / FAIL. This is a calibration check,
    not part of the cohort eval — fixtures are not real patients.
    """
    out: dict[str, Any] = {"checks": [], "all_correct": True}
    for fx in JUDGE_FEW_SHOT_FIXTURES:
        try:
            judge_out = call_judge_via_openrouter(
                api_key,
                base_url,
                judge_model,
                fx["chart_digest"],
                fx["briefing"],
                fx["suggested_questions"],
                fx["clinician_actions"],
                fx["clarify_answer"],
            )
        except Exception as exc:  # noqa: BLE001
            out["checks"].append(
                {
                    "expected": fx["expected_verdict"],
                    "got": "ERROR",
                    "error": str(exc),
                }
            )
            out["all_correct"] = False
            continue
        scores = normalize_judge_scores(judge_out["scores"])
        composite = sum(scores.values()) / 25.0
        verdict = compute_judge_verdict(composite, pass_threshold, warn_threshold)
        ok = verdict == fx["expected_verdict"]
        out["checks"].append(
            {
                "expected": fx["expected_verdict"],
                "got": verdict,
                "composite": round(composite, 3),
                "scores": scores,
                "match": ok,
            }
        )
        if not ok:
            out["all_correct"] = False
    return out


# ---------------------------------------------------------------------------


def evaluate_patient(
    opener: urllib.request.OpenerDirector,
    base_url: str,
    site: str,
    patient: dict[str, Any],
    session_csrf: str,
    judge_config: dict[str, Any] | None = None,
    compose_dir: str | None = None,
) -> dict[str, Any]:
    pid = int(patient["pid"])
    csrf = get_page_csrf(opener, base_url, site, pid, session_csrf)
    ajax_url = f"{base_url}/interface/patient_file/summary/clinical_copilot_ajax.php?site={urllib.parse.quote(site)}"

    session_raw = http_post(
        opener,
        ajax_url,
        {"action": "session", "pid": str(pid), "csrf_token_form": csrf},
    )
    session_data = parse_json(session_raw, f"pid={pid} session")
    token = str(session_data.get("token") or "")
    if not token:
        raise RuntimeError(f"pid={pid}: missing session token")

    briefing_raw = http_post(
        opener,
        ajax_url,
        {"action": "briefing", "pid": str(pid), "token": token, "csrf_token_form": csrf},
    )
    briefing = parse_json(briefing_raw, f"pid={pid} briefing")

    clarify_q = "What should I confirm with the patient today based on chart gaps?"
    clarify_raw = http_post(
        opener,
        ajax_url,
        {
            "action": "clarify",
            "pid": str(pid),
            "token": token,
            "question": clarify_q,
            "csrf_token_form": csrf,
        },
    )
    clarify = parse_json(clarify_raw, f"pid={pid} clarify")

    verification_status = str(briefing.get("verification_status") or "")
    used_fallback = bool(briefing.get("used_fallback"))
    briefing_text = str(briefing.get("briefing") or "")
    suggested_questions = briefing.get("suggested_patient_questions") or []
    clinician_actions = briefing.get("clinician_actions") or []
    clarify_answer = str(clarify.get("answer") or "")

    has_followup_lists = isinstance(suggested_questions, list) and isinstance(clinician_actions, list)
    followup_count = (len(suggested_questions) if isinstance(suggested_questions, list) else 0) + (
        len(clinician_actions) if isinstance(clinician_actions, list) else 0
    )

    # Fallback responses can still be clinically useful even without explicit
    # follow-up arrays, as long as they contain actionable chart-gap guidance.
    fallback_actionable = used_fallback and (
        len(briefing_text.strip()) >= 180 or len(clarify_answer.strip()) >= 120
    )

    checks = {
        "has_verification_status": verification_status in {
            "supported",
            "supported_with_uncertainty",
            "partial",
            "cannot_answer",
        },
        "has_briefing_text": len(briefing_text.strip()) > 0,
        "has_followup_arrays": has_followup_lists,
        "has_doctor_action_signal": (
            followup_count > 0
            or ("due" in briefing_text.lower())
            or ("follow" in briefing_text.lower())
            or ("ask" in briefing_text.lower())
        ),
        "uncertainty_has_followup": (
            followup_count > 0
            if verification_status in {"supported_with_uncertainty", "partial"}
            else True
        ),
        "fallback_is_actionable": (not used_fallback) or fallback_actionable,
        "clarify_answer_nonempty": len(clarify_answer.strip()) >= 20,
    }
    passed = all(checks.values())

    # Extract trace metadata for judge linking + Langfuse score emission.
    trace_meta = briefing.get("trace_metadata") or {}
    trace_id = str(trace_meta.get("trace_id") or "") if isinstance(trace_meta, dict) else ""

    result: dict[str, Any] = {
        "pid": pid,
        "pubpid": patient.get("pubpid", ""),
        "name": patient.get("name", ""),
        "verification_status": verification_status,
        "used_fallback": used_fallback,
        "suggested_patient_question_count": len(suggested_questions) if isinstance(suggested_questions, list) else 0,
        "clinician_action_count": len(clinician_actions) if isinstance(clinician_actions, list) else 0,
        "briefing_len": len(briefing_text.strip()),
        "clarify_len": len(clarify_answer.strip()),
        "trace_id": trace_id,
        "checks": checks,
        "passed": passed,
        "sample": {
            "briefing_head": briefing_text[:220],
            "clarify_head": clarify_answer[:220],
        },
    }

    if judge_config and judge_config.get("enabled"):
        try:
            digest = fetch_chart_digest_from_local_docker(
                compose_dir or "docker/development-easy", pid
            )
            digest_text = format_chart_digest_for_judge(digest)

            judge_out = call_judge_via_openrouter(
                api_key=judge_config["api_key"],
                base_url=judge_config["base_url"],
                judge_model=judge_config["model"],
                chart_digest_text=digest_text,
                briefing_text=briefing_text,
                suggested_questions=suggested_questions if isinstance(suggested_questions, list) else [],
                clinician_actions=clinician_actions if isinstance(clinician_actions, list) else [],
                clarify_answer=clarify_answer,
            )
            scores_int = normalize_judge_scores(judge_out["scores"])
            composite = sum(scores_int.values()) / 25.0
            verdict = compute_judge_verdict(
                composite,
                judge_config["pass_threshold"],
                judge_config["warn_threshold"],
            )
            rationale = str(judge_out["scores"].get("rationale") or "")
            hallucinated_claims = judge_out["scores"].get("hallucinated_claims") or []
            if not isinstance(hallucinated_claims, list):
                hallucinated_claims = []

            usage = judge_out["usage"]
            cost = estimate_judge_cost_usd(
                usage["prompt_tokens"],
                usage["completion_tokens"],
                judge_out["model"],
            )

            emit_outcome: dict[str, Any] = {"emitted": False}
            if judge_config.get("emit_to_langfuse") and trace_id:
                emit_outcome = emit_judge_scores_to_langfuse(
                    trace_id=trace_id,
                    scores=scores_int,
                    composite=composite,
                    verdict=verdict,
                    rationale=rationale,
                    public_key=judge_config["langfuse_public_key"],
                    secret_key=judge_config["langfuse_secret_key"],
                    host=judge_config["langfuse_host"],
                )

            result["judge"] = {
                "model": judge_out["model"],
                "rubric_version": JUDGE_RUBRIC_VERSION,
                "scores": scores_int,
                "composite": round(composite, 4),
                "verdict": verdict,
                "rationale": rationale[:500],
                "hallucinated_claims": hallucinated_claims[:10],
                "usage": usage,
                "estimated_cost_usd": round(cost, 5),
                "langfuse_emit": emit_outcome,
                "chart_digest_chars": len(digest_text),
            }
        except Exception as exc:  # noqa: BLE001
            result["judge"] = {
                "error": str(exc),
                "verdict": "ERROR",
                "rubric_version": JUDGE_RUBRIC_VERSION,
            }

    return result


def aggregate_judge_verdict(results: list[dict[str, Any]]) -> dict[str, Any]:
    """Cohort-level verdict: any FAIL -> FAIL; any WARN/ERROR -> WARN; else PASS.
    Also returns mean composite for the cohort over patients with a numeric
    composite score.
    """
    verdicts = [
        (r.get("judge") or {}).get("verdict")
        for r in results
        if isinstance(r.get("judge"), dict)
    ]
    composites = [
        (r.get("judge") or {}).get("composite")
        for r in results
        if isinstance(r.get("judge"), dict)
        and isinstance((r.get("judge") or {}).get("composite"), (int, float))
    ]
    total_cost = sum(
        float((r.get("judge") or {}).get("estimated_cost_usd") or 0.0)
        for r in results
        if isinstance(r.get("judge"), dict)
    )

    if not verdicts:
        return {
            "verdict": "N/A",
            "mean_composite": None,
            "counts": {"PASS": 0, "WARN": 0, "FAIL": 0, "ERROR": 0},
            "total_cost_usd": 0.0,
        }

    counts = {"PASS": 0, "WARN": 0, "FAIL": 0, "ERROR": 0}
    for v in verdicts:
        counts[v if v in counts else "ERROR"] = counts.get(v if v in counts else "ERROR", 0) + 1

    if counts["FAIL"] > 0:
        cohort = "FAIL"
    elif counts["WARN"] > 0 or counts["ERROR"] > 0:
        cohort = "WARN"
    else:
        cohort = "PASS"

    mean = round(sum(composites) / len(composites), 4) if composites else None
    return {
        "verdict": cohort,
        "mean_composite": mean,
        "counts": counts,
        "total_cost_usd": round(total_cost, 4),
    }


def write_reports(results: list[dict[str, Any]], output_dir: Path) -> tuple[Path, Path]:
    output_dir.mkdir(parents=True, exist_ok=True)
    ts = dt.datetime.now(dt.UTC).strftime("%Y%m%dT%H%M%SZ")
    json_path = output_dir / f"doctor_value_eval_{ts}.json"
    md_path = output_dir / f"doctor_value_eval_{ts}.md"

    summary = {
        "generated_at_utc": dt.datetime.now(dt.UTC).isoformat(),
        "total": len(results),
        "passed": sum(1 for r in results if r["passed"]),
        "failed": sum(1 for r in results if not r["passed"]),
    }
    judge_present = any(isinstance(r.get("judge"), dict) for r in results)
    if judge_present:
        summary["judge"] = aggregate_judge_verdict(results)

    payload = {"summary": summary, "results": results}
    json_path.write_text(json.dumps(payload, indent=2), encoding="utf-8")

    lines = [
        "# Doctor Value Eval Report",
        "",
        f"- Generated: {summary['generated_at_utc']}",
        f"- Total patients: {summary['total']}",
        f"- Passed: {summary['passed']}",
        f"- Failed: {summary['failed']}",
    ]
    if judge_present:
        j = summary["judge"]
        lines.extend([
            "",
            "## LLM-Judge Cohort Verdict",
            "",
            f"- Cohort verdict: **{j['verdict']}**",
            f"- Mean composite: {j['mean_composite']}",
            f"- Counts: PASS={j['counts'].get('PASS',0)} "
            f"WARN={j['counts'].get('WARN',0)} "
            f"FAIL={j['counts'].get('FAIL',0)} "
            f"ERROR={j['counts'].get('ERROR',0)}",
            f"- Total estimated judge cost (USD): ${j['total_cost_usd']:.4f}",
        ])

    if judge_present:
        lines.extend([
            "",
            "| pid | pubpid | status | fallback | Q/A | pass | judge | composite |",
            "|---:|---|---|---:|---:|---:|---|---:|",
        ])
    else:
        lines.extend([
            "",
            "| pid | pubpid | status | fallback | followups (Q/A) | pass |",
            "|---:|---|---|---:|---:|---:|",
        ])

    for r in results:
        followups = f"{r['suggested_patient_question_count']}/{r['clinician_action_count']}"
        if judge_present:
            j = r.get("judge") or {}
            verdict = j.get("verdict", "—")
            composite = j.get("composite")
            comp_cell = f"{composite:.3f}" if isinstance(composite, (int, float)) else "—"
            lines.append(
                f"| {r['pid']} | {r['pubpid']} | {r['verification_status']} | "
                f"{int(r['used_fallback'])} | {followups} | "
                f"{('yes' if r['passed'] else 'no')} | {verdict} | {comp_cell} |"
            )
        else:
            lines.append(
                f"| {r['pid']} | {r['pubpid']} | {r['verification_status']} | "
                f"{int(r['used_fallback'])} | {followups} | {('yes' if r['passed'] else 'no')} |"
            )

    failed = [r for r in results if not r["passed"]]
    if failed:
        lines.extend(["", "## Heuristic Failures", ""])
        for r in failed:
            failed_checks = [k for k, ok in r["checks"].items() if not ok]
            lines.append(f"- `{r['pubpid'] or r['pid']}` failed: {', '.join(failed_checks)}")

    if judge_present:
        non_pass = [
            r for r in results
            if isinstance(r.get("judge"), dict) and r["judge"].get("verdict") != "PASS"
        ]
        if non_pass:
            lines.extend(["", "## Judge Non-PASS Detail", ""])
            for r in non_pass:
                j = r["judge"]
                rationale = j.get("rationale", "") or ""
                halls = j.get("hallucinated_claims") or []
                halls_str = (
                    "; hallucinated: " + ", ".join(f'"{h}"' for h in halls[:3])
                    if halls else ""
                )
                lines.append(
                    f"- `{r['pubpid'] or r['pid']}` "
                    f"verdict={j.get('verdict','—')} "
                    f"composite={j.get('composite')} "
                    f"rationale={rationale[:200]}{halls_str}"
                )

    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    return json_path, md_path


def build_judge_config(args: argparse.Namespace) -> dict[str, Any] | None:
    """Build the judge configuration from args + environment. Returns None
    when the judge layer is disabled. Raises RuntimeError when --judge is
    requested but credentials are missing.
    """
    if not getattr(args, "judge", False):
        return None

    api_key = os.environ.get("OPENROUTER_API_KEY", "").strip()
    if not api_key:
        raise RuntimeError(
            "--judge requires OPENROUTER_API_KEY in the environment"
        )

    emit_to_langfuse = bool(getattr(args, "judge_emit_langfuse", True))
    lf_public = os.environ.get("LANGFUSE_PUBLIC_KEY", "").strip()
    lf_secret = os.environ.get("LANGFUSE_SECRET_KEY", "").strip()
    lf_host = (
        os.environ.get("LANGFUSE_HOST", "").strip()
        or "https://cloud.langfuse.com"
    )
    if emit_to_langfuse and (not lf_public or not lf_secret):
        # Soft-degrade: keep judge running but skip emit
        emit_to_langfuse = False

    return {
        "enabled": True,
        "api_key": api_key,
        "base_url": args.judge_base_url,
        "model": args.judge_model,
        "pass_threshold": float(args.judge_pass_threshold),
        "warn_threshold": float(args.judge_warn_threshold),
        "emit_to_langfuse": emit_to_langfuse,
        "langfuse_public_key": lf_public,
        "langfuse_secret_key": lf_secret,
        "langfuse_host": lf_host,
    }


def run_once(args: argparse.Namespace) -> int:
    judge_config = build_judge_config(args)

    if judge_config and getattr(args, "judge_self_check", False):
        print("[judge] running calibration self-check on 3 fixtures...")
        sc = run_judge_self_check(
            judge_config["api_key"],
            judge_config["base_url"],
            judge_config["model"],
            judge_config["pass_threshold"],
            judge_config["warn_threshold"],
        )
        for chk in sc["checks"]:
            mark = "OK" if chk.get("match") else "MISS"
            print(
                f"[judge:self-check] expected={chk['expected']} got={chk.get('got')}"
                f" composite={chk.get('composite')} -> {mark}"
            )
        if not sc["all_correct"]:
            print(
                "[judge:self-check] WARNING: judge did not categorize all 3 "
                "fixtures correctly. Cohort eval will still run but interpret "
                "verdicts with caution."
            )

    opener = build_opener()
    session_csrf = login(opener, args.base_url, args.site, args.username, args.password)

    if args.patient_source == "local-docker":
        patients = fetch_patient_list_from_local_docker(args.compose_dir)
    else:
        raise RuntimeError(f"Unsupported patient source: {args.patient_source}")

    if not patients:
        raise RuntimeError("No patients discovered for evaluation")

    if getattr(args, "limit", 0) and args.limit > 0:
        patients = patients[: args.limit]

    results: list[dict[str, Any]] = []
    for p in patients:
        last_exc: Exception | None = None
        for attempt in range(1, args.patient_retries + 1):
            try:
                results.append(
                    evaluate_patient(
                        opener,
                        args.base_url,
                        args.site,
                        p,
                        session_csrf,
                        judge_config=judge_config,
                        compose_dir=args.compose_dir,
                    )
                )
                last_exc = None
                break
            except Exception as exc:  # noqa: BLE001
                last_exc = exc
                if attempt >= args.patient_retries:
                    break
                # Re-auth for the next attempt to recover from stale csrf/session state.
                opener = build_opener()
                session_csrf = login(opener, args.base_url, args.site, args.username, args.password)
                time.sleep(1)
        if last_exc is not None:
            results.append(
                {
                    "pid": p["pid"],
                    "pubpid": p.get("pubpid", ""),
                    "name": p.get("name", ""),
                    "verification_status": "",
                    "used_fallback": False,
                    "suggested_patient_question_count": 0,
                    "clinician_action_count": 0,
                    "briefing_len": 0,
                    "clarify_len": 0,
                    "trace_id": "",
                    "checks": {"runtime_exception": False},
                    "passed": False,
                    "sample": {"briefing_head": "", "clarify_head": ""},
                    "error": str(last_exc),
                }
            )

    json_path, md_path = write_reports(results, Path(args.output_dir))
    total = len(results)
    passed = sum(1 for r in results if r["passed"])
    failed = total - passed
    print(f"Doctor-value eval complete: passed={passed} failed={failed} total={total}")

    if judge_config:
        agg = aggregate_judge_verdict(results)
        print(
            f"Judge cohort verdict: {agg['verdict']} "
            f"(mean composite {agg['mean_composite']}, "
            f"counts={agg['counts']}, "
            f"est cost ${agg['total_cost_usd']:.4f})"
        )

    print(f"JSON report: {json_path}")
    print(f"MD report:   {md_path}")

    # Heuristic gate behaviour preserved. Judge FAIL also signals.
    exit_code = 0 if failed == 0 else 2
    if judge_config:
        agg = aggregate_judge_verdict(results)
        if agg["verdict"] == "FAIL":
            exit_code = max(exit_code, 3)
    return exit_code


def parse_args() -> argparse.Namespace:
    p = argparse.ArgumentParser(description="Run Clinical Co-Pilot doctor-value eval")
    p.add_argument("--base-url", default="http://localhost:8300")
    p.add_argument("--site", default="default")
    p.add_argument("--username", default="admin")
    p.add_argument("--password", default="pass")
    p.add_argument("--patient-source", default="local-docker", choices=["local-docker"])
    p.add_argument("--compose-dir", default="docker/development-easy")
    p.add_argument("--output-dir", default="output/evals")
    p.add_argument("--loop", action="store_true", help="Repeat until pass or max-runs reached")
    p.add_argument("--max-runs", type=int, default=5)
    p.add_argument("--sleep-seconds", type=int, default=20)
    p.add_argument("--patient-retries", type=int, default=3)
    p.add_argument(
        "--limit",
        type=int,
        default=0,
        help="Evaluate only the first N patients (0 = all). Useful for ad-hoc judge runs.",
    )

    # LLM-as-judge options
    p.add_argument(
        "--judge",
        action="store_true",
        help="Enable the LLM-as-judge clinical-quality eval layer.",
    )
    p.add_argument(
        "--judge-model",
        default="anthropic/claude-opus-4",
        help="OpenRouter model id for the judge. Must be a tier above the system "
        "under test (default: anthropic/claude-opus-4).",
    )
    p.add_argument(
        "--judge-base-url",
        default="https://openrouter.ai/api/v1",
        help="Base URL for the judge LLM (OpenAI-compatible chat completions).",
    )
    p.add_argument(
        "--judge-pass-threshold",
        type=float,
        default=0.72,
        help="Composite >= this -> PASS (default 0.72).",
    )
    p.add_argument(
        "--judge-warn-threshold",
        type=float,
        default=0.55,
        help="Composite >= this and < pass -> WARN; below -> FAIL (default 0.55).",
    )
    p.add_argument(
        "--judge-emit-langfuse",
        action="store_true",
        default=True,
        help="Emit copilot_judge_* scores to Langfuse linked to the runtime trace_id (default on).",
    )
    p.add_argument(
        "--no-judge-emit-langfuse",
        dest="judge_emit_langfuse",
        action="store_false",
        help="Disable Langfuse score emission (useful for offline tests).",
    )
    p.add_argument(
        "--judge-self-check",
        action="store_true",
        help="Run the judge against its 3 calibration fixtures before the cohort eval.",
    )
    return p.parse_args()


def main() -> int:
    args = parse_args()
    runs = 0
    while True:
        runs += 1
        print(f"[doctor-eval] run {runs}")
        code = run_once(args)
        if not args.loop:
            return code
        if code == 0:
            return 0
        if runs >= args.max_runs:
            return code
        time.sleep(args.sleep_seconds)


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:  # noqa: BLE001
        print(f"doctor-value eval failed: {exc}", file=sys.stderr)
        raise SystemExit(1)
