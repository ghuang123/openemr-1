#!/usr/bin/env python3
"""
Export literal Clinical Co-Pilot briefings for every discovered patient.

Uses the same authenticated AJAX path as the panel:
- session
- briefing
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import time
from pathlib import Path
from typing import Any

import doctor_value_eval as evalmod


def export_patient_brief(
    opener: Any,
    base_url: str,
    site: str,
    patient: dict[str, Any],
    session_csrf: str,
) -> dict[str, Any]:
    pid = int(patient["pid"])
    csrf = evalmod.get_page_csrf(opener, base_url, site, pid, session_csrf)
    ajax_url = f"{base_url}/interface/patient_file/summary/clinical_copilot_ajax.php?site={site}"

    session_raw = evalmod.http_post(
        opener,
        ajax_url,
        {"action": "session", "pid": str(pid), "csrf_token_form": csrf},
        timeout=25,
    )
    session_data = evalmod.parse_json(session_raw, f"pid={pid} session")
    token = str(session_data.get("token") or "")
    if not token:
        raise RuntimeError(f"pid={pid}: missing session token")

    briefing_raw = evalmod.http_post(
        opener,
        ajax_url,
        {"action": "briefing", "pid": str(pid), "token": token, "csrf_token_form": csrf},
        timeout=25,
    )
    briefing = evalmod.parse_json(briefing_raw, f"pid={pid} briefing")

    return {
        "pid": pid,
        "pubpid": patient.get("pubpid", ""),
        "name": patient.get("name", ""),
        "success": True,
        "verification_status": str(briefing.get("verification_status") or ""),
        "used_fallback": bool(briefing.get("used_fallback")),
        "prompt_version": str(briefing.get("prompt_version") or ""),
        "confidence_signal": briefing.get("confidence_signal") or {},
        "trace_metadata": briefing.get("trace_metadata") or {},
        "suggested_patient_questions": briefing.get("suggested_patient_questions") or [],
        "clinician_actions": briefing.get("clinician_actions") or [],
        "briefing": str(briefing.get("briefing") or ""),
    }


def write_report(results: list[dict[str, Any]], output_dir: Path) -> tuple[Path, Path]:
    output_dir.mkdir(parents=True, exist_ok=True)
    ts = dt.datetime.now(dt.UTC).strftime("%Y%m%dT%H%M%SZ")
    json_path = output_dir / f"clinical_briefs_export_{ts}.json"
    md_path = output_dir / f"clinical_briefs_export_{ts}.md"

    summary = {
        "generated_at_utc": dt.datetime.now(dt.UTC).isoformat(),
        "total": len(results),
        "success": sum(1 for r in results if r.get("success")),
        "failed": sum(1 for r in results if not r.get("success")),
        "total_input_tokens": sum(int((r.get("trace_metadata") or {}).get("input_tokens", 0) or 0) for r in results),
        "total_output_tokens": sum(int((r.get("trace_metadata") or {}).get("output_tokens", 0) or 0) for r in results),
    }
    payload = {"summary": summary, "results": results}
    json_path.write_text(json.dumps(payload, indent=2), encoding="utf-8")

    lines = [
        "# Clinical Brief Export",
        "",
        f"- Generated: {summary['generated_at_utc']}",
        f"- Total patients: {summary['total']}",
        f"- Success: {summary['success']}",
        f"- Failed: {summary['failed']}",
        f"- Total input tokens: {summary['total_input_tokens']}",
        f"- Total output tokens: {summary['total_output_tokens']}",
        "",
    ]
    for r in results:
        lines.extend(
            [
                f"## pid {r.get('pid')} ({r.get('pubpid')}) — {r.get('name', '')}",
                "",
                f"- success: {'yes' if r.get('success') else 'no'}",
                f"- verification_status: {r.get('verification_status', '')}",
                f"- used_fallback: {'yes' if r.get('used_fallback') else 'no'}",
                f"- model_id: {(r.get('trace_metadata') or {}).get('model_id', '')}",
                f"- input_tokens: {(r.get('trace_metadata') or {}).get('input_tokens', 0)}",
                f"- output_tokens: {(r.get('trace_metadata') or {}).get('output_tokens', 0)}",
                "",
            ]
        )
        if r.get("error"):
            lines.append(f"- error: {r['error']}")
            lines.append("")
            continue
        lines.extend(
            [
                "```text",
                r.get("briefing", ""),
                "```",
                "",
            ]
        )

    md_path.write_text("\n".join(lines) + "\n", encoding="utf-8")
    return json_path, md_path


def main() -> int:
    p = argparse.ArgumentParser(description="Export literal co-pilot briefings for all patients")
    p.add_argument("--base-url", default="http://localhost:8300")
    p.add_argument("--site", default="default")
    p.add_argument("--username", default="admin")
    p.add_argument("--password", default="pass")
    p.add_argument("--compose-dir", default="docker/development-easy")
    p.add_argument("--output-dir", default="output/evals")
    args = p.parse_args()

    patients = evalmod.fetch_patient_list_from_local_docker(args.compose_dir)
    if not patients:
        raise RuntimeError("No patients discovered")

    results: list[dict[str, Any]] = []
    for patient in patients:
        last_error = ""
        for attempt in range(1, 4):
            opener = evalmod.build_opener()
            session_csrf = evalmod.login(opener, args.base_url, args.site, args.username, args.password)
            try:
                result = export_patient_brief(opener, args.base_url, args.site, patient, session_csrf)
                result["attempt"] = attempt
                results.append(result)
                last_error = ""
                break
            except Exception as exc:  # noqa: BLE001
                last_error = str(exc)
                if attempt < 3:
                    time.sleep(1.0)
                    continue
                results.append(
                    {
                        "pid": patient["pid"],
                        "pubpid": patient.get("pubpid", ""),
                        "name": patient.get("name", ""),
                        "success": False,
                        "verification_status": "",
                        "used_fallback": False,
                        "trace_metadata": {},
                        "briefing": "",
                        "error": last_error,
                        "attempt": attempt,
                    }
                )

    json_path, md_path = write_report(results, Path(args.output_dir))
    print(f"Export complete: success={sum(1 for r in results if r.get('success'))} failed={sum(1 for r in results if not r.get('success'))}")
    print(f"JSON: {json_path}")
    print(f"MD:   {md_path}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
