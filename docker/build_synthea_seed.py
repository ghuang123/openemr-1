#!/usr/bin/env python3
"""
Synthea CSV → OpenEMR SQL seed generator.

Reads MITRE Synthea sample CSVs, picks 30 random patients, and emits
OpenEMR-shaped INSERTs that match the schema used by docker/copilot-start.sh
golden patient seed.

Output: synthea-seed.sql in this directory.

Decisions:
- Patient pubpid prefixed with `SYN-` so the existing purge logic (which whitelists
  by pubpid) can be extended with a `LIKE 'SYN-%'` clause.
- Synthea natural NULLs are PRESERVED:
    medications.STOP → lists.enddate (often NULL)
    allergies.REACTION1 → lists.reaction (sometimes empty)
  These exercise our verifier's MissingTemporalData and MissingReactionDetail rules.
- One patient gets backdated vitals (>365 days old) to exercise the freshness rule.
- Limits per patient (keeps DB small + demo focused):
    - max 5 medications
    - max 3 allergies
    - max 5 conditions
    - max 3 encounters
    - max 1 vitals (most recent)
- pid is allocated by the caller via MAX(pid)+1; we use placeholder @pid_N variables.
"""
import csv
import random
import sys
from collections import defaultdict

random.seed(20260430)  # deterministic — same 30 patients every run

# Synthea includes SNOMED "findings" that are social determinants of health,
# not clinical conditions. They pollute the medical-problem list and would
# embarrass a clinical demo (e.g. "Has a criminal record") or look weird in
# a briefing (e.g. "Received higher education"). Filter them at seed-gen.
NON_CLINICAL_DESC_KEYWORDS = [
    "education",
    "employment",
    "criminal record",
    "housing",
    "social contact",
    "intimate partner abuse",
    "lack of access",
    "refugee",
    "unemployment",
    "risk activity",
    "reports of violence",
    "victim of",
    "limited social",
    "feels comfortable",
    "feels safe",
    "transport",
    "income below",
    "stress at work",
    "fear of",
]

NON_CLINICAL_ALLERGY_KEYWORDS = [
    "allergic disposition",  # meta-allergy entry; not a specific trigger
]


def is_non_clinical_condition(description):
    desc = (description or "").lower()
    return any(k in desc for k in NON_CLINICAL_DESC_KEYWORDS)


def is_non_clinical_allergy(description):
    desc = (description or "").lower()
    return any(k in desc for k in NON_CLINICAL_ALLERGY_KEYWORDS)


NUM_PATIENTS = 30
MAX_MEDS = 5
MAX_ALLERGIES = 3
MAX_CONDITIONS = 5
MAX_ENCOUNTERS = 3
SYNTHEA_DIR = "/tmp/synthea"
OUTPUT = "/tmp/synthea/synthea-seed.sql"


def sql_str(s):
    """Escape for SQL single-quoted string. Returns NULL for empty/None."""
    if s is None or s == "":
        return "NULL"
    return "'" + str(s).replace("\\", "\\\\").replace("'", "''") + "'"


def date_only(s):
    """Synthea dates are sometimes ISO datetime; OpenEMR wants YYYY-MM-DD."""
    if not s:
        return None
    return s.split("T")[0][:10]


def map_gender(g):
    return {"M": "Male", "F": "Female"}.get(g, "Unknown")


def map_severity(s):
    """Synthea severity values: MILD, MODERATE, SEVERE."""
    if not s:
        return "moderate"
    return s.lower() if s.lower() in ("mild", "moderate", "severe") else "moderate"


