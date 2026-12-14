# F11 Testing Guide — VS Code (Windows, Beginner Friendly)

This guide shows how to test **F11 — Availability Report** using Visual Studio
Code. No prior Laravel or PHP experience is assumed.

You will do three things:

1. Run the automated tests.
2. Run the website and check the Availability Report page.
3. Optionally change demo data and watch the numbers move.

---

## 1. Open the project in VS Code

1. Open **Visual Studio Code**.
2. Click **File → Open Folder…**
3. Select:

   ```
   D:\BRACU\cse470\BioMedOps
   ```

   Open `BioMedOps`, **not** its parent folder `cse470`.
4. If VS Code asks whether you trust the authors, click **Yes, I trust the
   authors**.

In the Explorer you should see `app`, `config`, `database`, `docs`,
`resources`, `routes`, and `tests`.

---

## 2. Open the VS Code terminal

1. Press **Ctrl + `** (the backtick key), or use **Terminal → New Terminal**.
2. Confirm the prompt looks like:

   ```
   PS D:\BRACU\cse470\BioMedOps>
   ```

All commands below are for **PowerShell**.

---

## 3. Make PHP available

### Option A — Use the PHP already on this PC (fastest)

```powershell
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v
```

Expected output starts with `PHP 8.2.x`.

The `$php` variable only lives in the current terminal. If you open a new
terminal, run the first line again.

### Option B — Install PHP permanently

```powershell
winget install --id PHP.PHP.NTS.8.2 -e
```

Close and reopen VS Code, then check `php -v`.

---

## 4. Check the project is ready

```powershell
Test-Path .env
Test-Path vendor\autoload.php
Test-Path database\database.sqlite
```

All three should print **True**.

If not, see section 9 of the
[F09 Testing Guide](./F09-testing-guide.md#9-repair-steps-if-something-is-missing).

---

## 5. Reset and seed the demo data

> **Warning:** `migrate:fresh` deletes the local demo database and rebuilds it.
> It only contains synthetic data, so this is safe here.

```powershell
& $php artisan migrate:fresh --seed
```

This rebuilds the demo data used by F11, including:

- commissioning events for X-Ray Machine 01, Ultrasound 02 and Portable
  Ultrasound 05,
- a planned preventive-maintenance window and an unplanned repair on X-Ray
  Machine 01,
- an unplanned repair on Ultrasound 02,
- 31 days of roster shifts for the X-Ray operator,
- no roster shift for the Ultrasound operator, so the Ultrasound assets stay
  unstaffed.

Re-seed right before manual testing if the demo database is old.

---

## 6. Run the automated tests

### 6.1 Whole suite

```powershell
& $php artisan test
```

Expected result:

```
Tests:    243 passed (729 assertions)
```

### 6.2 Only the F11 tests

```powershell
& $php artisan test --filter='AvailabilityReportTest|AvailabilityReportHttpTest'
```

Expected result:

```
Tests:    17 passed
```

### 6.3 One test file

```powershell
& $php artisan test tests/Feature/AvailabilityReportTest.php
```

### 6.4 One specific test

```powershell
& $php artisan test --filter=test_overlapping_planned_and_unplanned_downtime_counts_once_as_unplanned
```

### 6.5 What the F11 tests prove

| Test file | Count | What it checks |
|---|---:|---|
| `tests/Feature/AvailabilityReportTest.php` | 12 | Scheduled time only counts the operating calendar. Closed hours and closed weekdays are excluded. Planned/unplanned overlap counts once. Equipment and staffing gaps stay separate, while service unavailability is their union. Minutes are integer. Percentages use two-decimal integer basis points. Category calendars override the default. Uncommissioned assets and inverted windows are handled. |
| `tests/Feature/AvailabilityReportHttpTest.php` | 5 | The `/reports/availability` page renders, accepts an explicit window, rejects inverted windows and invalid dates, and shows an empty state when no assets exist. |

The tests use an **in-memory SQLite database** from `phpunit.xml`, so they do not
change the demo database.

---

## 7. Run the website and test manually

### 7.1 Start the development server

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Expected:

```
PHP 8.2.x Development Server (http://127.0.0.1:8888) started
```

Keep this terminal open. Use a second terminal (**Ctrl + Shift + `**) for other
commands.

If port 8000 is busy:

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Then use `http://127.0.0.1:8080` below.

### 7.2 Open the page

```
http://127.0.0.1:8888/reports/availability
```

Or open `http://127.0.0.1:8888` and click **Availability Report** in the left
sidebar.

### 7.3 What you should see

The page title is **Availability Report**. It has five summary cards, a
per-asset table, and an explanation panel.

With freshly seeded data and the default **last 30 days** window, the table
should look like this when the report is opened during operating hours
(08:00–18:00):

| Asset | Scheduled | Planned | Unplanned | Equipment unavail. | Staffing unavail. | Service unavail. | Service avail. |
|---|---:|---:|---:|---:|---:|---:|---:|
| X-Ray Machine 01 | ~18,000 | 60 | 90 | 150 | 0 | 150 | ~99.16% |
| Ultrasound 02 | ~18,000 | 0 | 90 | 90 | ~18,000 | ~18,000 | 0.00% |
| Portable Ultrasound 05 | ~18,000 | 0 | 0 | 0 | ~18,000 | ~18,000 | 0.00% |
| ECG Machine 03 | 0 | 0 | 0 | — | — | — | — |
| Portable X-Ray 04 | 0 | 0 | 0 | — | — | — | — |

