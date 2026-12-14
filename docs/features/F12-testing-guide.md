# F12 Testing Guide — VS Code (Windows, Beginner Friendly)

This guide shows how to test **F12 — PM plans with interval versions and due engine**
using Visual Studio Code. No prior Laravel or PHP experience is assumed.

You will:

1. Run the automated tests.
2. Run the website and open **PM Plans**.
3. Check that changing an interval does **not** rewrite an existing due date.
4. Check that completing a PM advances the due date correctly.

---

## 1. Open the project in VS Code

1. Open **Visual Studio Code**.
2. Click **File → Open Folder…**
3. Select:

   ```
   D:\BRACU\cse470\BioMedOps
   ```

   Open `BioMedOps`, **not** its parent folder `cse470`.
4. If VS Code asks whether you trust the authors, click **Yes, I trust the authors**.

---

## 2. Open the VS Code terminal

Press **Ctrl + `** (the backtick key), or use **Terminal → New Terminal**.
The prompt should look like:

```
PS D:\BRACU\cse470\BioMedOps>
```

All commands below are for **PowerShell**.

---

## 3. Make PHP available

```powershell
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v
```

Expected output starts with `PHP 8.2.x`. The `$php` variable lives only in the
current terminal; re-run the first line after opening a new one.

If PHP is not on this PC, install it once with:

```powershell
winget install --id PHP.PHP.NTS.8.2 -e
```

then reopen VS Code and use `php` instead of `& $php`.

---

## 4. Check the project is ready

```powershell
Test-Path .env
Test-Path vendor\autoload.php
Test-Path database\database.sqlite
```

All three should print **True**. If not, see the
[F09 Testing Guide](./F09-testing-guide.md#9-repair-steps-if-something-is-missing).

---

## 5. Reset and seed the demo data

> **Warning:** `migrate:fresh` deletes the local demo database and rebuilds it.
> It contains only synthetic data, so this is safe here.

```powershell
& $php artisan migrate:fresh --seed
```

This creates the F12 demo plans:

- **X-Ray preventive maintenance** — 90-day interval, last PM about 80 days ago,
  then a second **60-day** version effective about 5 days ago.
- **Ultrasound preventive maintenance** — 180-day interval, last PM about 30 days
  ago.
- **ECG calibration PM** — a **category** plan with a 30-day interval, last PM
  about 45 days ago.

---

## 6. Run the automated tests

### 6.1 Whole suite

```powershell
& $php artisan test
```

Expected:

```
Tests:    266 passed (798 assertions)
```

### 6.2 Only the F12 tests

```powershell
& $php artisan test --filter='PmServiceTest|PmPlansHttpTest'
```

Expected:

```
Tests:    23 passed
```

### 6.3 One test file

```powershell
& $php artisan test tests/Feature/PmServiceTest.php
```

### 6.4 One specific test

```powershell
& $php artisan test --filter=test_adding_an_interval_version_does_not_rewrite_the_existing_due_date
```

### 6.5 What the F12 tests prove

| Test file | Count | What it checks |
|---|---:|---|
| `tests/Feature/PmServiceTest.php` | 15 | Due date is last completion plus the applicable interval. Adding a version leaves the stored due date untouched. A later completion uses the newer version; a backdated completion uses the older version. Completions advance from the actual completion time. Version rows are append-only. Invalid intervals and targets are rejected. Overdue scope excludes future and inactive plans. |
| `tests/Feature/PmPlansHttpTest.php` | 8 | The `/pm/plans` page renders, shows overdue plans, creates plans, rejects an invalid interval and an unknown target, keeps the due date when a version is added, advances it on completion, and shows an empty state. |

The tests use an **in-memory SQLite database** from `phpunit.xml`, so they do not
touch the demo database.

---

## 7. Run the website and test manually

### 7.1 Start the development server

From the project folder (`D:\BRACU\cse470\BioMedOps`), run:

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Expected output includes:

```
PHP 8.2.x Development Server (http://127.0.0.1:8888) started
```

**Why this command (and not `php artisan serve`)?** On some Windows setups, `php artisan serve` fails to bind ports like 8000-8010 with `Failed to listen ... (reason: ?)` (Windows/Hyper-V excluded port ranges or local bind policy). The plain PHP built-in server (`php -S ... -t public`) on a free port such as `8888` works reliably. (`php artisan serve --host=127.0.0.1 --port=8888` may also work.)

Keep that terminal open. Use a second terminal (**Ctrl + Shift + `**) for other
commands.

### 7.2 Open the page

```
http://127.0.0.1:8888/pm/plans
```

Or open `http://127.0.0.1:8888` and click **PM Plans** in the left sidebar.

### 7.3 What you should see

The page title is **Preventive Maintenance Plans**. It has four summary cards, a
create-plan form, a plans table, and per-plan activity panels.

With freshly seeded data, the table should look like this (times are approximate):

