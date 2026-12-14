# F12 / F13 / F14 Testing Guide - VS Code (Windows)

This guide shows how to test the Sprint 3 PM features delivered in BioMedOps:

- **F12** - PM plans, immutable interval versions, and due-date engine
- **F13** - PM deferral approval workflow (with calibration/safety guard)
- **F14** - PM scheduler (weighted tardiness, conflict-free)

It assumes the project is already in `D:\BRACU\cse470\BioMedOps`.

---

## 1. Open the project and terminal

1. Open VS Code.
2. Open folder: `D:\BRACU\cse470\BioMedOps`.
3. Open a terminal (**Ctrl + `**).
4. Make the project PHP 8.2 available:

```powershell
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v
```

Expected: `PHP 8.2.x`.

---

## 2. Run automated tests (proof all features work)

Run the F12/F13/F14 tests:

```powershell
& $php artisan test --filter="PmSchedulerTest|PmServiceTest|PmDeferralServiceTest|PmDeferralHttpTest|PmPlansHttpTest"
```

Expected: all tests pass (F12/F13/F14 coverage).

Run the full application test suite:

```powershell
& $php artisan test
```

Expected (at delivery): **307 passed (929 assertions)**.

Optional style check:

```powershell
& $php vendor/bin/pint --dirty
```

---

## 3. Reset and seed demo data

> Warning: this deletes the local demo database and rebuilds it.

```powershell
& $php artisan migrate:fresh --seed
```

Seeded PM demo state:

| Plan | What it demonstrates |
|---|---|
| X-Ray preventive maintenance | F12 versioned plan (interval changed, due date not rewritten) + F13 approved deferral |
| Ultrasound preventive maintenance | F13 pending deferral blocked by failed safety record |
| ECG calibration PM | Overdue category plan with no deferral (F13/G5 case) |

The seeded engineer also has authorizations and roster shifts, so the F14 scheduler has a real contention case (one engineer, multiple due PM tasks).

---

## 4. Start the app

From the project folder (`D:\BRACU\cse470\BioMedOps`), run:

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Open: `http://127.0.0.1:8888/pm/plans`

Keep this terminal open while testing. Stop the server with **Ctrl + C**.

**Why this command (and not `php artisan serve`)?** On some Windows setups, `php artisan serve` fails to bind ports like 8000-8010 with `Failed to listen ... (reason: ?)`. This can happen when Windows/Hyper-V reserves/excludes those port ranges (or local policy blocks the bind). The plain PHP built-in server (`php -S ... -t public`) on a free port such as `8888` works reliably. (`php artisan serve --host=127.0.0.1 --port=8888` may also work, but use the `php -S` command above if it doesn't.)

---

## 5. Test F12 - PM plans and due engine

### 5.1 Confirm seeded plans and due dates
On `/pm/plans`, in **Plans and due dates** you should see:
- `X-Ray preventive maintenance` (asset plan, shows duration/weight)
- `Ultrasound preventive maintenance`
- `ECG calibration PM`

Check:
- **Latest interval** shows the active version (e.g. `v2 ... 120 days` for X-Ray after version change).
- **Next due** is a stored date (not blank for seeded plans).
- **Status** shows `Overdue` / `Scheduled` / `Due soon` as appropriate.

### 5.2 Create a new PM plan
In **Create a PM plan**:
1. Plan name: `Test PM Plan`
2. Applies to: any asset (e.g. `X-Ray 01`)
3. Interval: `30`
4. Duration (minutes): `60`
5. Criticality weight: `3`
6. Last PM (optional): set a recent date/time
7. Click **Create plan**

Expected:
- Success message: "PM plan created with its first interval version."
- The new plan appears with `v1`, a computed next due date, and `60 min · w=3`.

### 5.3 Add an interval version (must NOT rewrite due date) 
1. Find `X-Ray preventive maintenance` (or your new plan).
2. Open its details row.
3. Under **Add an interval version**, change interval (e.g. from 120 to 45 days), set effective time to now.
4. Click **Add version**.

Expected:
- Success message says "Existing due dates were not rewritten."
- Latest interval shows a new version number (e.g. v3) with the new interval.
- **Next due** date stays the same as before (this is the key F12 rule).

### 5.4 Complete a PM (advances due date)
1. In the same plan, under **Record a completed PM**, keep/set a completion time.
2. Click **Complete PM**.

Expected:
- Success message shows the new next due date.
- **Last PM** updates to the completion time.
- **Next due** becomes `completion time + interval of the version effective at completion`.

---

## 6. Test F13 - Deferral workflow

### 6.1 Approved deferral (original due date preserved)
For **X-Ray preventive maintenance**:
- Deferral badge shows **Deferred**.
- The row shows a **revised** date (approved +7 days in seeded data).
- In the details panel, deferral history shows status **approved**, requester, approver, decision time.
- The **Next due** column still shows the original stored due date (not rewritten).

This proves: original due date retained + separate approved revised date + approver/decision time stored.

### 6.2 Pending deferral blocked by calibration/safety
For **Ultrasound preventive maintenance**:
- Deferral badge shows **Pending approval**.
- In **Deferral approvals (supervisor / administrator)**, the pending request is visible.
- A red warning states approval is blocked because of a failed/expired calibration or safety check.

Try approving it:
1. Select a supervisor (not the requester).
2. Click **Approve**.

Expected: approval is refused (blocked calibration/safety). The request remains pending.

This proves: "A deferral does not override an overdue blocking calibration or safety condition."

### 6.3 Submit a new deferral request
Pick a plan that has a due date and no pending/active deferral (for example `ECG calibration PM`, or create one):
1. Open the plan details.
2. In **Deferral request**, enter a reason (at least 10 characters).
3. Pick a revised due date after the original due date.
4. Select a requesting user (engineer/supervisor/admin).
5. Click **Submit deferral request**.

Expected:
- Request appears as **Pending approval**.
- Original due date remains unchanged.

### 6.4 Approve / reject decision rules
In **Deferral approvals** for a pending request:
- The requester cannot be selected as the decider (UI disables that option; service also enforces it).
- Choose a different supervisor/admin.

**Reject path:** click **Reject**.
- Request becomes rejected.
- Plan remains on original schedule (no revised date applied).

**Approve path (on a non-blocked request):** click **Approve**.
- Request becomes approved.
- Revised date is shown.
- Original stored next due date is still unchanged.

### 6.5 G5 gap rule (PM overdue with no approved deferral)
The seeded **ECG calibration PM** is overdue and has no approved deferral. A gap scan should report G5.
You can verify via tinker:

```powershell
& $php artisan tinker --execute="echo json_encode(app(App\Services\GapDetector::class)->scan()->where('rule_code','G5')->pluck('asset.name')->values());"
```

Expected: includes `ECG 01`.

---

## 7. Test F14 - PM scheduler (weighted tardiness)

The scheduler panel is at the top of `/pm/plans`: **F14 — PM scheduler (weighted tardiness)**.

### 7.1 Check the comparison summary
You should see four cards:
- **Naive baseline (EDD, 1 engineer)** - weighted tardiness, constraint-blind.
- **Greedy priority (constraint-aware)** - weighted tardiness for a feasible/conflict-free schedule.
- **Brute-force optimum** - exact objective for small instances (<= 6 tasks).
- **Optimality gap (greedy vs optimum)** - percentage gap (0% means greedy matches optimum).

With seeded data (3 tasks), brute force is eligible and runs.

### 7.2 Check the greedy schedule table
The **Greedy schedule** table shows for each task:
- task/target/category/duration
- assigned engineer
- start/end
- effective due date (and "deferred ..." when an approved deferral applies)
- weight (W), tardiness, weighted tardiness (W x T)
- note

Verify:
- Every scheduled row has an engineer and a start/end.
- No engineer is double-booked (no overlapping start/end for the same engineer).
- Tasks are only assigned to engineers authorized for the task category and rostered in an operating window.
- X-Ray PM shows deferred effective due date (from F13) rather than the original due date.

### 7.3 Baseline vs brute-force details
Expand **Show baseline and brute-force comparison**.
- Baseline lists tasks in earliest-due order on one engineer (ignores skills/roster/windows) — this is intentionally naive for comparison.
- Brute-force table shows the exact optimum for the small instance.
- Engineers considered are listed with categories and available minutes.

### 7.4 Confirm objective meaning
For any scheduled row:
- `tardiness = max(0, completion_time - effective_due_time)` in minutes.
- `weighted tardiness = weight * tardiness`.
- Scheduler objective = sum of weighted tardiness across scheduled tasks.

### 7.5 Small-instance brute-force rule
Brute force runs only when there are 6 or fewer schedulable tasks. The UI shows this rule. (The seeded demo has 3 tasks; automated test `PmSchedulerTest` covers the >6 case.)

---

## 8. Quick regression smoke checks

- `/pm/plans` loads without error (HTTP 200).
- Creating a plan, adding a version, completing a PM, requesting/deciding a deferral all show success/error flash messages (no crashes).
- Full suite passes: `& $php artisan test` -> 307 passed.
- No lint issues: `& $php vendor/bin/pint --dirty`.

---

## Notes

- F13 deferrals never rewrite `pm_plans.next_due_at`; they store an approved revised date.
- F14 uses the **effective** due date (approved deferral revised date when active).
- The naive baseline is reported for comparison only; the greedy/brute-force schedules are the conflict-free, constraint-aware schedules.
