# BioMedOps Development Log

This log records delivered work, verification, and outstanding work. Update it
after each successful push so the project history stays useful to the team.

**Last reconciled:** 2026-12-25  
**Workspace base:** `fefa1fe` (`origin/main`)  
**Current branch:** `feature/f25-f26-followup`, created from refreshed `main`

## Product north star — reminder and working goal

### Envisioned product

BioMedOps is a single-facility web application for a hospital imaging or
diagnostic department to track equipment from receipt through installation,
commissioning, use, maintenance, repair, and retirement. Store keepers,
department users, biomedical engineers, supervisors, administrators, and
read-only auditors use it to answer:

1. Is this asset technically ready, and what recorded condition blocks it?
2. Is a qualified operator authorized and rostered to use it now?
3. What maintenance or repair is due or late, who owns the work, and how long
   has the equipment or service been unavailable?
4. Do records show a gap or contradiction, and can the change history be
   verified?

The product should derive readiness and availability from source records,
preserve event/history records, avoid double-counting overlapping downtime,
track ticket/SLA and maintenance accountability, flag named data/workflow
gaps, and provide a tamper-evident audit trail. It is an academic prototype
using synthetic data—not a clinical-safety, regulatory, or accreditation
system. It does not replace physical maintenance, staffing, parts, or
professional judgment.

### Working goal for the team

Work toward a demonstrable, end-to-end single-facility prototype—not just a
collection of isolated feature branches. Starting from seeded data, a reviewer
should be able to follow an asset through receipt and commissioning, see
technical and staffing readiness separately, report and resolve a fault through
the authorized ticket workflow, inspect maintenance/downtime and SLA records,
run the implemented gap checks, and inspect/verify audit history.

Call the project ready to demonstrate only when:

- The team-approved required feature list and acceptance criteria are recorded;
  optional features are clearly separated and unfinished work is reported
  honestly.
- The main user journeys work through authorized controllers/services and
  persisted records, not only direct model edits or isolated service tests.
- Readiness, staffing, SLA, downtime/availability, enabled gap rules, and
  audit verification pass their documented truth-table, boundary, positive/
  negative, integrity, and applicable concurrency tests.
- Gaps and audit events identify relevant records and next steps; audit
  limitations and unavailable dependency-based rules are visible rather than
  implied complete.
- A fresh supported setup can run incremental migrations, seed demonstrative
  synthetic data, start the app, and execute the test suite without destructive
  database-reset instructions.
- The final demo and report state what is complete, what is staged or absent,
  what was tested, and what the prototype cannot establish.

Use the SRS in `BioMedOps_Team_Project_Brief.md` as the detailed source of
acceptance criteria. This north star is a reminder of the user-visible outcome,
not a claim that the listed journeys or all planned features are already
implemented.

## Project baseline

The workspace began from commit `a976f37`, which recorded F01, F03, F08, F10,
F16, and F18. Work for F25 and F26 was developed on `feature/f25-f26`, tested,
and pushed. The changes are now included in the repository's `main` history.

## Delivered by our F25/F26 work

The following records the original feature-branch delivery; current
follow-up changes and outstanding work are tracked below.

### F26: audit-chain backend

- Added `AuditChainService::append()` and `verify()`, audit entries, a locked
  chain-head row, migrations, and feature tests.
- Verification checks consecutive sequence numbers, previous hashes, entry
  contents, and the head, reporting the first detected break.
- Model-level updates and deletes are rejected. The chain is tamper-evident,
  not tamper-proof; a complete database rewrite including the head is outside
  its protection.

### F25: gap-detection backend

- Added `GapDetector::detect()` and `scan()`, finding persistence, rule
  interface/data objects, configuration, migration, and feature tests.
- Initially enabled G1, G3, G7, and G8; later F23 work enabled G9. The
  follow-up section below records the current enabled rules.
- Scans update recurring findings, resolve findings that disappear, and
  reopen findings if they recur.
- G8 reports contradictory source records; it does not compare a cached
  readiness value.
- Added the initial F25/F26 SRS updates in `BioMedOps_Team_Project_Brief.md`.
- Added MariaDB-compatible current timestamp defaults to existing migrations
  after migration validation exposed the need.

### Commits and verification

| Commit | Change |
|---|---|
| `10584f6` | F26 hash-chained audit append and verification |
| `9133186` | F25 detector with G1, G3, G7, and G8 |
| `99b947c` | Current timestamp defaults for existing migrations |

Verification performed:

- `php artisan test` passed after the F25/F26 implementation: 166 tests and
  410 assertions.
