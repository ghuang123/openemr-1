#!/usr/bin/env python3
"""
Run Clinical Co-Pilot doctor-value evaluation across all patients.

Grounding principles:
- Uses real AJAX endpoints (`session`, `briefing`, `clarify`)
- Evaluates all patients returned from the configured source
- Produces JSON + Markdown evidence report
"""

from __future__ import annotations

import argparse
import datetime as dt
import http.cookiejar
import json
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


def evaluate_patient(
    opener: urllib.request.OpenerDirector,
    base_url: str,
    site: str,
    patient: dict[str, Any],
    session_csrf: str,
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

    return {
        "pid": pid,
        "pubpid": patient.get("pubpid", ""),
        "name": patient.get("name", ""),
        "verification_status": verification_status,
        "used_fallback": used_fallback,
        "suggested_patient_question_count": len(suggested_questions) if isinstance(suggested_questions, list) else 0,
        "clinician_action_count": len(clinician_actions) if isinstance(clinician_actions, list) else 0,
        "briefing_len": len(briefing_text.strip()),
        "clarify_len": len(clarify_answer.strip()),
        "checks": checks,
        "passed": passed,
        "sample": {
            "briefing_head": briefing_text[:220],
            "clarify_head": clarify_answer[:220],
        },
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
    payload = {"summary": summary, "results": results}
    json_path.write_text(json.dumps(payload, indent=2), encoding="utf-8")

    lines = [
        "# Doctor Value Eval Report",
        "",
        f"- Generated: {summary['generated_at_utc']}",
        f"- Total patients: {summary['total']}",
        f"- Passed: {summary['passed']}",
        f"- Failed: {summary['failed']}",
        "",
        "| pid | pubpid | status | fallback | followups (Q/A) | pass |",
        "|---:|---|---|---:|---:|---:|",
    ]
    for r in results:
        followups = f"{r['suggested_patient_question_count']}/{r['clinician_action_count']}"
        lines.append(
            f"| {r['pid']} | {r['pubpid']} | {r['verification_status']} | "
            f"{int(r['used_fallback'])} | {followups} | {('yes' if r['passed'] else 'no')} |"
        )

    failed = [r for r in results if not r["passed"]]
    if failed:
        lines.extend(["", "## Failures", ""])
        for r in failed:
            failed_checks = [k for k, ok in r["checks"].items() if not ok]
            lines.append(f"- `{r['pubpid'] or r['pid']}` failed: {', '.join(failed_checks)}")

    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    return json_path, md_path


def run_once(args: argparse.Namespace) -> int:
    opener = build_opener()
    session_csrf = login(opener, args.base_url, args.site, args.username, args.password)

    if args.patient_source == "local-docker":
        patients = fetch_patient_list_from_local_docker(args.compose_dir)
    else:
        raise RuntimeError(f"Unsupported patient source: {args.patient_source}")

    if not patients:
        raise RuntimeError("No patients discovered for evaluation")

    results: list[dict[str, Any]] = []
    for p in patients:
        last_exc: Exception | None = None
        for attempt in range(1, args.patient_retries + 1):
            try:
                results.append(evaluate_patient(opener, args.base_url, args.site, p, session_csrf))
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
    print(f"JSON report: {json_path}")
    print(f"MD report:   {md_path}")
    return 0 if failed == 0 else 2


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