| Plan | Target | Latest interval | Last PM | Due version | Status |
|---|---|---|---|---|---|
| X-Ray preventive maintenance | X-Ray Machine 01 | v2 · 60 days | ~80 days ago | **v1 · 90 days** | Scheduled |
| Ultrasound preventive maintenance | Ultrasound 02 | v1 · 180 days | ~30 days ago | v1 · 180 days | Scheduled |
| ECG calibration PM | ECG (category) | v1 · 30 days | ~45 days ago | v1 · 30 days | Overdue |

### 7.4 What to verify

1. **Due date = last PM + interval**
   - The X-Ray plan's last PM is about 80 days ago and its **due version** is
     `v1 · 90 days`, so the next due date is about 10 days from now.
2. **Changing an interval does not rewrite the due date** (core acceptance)
   - The X-Ray plan already has a **v2 · 60 days** version, but its due version is
     still **v1 · 90 days**. The stored due date did not move when v2 was added.
3. **Completing a PM advances from the actual completion**
   - Use the X-Ray activity panel, keep the completion time at now, and click
     **Complete PM**. The due date moves to now + 60 days and the due version
     becomes v2.
4. **A backdated completion uses the old version**
   - This is covered by the automated test
     `test_a_backdated_completion_uses_the_version_that_was_effective_then`.
5. **Overdue list is real**
   - The ECG category plan has a due date about 15 days in the past and shows a
     red **Overdue** badge.
6. **Category plans are labelled**
   - The ECG row says `ECG (category)` and `Category plan`.

### 7.5 Try a custom completion

1. Expand **X-Ray preventive maintenance** at the bottom of the page.
2. Change **Completed at** to a date inside the last 30 days.
3. Click **Complete PM**.
4. Confirm the next due date is the completion time plus 60 days (v2).

### 7.6 Try adding an interval version

1. Open the same activity panel.
2. Set **New interval (days)** to `120` and **Effective from** to now.
3. Click **Add version**.
4. Confirm:
   - the version history now shows v3,
   - the **Next due** date did **not** change,
   - the **Due version** still points at whichever version produced that due date.

### 7.7 Stop the server

Click the server terminal and press **Ctrl + C**.

---

## 8. Optional: change data and watch the result

Open a second terminal and point `$php` at the same executable as in section 3.

### Experiment A — Complete the X-Ray PM

Use the page as in section 7.5. Expected: the due date advances, and the due
version becomes v2 because v2 is now the version in effect.

### Experiment B — Add an earlier version (should be rejected)

Use the activity panel and set **Effective from** to a date before the latest
version. Expected: an error explaining that a new version must take effect after
the latest one. No version is created.

### Experiment C — Create a plan with no prior PM

In the create form:

- Plan name: `MRI quarterly PM`
- Applies to: X-Ray Machine 01
- Interval: `90`
- Leave **Last PM** empty
- Effective from: now

Expected: the plan's first due date is the effective time plus 90 days and the
Last PM column says `Not recorded`.

### Reset after experimenting

```powershell
& $php artisan migrate:fresh --seed
```

---

## 9. Troubleshooting

| Problem | Cause | Fix |
|---|---|---|
| `php : The term 'php' is not recognized` | PHP is not on PATH | Use `& $php ...` from section 3, or install PHP and reopen VS Code. |
| `could not find driver` | PDO SQLite is disabled | Enable `extension=pdo_sqlite` and `extension=sqlite3` in `php.ini`. |
| `No application encryption key` | Empty `APP_KEY` | `& $php artisan key:generate`. |
| `Failed to listen ... (reason: ?)` | Windows/Hyper-V excluded port range or local bind policy blocks that port | Use `php -S 127.0.0.1:8888 -t public` (section 7.1) on a free port. |
| A new version is rejected | It was effective before the latest version | Pick a later **Effective from** time. |
| The page shows old numbers | Browser cache or old database | `migrate:fresh --seed`, then **Ctrl + F5**. |
| A test fails | Real bug or environment issue | Read the `FAIL` block; re-run just that test with `--filter=test_name`. |

---

## 10. One-page checklist

```powershell
# 1. Open D:\BRACU\cse470\BioMedOps in VS Code, then open the terminal.

# 2. Point to PHP
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v

# 3. Rebuild demo data
& $php artisan migrate:fresh --seed

# 4. Run all tests
& $php artisan test

# 5. Run only F12 tests
& $php artisan test --filter='PmServiceTest|PmPlansHttpTest'

# 6. Start the website
& $php -S 127.0.0.1:8888 -t public

# 7. Open the page
#    http://127.0.0.1:8888/pm/plans

# 8. Confirm:
#    - X-Ray plan: latest interval v2 (60 days), due version still v1 (90 days)
#    - ECG category plan: Overdue
#    - Complete PM advances the due date from the completion time
#    - Adding a version leaves the existing due date unchanged

# 9. Stop the server with Ctrl + C.
```

If all of that works, F12 is verified: due dates are computed from the last PM and
the applicable interval version, and past due dates are not rewritten when an
interval changes.