def main():
    # ---- Load patients ----
    with open(f"{SYNTHEA_DIR}/patients.csv", encoding="utf-8") as f:
        patients = list(csv.DictReader(f))

    # Filter out deceased, sample 30
    living = [p for p in patients if not p.get("DEATHDATE", "").strip()]
    if len(living) < NUM_PATIENTS:
        print(f"Only {len(living)} living patients available", file=sys.stderr)
        sys.exit(1)
    chosen = random.sample(living, NUM_PATIENTS)
    chosen_ids = {p["Id"] for p in chosen}
    print(f"Selected {len(chosen_ids)} patients from {len(living)} living "
          f"(of {len(patients)} total)", file=sys.stderr)

    # ---- Index related rows by patient id ----
    def index_by_patient(filename, patient_col="PATIENT"):
        idx = defaultdict(list)
        with open(f"{SYNTHEA_DIR}/{filename}", encoding="utf-8") as f:
            for row in csv.DictReader(f):
                pid = row.get(patient_col)
                if pid in chosen_ids:
                    idx[pid].append(row)
        return idx

    medications = index_by_patient("medications.csv")
    allergies = index_by_patient("allergies.csv")
    conditions = index_by_patient("conditions.csv")
    encounters = index_by_patient("encounters.csv")
    observations = index_by_patient("observations.csv")

    # ---- Pick most recent vitals per patient (one row in form_vitals) ----
    def latest_vitals(pid):
        """Build a single vitals snapshot from the most recent observations."""
        obs = observations.get(pid, [])
        if not obs:
            return None
        # Group by encounter, find latest. Pick BP, pulse, weight, height where available.
        by_date = sorted(obs, key=lambda r: r.get("DATE", ""), reverse=True)
        # Snap to a date and gather the values at that date
        latest_date = date_only(by_date[0]["DATE"]) if by_date else None
        if not latest_date:
            return None
        same_day = [r for r in by_date if date_only(r.get("DATE", "")) == latest_date]
        v = {"date": latest_date, "bps": None, "bpd": None, "pulse": None,
             "weight": None, "height": None, "bmi": None}
        for r in same_day:
            code = r.get("CODE", "")
            value = r.get("VALUE", "")
            try:
                fval = float(value)
            except (ValueError, TypeError):
                continue
            if code == "8480-6":  # Systolic BP
                v["bps"] = int(fval)
            elif code == "8462-4":  # Diastolic BP
                v["bpd"] = int(fval)
            elif code == "8867-4":  # Heart rate
                v["pulse"] = int(fval)
            elif code == "29463-7":  # Body weight (kg)
                v["weight"] = round(fval * 2.20462, 1)  # to lbs
            elif code == "8302-2":  # Body height (cm)
                v["height"] = round(fval / 2.54, 1)  # to inches
            elif code == "39156-5":  # BMI
                v["bmi"] = round(fval, 1)
        # Only return if we got at least one BP or pulse value
        if v["bps"] is None and v["pulse"] is None:
            return None
        return v

    # ---- Generate SQL ----
    out = []
    out.append("-- Synthea-derived patient seed for Clinical Co-Pilot demo.")
    out.append("-- Generated by tools/build_synthea_seed.py from MITRE Synthea sample data.")
    out.append("-- License: Apache-2.0 (Synthea data is freely usable).")
    out.append("-- Each patient is a real Synthea-generated record; natural NULLs in")
    out.append("-- medication enddate, allergy reaction, etc. are preserved to exercise")
    out.append("-- the Co-Pilot's verification layer authentically.")
    out.append("")
    out.append("-- Idempotent: skips patients whose pubpid already exists.")
    out.append("")

    for idx, p in enumerate(chosen):
        sid = p["Id"]
        pubpid = f"SYN-{sid[:8].upper()}"
        fname = p.get("FIRST", "Unknown").strip()
        # Strip trailing digit suffix Synthea adds (e.g. "John123")
        fname = "".join(c for c in fname if not c.isdigit()) or "Unknown"
        lname = p.get("LAST", "Unknown").strip()
        lname = "".join(c for c in lname if not c.isdigit()) or "Unknown"
        dob = p.get("BIRTHDATE", "1970-01-01")
        sex = map_gender(p.get("GENDER", "Unknown"))
        street = p.get("ADDRESS", "").strip()
        city = p.get("CITY", "").strip()
        state = p.get("STATE", "").strip()
        zip_code = p.get("ZIP", "").strip()

        out.append(f"-- ====== Patient {idx + 1}/{NUM_PATIENTS}: {fname} {lname} ({pubpid}) ======")
        # OpenEMR's patient_data has AUTO_INCREMENT on `id`, NOT `pid`. `pid` is
        # NOT NULL DEFAULT 0 with a UNIQUE constraint — so we must compute the
        # next pid manually (matches the addPatient closure in copilot-start.sh).
        out.append(f"SET @next_pid := (SELECT COALESCE(MAX(pid), 0) + 1 FROM patient_data WHERE pid > 0);")
        out.append(f"INSERT IGNORE INTO patient_data (pid, pubpid, fname, lname, DOB, sex, "
                   f"street, city, state, postal_code, hipaa_allowemail, hipaa_allowsms, "
                   f"date, uuid)")
        out.append(f"  VALUES (@next_pid, {sql_str(pubpid)}, {sql_str(fname)}, {sql_str(lname)}, "
                   f"{sql_str(dob)}, {sql_str(sex)}, {sql_str(street)}, {sql_str(city)}, "
                   f"{sql_str(state)}, {sql_str(zip_code)}, 'NO', 'NO', NOW(), "
                   f"UNHEX(REPLACE(UUID(), '-', '')));")  # cross-compat MySQL+MariaDB
        out.append(f"SET @pid := (SELECT pid FROM patient_data WHERE pubpid = {sql_str(pubpid)});")
        out.append("")

        # ---- Medications (lists.type='medication') ----
        meds = medications.get(sid, [])[:MAX_MEDS]
        if meds:
            out.append(f"-- {len(meds)} medications")
            for m in meds:
                title = m.get("DESCRIPTION", "").strip()
                begdate = date_only(m.get("START", ""))
                enddate = date_only(m.get("STOP", ""))  # often NULL in Synthea
                if not title:
                    continue
                out.append(f"INSERT IGNORE INTO lists (pid, type, title, begdate, enddate, "
                           f"user, activity, date) "
                           f"VALUES (@pid, 'medication', {sql_str(title)}, "
                           f"{sql_str(begdate)}, {sql_str(enddate)}, 'admin', 1, NOW());")
            out.append("")

        # ---- Allergies (lists.type='allergy') ----
        allergs = [a for a in allergies.get(sid, [])
                   if not is_non_clinical_allergy(a.get("DESCRIPTION", ""))][:MAX_ALLERGIES]
        if allergs:
            out.append(f"-- {len(allergs)} allergies")
            for a in allergs:
                title = a.get("DESCRIPTION", "").strip()
                begdate = date_only(a.get("START", ""))
                reaction = a.get("DESCRIPTION1", "").strip() or a.get("REACTION1", "").strip()
                severity = map_severity(a.get("SEVERITY1", ""))
                if not title:
                    continue
                # `lists.reaction` is NOT NULL DEFAULT ''. Use empty string when
                # Synthea has no reaction documented — EvidenceAssembler.php:219
                # converts '' back to null when building the bundle, so the
                # verifier's MissingReactionDetail rule still fires correctly.
                reaction_sql = sql_str(reaction) if reaction else "''"
                out.append(f"INSERT IGNORE INTO lists (pid, type, title, begdate, reaction, "
                           f"severity_al, user, activity, date) "
                           f"VALUES (@pid, 'allergy', {sql_str(title)}, "
                           f"{sql_str(begdate)}, {reaction_sql}, "
                           f"{sql_str(severity)}, 'admin', 1, NOW());")
            out.append("")

        # ---- Conditions (lists.type='medical_problem') ----
        # Filter out social-determinant "findings" before truncating.
        conds = [c for c in conditions.get(sid, [])
                 if not is_non_clinical_condition(c.get("DESCRIPTION", ""))][:MAX_CONDITIONS]
        if conds:
            out.append(f"-- {len(conds)} medical problems")
            for c in conds:
                title = c.get("DESCRIPTION", "").strip()
                begdate = date_only(c.get("START", ""))
                code = c.get("CODE", "").strip()
                if not title:
                    continue
                out.append(f"INSERT IGNORE INTO lists (pid, type, title, diagnosis, begdate, "
                           f"user, activity, date) "
                           f"VALUES (@pid, 'medical_problem', {sql_str(title)}, "
                           f"{sql_str('SNOMED:' + code if code else '')}, "
                           f"{sql_str(begdate)}, 'admin', 1, NOW());")
            out.append("")

        # ---- Encounters (form_encounter + forms) ----
        encs = sorted(encounters.get(sid, []), key=lambda r: r.get("START", ""), reverse=True)[:MAX_ENCOUNTERS]
        if encs:
            out.append(f"-- {len(encs)} most-recent encounters")
            for e in encs:
                edate = date_only(e.get("START", ""))
                ereason = e.get("DESCRIPTION", "").strip() or e.get("REASONDESCRIPTION", "").strip() or "Visit"
                if not edate:
                    continue
                out.append(f"INSERT INTO form_encounter (date, reason, pid, provider_id, "
                           f"facility_id, pc_catid) VALUES ({sql_str(edate)}, "
                           f"{sql_str(ereason)}, @pid, 1, 1, 5);")
                out.append(f"SET @enc := LAST_INSERT_ID();")
                out.append(f"INSERT INTO forms (date, encounter, form_name, form_id, pid, "
                           f"user, authorized) VALUES ({sql_str(edate)}, @enc, "
                           f"'New Patient Encounter', @enc, @pid, 'admin', 1);")
            out.append("")

        # ---- Vitals (one row, most recent) ----
        v = latest_vitals(sid)
        if v:
            # Backdate the FIRST patient's vitals to exercise the freshness rule.
            vdate = "2024-08-15" if idx == 0 else v["date"]
            comment = " (BACKDATED to test freshness rule)" if idx == 0 else ""
            out.append(f"-- vitals snapshot{comment}")
            out.append(f"INSERT INTO forms (date, encounter, form_name, form_id, pid, "
                       f"user, authorized, formdir) "
                       f"VALUES ({sql_str(vdate)}, 0, 'Vitals', 0, @pid, 'admin', 1, 'vitals');")
            out.append(f"SET @vform := LAST_INSERT_ID();")
            out.append(f"UPDATE forms SET form_id = @vform WHERE id = @vform;")
            cols = ["id", "date", "pid"]
            vals = ["@vform", sql_str(vdate), "@pid"]
            for col in ["bps", "bpd", "pulse", "weight", "height", "bmi"]:
                if v.get(col) is not None:
                    cols.append("BMI" if col == "bmi" else col)
                    vals.append(str(v[col]))
            out.append(f"INSERT INTO form_vitals ({', '.join(cols)}) "
                       f"VALUES ({', '.join(vals)});")
            out.append("")

        out.append("")

    with open(OUTPUT, "w", encoding="utf-8") as f:
        f.write("\n".join(out))
    print(f"Wrote {OUTPUT} ({len(out)} lines)", file=sys.stderr)


if __name__ == "__main__":
    main()
