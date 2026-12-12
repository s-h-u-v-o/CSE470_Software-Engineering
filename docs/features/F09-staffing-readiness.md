# F09 — Staffing Readiness and Service Availability

**Owner:** Ahsanur Rahman Niloy  
**Sprint:** 2  
**Status:** Implemented

## Refined requirement

For an asset at a given time `t`, derive staffing readiness from time-bounded operator records, then combine it with derived technical readiness to report service availability.

An asset is **staffing-ready** only when at least one operator has:

1. an `OperatorAuthorization` for the asset's category that is valid at `t`, and
2. a `RosterShift` that covers `t`.

If the asset is technically ready but staffing-ready is false, the UI reports:

> **No qualified operator rostered**

The equipment must not be described as broken. If technical readiness fails, the technical blocker remains the primary status even when an operator is rostered.

## Definitions

```
staffing_ready  = valid category authorization AND covering roster shift exists at t
service_available = technical_ready AND staffing_ready
```

- Authorization endpoints are inclusive: `valid_from <= t <= valid_to`.
- Roster shifts are half-open: `start_time <= t < end_time`.
- Service availability never overrides a technical block.
- No readiness or staffing flag is stored on the asset.

## Result truth table

| Technical readiness | Valid authorization | Rostered shift | Service available | Primary display |
|---|---|---|---|---|
| Ready | Yes | Yes | Yes | Service available |
| Ready | Yes | No | No | No qualified operator rostered |
| Ready | No | — | No | No qualified operator rostered |
| Blocked by critical ticket | Yes | Yes | No | Technical blocker |
| Quarantined / out of service | Yes | Yes | No | Technical blocker |
| Not commissioned | Yes | Yes | No | Not ready |
| Blocked | No | No | No | Technical blocker; staffing also reported separately |

## Implementation map

| Layer | File |
|---|---|
| Service | `app/Services/StaffingService.php` |
| Technical readiness dependency | `app/Services/ReadinessService.php` |
| Controller | `app/Http/Controllers/ReadinessController.php` |
| View | `resources/views/readiness/dashboard.blade.php` |
| Route | `GET /readiness` (`readiness.dashboard`) |
| Models | `OperatorAuthorization`, `RosterShift`, `Asset` |
| Seed demo | `database/seeders/DatabaseSeeder.php` (Portable Ultrasound 05) |

### Service API

- `statusFor(Asset $asset, ?DateTimeInterface $at = null): array`
  - Returns `staffed`, reason `state`, label, detail, authorized operators and rostered operators.
- `isStaffed(Asset $asset, ?DateTimeInterface $time = null): bool`
  - Backwards-compatible boolean wrapper.
- `availabilityFor(Asset $asset, ?DateTimeInterface $at = null): array`
  - Returns the technical result, staffing result, combined availability and the primary blocker.

## Tests

- `tests/Feature/StaffingServiceTest.php`
  - missing authorization, valid authorization and shift, authorized but not rostered, expired and future authorizations, wrong category, shift outside time, multiple operators, shift boundaries, historical evaluation.
- `tests/Feature/ServiceAvailabilityTest.php`
  - available, technically ready but unstaffed, critical ticket, quarantine, not commissioned, technical-block precedence, hold release recovery.
- `tests/Feature/ReadinessDashboardTest.php`
  - HTTP render, exact staffing label, technical blocker display and summary data.

Run:

```bash
php artisan test --filter='StaffingServiceTest|ServiceAvailabilityTest|ReadinessDashboardTest'
```

For a beginner-friendly, step-by-step walkthrough in VS Code, see
[F09 Testing Guide](./F09-testing-guide.md).

## Deliberate limits

- The dashboard evaluates current server time. The service accepts `t` so future reports can reuse the same derivation.
- Record versioning for edited authorization/roster history remains an F05 hardening concern; F09 reads the stored effective records.
- No new readiness flag or cached availability column was added.