- `php artisan migrate` successfully applied the three F25/F26 migrations.
- The F25/F26 feature tests passed: 27 tests and 64 assertions.
- After syncing with current `main`, `php artisan test` passed: **174 tests and
  424 assertions**.

## Main refresh and feature reconciliation — 2026-12-25

Fetched `origin` and fast-forwarded local `main` from `894d3b2` to `fefa1fe`.
The refreshed main contains work for F02, F04-F07, F09, F11-F15, F17, F19-F21,
F23, and calibration records used by F13/F24. F23 commit `9e1312b` is an
ancestor of `fefa1fe`; the comparison found no F23-only commits missing from
main. Upstream changes after F23 include revisions to the corrective-action
page and gap-detector registration/tests, plus its integration with the new
features.

Before refreshing, the original commit was preserved by local branch
`backup/feature-f23-pre-main-2026-12-25`; the uncommitted `.gitignore` diff,
this log, and the worktree status were copied to the session snapshot directory.
The current follow-up branch starts at `fefa1fe`. At branch creation the only
workspace changes carried over were the `.gitignore` edit and this untracked
development log.

## F23 and G9 work — committed, pushed, and now in `main`

Commit `9e1312b` adds the corrective-action workflow and enables G9. It was
pushed to `origin/feature/f23` and is now included in refreshed `main`.

- Added corrective-action records and ticket links, a migration, model,
  service, controller, routes, navigation, and a corrective-actions page.
- Supervisors can create and assign an action to a biomedical engineer.
  Assigned engineers and supervisors can start and complete it; completion
  requires an outcome.
- G9 identifies assets with at least the configured threshold of tickets in a
  rolling window (defaults: 3 tickets in 90 days). Findings include the current
  ticket cohort. Creating an action resolves the finding, while a later
  uncovered cohort can produce a new finding.
- Corrective-action create/start/complete changes append F26 audit events
  inside their database transactions.
- Updated the SRS and gap-detector tests to reflect G9 being enabled. Added
  coverage for the threshold/window, per-asset grouping, finding lifecycle,
  workflow permissions, audit behavior, and the page.

Verification on the F23 branch:

- The full VS Code test run passed: **187 tests, 0 failures**.
- PHP lint, route listing, language diagnostics, and `git diff --check` passed.
- The CLI `php artisan test` command could not bootstrap PHPUnit in this
  environment; the full suite was run successfully through the VS Code test
  runner.
- The feature commit is pushed. Its original pre-sync workspace had a
  `.gitignore` addition for `/.dev-server-router.php` and this untracked log.

At the time of the F23 branch, some legacy business controllers still accepted
client-selected actor IDs. The follow-up review and local fix are recorded below.

## Outstanding work after refreshing `main`

- **F24:** delivered locally on this working branch: a follow-up migration adds
  readings and private certificate metadata without changing the F13 migration;
  the upload flow hashes certificates, appends the hash to the audit chain,
  checks integrity before download, and reports missing/altered files. Focused
  HTTP coverage is in `CalibrationRecordHttpTest`.
- **G6:** now registered and enabled through the detector; positive and
  negative cases run through the integrated detector tests.
- **F26 integration:** audit appends cover corrective actions, receiving,
  lifecycle transitions, ticket workflows, SLA pauses, PM bookings/deferrals,
  parts, vendors, custody, expected equipment, escalations, ticket claims,
  calibration uploads, asset holds/checklists/downtime, and PM plan
  creation/version/completion. The operator registry currently has no
  authorization or roster write routes; seeded/test setup is not a user action
  to append to the audit chain.
- **Concurrency:** added a separate-process audit append test and test-only
  worker. Its MariaDB row-lock case remains unverified until `RACE_DB=mysql`
  is configured for a dedicated race database.
- **Authorization:** the follow-up review now derives business actors from the
  authenticated request user. See the local actor-attribution section below.

## Follow-up work on `feature/f25-f26-followup` — local, not pushed

Based on refreshed `main` at `fefa1fe`:

- G1 now measures age from `receivings.received_date`; assets without a receipt
  do not receive a fabricated age finding.
- Added G2 using the selected interpretation: an expired term on an
  uncommissioned asset or one with an active out-of-service hold. Registered
  G4 and G10. F24 is now implemented locally and G6 is enabled and tested via
  the detector.
- Added the general findings page, open/resolved filtering, scan action and
  explicit enabled/staged rule list. Scan is restricted to supervisors and
  administrators.
- Added an authorized audit viewer for auditors, supervisors and
  administrators, including on-demand first-break chain verification.
