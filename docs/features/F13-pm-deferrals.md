# F13 — PM Deferral Approval Workflow

**Owner:** Ahsanur Rahman Niloy  
**Sprint:** 2  
**Status:** Implemented

## Refined requirement

A PM due date may be moved only through a recorded request and a supervisor's
decision. The workflow must retain the **original due date**, the **revised
date**, the **reason**, the **approver** and the **decision time**. A deferral
must never override a blocking calibration or safety condition.

## Definitions

```
original due date   = pm_plans.next_due_at snapshotted when the request is filed
requested revised   = the later date proposed by the requester
approved revised    = the requested date stored only after a supervisor approves
active deferral     = approved, approved_revised_due_at >= now,
                      and original_due_at = the plan's current next_due_at
blocking record     = latest calibration/safety record for an asset/check_type
                      whose result != 'pass' or whose valid_until < now
```

Rules:

- A deferral **never edits** `pm_plans.next_due_at` or `last_completed_at`.
  The original schedule therefore remains visible and reconstructable.
- The revised date must be **strictly after** the original due date and **in the
  future**.
- Only **one request may be pending** per plan, and only **one approved deferral
  may be active** per plan.
- Only a **supervisor or administrator** may approve or reject.
- The person who filed the request **cannot decide their own request**
  (separation of duties).
- A PM completion after the request changes the stored due date and makes the
  request **stale**; it cannot be approved.
- A revised date that passes while the request is still pending is refused at
  decision time; the requester must file a new request.
- **Pending is not approved.** A pending request does not silence the overdue
  state or the G5 gap. Only an approved, still-covering deferral does.
- Once `approved_revised_due_at` passes, the deferral stops covering the plan and
  the overdue state returns.

## Blocking calibration/safety guard

Approval is refused when a blocking record exists for:

- an **asset plan**: the plan's asset, or
- a **category plan**: any asset currently in the plan's category.

For each `(asset, check_type)` the **latest** record by `checked_at` (then `id`)
is authoritative:

- `result != 'pass'` → blocking (a failed check), or
- `valid_until` is in the past → blocking (an expired check).

A newer passing record supersedes an older failure of the same check type.
A passing record with a future `valid_until` (or no `valid_until`) does not block.
The refusal message names the asset, the check type and whether the record failed
or expired. The request stays pending; it is not silently approved.

This is deliberately a **record-level** guard. It does not claim that the
physical device is safe or unsafe; it states that the stored calibration/safety
record cannot support a deferral.

## Data model

### `pm_deferrals`

| Column | Notes |
|---|---|
| `pm_plan_id` | FK, cascades with the plan |
| `status` | `pending`, `approved`, or `rejected` |
| `reason` | required text, at least 10 characters |
| `original_due_at` | snapshot of the plan due date at request time |
| `requested_revised_due_at` | date proposed by the requester |
| `approved_revised_due_at` | set only on approval; null while pending/rejected |
| `requested_by` | nullable FK to users |
| `requested_at` | when the request was filed |
| `decided_by` | nullable FK to users; the approver/rejector |
| `decided_at` | when the decision was recorded |
| `decision_note` | optional supervisor note |

### `calibration_records`

The minimal F13 dependency (F24 will extend it):

| Column | Notes |
|---|---|
| `asset_id` | FK to assets |
| `check_type` | `calibration` or `safety` |
| `checked_at` | when the check happened |
| `valid_until` | nullable validity end |
| `result` | `pass` or `fail` |
| `notes` | optional |
| `created_by` | nullable FK to users |

## Implementation map

| Layer | File |
|---|---|
| Models | `app/Models/PmDeferral.php`, `app/Models/CalibrationRecord.php` |
| Plan relation | `app/Models/PmPlan.php` (`deferrals()`) |
| Service | `app/Services/PmDeferralService.php` |
| Controller | `app/Http/Controllers/PmDeferralController.php` |
| Page controller | `app/Http/Controllers/PmController.php` |
| View | `resources/views/pm/plans.blade.php` |
| Gap rule | `app/Services/Gaps/PmOverdueWithoutDeferralRule.php` (`G5`) |
| Migrations | `2026_12_13_100000_create_pm_deferrals_table.php`, `2026_12_12_110000_create_calibration_records_table.php` |
| Routes | `POST /pm/plans/{pmPlan}/deferrals` (`pm.deferrals.store`), `POST /pm/deferrals/{pmDeferral}/approve` (`pm.deferrals.approve`), `POST /pm/deferrals/{pmDeferral}/reject` (`pm.deferrals.reject`) |
| Seed demo | `database/seeders/DatabaseSeeder.php` |

### Service API

- `request(PmPlan, User, DateTimeInterface $revisedDueAt, string $reason): PmDeferral`
  - Snapshots the plan due date; does not change the plan.
