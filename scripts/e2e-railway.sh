#!/usr/bin/env bash
# Run the CoPilot E2E suite against the Railway production deployment.
#
# Required env vars (set in shell or in .env.railway, which is gitignored):
#   RAILWAY_URL       — e.g. https://openemr-app-production.up.railway.app
#   E2E_LOGIN_USER    — Railway admin username
#   E2E_LOGIN_PASS    — Railway admin password
#
# Usage:
#   RAILWAY_URL=https://... E2E_LOGIN_USER=admin E2E_LOGIN_PASS=secret ./scripts/e2e-railway.sh
#
# Or create .env.railway (gitignored):
#   echo 'RAILWAY_URL=https://openemr-app-production.up.railway.app' >> .env.railway
#   echo 'E2E_LOGIN_USER=admin'     >> .env.railway
#   echo 'E2E_LOGIN_PASS=<secret>'  >> .env.railway
#   ./scripts/e2e-railway.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
ENV_FILE="$REPO_ROOT/.env.railway"

# Load .env.railway if it exists and vars aren't already set
if [[ -f "$ENV_FILE" ]]; then
  # shellcheck disable=SC1090
  source "$ENV_FILE"
fi

: "${RAILWAY_URL:?Set RAILWAY_URL or create .env.railway}"
: "${E2E_LOGIN_USER:?Set E2E_LOGIN_USER or create .env.railway}"
: "${E2E_LOGIN_PASS:?Set E2E_LOGIN_PASS or create .env.railway}"

FILTER="${1:-CoPilotPanelTest}"

echo "==> Running E2E against $RAILWAY_URL (filter: $FILTER)"

cd "$REPO_ROOT/docker/development-easy"

docker compose exec \
  -e PANTHER_EXTERNAL_BASE_URI="$RAILWAY_URL" \
  -e E2E_LOGIN_USER="$E2E_LOGIN_USER" \
  -e E2E_LOGIN_PASS="$E2E_LOGIN_PASS" \
  openemr php /var/www/localhost/htdocs/openemr/vendor/bin/phpunit \
  --no-coverage \
  --filter "$FILTER" \
  /var/www/localhost/htdocs/openemr/tests/Tests/E2e/ClinicalCoPilot/CoPilotPanelTest.php