`Scheduled` is about 18,000 minutes because the default window is 30 days and
the default calendar is 10 hours per day. The exact number can shift slightly
with the time of day when you open the page; the important part is that only
scheduled time is counted.

ECG Machine 03 and Portable X-Ray 04 are **not operational**, so their row shows
`Not yet commissioned.` instead of percentages. That is intentional.

### 7.4 What to verify

1. **Planned vs unplanned are separate**
   - X-Ray Machine 01 shows **60** planned minutes and **90** unplanned minutes.
2. **Equipment unavailable is planned + unplanned**
   - X-Ray Machine 01 shows **150** equipment-unavailable minutes.
3. **Staffing is a separate measure**
   - Portable Ultrasound 05 shows **equipment 100.00%** but **staffing 0.00%**.
   - The equipment is not described as broken.
4. **Service is the union, not the sum**
   - If equipment downtime and a staffing gap overlap, service unavailability
     does not double-count. The automated test
     `test_service_unavailability_is_the_union_not_the_sum_of_equipment_and_staffing`
     proves this.
5. **Only scheduled time is counted**
   - The planned X-Ray maintenance starts at 09:00, inside the 08:00–18:00
     calendar. Downtime outside those hours would be clipped.
6. **Not-commissioned assets are not given a fake 0%**
   - ECG Machine 03 and Portable X-Ray 04 show a note, not a percentage.
7. **Percentages are two-decimal integer math**
   - Example: 150 unavailable of 18,000 scheduled = 99.16%, not a floating-point
     value.

### 7.5 Try a custom window

Use the **From** and **To** fields and click **Update report**. For example,
pick a single day during the seeded X-Ray maintenance to see the minutes change.
Click **Last 30 days** to return to the default.

The report ignores any future time and tells you so under the form.

### 7.6 Stop the server

Click the server terminal and press **Ctrl + C**.

---

## 8. Optional: change data and watch the result change

Open a second terminal and point `$php` at the same executable as in section 3.

### Experiment A — Give the Ultrasound operator a shift

```powershell
& $php artisan tinker --execute='\App\Models\RosterShift::create(["user_id" => \App\Models\User::where("email", "unrostered@biomedops.com")->value("id"), "start_time" => now()->subDays(30)->startOfDay()->setTime(8, 0), "end_time" => now()->endOfDay()->setTime(18, 0)]);'
```

Refresh the report.

Expected change:

- Portable Ultrasound 05 staffing unavailability drops and its service
  availability rises.
- Ultrasound 02 still has unplanned downtime, so its equipment availability
  stays below 100%.

### Experiment B — End the X-Ray operator's shifts

```powershell
& $php artisan tinker --execute='\App\Models\RosterShift::whereHas("user", fn ($q) => $q->where("email", "operator@biomedops.com"))->update(["end_time" => now()->subMinute()]);'
```

Refresh the report.

Expected change:

- X-Ray Machine 01 staffing unavailability rises sharply.
- Its equipment availability stays the same, because equipment and staffing are
  separate measures.

### Experiment C — Change the operating calendar

Open `config/availability.php` and change the default to weekdays only:

```php
'default' => [
    'days' => [1, 2, 3, 4, 5],
    'start' => '08:00',
    'end' => '18:00',
],
```

Then clear the config cache and refresh:

```powershell
& $php artisan config:clear
```

Expected change:

- Scheduled minutes drop because Saturdays and Sundays are no longer counted.
- Downtime that fell on a closed day is excluded.
- The **Schedule** label under each asset changes to `Mon, Tue, Wed, Thu, Fri
  08:00-18:00`.

### Reset after experimenting

```powershell
& $php artisan migrate:fresh --seed
```

---

## 9. Troubleshooting

| Problem | Cause | Fix |
|---|---|---|
| `php : The term 'php' is not recognized` | PHP is not on PATH | Use `& $php ...` from section 3, or install PHP permanently and restart VS Code. |
| `could not find driver` | PDO SQLite is disabled | Enable `extension=pdo_sqlite` and `extension=sqlite3` in `php.ini`. |
| `No application encryption key` | Empty `APP_KEY` | `& $php artisan key:generate`. |
| `Failed to listen ... (reason: ?)` / port busy | Port blocked/reserved or in use | Use `& $php -S 127.0.0.1:8888 -t public` (or another free port). |
| The page shows old numbers | Config or browser cache | `& $php artisan config:clear`, then press **Ctrl + F5**. |
| `migrate:fresh` asks for confirmation | It is destructive | Add `--force` only for the local demo database. |
| A test fails | Real bug or environment issue | Read the `FAIL` block; it shows expected vs actual. Re-run just that test with `--filter=test_name`. |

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

# 5. Run only F11 tests
& $php artisan test --filter='AvailabilityReportTest|AvailabilityReportHttpTest'

# 6. Start the website
& $php -S 127.0.0.1:8888 -t public

# 7. Open the report
#    http://127.0.0.1:8888/reports/availability

# 8. Confirm:
#    - X-Ray Machine 01: 60 planned, 90 unplanned, ~99.16% service
#    - Portable Ultrasound 05: equipment 100.00%, staffing 0.00%
#    - ECG Machine 03 and Portable X-Ray 04: "Not yet commissioned."
#    - Percentages use two decimals and never count closed time.

# 9. Stop the server with Ctrl + C.
```

If all of that works, F11 is verified: planned, unplanned and unavailable minutes
are derived inside scheduled time, staffing unavailability is reported
separately, service unavailability is the union, and the percentages match the
hand-calculated ground truth in the tests.