- `approve(PmDeferral, User, ?string $note): PmDeferral`
  - Re-checks pending state, independence, stale due date, revised date and the
    calibration/safety guard inside one transaction with row locks.
- `reject(PmDeferral, User, ?string $note): PmDeferral`
  - Records the decision; the original due date still applies.
- `activeFor(PmPlan, ?DateTimeInterface $at): ?PmDeferral`
- `pendingFor(PmPlan): ?PmDeferral`
- `latestFor(PmPlan): ?PmDeferral`
- `summaryFor(PmPlan, ?DateTimeInterface $at): array`
  - UI state: `none`, `pending`, `deferred`, `rejected`, or `expired`, with the
    effective due date and whether a new request is currently allowed.
- `blockingCalibrationFor(PmPlan, ?DateTimeInterface $at): ?array`
- `blockingMessage(array $block): string`

Both request and decision methods append to the F26 hash-chained audit trail:
`pm_deferral.requested`, `pm_deferral.approved`, `pm_deferral.rejected`.

## UI behaviour

`/pm/plans` now shows:

- a **Deferred** summary card,
- a **Deferral** column on every plan (pending, approved, rejected or expired),
- the approved revised date next to the unchanged original schedule,
- a per-plan **deferral request** form with the suggested revised date, reason and
  acting requester,
- the plan's **deferral history** with every reason and decision, and
- a **Deferral approvals** queue that lists pending requests first. Pending rows
  expose approve/reject forms, disable approval when a blocking calibration
  exists, and display the blocking message.

The page still uses the prototype's local "acting as" selector because
authentication is not wired in yet. Role and separation-of-duties checks are
enforced **in the service**, not only in the view.

## G5 — overdue PM without an approved deferral

F13 enables G5. The rule finds active plans whose stored `next_due_at` is in the
past and which have **no approved deferral** whose `approved_revised_due_at`
still covers now and whose `original_due_at` matches the plan's stored due date.

- a pending request does **not** suppress G5,
- a rejected request does **not** suppress G5,
- an approved, still-covering deferral does suppress G5,
- when the revised date passes, G5 returns if the PM is still not completed.

The enabled gap codes are now **G1, G3, G5, G7, G8 and G9**. G2, G4, G6 and G10
remain not enabled until F04, F19, F24 and F05 respectively are delivered and
tested.

## Tests

- `tests/Feature/PmDeferralServiceTest.php` (20 tests)
  - request snapshots the due date and leaves the plan unchanged,
  - revised date must be later than the original and in the future,
  - reason length and requester role rules,
  - one pending request per plan,
  - approval stores revised date, approver, decision time and audit entry,
  - original due date remains unchanged after approval,
  - separation of duties and engineer-approval refusal,
  - rejection keeps the original schedule,
  - a decided request cannot be decided again,
  - stale requests after a completion are refused,
  - a revised date that passed while pending is refused,
  - active deferral covers until its revised date, then expires,
  - failed and expired calibration records block approval,
  - any asset in a category plan can block approval,
  - a current passing record does not block; a newer pass supersedes an older fail.
- `tests/Feature/PmDeferralHttpTest.php` (10 tests)
  - page render, request submission, pending queue and blocking message,
  - approval and rejection through HTTP keep the stored due date,
  - engineer and self-approval attempts are refused with an error flash,
  - blocking calibration refuses approval through HTTP,
  - revised date validation and reason validation.
- `tests/Feature/GapDetectorTest.php`
  - G5 positive case, pending/rejected non-suppression, approved suppression,
    return after expiry, and inactive-plan exclusion.
  - staging test now expects G1, G3, G5, G7, G8, G9 to be enabled.

Run:

```bash
php artisan test --filter='PmDeferral|GapDetector'
```

For a beginner-friendly walkthrough, see
[F13 Testing Guide](./F13-testing-guide.md).

## Seeded demo data

`migrate:fresh --seed` now also creates:

- a **passing** calibration record for **X-Ray Machine 01**,
- a **failed safety** record for **Ultrasound 02**,
- an **approved** deferral on the X-Ray plan (original due date kept, revised
  date one week later), and
- a **pending** deferral on the Ultrasound plan, which the failed safety record
  blocks from approval.

The ECG category plan remains overdue with no deferral, so the seeded gap scan
produces one **G5** finding and the deferral workflow can be demonstrated in
three states: pending-blocked, approved and none.

## Deliberate limits

- Deferrals move a **plan-level due date**, not individual task slots (F14/F15).
- The guard reads **recorded** calibration/safety checks. It does not decide
  clinical safety or replace F24's full calibration records, readings and
  certificate controls.
- There is no multi-step approval chain or notification yet (F19/F27).
- The page is not authentication-gated; the local acting-as selector is a
  prototype convenience, while service-level role checks remain authoritative.
