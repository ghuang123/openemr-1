#!/usr/bin/env bash
set -euo pipefail

# Cursor pre-deploy hook for Railway commands.
# This hook must write valid JSON to stdout for Cursor's hook runtime.
# Use stderr for diagnostics only.

if ! command -v railway >/dev/null 2>&1; then
  echo "[pre-railway-deploy] railway CLI is not installed or not in PATH." >&2
  printf '%s\n' '{"permission":"deny","user_message":"Railway CLI not found in PATH. Install Railway CLI before deploy.","agent_message":"Deployment blocked: railway command is unavailable."}'
  exit 1
fi

echo "[pre-railway-deploy] preflight OK" >&2
printf '%s\n' '{"permission":"allow","user_message":"Railway deploy preflight passed.","agent_message":"Pre-deploy checks passed."}'
