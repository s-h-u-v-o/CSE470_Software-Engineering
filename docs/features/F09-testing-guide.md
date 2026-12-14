# F09 Testing Guide — VS Code (Windows, Beginner Friendly)

This guide shows how to test **F09 — Staffing Readiness and Service Availability**
using Visual Studio Code. No prior Laravel or PHP experience is assumed.

You will do three things:

1. Run the automated tests.
2. Run the website and check the Service Readiness page.
3. Optionally change demo data and watch the status change.

---

## 1. Open the project in VS Code

1. Open **Visual Studio Code**.
2. Click **File → Open Folder…**
3. Select this folder:

   ```
   D:\BRACU\cse470\BioMedOps
   ```

   Open `BioMedOps`, **not** its parent folder `cse470`.
4. If VS Code asks *“Do you trust the authors of the files in this folder?”*,
   click **Yes, I trust the authors**.

In the left sidebar (Explorer) you should see folders such as `app`, `database`,
`resources`, `routes`, and `tests`.

---

## 2. Open the VS Code terminal

1. Press **Ctrl + `** (the backtick key, below Esc), or use
   **Terminal → New Terminal**.
2. A panel opens at the bottom.
3. Make sure the terminal says **PowerShell** and the prompt looks like:

   ```
   PS D:\BRACU\cse470\BioMedOps>
   ```

If it is not PowerShell, click the small arrow next to the `+` in the terminal
panel, choose **Select Default Profile**, pick **PowerShell**, close the terminal
and open a new one.

> All commands in this guide are for **PowerShell**.

---

## 3. Make PHP available in the terminal

### Option A — Use the PHP already prepared on this PC (fastest)

This machine already has a working PHP download. Paste this into the terminal and
press Enter:

```powershell
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v
```

Expected output starts with:

```
PHP 8.2.36 (cli) ...
```

The `$php` variable only exists in the current terminal. If you close the
terminal, paste the first line again.

### Option B — Install PHP permanently (recommended for the future)

In PowerShell:

```powershell
winget install --id PHP.PHP.NTS.8.2 -e
```

Close VS Code completely, reopen it, open the terminal again, and check:

```powershell
php -v
```

If `php` is still not recognized, find where winget installed it:

```powershell
Get-ChildItem "$env:LOCALAPPDATA\Microsoft\WinGet\Packages" -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Select-Object -First 1 -ExpandProperty FullName
```

Add that folder to your user PATH, then restart VS Code. Ask for help if you get
stuck here.

### Verify the required PHP extensions

```powershell
& $php -m
```

You should see these names in the list:

```
curl
fileinfo
mbstring
openssl
pdo_sqlite
sqlite3
zip
```

If `pdo_sqlite` or `sqlite3` is missing, open `php.ini` (run `& $php --ini` to
find it) and remove the leading `;` from lines like `;extension=pdo_sqlite`.

---

## 4. Check that the project is ready

Run these three commands:

```powershell
Test-Path .env
Test-Path vendor\autoload.php
Test-Path database\database.sqlite
```

All three should print **True**.

If any prints **False**, jump to section 9 (repair steps), then come back here.

---

## 5. Reset and seed the demo data

> **Warning:** `migrate:fresh` deletes everything in the local demo database and
> recreates it. This is safe here because it only contains synthetic demo data.

```powershell
& $php artisan migrate:fresh --seed
```

This rebuilds the database and inserts the demo records used by F09.

For example, `Portable Ultrasound 05` is deliberately seeded as:

- **technically ready**, but
- **no roster shift** for the qualified Ultrasound operator.

That is the main F09 demo case.

> Re-run this command right before manual testing. The seeded X-Ray shift ends a
> few hours after seeding; if you seeded yesterday, the shift will be over.

---

## 6. Run the automated tests

### 6.1 Run the whole test suite

```powershell
& $php artisan test
```

Expected result:

```
Tests:    243 passed (729 assertions)
```

### 6.2 Run only the F09 tests

```powershell
& $php artisan test --filter='StaffingServiceTest|ServiceAvailabilityTest|ReadinessDashboardTest'
```

Expected result: **19 passed** tests:

```
PASS  Tests\Feature\ReadinessDashboardTest
PASS  Tests\Feature\ServiceAvailabilityTest
PASS  Tests\Feature\StaffingServiceTest

