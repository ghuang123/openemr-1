# Self-Hosted Langfuse — Alternative Path

> **Read this first.** For most development, you do **not** need this.
> The Co-Pilot's default observability path is **Langfuse Cloud** (regular
> tier at `cloud.langfuse.com` for synthetic data, or HIPAA tier at
> `hipaa.cloud.langfuse.com` under a signed BAA for real PHI). Both are
> a single env-var change away.
>
> Use this self-host path only when:
> - the deployment environment cannot reach Langfuse Cloud (air-gapped,
>   policy restrictions), **or**
> - you are exercising the self-host configuration as part of an
>   acquisition diligence proof, **or**
> - you need to test trace flow with no external network dependency.

Self-hosted Langfuse for the Clinical Co-Pilot, runnable locally next to OpenEMR.

---

## What this gives you

A fully isolated Langfuse v3 stack — Postgres, Clickhouse, Redis, MinIO,
plus the Langfuse web and worker services — all on a private Docker network,
with the web UI bound only to `127.0.0.1:3000`. The Co-Pilot inside the
sibling OpenEMR container can reach it as `http://langfuse-web:3000`.

The compose file is **opt-in**: it lives in `docker-compose.langfuse.yml`
alongside the main `docker-compose.yml` and is loaded with an explicit `-f`
flag. Day-to-day OpenEMR development does not require it.

---

## Prerequisites

1. The main OpenEMR development stack works:
   ```
   cd docker/development-easy
   docker compose up --detach --wait
   ```
2. About 4 GB free RAM for the Langfuse services on top of OpenEMR.
3. Ports `3000` (Langfuse UI) and the existing OpenEMR ports.

---

## Bootstrap

```bash
cd docker/development-easy

# 1) Generate secrets (one-time)
cp .env.langfuse.example .env.langfuse
echo "LANGFUSE_SALT=$(openssl rand -base64 32)"            >> .env.langfuse
echo "LANGFUSE_ENCRYPTION_KEY=$(openssl rand -hex 32)"     >> .env.langfuse
echo "LANGFUSE_NEXTAUTH_SECRET=$(openssl rand -base64 32)" >> .env.langfuse
echo "LANGFUSE_INIT_USER_PASSWORD=$(openssl rand -base64 24)" >> .env.langfuse
# (Then edit .env.langfuse to remove duplicate empty lines and confirm values.)

# 2) Start Langfuse alongside OpenEMR
docker compose \
  -f docker-compose.yml \
  -f docker-compose.langfuse.yml \
  --env-file .env.langfuse \
  up -d

# 3) Wait for langfuse-web to be ready (a few minutes on first run; migrations run)
docker compose logs -f langfuse-web | head -100

# 4) Open the UI
open http://localhost:3000   # Login with the LANGFUSE_INIT_USER_EMAIL + PASSWORD
```

After login the bootstrap user lands in the seeded `clinical-copilot` org and
project. Create an API key pair under **Project Settings → API Keys**.

---

## Wiring the Co-Pilot to send traces

In `.env` (NOT `.env.langfuse`):

```
COPILOT_LANGFUSE_ENABLED=1
LANGFUSE_HOST=http://langfuse-web:3000
LANGFUSE_PUBLIC_KEY=pk-lf-...        # from the Langfuse UI
LANGFUSE_SECRET_KEY=sk-lf-...        # from the Langfuse UI
LANGFUSE_OTEL_ENDPOINT=http://langfuse-web:3000/api/public/otel/v1/traces
```

Restart OpenEMR:

```bash
docker compose restart openemr
```

Generate a briefing inside OpenEMR; it should appear in Langfuse within a
few seconds.

---

## Security notes (read every time)

This is a research-only setup. Do not put real PHI through it without
addressing every item below.

1. **Pinned image versions.** All five image tags are pinned to specific
   minor releases. Do not move to `:latest`. Upgrade quarterly with a
   change-controlled PR.

2. **Bound to localhost.** The web UI port is bound only to `127.0.0.1`. Do
   not change to `0.0.0.0` without an authenticated reverse proxy.

3. **No PHI in spans.** The Co-Pilot's tracing contract is metadata-only —
   see `docs/COMPLIANCE.md` §5 for the whitelist. The trace contract is
   enforced by reviewer discipline today; a typed attribute whitelist is on
   the roadmap.

4. **Volumes are unencrypted by default.** Encrypting `langfuse_postgres`,
   `langfuse_clickhouse_data`, and `langfuse_minio` volumes at rest is
   the operator's responsibility — required before any real-PHI use.

5. **Secrets management.** `.env.langfuse` is gitignored; never commit
   real values. For production use a secrets manager.

6. **No telemetry.** `TELEMETRY_ENABLED=false` is set on web and worker so
   the local Langfuse instance does not phone home.

7. **Backups.** Not configured here. Configure Postgres + Clickhouse +
   MinIO backups with encryption-at-rest before any real-PHI use, and test
   restores quarterly.

8. **Auth.** `AUTH_DISABLE_SIGNUP=true` prevents drive-by account creation.
   For multi-user research access, configure SSO before opening the UI to
   anyone outside the bootstrap user.

9. **Port 3000 collisions.** If your host already runs something on 3000,
   set `LANGFUSE_WEB_PORT=3001` (or higher) in `.env.langfuse`.

10. **Resource pressure.** Clickhouse and Postgres hold all trace history.
    Apply retention policies in the Langfuse UI before disk fills.

---

## Upgrade cadence

Quarterly. Procedure:

1. Read the Langfuse changelog from the pinned version forward.
2. Bump the three Langfuse image tags (`web`, `worker`) together.
3. Test in a development branch first; capture migration output.
4. Apply in main.
5. Document the version bump in `docs/COMPLIANCE.md` revisit log.

Never upgrade during the 14-day window before a defense or customer demo.

---

## Tearing down

```bash
docker compose -f docker-compose.yml -f docker-compose.langfuse.yml \
  --env-file .env.langfuse \
  down
```

To wipe trace data permanently:

```bash
docker compose -f docker-compose.yml -f docker-compose.langfuse.yml \
  --env-file .env.langfuse \
  down -v
```

Use `down -v` only if you are sure you want to delete trace history. It
removes the Postgres, Clickhouse, Redis, and MinIO volumes.

---

## Troubleshooting

- **`langfuse-web` keeps restarting:** check `langfuse-postgres` and
  `langfuse-clickhouse` healthchecks; they must be healthy before
  `langfuse-web` migrates.
- **OpenEMR cannot resolve `langfuse-web`:** the `langfuse-web` service
  joins both the `langfuse_internal` and the default networks; the
  `default` network is the one OpenEMR is on. Confirm with
  `docker network inspect development-easy_default`.
- **Migrations stuck:** `docker compose logs langfuse-worker` — Clickhouse
  migrations run from the worker container.
- **Disk fills up:** check `langfuse_clickhouse_data` and
  `langfuse_postgres` volumes; apply retention in the Langfuse UI.
