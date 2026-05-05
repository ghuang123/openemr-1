# Overnight Agent Lessons (V8 sweep, 2026-05-05)

Extracted from the 10 vertical status files. Future overnight orchestrators
should read this file before dispatching agents — saves repeating the same
gotchas.

## Repo / branch state surprises

1. **Trunk `feature/w2-clinical-copilot` is a slim 495-file delta branch**, not the full OpenEMR tree. `composer.json` and `library/classes/Document.class.php` live in the openemr base image, NOT the branch. Agents that assume "I can read composer.json from the branch" will fail. Use the running container's `vendor/` to introspect dependencies, not git-tracked files.
2. **The base image uses `mariadb` CLI, not `mysql`.** Commands like `docker compose exec mysql mysql -uroot ...` fail with "executable file not found in $PATH"; use `mariadb` instead.
3. **Worktrees can collide on the main checkout's working tree** when agents create files in shared paths (`tests/eval/screenshots/`, `tests/eval/results/`). Either use git worktree per agent OR have the orchestrator clean conflict zones (`git clean -fd`) before retrying merges.
4. **Trunk advances during overnight runs.** The voice-scribe agent committed to `feature/w2-clinical-copilot` while V8 verticals were dispatched from base `27e1ccdbf`. Rebase + retest is the safe pattern; trust merge conflict messages over assumed-stable bases.

## PHPStan / phpcs gotchas

5. **`catch (\Throwable)` is forbidden by `openemr.forbiddenCatchType` rule** — including `\Exception` (which contains `\ErrorException`). Narrow to `\RuntimeException` for QueryUtils calls (matches BriefingCache pattern), or to `\DateMalformedStringException` for `DateTimeImmutable` parses (PHP 8.3+).
6. **`match` on string types needs explicit `default => throw`** — phpstan reports `match.unhandled` if no default. On enum types, omit default (phpstan verifies exhaustiveness).
7. **`\stdClass|array` return types confuse phpstan.** Use `json_encode + json_decode($json, false)` round-trip to produce stdClass-rooted trees instead of recursive convert helpers.
8. **Pre-existing baseline errors** (e.g., `EvidenceSourceInterfaceContractTest.php` access-level fatal, `InsightChartWriteTest.php` argument.type) are NOT V8 regressions. Verify by running phpstan on the file at the trunk SHA the agent branched from.

## Schema / SQL gotchas

9. **OpenEMR's existing `documents` table uses SHA3-512** (`hash` column, computed but never queried for dedup). Our W2 cache uses SHA-256. Different fields; no collision; documented in `lessons` for FHIR audit work later.
10. **`copilot_extracted_facts.sql` must be COPY'd in Dockerfile AND added to `copilot-start.sh` boot loop.** V3 shipped only the SQL file; F1 had to wire both. Without F1, the cache table never exists in production (Railway). Symptom: silent ExtractionCache failures.
11. **`composer.json` for the eval script edit is on master, not on the slim trunk branch.** When merging V8g, the autoload-dev + script entries need to be carried forward to wherever composer.json actually lives in the deploy artifact.

## Browser / Panther gotchas

12. **`safe_href()` blocks `javascript:` URL schemes** in templates (whitelists http/https/mailto/tel/ftp/ftps only). The Documents tab's HTML_TreeMenu uses `javascript:` for category-folder toggles — if the safe-href filter touches them, the upload form never renders. Symptom: "Documents tab shows no upload widget" — actually a working-as-designed UX where doctor must click a category folder, but masked by JS error if safe_href fires.
13. **macOS does NOT have GNU `timeout` builtin.** Wrapping `docker compose exec ... timeout 600 phpunit` returns exit 0 instantly without running the command. Always read stdout for the actual pass marker (e.g., "OK (N tests, M assertions)"), never trust exit code alone.
14. **Anthropic Citations API returns spans on TEXT blocks, not TOOL_USE blocks.** When using tool-forcing for structured output, the citations are on adjacent text content (often empty under tool-forcing). Synthesize citations from the payload's own `citation` sub-objects in that case.

## V3-specific (informational, since V3 is shipped)

15. **Sonnet under low-confidence OCR (scanned PNGs) borrows fields across object types.** The Reyes intake form had `rxnorm_code` emitted on an allergy entry. Fix: explicit per-object field allowlist in the prompt + bump `PROMPT_VERSION`.
16. **Tool-input field shapes that look-alike** (e.g., `loinc_code` on tests vs. on panel) don't get borrowed in our test runs but are at risk on rougher inputs. Worth adding a phpstan-rule or eval case to catch.

## Failure-mode patterns the dispatch brief got right

17. **Time-box per agent (90 min cap) + 3-fail rule** prevented thrashing. Every agent that hit a wall stopped cleanly with a status file.
18. **Verifier-subagent pattern for Browser tests** (read-only Explore agent reads the agent's claimed-done state and confirms) caught at least one "agent reported green but JS console had warnings" case.
19. **PHI-safe Langfuse:** filenames are PHI-adjacent because they contain surnames (`p30-bosco-lipid-panel.pdf`). Hash with `substr(sha256(filename), 0, 12)` instead of logging raw. V8b enforced; V8e + voice-scribe followed.

## What the dispatch brief should add for next overnight

20. **Pre-merge cleanup phase.** Before merging the first vertical, orchestrator runs `git clean -fd <known-shared-paths>` to remove untracked agent artifacts that block merges. Saves ~20 min of manual conflict resolution at integration time.
21. **Branch-name-vs-worktree collision check.** When agents create worktrees, verify branch names don't already point to existing worktrees. V8b's worktree-creation hit a name clash with the orchestrator's adoring-feistel worktree (already on `feature/v8b-ajax-endpoints`); silent confusion ensued.
22. **`composer eval` baseline.json belongs in trunk.** First green run produces it; CI compares future runs against it. Don't gitignore the baseline file — it IS the reference.
