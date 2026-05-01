# Clinical Co-Pilot — AI-Powered Chart Assistant for OpenEMR

An AI clinical decision-support agent embedded directly into OpenEMR. The Co-Pilot reads the chart, grounds every claim in source data, and answers physician questions in real time — including automatically detecting questions spoken aloud during a patient visit (Auto-Insight).

**Live demo:** https://openemr-app-production.up.railway.app — Login: `admin` / `y4q13FENtwhzwOfqOGUZ`

**Docs:** [ARCHITECTURE.md](ARCHITECTURE.md) · [USERS.md](USERS.md) · [AUDIT.md](AUDIT.md)

**Submission Docs (grader quick links):**
- [GAUNTLET_STATUS_UPDATE.md](docs/GAUNTLET_STATUS_UPDATE.md)
- [CLINICAL_COPILOT_DECK.md](docs/CLINICAL_COPILOT_DECK.md)
- [DOCTOR_WALKTHROUGH.md](docs/DOCTOR_WALKTHROUGH.md)
- [CLINICAL_COPILOT_GOLDEN_STANDARD.md](docs/CLINICAL_COPILOT_GOLDEN_STANDARD.md)
- [COVERAGE_MATRIX.md](docs/COVERAGE_MATRIX.md)
- [COPILOT_ANALYTICS_DASHBOARD_SPEC.md](docs/COPILOT_ANALYTICS_DASHBOARD_SPEC.md)
- [COPILOT_SESSION_RECORDING_PLAN.md](docs/COPILOT_SESSION_RECORDING_PLAN.md)

---

## Grader Quick Start (Railway + Local Parity)

This branch is set up so Railway and local behavior stay aligned for Clinical Co-Pilot.

### 1) Validate live Railway demo

- URL: `https://openemr-app-production.up.railway.app`
- Login: `admin` / `y4q13FENtwhzwOfqOGUZ`
- Open patient chart (for example `pid=7` Jane-style seeded record)
- Launch **Clinical Co-Pilot** panel and verify:
  - trust rail badges (verification/fallback/freshness/confidence)
  - actionable briefing
  - clarify response path

### 2) Validate local environment

Use development-easy:

```bash
cd docker/development-easy
docker compose up --detach --wait
```

Then run doctor-value eval:

```bash
cd /var/www/localhost/htdocs/openemr
python3 scripts/doctor_value_eval.py --base-url http://localhost:8300 --username admin --password pass --patient-retries 3
```

### 3) Validate Railway golden cohort from your machine

Run targeted probe (Jane/John + Synthea sample):

```bash
python3 - <<'PY'
import scripts.doctor_value_eval as d
base='https://openemr-app-production.up.railway.app'
for pid in [7,8,9,10]:
    op=d.build_opener()
    csrf=d.login(op,base,'default','admin','pass')
    r=d.evaluate_patient(op,base,'default',{'pid':pid,'pubpid':'','name':''},csrf)
    print(pid, r['verification_status'], r['used_fallback'], r['passed'])
PY
```

### 4) What changed for reliability and grading

- Deterministic confidence signal in briefing + clarify responses
- Expanded post-generation validation and safer fallback behavior
- Langfuse/OpenTelemetry metadata improvements (`total_tokens`, generation attributes)
- UI readability polish in panel trust rail/cards/clarify sections
- Railway/local drift protection via Dockerfile coverage validation

### 5) Privacy and secret-safety posture

- No real credentials are committed in this branch.
- Local artifacts (`output/`, `.playwright-cli/`, local IDE files) are excluded from commit scope.
- Observability is metadata-only by default for safer trace operations.

---

## Run Locally

### Option A — Production Docker (recommended, identical to the live demo)