- Added transactional audit appends to receiving, lifecycle, ticket workflow
  and SLA pause/resume writes.
- Added transactional audit coverage for asset holds, commissioning checklist
  changes, downtime intervals, and PM plan creation/version/completion. These
  writes now attribute the authenticated session user.
- Updated the SRS to match the F24 workflow and enabled-rule set.

## F24 calibration/safety records — local, not pushed

- Added a backward-compatible migration for structured readings, private
  certificate paths and SHA-256 digests; existing F13 records remain nullable.
- Added role-checked record and download routes. New uploads are limited to
  PDF/JPEG/PNG files up to 10 MB, stored on the private local disk, verified
  against their hash before download, and linked to a transactional audit event.
- Added the asset-page form, readings display and explicit verified/missing/
  altered certificate states. Enabled G6 in the detector and updated the brief.
- Added tests for successful upload/audit/download, missing and altered
  certificates, legacy-record compatibility, role access and integrated G6.
- Focused F24/G6 tests passed: 38 tests, 101 assertions. The full suite passed:
  394 tests, 1,315 assertions. `git diff --check` and calibration route checks
  also passed.

## F26 asset and PM write coverage — local, not pushed

- Added transaction-coupled audit events for asset hold activation/release,
  checklist creation/toggle, and downtime start/end. Checklist and downtime
  records now attribute the authenticated user; lifecycle transitions use the
  same server-derived actor.
- Added audit events for PM plan creation, interval-version additions, and
  completion. The PM controller passes the authenticated actor through to the
  service, and legacy HTTP tests now sign in instead of bypassing auth with no
  current user.
- Operator authorization and roster changes have no application write routes;
  only the registry read view and seed/test fixture writes exist, so those
  fixture writes are not logged as business actions.
- Added focused integration tests. Final `php artisan test` passed: 396 tests,
  1,333 assertions. `git diff --check` and affected route checks passed.

## F26 audit-head concurrency test — local, not pushed

- Added `AuditChainConcurrencyTest`, using independent Artisan processes
  synchronized at a common start time, plus a test-environment-only append
  worker. The race asserts all appends succeed, sequence numbers are
  contiguous, the chain head matches, and full verification passes.
- The isolated one-process worker smoke test passed. The 20-process
  MariaDB-specific race was skipped because `RACE_DB=mysql` was not present in
  the PHP test process (`pdo_mysql` is enabled). An explicit rerun with
  `RACE_DB=mysql` and the project's configured MySQL account reached MariaDB
  but was denied access to the dedicated `biomedops_race` database (error
  1044), before migrations ran. No database was reset. The race harness runs
  `migrate:fresh`; grant the configured account access to a dedicated database
  whose name contains `race`, make `RACE_DB=mysql` visible to the PHP test
  process, and rerun the test.
- At this stage, `php artisan test` passed **397 tests, with 1 skipped and
  1,338 assertions**.
  `git diff --check`, command registration, and PHP diagnostics passed.

Verification on this follow-up branch:

- `php artisan test`: **390 tests, 1,290 assertions passed**.
- `git diff --check` passed.
- `php artisan route:list --path=findings` and `--path=audit` list the expected
  routes.

## Legacy actor attribution review — local, not pushed

- Replaced client-selected actor IDs and local/testing fallbacks with the
  authenticated request user in corrective actions, escalations, PM deferrals,
  tickets, receiving, and the shared domain-action controller trait used by
  custody transfers, expected equipment, PM bookings, parts, and vendors.
- Removed actor selectors from the related forms while retaining legitimate
  business selections such as assigned engineers, corrective-action owners,
  and custody transfer participants. Role checks continue to run in the
  existing services using the authenticated actor.
- HTTP tests now authenticate as the acting user and include forged
  `acting_user_id` values to verify they cannot authorize work or change actor
  attribution. The changed tests exercise the auth middleware rather than
  bypassing it.
- Focused tests passed: **59 tests, 260 assertions**. Full `php artisan test`
  passed: **400 tests, 1 skipped, 1,353 assertions**. The skipped test is the
  20-process MariaDB race, still blocked by the dedicated database grant.
  `git diff --check` passed.

## Update this log after a successful push

Add a dated entry with:

1. The pushed branch and commit hash.
2. Features/files changed and whether they are complete or partial.
3. Exact tests, migrations, or other checks run and their results.
4. New open issues, dependency changes, or decisions.
5. Any relevant upstream changes incorporated since the last entry.

Do not record a check as passing unless it was run; distinguish local branch
changes from work merged by other contributors.