Tests:    19 passed
```

### 6.3 Run one test file

```powershell
& $php artisan test tests/Feature/ServiceAvailabilityTest.php
```

### 6.4 Run one specific test

```powershell
& $php artisan test --filter=test_technically_ready_but_unstaffed_shows_the_staffing_blocker
```

### 6.5 What the F09 tests prove

| Test file | Count | What it checks |
|---|---:|---|
| `tests/Feature/StaffingServiceTest.php` | 11 | Valid authorization + covering shift = staffed. Expired, future, wrong-category, or out-of-hours records do not count. Shift start/end boundaries and historical evaluation are correct. |
| `tests/Feature/ServiceAvailabilityTest.php` | 7 | Service is available only when technical **and** staffing readiness pass. The exact label `No qualified operator rostered` appears. Critical tickets, quarantine, out-of-service holds, and uncommissioned assets always block service. Releasing a hold restores availability. |
| `tests/Feature/ReadinessDashboardTest.php` | 1 | The `/readiness` page renders technical, staffing, and service availability correctly over HTTP. |

The tests use an **in-memory SQLite database** (`phpunit.xml`), so running them
does not change the demo database.

---

## 7. Run the website and test manually

### 7.1 Start the development server

In the VS Code terminal:

```powershell
& $php -S 127.0.0.1:8888 -t public
```

Expected output:

```
PHP 8.2.x Development Server (http://127.0.0.1:8888) started
```

Keep this terminal running. To run other commands, open a second terminal with
**Ctrl + Shift + `** (or the `+` button in the terminal panel).

### 7.2 Open the Service Readiness page

In your browser, open:

```
http://127.0.0.1:8888/readiness
```

You can also open `http://127.0.0.1:8888` and click **Service Readiness** in the
left sidebar.

### 7.3 What you should see

The page title is **Service Readiness**. It has four summary cards and a table.

With freshly seeded data, the table should match this:

| Asset | Technical Readiness | Staffing Readiness | Service Availability |
|---|---|---|---|
| X-Ray Machine 01 | Technically ready | Qualified operator on duty | Service available |
| Ultrasound 02 | Blocked by ticket | No qualified operator rostered | Blocked by ticket |
| ECG Machine 03 | Not ready | No qualified operator rostered | Not ready |
| Portable X-Ray 04 | Not ready | Qualified operator on duty | Not ready |
| Portable Ultrasound 05 | Technically ready | No qualified operator rostered | **No qualified operator rostered** |

Summary cards:

| Card | Expected value |
|---|---:|
| Total assets | 5 |
| Technically ready | 2 |
| Staffing covered | 2 |
| Service available | 1 |

### 7.4 What to verify

1. **Exact F09 wording**
   - The `Portable Ultrasound 05` row shows **No qualified operator rostered**.
   - It does **not** say the equipment is broken.
2. **Staffing gap is separate from equipment fault**
   - Under Service Availability for `Portable Ultrasound 05` it says:
     **“Staffing blocker only. Equipment is technically fit.”**
3. **Technical block wins**
   - `Ultrasound 02` shows **Blocked by ticket** even though staffing is also
     missing.
   - `Portable X-Ray 04` is not ready even though an X-Ray operator is on duty.
4. **Ready + staffed = available**
   - `X-Ray Machine 01` shows **Service available**.

### 7.5 Stop the server

Click in the terminal running the server and press **Ctrl + C**.

---

## 8. Optional: change data and watch the result change

These experiments use `php artisan tinker`, a command-line PHP console.

Start the website with `& $php -S 127.0.0.1:8888 -t public` in one terminal, then run these in
a second terminal.

### Experiment A — Give the Ultrasound operator a shift

The `Unrostered Op` is authorized for Ultrasound but has no shift.

```powershell
& $php artisan tinker --execute='\App\Models\RosterShift::create(["user_id" => \App\Models\User::where("email", "unrostered@biomedops.com")->value("id"), "start_time" => now()->subHour(), "end_time" => now()->addHour()]);'
```

Refresh `http://127.0.0.1:8888/readiness`.

Expected change:

- `Portable Ultrasound 05` becomes **Qualified operator on duty** and
  **Service available**.
- `Ultrasound 02` is still **Blocked by ticket**, because a technical block
  always wins.

### Experiment B — End the X-Ray operator’s shift

```powershell
& $php artisan tinker --execute='\App\Models\RosterShift::whereHas("user", fn ($q) => $q->where("email", "operator@biomedops.com"))->update(["end_time" => now()->subMinute()]);'
```

Refresh the page.

Expected change:

- `X-Ray Machine 01` becomes **No qualified operator rostered**.
- It remains technically ready, so the technical column stays green.

### Experiment C — Add a critical ticket to an available X-Ray

```powershell
& $php artisan tinker --execute='\App\Models\Ticket::create(["asset_id" => \App\Models\Asset::where("serial_number", "SN-XR-001")->value("id"), "reported_by" => \App\Models\User::where("email", "engineer@biomedops.com")->value("id"), "state" => "reported", "severity" => "critical", "description" => "Detector failure", "occurred_at" => now(), "recorded_at" => now()]);'
```

Refresh the page.

Expected change:

- `X-Ray Machine 01` shows **Blocked by ticket** and the blocker
  **Detector failure**.
- This proves a technical block takes precedence over staffing.

### Reset after experimenting

```powershell
& $php artisan migrate:fresh --seed
```

That restores the original demo state.

> If a `tinker --execute` command complains about quotes, run `& $php artisan
> tinker`, paste the PHP statement without the outer `--execute='...'` wrapper,
> press Enter, then type `exit`.

---

## 9. Repair steps if something is missing

### 9.1 `vendor\autoload.php` is missing

The project dependencies are not installed. In the project folder:

```powershell
Invoke-WebRequest https://getcomposer.org/composer.phar -OutFile composer.phar
& $php composer.phar install
```

This downloads Composer and installs all Laravel packages. It can take a few
minutes.

### 9.2 `.env` is missing

```powershell
Copy-Item .env.example .env
& $php artisan key:generate
```

### 9.3 Application key is empty

```powershell
& $php artisan key:generate
```

### 9.4 `database\database.sqlite` is missing

```powershell
New-Item -ItemType File -Path database\database.sqlite
& $php artisan migrate:fresh --seed
```

### 9.5 PHP was in the temp folder and disappeared

Windows may clean temporary files. Use **Option B** in section 3 to install PHP
permanently.

---

## 10. Troubleshooting

| Problem | Cause | Fix |
|---|---|---|
| `php : The term 'php' is not recognized` | PHP is not on PATH | Use `& $php ...` from section 3, or install PHP permanently and restart VS Code. |
| `could not find driver` | PDO SQLite extension is disabled | Enable `extension=pdo_sqlite` and `extension=sqlite3` in `php.ini`. |
| `No application encryption key has been specified` | `.env` has an empty `APP_KEY` | Run `& $php artisan key:generate`. |
| `Failed to open stream: No such file or directory` for `.env` | `.env` does not exist | Copy `.env.example` to `.env` and generate a key. |
| `vendor/autoload.php` missing | Dependencies are not installed | Run the Composer install in section 9.1. |
| `Database file at path ... does not exist` | SQLite file is missing | Create `database\database.sqlite`, then migrate and seed. |
| `Failed to listen ... (reason: ?)` / port busy | Port blocked/reserved or in use | Use `& $php -S 127.0.0.1:8888 -t public` (or another free port). |
| Tests fail with old data | Stale config or database | Run `& $php artisan optimize:clear`, then `& $php artisan migrate:fresh --seed`. |
| Page shows an old result | Browser cache or server not refreshed | Press **Ctrl + F5**, or restart the `php -S` server. |
| `migrate:fresh` asks for confirmation | It is destructive | Add `--force` only when you are sure it is the local demo database. |
| A test fails | Real bug or environment problem | Read the `FAIL` block: it shows the expected and actual values. Re-run only that test with `--filter=test_name`. |

---

## 11. Useful VS Code shortcuts

| Shortcut | Action |
|---|---|
| **Ctrl + `** | Open/close the terminal |
| **Ctrl + Shift + `** | New terminal |
| **Ctrl + P** | Quickly open a file by name |
| **Ctrl + Shift + F** | Search across the project |
| **Ctrl + B** | Show/hide the sidebar |
| **Ctrl + C** | Stop the running server or command |

### Optional extensions

You do **not** need any extension to run the tests. If you want nicer editing:

1. Press **Ctrl + Shift + X** to open Extensions.
2. Search for and install:
   - **PHP Intelephense** — PHP autocomplete and navigation.
   - **Laravel Blade Snippets** — Blade template highlighting.
   - **PHP Debug** — optional, for step-by-step debugging with Xdebug.

Running tests from the integrated terminal is the simplest and most reliable
workflow.

---

## 12. One-page checklist

```powershell
# 1. Open the BioMedOps folder in VS Code, then open the terminal.

# 2. Point to PHP (Option A)
$php = "C:\Users\ahsan\AppData\Local\Temp\opencode\php82\dist\php.exe"
& $php -v

# 3. Rebuild demo data
& $php artisan migrate:fresh --seed

# 4. Run all tests
& $php artisan test

# 5. Run only F09 tests
& $php artisan test --filter='StaffingServiceTest|ServiceAvailabilityTest|ReadinessDashboardTest'

# 6. Start the website
& $php -S 127.0.0.1:8888 -t public

# 7. Open in the browser
#    http://127.0.0.1:8888/readiness

# 8. Confirm this row:
#    Portable Ultrasound 05
#      Technical: Technically ready
#      Staffing:  No qualified operator rostered
#      Service:   No qualified operator rostered

# 9. Stop the server with Ctrl + C.
```

If all of that works, F09 is verified: staffing is derived correctly, the exact
unstaffed message is shown, and technical blocks always take precedence.
