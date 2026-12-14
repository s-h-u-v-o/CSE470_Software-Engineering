# F13 Testing Guide — VS Code (Windows, Beginner Friendly)

This guide shows how to test **F13 — PM deferral approval workflow** using Visual
Studio Code. No prior Laravel experience is assumed.

You will:

1. Run the automated tests.
2. Reset and seed the demo data.
3. Open **PM Plans** and inspect an approved, a pending and a not-deferred plan.
4. Submit a request and decide it as a supervisor.
5. Confirm that a failed safety record blocks approval.
6. Confirm that the original due date is never rewritten.

---

## 1. Open the project in VS Code

1. Open **Visual Studio Code**.
2. Click **File → Open Folder…**
3. Select:

   ```
   D:\BRACU\cse470\BioMedOps
   ```

   Open `BioMedOps`, **not** its parent folder `cse470`.
4. If asked whether you trust the authors, click **Yes, I trust the authors**.

---

## 2. Open the terminal and make PHP available

Press **Ctrl + `** (backtick), or use **Terminal → New Terminal**.

```powershell
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v
```

Expected: a line starting with `PHP 8.2.x`. Re-run the first line after opening a
new terminal.

---

## 3. Run the automated tests

```powershell
& $php artisan test --filter='PmDeferral|GapDetector'
```

Expected: **51 passed**. For the whole project:

```powershell
& $php artisan test
```

Expected: **302 passed (901 assertions)** at the time F13 was delivered.

---

## 4. Reset and seed the demo data

> **Warning:** `migrate:fresh` deletes the local demo database and rebuilds it.
> It contains only synthetic data, so this is safe here.

```powershell
& $php artisan migrate:fresh --seed
```

The seed creates two deferrals:

| Plan | State | Why |
|---|---|---|
| X-Ray preventive maintenance | **Approved** | One week extension; calibration is current |
| Ultrasound preventive maintenance | **Pending** | Blocked by a failed safety record |
| ECG calibration PM | **None** | Category plan left overdue, so G5 can fire |

---

## 5. Start the website

From the project folder (`D:\BRACU\cse470\BioMedOps`), run:

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Leave the terminal open. In the browser go to:

```
http://127.0.0.1:8888/pm/plans
```

Stop the server later with **Ctrl + C**.

**Why this command (and not `php artisan serve`)?** On some Windows setups, `php artisan serve` fails to bind ports like 8000-8010 with `Failed to listen ... (reason: ?)` (Windows/Hyper-V excluded port ranges or local bind policy). The plain PHP built-in server on a free port (`8888`) works reliably. (`php artisan serve --host=127.0.0.1 --port=8888` may also work.)

---

## 6. Look at the seeded deferrals

On **PM Plans**:

1. The summary row shows a **Deferred** card with value **1**.
2. In the plan table, the **Deferral** column:
   - X-Ray plan → **Deferred**, with a revised date one week after the original.
   - Ultrasound plan → **Pending approval**.
   - ECG plan → **None** and status **Overdue**.
3. Scroll to **Deferral approvals**:
   - Deferral #1 is **Approved** and shows who approved it and when.
   - Deferral #2 is **Pending** and shows a red message:
     *“Approval blocked: asset "Ultrasound 02" has a safety record that failed …”*
   - The **Approve** button for #2 is disabled, but **Reject** is still allowed.

Check the X-Ray plan row: the **Next due** cell still shows the original date.
The approved revised date appears only in the deferral column/history. That is
the core acceptance criterion: the original due date is retained.

---

## 7. Submit your own request

Use a plan that has no pending/active deferral (for example the ECG plan).

> The ECG plan is overdue and has **no ECG asset** in the seed, so no calibration
> record blocks it.

1. Expand the plan under **Record maintenance activity**.
2. In **Deferral request**, choose a revised date after the original due date.
3. Choose **Biomed Engineer** as *Requesting as*.
4. Enter a reason of at least 10 characters, e.g.
   `Vendor calibration visit moved to next month.`
5. Click **Submit deferral request**.

Expected:

- a green flash message with the new deferral number,
- the plan’s **Next due** is unchanged,
- the **Deferral** column becomes **Pending approval**,
- the request appears at the top of **Deferral approvals**.

Try entering a revised date **before** the original due date. Expected: a red
error, no request created.

---

## 8. Approve or reject as a supervisor

In **Deferral approvals**, on the pending row:

1. Choose **Supervisor** under *Deciding as*.
2. Optionally type a decision note.
3. Click **Approve** or **Reject**.

Expected:

- **Approve** → status **Approved**, revised date stored, approver and decision
  time shown. The plan's **Next due** is still the original date.
- **Reject** → status **Rejected**, revised date cleared, original schedule still
  applies.
- After either decision, the buttons disappear; a decided request cannot be
  decided again.

Negative checks:

- Choose **Biomed Engineer** as the decider → red error; only a supervisor or
  administrator may decide.
- If the supervisor filed the request, their option is disabled and the service
  refuses self-approval.

---

## 9. Confirm the safety guard

The seeded Ultrasound deferral is already blocked. You can prove it directly:

1. In **Deferral approvals**, the warning names **Ultrasound 02** and the failed
   safety record.
2. The **Approve** button is disabled.
3. If you force the request through the service (for example from `artisan
   tinker`), it raises an error instead of approving.

Try changing the seed temporarily:

- Add a **passing** safety record with a future `valid_until` for Ultrasound 02.
- Reload the page: the block disappears and **Approve** becomes enabled.

A newer passing record supersedes an older failure for the same check type.

---

## 10. Confirm G5 in the database

G5 is stored by the gap scanner; the PM page itself shows the overdue plan.

```powershell
& $php artisan tinker --execute="dump(App\Models\GapFinding::query()->where('code','G5')->get(['subject_id','message'])->toArray());"
```

Expected: one G5 finding for the overdue **ECG calibration PM** plan. Its message
says the plan is overdue with no approved deferral.

After you approve a covering deferral for that plan, run the scanner again:

```powershell
& $php artisan tinker --execute="app(App\Services\GapDetector::class)->scan();"
```

Expected: the ECG G5 finding is resolved while the deferral still covers the due
date. Once the revised date passes, G5 returns if the PM is still not completed.

---

## 11. Check the audit trail

Every request and decision is appended to the F26 audit chain:

```powershell
& $php artisan tinker --execute="dump(App\Models\AuditEntry::query()->where('event_type','like','pm_deferral%')->get(['event_type','actor_role','subject_id'])->toArray());"
```

Expected event types: `pm_deferral.requested`, `pm_deferral.approved` (and
`pm_deferral.rejected` if you rejected one).

---

## 12. Troubleshooting

| Symptom | Fix |
|---|---|
| `could not find driver` | Use the bundled PHP path from step 2. |
| Page shows an old due date after approval | Correct: deferrals never edit `pm_plans.next_due_at`. |
| Approve button disabled | A blocking calibration/safety record exists, or the only decider is the requester. |
| `A revised date that passed…` error | The proposed date is now in the past; submit a new future request. |
| No G5 finding | The ECG plan is not overdue, or it already has an approved covering deferral. |
