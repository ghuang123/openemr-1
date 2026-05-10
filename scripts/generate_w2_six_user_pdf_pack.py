#!/usr/bin/env python3
"""Generate a six-patient Week 2 PDF upload test pack.

The files are intentionally synthetic and are meant for manual attach/extract
testing across exactly two document types: lab_pdf and intake_form.
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

from reportlab.lib import colors
from reportlab.lib.pagesizes import LETTER
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import inch
from reportlab.platypus import (
    Paragraph,
    SimpleDocTemplate,
    Spacer,
    Table,
    TableStyle,
)


ROOT = Path(__file__).resolve().parents[1]
OUT_DIR = ROOT / "output" / "pdf" / "w2-six-user-pdf-test-pack"


PATIENTS: list[dict[str, Any]] = [
    {
        "key": "p101-amelia-hart",
        "pid": 101,
        "full_name": "Amelia Hart",
        "dob": "1979-02-14",
        "sex": "F",
        "mrn": "SYN-W2-0101",
        "phone": "555-0101",
        "address": "101 Cedar Ave, Test City, IL 60601",
        "chief_concern": "Fatigue and cholesterol follow-up",
        "medications": ["Atorvastatin 20 mg PO nightly", "Vitamin D3 1000 IU PO daily"],
        "allergies": ["Penicillin - rash"],
        "family_history": ["Mother - type 2 diabetes", "Father - myocardial infarction at age 64"],
        "lab": {
            "panel": "Lipid Panel",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-101",
            "specimen": "Serum, SST",
            "fasting": "Yes",
            "collected": "2026-05-01 08:15",
            "tests": [
                ["Total Cholesterol", "2093-3", "232", "mg/dL", "<200", "H"],
                ["LDL Cholesterol", "13457-7", "151", "mg/dL", "<100", "H"],
                ["HDL Cholesterol", "2085-9", "46", "mg/dL", ">=50", "L"],
                ["Triglycerides", "2571-8", "174", "mg/dL", "<150", "H"],
            ],
        },
    },
    {
        "key": "p102-marcus-lee",
        "pid": 102,
        "full_name": "Marcus Lee",
        "dob": "1967-11-03",
        "sex": "M",
        "mrn": "SYN-W2-0102",
        "phone": "555-0102",
        "address": "202 Maple St, Test City, IL 60602",
        "chief_concern": "Diabetes follow-up and medication review",
        "medications": ["Metformin 500 mg PO BID", "Lisinopril 10 mg PO daily"],
        "allergies": ["No known drug allergies"],
        "family_history": ["Father - hypertension", "Brother - type 2 diabetes"],
        "lab": {
            "panel": "Hemoglobin A1c and Glucose",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-102",
            "specimen": "Whole blood EDTA and plasma",
            "fasting": "No",
            "collected": "2026-05-02 09:20",
            "tests": [
                ["Hemoglobin A1c", "4548-4", "8.1", "%", "<5.7", "H"],
                ["Estimated Average Glucose", "27353-2", "186", "mg/dL", "70-125", "H"],
                ["Glucose", "2345-7", "142", "mg/dL", "70-99", "H"],
            ],
        },
    },
    {
        "key": "p103-sophia-patel",
        "pid": 103,
        "full_name": "Sophia Patel",
        "dob": "1988-06-21",
        "sex": "F",
        "mrn": "SYN-W2-0103",
        "phone": "555-0103",
        "address": "303 Pine Rd, Test City, IL 60603",
        "chief_concern": "Annual wellness visit",
        "medications": ["Levothyroxine 50 mcg PO daily"],
        "allergies": ["Sulfa antibiotics - hives"],
        "family_history": ["Mother - hypothyroidism", "Maternal aunt - breast cancer"],
        "lab": {
            "panel": "Complete Blood Count",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-103",
            "specimen": "Whole blood, lavender tube",
            "fasting": "No",
            "collected": "2026-05-03 10:05",
            "tests": [
                ["Hemoglobin", "718-7", "11.8", "g/dL", "12.0-15.5", "L"],
                ["WBC", "6690-2", "6.3", "10^3/uL", "4.0-11.0", "N"],
                ["Platelets", "777-3", "272", "10^3/uL", "150-400", "N"],
                ["MCV", "787-2", "77", "fL", "80-100", "L"],
            ],
        },
    },
    {
        "key": "p104-noah-garcia",
        "pid": 104,
        "full_name": "Noah Garcia",
        "dob": "1959-09-30",
        "sex": "M",
        "mrn": "SYN-W2-0104",
        "phone": "555-0104",
        "address": "404 Birch Blvd, Test City, IL 60604",
        "chief_concern": "Blood pressure check and kidney labs",
        "medications": ["Amlodipine 5 mg PO daily", "Hydrochlorothiazide 25 mg PO daily"],
        "allergies": ["Shellfish - nausea"],
        "family_history": ["Father - chronic kidney disease", "Mother - hypertension"],
        "lab": {
            "panel": "Comprehensive Metabolic Panel",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-104",
            "specimen": "Serum",
            "fasting": "Yes",
            "collected": "2026-05-04 07:45",
            "tests": [
                ["Glucose", "2345-7", "108", "mg/dL", "70-99", "H"],
                ["Creatinine", "2160-0", "1.4", "mg/dL", "0.7-1.3", "H"],
                ["eGFR", "33914-3", "56", "mL/min/1.73m2", ">=60", "L"],
                ["ALT", "1742-6", "28", "U/L", "7-56", "N"],
            ],
        },
    },
    {
        "key": "p105-evelyn-brooks",
        "pid": 105,
        "full_name": "Evelyn Brooks",
        "dob": "1994-12-05",
        "sex": "F",
        "mrn": "SYN-W2-0105",
        "phone": "555-0105",
        "address": "505 Spruce Way, Test City, IL 60605",
        "chief_concern": "New patient intake for palpitations",
        "medications": ["Albuterol inhaler 90 mcg PRN"],
        "allergies": ["Latex - itching"],
        "family_history": ["Mother - asthma", "Father - atrial fibrillation"],
        "lab": {
            "panel": "Thyroid Function Panel",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-105",
            "specimen": "Serum",
            "fasting": "No",
            "collected": "2026-05-05 13:10",
            "tests": [
                ["TSH", "3016-3", "0.22", "uIU/mL", "0.40-4.50", "L"],
                ["Free T4", "3024-7", "1.8", "ng/dL", "0.8-1.8", "N"],
                ["Free T3", "3051-0", "4.3", "pg/mL", "2.3-4.2", "H"],
            ],
        },
    },
    {
        "key": "p106-daniel-kim",
        "pid": 106,
        "full_name": "Daniel Kim",
        "dob": "1972-04-18",
        "sex": "M",
        "mrn": "SYN-W2-0106",
        "phone": "555-0106",
        "address": "606 Walnut Ln, Test City, IL 60606",
        "chief_concern": "Pre-operative clearance intake",
        "medications": ["Aspirin 81 mg PO daily"],
        "allergies": ["No known drug allergies"],
        "family_history": ["Father - colon cancer at age 68", "Mother - hyperlipidemia"],
        "lab": {
            "panel": "Basic Metabolic Panel",
            "lab_name": "AgentForge Clinical Laboratory",
            "accession": "AFL-260509-106",
            "specimen": "Serum",
            "fasting": "Yes",
            "collected": "2026-05-06 08:40",
            "tests": [
                ["Sodium", "2951-2", "139", "mmol/L", "135-145", "N"],
                ["Potassium", "2823-3", "5.3", "mmol/L", "3.5-5.1", "H"],
                ["BUN", "3094-0", "24", "mg/dL", "7-20", "H"],
                ["Creatinine", "2160-0", "1.1", "mg/dL", "0.7-1.3", "N"],
            ],
        },
    },
]


styles = getSampleStyleSheet()
styles.add(
    ParagraphStyle(
        name="Small",
        parent=styles["Normal"],
        fontName="Helvetica",
        fontSize=8,
        leading=10,
        textColor=colors.HexColor("#3f4652"),
    )
)
styles.add(
    ParagraphStyle(
        name="Section",
        parent=styles["Heading2"],
        fontName="Helvetica-Bold",
        fontSize=11,
        leading=14,
        spaceBefore=8,
        spaceAfter=4,
        textColor=colors.HexColor("#243447"),
    )
)


def paragraph(text: str, style: str = "Normal") -> Paragraph:
    return Paragraph(text.replace("&", "&amp;"), styles[style])


def base_doc(path: Path, title: str) -> SimpleDocTemplate:
    return SimpleDocTemplate(
        str(path),
        pagesize=LETTER,
        rightMargin=0.55 * inch,
        leftMargin=0.55 * inch,
        topMargin=0.55 * inch,
        bottomMargin=0.55 * inch,
        title=title,
        author="AgentForge Clinical Co-Pilot synthetic fixtures",
    )


def standard_table(rows: list[list[Any]], widths: list[float] | None = None) -> Table:
    table = Table(rows, colWidths=widths, repeatRows=1)
    table.setStyle(
        TableStyle(
            [
                ("BACKGROUND", (0, 0), (-1, 0), colors.HexColor("#e8eef6")),
                ("TEXTCOLOR", (0, 0), (-1, 0), colors.HexColor("#1f2a36")),
                ("FONTNAME", (0, 0), (-1, 0), "Helvetica-Bold"),
                ("FONTSIZE", (0, 0), (-1, -1), 8),
                ("LEADING", (0, 0), (-1, -1), 10),
                ("GRID", (0, 0), (-1, -1), 0.35, colors.HexColor("#aab4c2")),
                ("VALIGN", (0, 0), (-1, -1), "TOP"),
                ("ROWBACKGROUNDS", (0, 1), (-1, -1), [colors.white, colors.HexColor("#f7f9fc")]),
                ("LEFTPADDING", (0, 0), (-1, -1), 5),
                ("RIGHTPADDING", (0, 0), (-1, -1), 5),
                ("TOPPADDING", (0, 0), (-1, -1), 4),
                ("BOTTOMPADDING", (0, 0), (-1, -1), 4),
            ]
        )
    )
    return table


def demographic_rows(patient: dict[str, Any]) -> list[list[str]]:
    return [
        ["Patient", patient["full_name"], "DOB", patient["dob"]],
        ["Sex", patient["sex"], "MRN", patient["mrn"]],
        ["Phone", patient["phone"], "Address", patient["address"]],
    ]


def build_lab_pdf(patient: dict[str, Any], path: Path) -> None:
    lab = patient["lab"]
    elements: list[Any] = [
        paragraph("AgentForge Clinical Laboratory", "Title"),
        paragraph("Synthetic lab PDF for OpenEMR Clinical Co-Pilot testing", "Small"),
        Spacer(1, 0.12 * inch),
        paragraph("Document Type: lab_pdf", "Section"),
        standard_table(demographic_rows(patient), [0.85 * inch, 2.0 * inch, 0.65 * inch, 2.9 * inch]),
        paragraph("Order and Specimen", "Section"),
        standard_table(
            [
                ["Panel", lab["panel"], "Accession", lab["accession"]],
                ["Lab", lab["lab_name"], "Status", "FINAL"],
                ["Specimen", lab["specimen"], "Fasting", lab["fasting"]],
                ["Collected", lab["collected"], "Reported", "2026-05-09 09:00"],
            ],
            [0.85 * inch, 2.35 * inch, 0.85 * inch, 2.35 * inch],
        ),
        paragraph("Result Table", "Section"),
        standard_table(
            [["Test Name", "LOINC", "Value", "Unit", "Reference Range", "Abnormal Flag"]]
            + lab["tests"],
            [1.75 * inch, 0.9 * inch, 0.65 * inch, 0.75 * inch, 1.25 * inch, 1.0 * inch],
        ),
        Spacer(1, 0.15 * inch),
        paragraph(
            "Source citation hints: patient demographics are on page 1 under Patient; "
            "specimen facts are on page 1 under Order and Specimen; lab values are on "
            "page 1 under Result Table.",
            "Small",
        ),
        paragraph("Synthetic data only. Not a real patient record.", "Small"),
    ]
    base_doc(path, f"{patient['full_name']} lab_pdf").build(elements)


def build_intake_pdf(patient: dict[str, Any], path: Path) -> None:
    elements: list[Any] = [
        paragraph("New Patient Intake Form", "Title"),
        paragraph("Synthetic intake form for OpenEMR Clinical Co-Pilot testing", "Small"),
        Spacer(1, 0.12 * inch),
        paragraph("Document Type: intake_form", "Section"),
        standard_table(demographic_rows(patient), [0.85 * inch, 2.0 * inch, 0.65 * inch, 2.9 * inch]),
        paragraph("Chief Concern", "Section"),
        standard_table([["Field", "Response"], ["Chief concern", patient["chief_concern"]]], [1.35 * inch, 5.0 * inch]),
        paragraph("Current Medications", "Section"),
        standard_table([["Medication"]] + [[m] for m in patient["medications"]], [6.35 * inch]),
        paragraph("Allergies", "Section"),
        standard_table([["Substance and Reaction"]] + [[a] for a in patient["allergies"]], [6.35 * inch]),
        paragraph("Family History", "Section"),
        standard_table([["Relation and Condition"]] + [[f] for f in patient["family_history"]], [6.35 * inch]),
        Spacer(1, 0.18 * inch),
        paragraph("Patient signature: Synthetic Test User", "Normal"),
        paragraph("Date signed: 2026-05-09", "Normal"),
        Spacer(1, 0.15 * inch),
        paragraph(
            "Source citation hints: demographics, chief concern, current medications, "
            "allergies, and family history are all on page 1 in their named sections.",
            "Small",
        ),
        paragraph("Synthetic data only. Not a real patient record.", "Small"),
    ]
    base_doc(path, f"{patient['full_name']} intake_form").build(elements)


def manifest_entry(patient: dict[str, Any]) -> dict[str, Any]:
    lab_tests = patient["lab"]["tests"]
    return {
        "pid": patient["pid"],
        "patient_key": patient["key"],
        "full_name": patient["full_name"],
        "dob": patient["dob"],
        "sex": patient["sex"],
        "documents": {
            "lab_pdf": f"{patient['key']}-lab.pdf",
            "intake_form": f"{patient['key']}-intake.pdf",
        },
        "expected_core_extracts": {
            "lab_pdf": {
                "patient.full_name": patient["full_name"],
                "patient.dob": patient["dob"],
                "panel.name": patient["lab"]["panel"],
                "tests.0.test_name": lab_tests[0][0],
                "tests.0.value": lab_tests[0][2],
                "tests.0.unit": lab_tests[0][3],
                "tests.0.reference_range": lab_tests[0][4],
                "tests.0.abnormal_flag": lab_tests[0][5],
            },
            "intake_form": {
                "demographics.full_name": patient["full_name"],
                "demographics.dob": patient["dob"],
                "chief_concern.text": patient["chief_concern"],
                "current_medications.0.name": patient["medications"][0],
                "allergies.0.substance": patient["allergies"][0],
                "family_history.0.condition": patient["family_history"][0],
            },
        },
    }


def main() -> None:
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    entries = []
    for patient in PATIENTS:
        lab_path = OUT_DIR / f"{patient['key']}-lab.pdf"
        intake_path = OUT_DIR / f"{patient['key']}-intake.pdf"
        build_lab_pdf(patient, lab_path)
        build_intake_pdf(patient, intake_path)
        entries.append(manifest_entry(patient))

    manifest = {
        "pack": "w2-six-user-pdf-test-pack",
        "created_for": "OpenEMR Clinical Co-Pilot Week 2 attach/extract testing",
        "synthetic": True,
        "document_types": ["lab_pdf", "intake_form"],
        "criteria": {
            "patients": 6,
            "documents_per_patient": 2,
            "total_pdfs": 12,
        },
        "patients": entries,
    }
    (OUT_DIR / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")

    print(f"Wrote {len(entries) * 2} PDFs and manifest to {OUT_DIR}")


if __name__ == "__main__":
    main()