Builds the same image as Railway from source. Requires an [OpenRouter API key](https://openrouter.ai/keys) (free tier works).

**Prerequisites:** Docker, Docker Compose

```bash
git clone https://github.com/ghuang123/openemr.git
cd openemr
cp .env.example .env
```

Open `.env` and set these two values:

```
OPENROUTER_API_KEY=sk-or-...           # free at openrouter.ai
COPILOT_SESSION_KEY=change-me-32chars  # any random string, min 32 chars
```

Then start:

```bash
cd docker/production
docker compose up --build
```

First boot takes **3–5 minutes** (imports the OpenEMR schema and seeds demo patients). Watch for `[copilot-start] Starting Apache...`

**App:** http://localhost · **Login:** `admin` / `pass`

---

### Option B — Development-easy (live code edits, local LLM via Ollama)

Mounts the source directory directly so edits are live. Uses a local Ollama model — no API key required.

**Prerequisites:** Docker, Docker Compose, [Ollama](https://ollama.com) running locally

```bash
ollama pull qwen2.5:14b        # ~9 GB, one-time download
```

```bash
cd docker/development-easy
docker compose up --detach --wait
```

**App:** http://localhost:8300 · **Login:** `admin` / `pass`

To use OpenRouter instead of Ollama, add `OPENROUTER_API_KEY=sk-or-...` to a `.env` file in the repo root and set `COPILOT_LLM_BASE_URL=` (empty) in that same file.

---

## Demo Patients

Five pre-seeded clinical personas are available after first boot:

| Patient | Key conditions / scenario |
|---------|--------------------------|
| Arthur (DOB 1955) | Hypertension + Type 2 Diabetes, Penicillin allergy — Lisinopril titration |
| Brenda (DOB 1982) | Acute lumbar strain — Ibuprofen + Physical Therapy referral |
| Charlie (DOB 1970) | Lisinopril allergy with an active Lisinopril Rx — allergy-drug conflict |
| Dorothy (DOB 1960) | Adjustment disorder with anxiety, social determinants (housing instability, 1 ppd tobacco) |
| Edward (DOB 1995) | Blank chart — tests "no data" handling |

To open the Co-Pilot: **Patient chart → Summary tab → Clinical Co-Pilot panel → Briefing**

During a voice session, speak a question aloud ("Is she still on Lisinopril?") and the Auto-Insight feature automatically pulls the chart-grounded answer — no typing required.

---

## Environment Variables

| Variable | Required | Default | Description |
|----------|----------|---------|-------------|
| `OPENROUTER_API_KEY` | Yes (Option A) | — | LLM API key from openrouter.ai |
| `COPILOT_SESSION_KEY` | Yes (Option A) | — | HMAC signing key, min 32 chars |
| `COPILOT_MODEL` | No | `meta-llama/llama-3.3-8b-instruct:free` | LLM model identifier |
| `COPILOT_LLM_BASE_URL` | No | `""` (OpenRouter) | Set to Ollama URL for local model |
| `COPILOT_LANGFUSE_ENABLED` | No | `0` | Set to `1` to enable observability traces |

---

[![Syntax Status](https://github.com/openemr/openemr/actions/workflows/syntax.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/syntax.yml)
[![Styling Status](https://github.com/openemr/openemr/actions/workflows/styling.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/styling.yml)
[![Testing Status](https://github.com/openemr/openemr/actions/workflows/test.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/test.yml)
[![JS Unit Testing Status](https://github.com/openemr/openemr/actions/workflows/js-test.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/js-test.yml)
[![PHPStan](https://github.com/openemr/openemr/actions/workflows/phpstan.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/phpstan.yml)
[![Rector](https://github.com/openemr/openemr/actions/workflows/rector.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/rector.yml)
[![ShellCheck](https://github.com/openemr/openemr/actions/workflows/shellcheck.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/shellcheck.yml)
[![Docker Compose Linting](https://github.com/openemr/openemr/actions/workflows/docker-compose-lint.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/docker-compose-lint.yml)
[![Dockerfile Linting](https://github.com/openemr/openemr/actions/workflows/hadolint.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/hadolint.yml)
[![Isolated Tests](https://github.com/openemr/openemr/actions/workflows/isolated-tests.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/isolated-tests.yml)
[![Inferno Certification Test](https://github.com/openemr/openemr/actions/workflows/inferno-test.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/inferno-test.yml)
[![Composer Checks](https://github.com/openemr/openemr/actions/workflows/composer.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/composer.yml)
[![Composer Require Checker](https://github.com/openemr/openemr/actions/workflows/composer-require-checker.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/composer-require-checker.yml)
[![API Docs Freshness Checks](https://github.com/openemr/openemr/actions/workflows/api-docs.yml/badge.svg)](https://github.com/openemr/openemr/actions/workflows/api-docs.yml)
[![codecov](https://codecov.io/gh/openemr/openemr/graph/badge.svg?token=7Eu3U1Ozdq)](https://codecov.io/gh/openemr/openemr)

[![Backers on Open Collective](https://opencollective.com/openemr/backers/badge.svg)](#backers) [![Sponsors on Open Collective](https://opencollective.com/openemr/sponsors/badge.svg)](#sponsors)

# OpenEMR

[OpenEMR](https://open-emr.org) is a Free and Open Source electronic health records and medical practice management application. It features fully integrated electronic health records, practice management, scheduling, electronic billing, internationalization, free support, a vibrant community, and a whole lot more. It runs on Windows, Linux, Mac OS X, and many other platforms.

### Contributing

OpenEMR is a leader in healthcare open source software and comprises a large and diverse community of software developers, medical providers and educators with a very healthy mix of both volunteers and professionals. [Join us and learn how to start contributing today!](https://open-emr.org/wiki/index.php/FAQ#How_do_I_begin_to_volunteer_for_the_OpenEMR_project.3F)

> Already comfortable with git? Check out [CONTRIBUTING.md](CONTRIBUTING.md) for quick setup instructions and requirements for contributing to OpenEMR by resolving a bug or adding an awesome feature 😊.

### Support

Community and Professional support can be found [here](https://open-emr.org/wiki/index.php/OpenEMR_Support_Guide).

Extensive documentation and forums can be found on the [OpenEMR website](https://open-emr.org) that can help you to become more familiar about the project 📖.

### Reporting Issues and Bugs

Report these on the [Issue Tracker](https://github.com/openemr/openemr/issues). If you are unsure if it is an issue/bug, then always feel free to use the [Forum](https://community.open-emr.org/) and [Chat](https://www.open-emr.org/chat/) to discuss about the issue 🪲.

### Reporting Security Vulnerabilities

Check out [SECURITY.md](.github/SECURITY.md)

### API

Check out [API_README.md](API_README.md)

### Docker

Check out [DOCKER_README.md](DOCKER_README.md)

### FHIR

Check out [FHIR_README.md](FHIR_README.md)

### For Developers

If using OpenEMR directly from the code repository, then the following commands will build OpenEMR (Node.js version 24.* is required) :

```shell
composer install --no-dev
npm install
npm run build
composer dump-autoload -o
```

### Contributors

This project exists thanks to all the people who have contributed. [[Contribute]](CONTRIBUTING.md).
<a href="https://github.com/openemr/openemr/graphs/contributors"><img src="https://opencollective.com/openemr/contributors.svg?width=890" /></a>


### Sponsors

Thanks to our [ONC Certification Major Sponsors](https://www.open-emr.org/wiki/index.php/OpenEMR_Certification_Stage_III_Meaningful_Use#Major_sponsors)!


### License

[GNU GPL](LICENSE)
