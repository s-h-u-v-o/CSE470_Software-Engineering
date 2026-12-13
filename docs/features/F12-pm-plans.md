# F12 — PM Plans with Interval Versions and Due Engine

**Owner:** Ahsanur Rahman Niloy  
**Sprint:** 2  
**Status:** Implemented

## Refined requirement

Keep a preventive-maintenance (PM) plan per **asset or asset category**, version its
interval over time, and compute the next due date from the **last completed PM**
plus the interval version that was in effect at that completion. Adding or changing
an interval must **not rewrite a past due date**.

## Definitions

```
version            = (version_number, interval_days, effective_from)
applicable_version = the version with the greatest effective_from <= an instant
next_due_at        = last_completed_at + applicable_version.interval_days
```

Rules:

- A plan targets **exactly one** asset or asset category.
- Interval versions are **append-only**. Changing the interval creates a new version;
  existing version rows are never edited.
- A new version must take effect **strictly after** the latest version, so version
  selection is unambiguous.
- The due engine selects the version effective **at the completion instant**, so a
  backdated completion uses the interval that was in force then.
- A due date is stored on the plan (`next_due_at`) together with the version that
  produced it (`due_version_id`). Adding a version does **not** touch those fields.
- The first due date is anchored to the last completion when one is supplied;
  otherwise it is the plan's effective time plus one interval.
- Completing a PM sets `last_completed_at`, re-selects the applicable version and
  advances `next_due_at` from the actual completion time.
- **Overdue** means an active plan whose stored `next_due_at` is earlier than now.
- Durations and intervals are integer days/minutes; no floating-point math.

## Data model

### `pm_plans`

| Column | Notes |
|---|---|
| `asset_id` | nullable FK; set for an asset plan |
| `asset_category_id` | nullable FK; set for a category plan |
| `name` | display name |
| `is_active` | inactive plans are excluded from the overdue list |
| `last_completed_at` | last recorded PM completion, nullable |
| `next_due_at` | stored due-date snapshot |
| `due_version_id` | which interval version produced `next_due_at` |
| `created_by` | nullable FK to users |

The model enforces the XOR target rule (`asset_id` xor `asset_category_id`) on save.

### `pm_plan_versions`

| Column | Notes |
|---|---|
| `pm_plan_id` | FK, cascades with the plan |
| `version_number` | unique per plan, starting at 1 |
| `interval_days` | integer, at least 1 |
| `effective_from` | when the version takes effect |
| `notes` | optional reason for the change |
| `created_by` | nullable FK to users |

The model rejects updates to an existing version, which makes the version history
immutable in normal application flow.

## Implementation map

| Layer | File |
|---|---|
| Models | `app/Models/PmPlan.php`, `app/Models/PmPlanVersion.php` |
| Service | `app/Services/PmService.php` |
| Controller | `app/Http/Controllers/PmController.php` |
| View | `resources/views/pm/plans.blade.php` |
| Routes | `GET /pm/plans` (`pm.plans`), `POST /pm/plans` (`pm.plans.store`), `POST /pm/plans/{pmPlan}/versions` (`pm.plans.versions.store`), `POST /pm/plans/{pmPlan}/complete` (`pm.plans.complete`) |
| Migration | `database/migrations/2026_12_12_100000_create_pm_plans_tables.php` |
| Navigation | `resources/views/layouts/app.blade.php` |
| Seed demo | `database/seeders/DatabaseSeeder.php` |

### Service API

- `createPlan(?Asset, ?AssetCategory, string $name, int $intervalDays, ?Carbon $effectiveFrom, ?Carbon $lastCompletedAt, ?int $createdBy, ?string $notes): PmPlan`
  - Creates the plan and its first version, then computes the first due date.
- `addVersion(PmPlan, int $intervalDays, ?Carbon $effectiveFrom, ?int $createdBy, ?string $notes): PmPlanVersion`
  - Appends a version; never changes `next_due_at` or `last_completed_at`.
- `complete(PmPlan, ?Carbon $completedAt): PmPlan`
  - Records completion and advances the due date using the version effective then.
- `versionApplicableAt(PmPlan, DateTimeInterface $at): ?PmPlanVersion`
- `latestVersion(PmPlan): ?PmPlanVersion`
- `computeDueAt(DateTimeInterface $anchor, PmPlanVersion $version): Carbon`
- `dueAtFrom(DateTimeInterface $anchor, int $intervalDays): Carbon`
- `statusFor(PmPlan, ?DateTimeInterface $at): array`
  - Returns `state` (`overdue`, `due_soon`, `scheduled`, `inactive`, `no_due_date`),
    `overdue`, `due_at`, and `minutes_until_due`.

Plan writes use `lockForUpdate()` inside a transaction so a concurrent completion
cannot compute a due date from a stale version.

## UI behaviour

`/pm/plans` shows:

- summary cards for total, overdue, due-within-7-days and inactive plans,
- a create-plan form (asset or category target, interval, optional last PM and
  effective time),
- a table of plans with latest interval, last PM, next due, the due version, and
  status,
- per-plan activity panels to record a completion or append an interval version,
- the full version history, and
- a methodology note explaining that due dates are not rewritten.

## Tests

- `tests/Feature/PmServiceTest.php` (15 tests)
  - due date = last completion + interval,
  - first due date anchors to the plan start when no completion exists,
  - adding a version does not rewrite the due date (**core acceptance**),
  - later completion uses the version effective then,
  - backdated completion uses the older version,
  - completions advance from the actual completion date,
  - version numbers increment and old rows stay unchanged,
  - new versions must take effect after the latest one,
  - interval must be at least one day,
  - exactly-one-target validation,
  - completion before the first version is rejected,
  - overdue scope excludes future and inactive plans,
  - status classification,
  - category-plan labelling.
- `tests/Feature/PmPlansHttpTest.php` (8 tests)
  - page render, overdue display, create, invalid interval, unknown target,
    version add keeps due date, completion advances due, empty state.

Run:

```bash
php artisan test --filter='PmServiceTest|PmPlansHttpTest'
```

For a beginner-friendly, step-by-step walkthrough in VS Code, see
[F12 Testing Guide](./F12-testing-guide.md).

## Seeded demo data

`migrate:fresh --seed` creates:

- **X-Ray preventive maintenance** — asset plan, 90-day interval, last PM 80 days
  ago, so it is due in about 10 days. A second 60-day version took effect 5 days
  ago; the stored due date is still the one produced by version 1.
- **Ultrasound preventive maintenance** — asset plan, 180-day interval, last PM
  30 days ago.
- **ECG calibration PM** — category plan over the ECG category, 30-day interval,
  last PM 45 days ago, so it appears in the overdue list.

## Deliberate limits

- **F12 models the plan schedule, not individual scheduled tasks.** Turning due
  dates into assigned engineer tasks and slots belongs to F14; deferrals belong to
  F13.
- A **category plan** holds one schedule for the category. Per-asset task
  generation for a category plan is part of the scheduler work, not F12.
- Only the **last** completion is stored on the plan. A full completion history
  belongs with the task/record workflow.
- There is no holiday calendar; intervals are plain calendar days.
- The page is not authentication-gated yet, consistent with the rest of the
  prototype.
