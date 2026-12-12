# F11 — Availability Report

**Owner:** Ahsanur Rahman Niloy  
**Sprint:** 2  
**Status:** Implemented

## Refined requirement

Report, inside a configurable **scheduled operating calendar**, the minutes that an
asset was planned-down, unplanned-down, or unavailable, plus its availability
percentage. Results must match hand-calculated ground truth.

The report keeps three distinct measures:

1. **Equipment availability** — planned and unplanned technical downtime.
2. **Staffing availability** — scheduled time with no qualified, rostered operator.
3. **Service availability** — the union of equipment and staffing unavailability.

## Definitions

```
scheduled_minutes          = report window ∩ operating calendar ∩ operational life
planned_minutes            = planned downtime ∩ scheduled time
unplanned_minutes          = unplanned downtime ∩ scheduled time
equipment_unavailable      = planned_minutes + unplanned_minutes
staffing_unavailable       = scheduled time with no valid authorization + covering shift
service_unavailable        = equipment_unavailable ∪ staffing_unavailable
equipment_availability_%   = (scheduled - equipment_unavailable) / scheduled * 100
staffing_availability_%    = (scheduled - staffing_unavailable) / scheduled * 100
service_availability_%     = (scheduled - service_unavailable) / scheduled * 100
```

Rules:

- All intervals are half-open `[start, end)`.
- Only **scheduled operating time** is counted. Nights, closed weekdays, time
  before commissioning, and time after retirement are excluded.
- Future time is never counted; the report end is clipped to `now()`.
- Planned/unplanned overlap counts once, as **unplanned**. This is inherited
  from the F10 `DowntimeLedger`.
- Service unavailability is the **union**, not the sum, so a repair during a
  staffing gap is not double-counted.
- Durations are integer minutes `(int) intdiv(seconds, 60)`.
- Availability uses integer basis points: `intdiv(available * 10000, scheduled)`,
  formatted to two decimals without floating-point math.
- If an asset has no scheduled time in the window, it is shown as
  **not operational** with a reason instead of a misleading `0.00%`.

## Operating calendar

The calendar is configured in `config/availability.php`:

```php
'default' => [
    'days' => [1, 2, 3, 4, 5, 6, 7], // ISO-8601: 1 = Monday, 7 = Sunday
    'start' => '08:00',
    'end' => '18:00',
],

'categories' => [
    'Ultrasound' => [
        'days' => [1, 2, 3, 4, 5],
        'start' => '09:00',
        'end' => '17:00',
    ],
],
```

Category overrides are keyed by `AssetCategory` name. Missing keys fall back to
the default.

## Implementation map

| Layer | File |
|---|---|
| Service | `app/Services/AvailabilityReport.php` |
| Downtime dependency | `app/Services/DowntimeLedger.php` (F10) |
| Controller | `app/Http/Controllers/ReportController.php` |
| View | `resources/views/reports/availability.blade.php` |
| Route | `GET /reports/availability` (`reports.availability`) |
| Config | `config/availability.php` |
| Models | `StatusEvent`, `Asset`, `OperatorAuthorization`, `RosterShift` |
| Navigation | `resources/views/layouts/app.blade.php` |
| Seed demo | `database/seeders/DatabaseSeeder.php` |

### Service API

- `forAssets(Collection $assets, ?Carbon $from = null, ?Carbon $to = null): array`
  - Returns `from`, `to`, per-asset `rows`, and `totals`.
  - Defaults to the last 30 days and clips `to` to now.
  - Throws `ValidationException` when the window is inverted.
- `forAsset(Asset $asset, Carbon $from, Carbon $to): array`
  - Returns one row with scheduled, planned, unplanned, unavailable, staffing
    unavailable and service unavailable minutes, plus basis points and formatted
    percentages.
- `formatBasisPoints(int $basisPoints): string`
  - Formats integer basis points as `99.83%`.

Each row also carries `operational`, `note`, and the resolved `schedule` label.

## How the sweep works

For each scheduled window the service builds boundary points from:

- the window start and end,
- every downtime interval from the F10 ledger,
- every authorization `valid_from` / `valid_to`, and
- every roster shift `start_time` / `end_time`.

Between consecutive boundaries the cause and staffing state are constant, so a
midpoint test is enough. Each sub-interval contributes exact seconds to
scheduled, planned, unplanned, staffing, and service totals. This avoids
off-by-one errors and double counting.

## Tests

- `tests/Feature/AvailabilityReportTest.php`
  - scheduled time excludes closed hours and non-operating weekdays,
  - unstaffed time is reported separately from equipment downtime,
  - planned downtime outside the calendar is clipped,
  - planned/unplanned overlap counts once as unplanned,
  - partial staffing gaps,
  - service unavailability is the union, not the sum,
  - two-decimal basis-point flooring,
  - category calendar overrides,
  - uncommissioned assets,
  - inverted windows,
  - totals across assets.
- `tests/Feature/AvailabilityReportHttpTest.php`
  - page render, explicit window, invalid window, invalid date, empty state.

Run:

```bash
php artisan test --filter='AvailabilityReportTest|AvailabilityReportHttpTest'
```

For a beginner-friendly, step-by-step walkthrough in VS Code, see
[F11 Testing Guide](./F11-testing-guide.md).

## Seeded demo data

`migrate:fresh --seed` creates:

- **X-Ray Machine 01** — commissioned, staffed for the last 31 days, with
  60 planned minutes (preventive maintenance) and 90 unplanned minutes (detector
  fault).
- **Ultrasound 02** — commissioned but unstaffed, with 90 unplanned minutes.
- **Portable Ultrasound 05** — commissioned but unstaffed, with no downtime.
- **ECG Machine 03** and **Portable X-Ray 04** — not commissioned, so they show
  as not operational with a reason.

## Deliberate limits

- The calendar is configuration-driven; there is no per-asset calendar editor.
  Per-category overrides cover the current scope.
- The report uses the existing F10 ledger instead of duplicating interval logic.
- The report uses **recorded downtime intervals**. It does not re-evaluate live
  technical readiness (F08) or live staffing readiness (F09) at report time; use
  the Service Readiness dashboard for the current instant.
- The report is read-only and stores no derived availability values.
- Operating calendars do not yet model holidays or one-off closures. A holiday
  can be added later without changing the minute math.
