# V8a — Demo Seed Builder — Status

- **Status:** done
- **Branch:** `feature/v8a-demo-seed`
- **Final commit SHA:** `e68171026d104965517637de35ac72aa71b40e33`
- **Worktree:** `/Users/gracehuang/Dev/Gauntlet/openemr/.claude/worktrees/v8a-demo-seed`
- **Cost spent:** $0.00 (no LLM calls; payloads lifted from existing test code)
- **Time spent:** ~1h 15m

## Files changed (3 commits)

```
984cd6d80 feat(copilot/w2): revive demo fixture generator (V8a)
   A  scripts/generate_w2_fixtures.php          (PHP fixture builder)
   D  scripts/generate_w2_fixtures.php.deferred (replaced by the above)

f638e13ac feat(copilot/w2): add 6 demo PDFs + idempotent seed SQL (V8a)
   A  sql/seed_copilot_demo_data.sql
   A  tests/eval/fixtures/demo/p30-bosco-lipid-panel.pdf
   A  tests/eval/fixtures/demo/p30-bosco-intake.pdf
   A  tests/eval/fixtures/demo/p37-bailey-cmp.pdf
   A  tests/eval/fixtures/demo/p37-bailey-intake.pdf
   A  tests/eval/fixtures/demo/p39-bergstrom-immunization.pdf
   A  tests/eval/fixtures/demo/p39-bergstrom-wellbaby-intake.pdf

e68171026 build(copilot/w2): COPY V8a demo seed into /copilot-sql/
   M  Dockerfile  (APPEND `sql/seed_copilot_demo_data.sql` to existing COPY block)
```

Per scope, did NOT touch `docker/copilot-start.sh` (F1's responsibility),
nor any V3 file in `src/ClinicalCoPilot/W2/`, nor any other vertical's files.

## Verifications run

### 1. `composer phpcs` (in container) — PASS
```
$ docker compose ... exec openemr composer phpcs -- scripts/generate_w2_fixtures.php
. 1 / 1 (100%)
Time: 50ms; Memory: 18MB
```

### 2. `composer phpstan` (in container) — PASS (no new entries)
`composer phpstan` does not include `scripts/` in its `paths:` list
(see `phpstan.neon.dist`), so the script is outside its analysis scope —
the same way `scripts/verify_chart_writes.php` and
`scripts/export_clinical_briefs.php` already are. **Zero new errors
introduced; no baseline edits.**

The 524 errors `composer phpstan` reports on this branch are pre-existing
on `feature/w2-clinical-copilot` (verified by trunk SHA `27e1ccdbf`
parent of the V8a branch).

### 3. SQL syntactically valid + 0 errors — PASS
```
$ docker compose ... exec -T mysql mariadb -uroot -proot openemr \
    < sql/seed_copilot_demo_data.sql
$ echo $?
0
```

### 4. `copilot_extracted_facts` row count = 6 — PASS
```sql
SELECT COUNT(*) FROM copilot_extracted_facts WHERE model_id='seed-fixture-v1';
-- → 6
```

### 5. `documents` row count = 6 (foreign_id IN (30,37,39)) — PASS
```sql
SELECT COUNT(*) FROM documents WHERE foreign_id IN (30,37,39);
-- → 6
```

Per-row breakdown after fresh load:
```
id     | foreign_id | name                                 | doc_type    | facts | ambig
-------+------------+--------------------------------------+-------------+-------+------
30001  | 30         | p30-bosco-lipid-panel.pdf            | lab_pdf     |   3   |  no
30002  | 30         | p30-bosco-intake.pdf                 | intake_form |   3   |  yes
30003  | 37         | p37-bailey-cmp.pdf                   | lab_pdf     |   6   |  no
30004  | 37         | p37-bailey-intake.pdf                | intake_form |   4   |  no
30005  | 39         | p39-bergstrom-immunization.pdf       | lab_pdf     |   4   |  no
30006  | 39         | p39-bergstrom-wellbaby-intake.pdf    | intake_form |   3   |  no
```

### 6. PDF size sanity (each > 1 KB) — PASS
```
p30-bosco-intake.pdf            31601 bytes
p30-bosco-lipid-panel.pdf       31407 bytes
p37-bailey-cmp.pdf              31433 bytes
p37-bailey-intake.pdf           31603 bytes
p39-bergstrom-immunization.pdf  31522 bytes
p39-bergstrom-wellbaby-intake.pdf 31585 bytes
```
All 6 files are real single-page PDFs rendered by mPDF.

### 7. JSON Schema validation (one-off harness) — PASS 6/6
Used `OpenEMR\ClinicalCoPilot\W2\Schema\JsonSchemaValidator` +
`SchemaLoader` against the loaded `copilot_extracted_facts` rows
(the harness script was a local-only helper, not committed):
```
[PASS] pid=30 doc_id=30001 doc_type=lab_pdf
[PASS] pid=30 doc_id=30002 doc_type=intake_form
[PASS] pid=37 doc_id=30003 doc_type=lab_pdf
[PASS] pid=37 doc_id=30004 doc_type=intake_form
[PASS] pid=39 doc_id=30005 doc_type=lab_pdf
[PASS] pid=39 doc_id=30006 doc_type=intake_form

Validated 6 rows; 0 failures.
```

### 8. Idempotency — PASS
Ran the seed twice in succession on a populated DB; counts stayed at 6
in both `documents` and `copilot_extracted_facts`. Re-running the seed
is a no-op (INSERT IGNORE on documents, ON DUPLICATE KEY UPDATE on the
`(pdf_hash, prompt_version, doc_type)` unique key).

## Dependency: F1 must land before this seed loads on container boot

V8a's brief states F1 of the orchestrator owns ALL `docker/copilot-start.sh`
edits. F1's tasks:

1. Add `sql/copilot_extracted_facts.sql` to the Dockerfile COPY block
   (the table-creation migration — required before our seed can load).
2. Add `/copilot-sql/copilot_extracted_facts.sql` to the boot loop.
3. Add a conditional load step at the END of the boot SQL loop for V8a's
   seed.

As of the V8a worktree branch base (`27e1ccdbf`), F1 is **not yet
committed** on trunk:
- `Dockerfile` does NOT include `sql/copilot_extracted_facts.sql` in the
  `/copilot-sql/` COPY block.
- `docker/copilot-start.sh` does NOT include
  `/copilot-sql/copilot_extracted_facts.sql` in its boot SQL loop.
- No conditional `seed_copilot_demo_data.sql` loader is wired in.

I verified locally by manually applying `sql/copilot_extracted_facts.sql`
to MariaDB before loading my seed — that's the path F1 should bake in.

**Next step for human:** confirm F1 lands on trunk before V8a is merged
(or land them together). Once F1 is in, my `Dockerfile` edit (which
APPENDs `sql/seed_copilot_demo_data.sql` to the same COPY block) will
trivially merge.

## How to demo manually

```bash
# Inside the openemr container, regenerate fixtures from scratch:
docker compose -f docker/development-easy/docker-compose.yml exec openemr \
    php /var/www/localhost/htdocs/openemr/scripts/generate_w2_fixtures.php

# Apply the seed (idempotent):
docker compose -f docker/development-easy/docker-compose.yml exec -T mysql \
    mariadb -uroot -proot openemr \
    < sql/seed_copilot_demo_data.sql

# Confirm:
docker compose -f docker/development-easy/docker-compose.yml exec -T mysql \
    mariadb -uroot -proot openemr \
    -e "SELECT pid, doc_type, fact_count, has_ambiguity FROM copilot_extracted_facts WHERE model_id='seed-fixture-v1' ORDER BY pid, doc_type;"
```
