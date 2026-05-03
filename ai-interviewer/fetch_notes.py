"""
Refresh Gauntlet lecture notes from Google Drive.

First-time setup:
  1. Go to https://console.cloud.google.com
  2. Create a project (or use existing)
  3. Enable "Google Drive API"
  4. Go to APIs & Services → Credentials
  5. Create OAuth 2.0 Client ID → Desktop App
  6. Download JSON → save as ~/.interviewer_credentials.json
  7. Run: python fetch_notes.py --auth

After setup, just run: python fetch_notes.py
"""
import argparse
import os
import re
from pathlib import Path

NOTES_DIR      = Path(__file__).parent / "notes"
TOKEN_PATH     = Path.home() / ".interviewer_token.json"
CREDS_PATH_ENV = os.getenv("GOOGLE_CREDENTIALS_PATH", str(Path.home() / ".interviewer_credentials.json"))
SCOPES         = ["https://www.googleapis.com/auth/drive.readonly"]
GAUNTLET_FOLDER_ID = "1sYSI1mqyA6KtUEDqbGrqUPJoaug1S71Z"


def get_credentials():
    from google.oauth2.credentials import Credentials
    from google_auth_oauthlib.flow import InstalledAppFlow
    from google.auth.transport.requests import Request

    creds = None
    if TOKEN_PATH.exists():
        creds = Credentials.from_authorized_user_file(str(TOKEN_PATH), SCOPES)

    if not creds or not creds.valid:
        if creds and creds.expired and creds.refresh_token:
            creds.refresh(Request())
        else:
            flow = InstalledAppFlow.from_client_secrets_file(CREDS_PATH_ENV, SCOPES)
            creds = flow.run_local_server(port=0)
        TOKEN_PATH.write_text(creds.to_json())

    return creds


def slugify(title: str) -> str:
    s = title.lower()
    s = re.sub(r'[^a-z0-9\s-]', '', s)
    s = re.sub(r'\s+', '-', s.strip())
    return s[:80]


def fetch_all_notes():
    from googleapiclient.discovery import build

    creds   = get_credentials()
    service = build("drive", "v3", credentials=creds)

    results = service.files().list(
        q=f"'{GAUNTLET_FOLDER_ID}' in parents and trashed=false",
        fields="files(id, name, mimeType)",
        pageSize=50,
    ).execute()

    files = results.get("files", [])
    print(f"Found {len(files)} files in Gauntlet folder")

    NOTES_DIR.mkdir(exist_ok=True)
    downloaded = 0

    for f in files:
        fid  = f["id"]
        name = f["name"]
        mime = f["mimeType"]

        if mime == "application/vnd.google-apps.document":
            content = service.files().export(
                fileId=fid, mimeType="text/plain"
            ).execute()
            text = content.decode("utf-8") if isinstance(content, bytes) else content

        elif mime == "text/plain":
            content = service.files().get_media(fileId=fid).execute()
            text = content.decode("utf-8") if isinstance(content, bytes) else content

        else:
            print(f"  Skipping {name} ({mime})")
            continue

        slug     = slugify(name)
        out_path = NOTES_DIR / f"{slug}.txt"
        out_path.write_text(text, encoding="utf-8")
        print(f"  ✓ {name} → {out_path.name} ({len(text):,} chars)")
        downloaded += 1

    print(f"\nDone. {downloaded} files saved to {NOTES_DIR}/")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Fetch Gauntlet lecture notes from Google Drive")
    parser.add_argument("--auth", action="store_true", help="Run OAuth flow (first-time setup)")
    args = parser.parse_args()

    if args.auth:
        print("Running OAuth flow — a browser window will open...")
        get_credentials()
        print(f"Token saved to {TOKEN_PATH}")
    else:
        fetch_all_notes()
