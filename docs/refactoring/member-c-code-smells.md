# Refactoring Member C's features (F15–F21): code smells and remedies

**Scope:** only my own code. That means the ticket workflow (F16), claim (F17), SLA clock (F18), escalation (F19), PM slot booking (F15), parts requisitions (F20) and the vendor log (F21).
- I did not touch any teammate's file.
- In `TicketService` and `SlaEngine`, a teammate added audit-trail lines in PR #15. Every one of those lines is unchanged; I refactored only the code around them.

**Rule followed:** a refactor changes *how* the code works, never *what* it does (slides 2, 3 and 5, "the two hats"). No feature was added and no test was changed.

## How we know behaviour did not change

| Check | Result |
|---|---|
| Full test suite, run after **every** step (baby steps, slide 8) | 400 passed, 1 skipped, before and after every step |
| Test files changed | **None.** The same tests prove the same behaviour. |
| 20-process race tests on real MySQL (F15 booking, F17 claim) | Pass |
| Public methods and constants | Unchanged. Only two additions: `TicketEvent::record()` and `SlaEngine::CLOCKS`. |
| Teammate's lines inside `TicketService` (22) and `SlaEngine` (14) | All present, character for character |
| Error messages, lock order, database writes, audit entries | Same text, same order, same values |

Each step is a separate commit on branch `refactor/member-c-code-smells`, so it can be reviewed or reverted on its own.

---

## Step 1: Move Method + Introduce Parameter Object (`TicketEvent::record`)

**Smells:**
- **Duplicated Code:** `TicketService` and `SlaEngine` each had their own private `record()` that built the same ticket-history row.
- **Feature Envy:** that code only used `TicketEvent`'s data.
- **Long Parameter List:** `record()` took 8 values, two of them a severity pair passed as loose strings or as a `[from, to]` array.

**Remedies:** Move Method (slide 37) and Introduce Parameter Object (slide 22).

```php
// Before (TicketService)
$this->record($locked, $actor, 'severity_reclassified', $locked->state, $locked->state, $from, $newSeverity, $reason);

// After: the method lives on the model whose data it writes
TicketEvent::record($locked, $actor, 'severity_reclassified', $locked->state, $locked->state, $reason,
    new SeverityChange($from, $newSeverity));
```

`App\Support\SeverityChange` is a two-field object: `from` and `to`.

## Step 2: Extract Method (one `lockTicket()` helper)

**Smell:** Duplicated Code, literal (slide 28). The line below was written in **8 places** across 5 services:

```php
Ticket::whereKey($id)->lockForUpdate()->firstOrFail();
```

**Remedy:** Extract Method into the trait `App\Support\LocksTickets::lockTicket()`. The lock-order rule from brief Section 14 is written next to it.

`VendorService` has one similar line that uses `->first()`. It is deliberately left as it is: it must not fail when the ticket is missing, so it is *not* the same code, and replacing it would change behaviour.

## Step 3: Extract Method in `TicketService` (F16, F17)

**Smells:** Long Method, Comments, Duplicated Code, Inappropriate Naming.

| Before | After |
|---|---|
| `claim()` had its two rejection checks inline | `assertClaimable()` |
| `reclassify()` had three state checks inline | `assertReclassifiable()` |
| `move()` had the state-machine guard inline | `assertTransitionAllowed()` |
| `// Pauses are only eligible while waiting; leaving that state ends any active pause.` above an `if` block | `endPauseIfLeavingWaitingState()`: the name replaces the comment (slide 15) |
| Four slightly different "text must not be blank" checks | One `requireText()` |
| `in_array($x, self::WAITING_STATES, true)` written three times | `isWaitingState()` |
| Closure parameters named `$t` | `$locked` |

`move()` now reads like a table of contents (slide 18): lock → check → change → record history → end pause → audit.

## Step 4: Rename + Extract Method + Decompose Conditional in `SlaEngine` (F18)

**Smell:** Inappropriate Naming, exactly as in slide 11. The interval maths used `$s`, `$e`, `$a`, `$b`, `$curStart` and `$curEnd`.

```php
// Before
$a = max($s, $pStart->getTimestamp());
$b = min($e, ($pEnd ?? $end)->getTimestamp());

// After
$clippedStart = max($windowStart, $pauseStart->getTimestamp());
$clippedEnd = $pauseEnd === null ? $windowEnd : min($windowEnd, $pauseEnd->getTimestamp());
```

- **Long Method:** `elapsedMinutes()` is split into its two real steps, `clipToWindow()` then `unionSeconds()`. Overlapping pauses are counted once.
- **Extract Method:** `evaluate()`'s inline closures become `firstEntryInto()`, `pauseIntervalsAsOf()` and `isPausedAt()`.
- **Decompose Conditional (slide 20):** the status `match` becomes `clockStatus()`, and `pause()`'s three refusal checks become `assertPausable()`.

The 32 hand-calculated SLA tests pass unchanged.

## Step 5: Decompose Conditional in the escalation chain (F19) and the G4 rule

**Smell:** Long Method with a complicated `if / elseif / else`.

```php
// Before
if (!$last) { $level = 1; }
elseif (!$c['stopped'] && $last->acknowledged_at === null && $last->level < count($chain)
    && $last->escalated_at->diffInMinutes($now, true) >= $step) { $level = $last->level + 1; }
else { continue; }

// After
$level = $this->nextLevel($this->latestEscalation($ticket->id, $clock), $clockResult, $now);
```

`nextLevel()` names each of the four climb conditions on its own line.

- **Data Duplication (slide 30):** the list `['response', 'resolution']` was typed in two files. It is now `SlaEngine::CLOCKS`.
- **G4 rule:** `hasEscalation()` and `findingFor()` are extracted, and `$c` is renamed `$clockResult`.

## Step 6: Extract Method + Introduce Parameter Object in PM booking (F15)

**Smell:** Long Method. `assertBookable()` was 55 lines doing eight checks. It is now a list of named checks, run in the **same order with the same messages**:

```php
private function assertBookable(PmPlan $plan, User $engineer, TimeSlot $slot, ?int $ignoreBookingId = null): void
{
    $this->assertPlanActive($plan);
    $this->assertNotInPast($slot);
    $this->assertIsEngineer($engineer);
    $this->assertAuthorizedForCategory($plan, $engineer, $slot);
    $this->assertRostered($engineer, $slot);
    $this->assertInsideMaintenanceWindow($plan, $slot);
    $this->assertPlanHasNoOpenBooking($plan, $ignoreBookingId);
    $this->assertEngineerIsFree($engineer, $slot, $ignoreBookingId);
}
```

- **Long Parameter List → Introduce Parameter Object:** `$start, $end` travelled together everywhere. They are now `App\Support\TimeSlot`, with `forPlan()` and `label()`. This is the same idea as the slides' `DateRange` example.
- **Duplicated Code:**
  - Booking create and close code repeated in `book`, `reschedule` and `cancel` becomes `createBooking()` and `closeBooking()`.
  - The plan lock becomes `lockPlan()`.
  - The audit timestamp format, written 3 times here and again in `VendorService`, becomes `App\Support\AuditTimestamp`.

The lock order, and the rule "take every lock before any plain read" (the fix for the MySQL race bug), are unchanged. The MySQL race tests confirm it.

## Step 7: Extract Method + Rename in parts (F20) and vendors (F21)

**Parts requisitions:**
- The "is anything still on order?" block becomes `resumeWorkIfNoPartsOutstanding()`.
- The state check becomes `assertCanRequestParts()`, and the part-number cleanup becomes `cleanPartNumber()`.
- Three blank-text checks become `requireText()`.
- `payload($r)` becomes `payload($requisition)`.

**Vendor log:**
- `scorecard()` was one long method. It now reads `visitsCalledIn()` → `scorecardRow()` for each vendor → `rankVendorsWithEnoughData()`. That method name replaces the old comment "Rank only vendors with enough finished visits…".
- Renames:
  - `$l` → `$visit`
  - `minute()` → `toWholeMinute()`
  - `update()` → `changeVisit()`
  - the notes expression → `appendNote()`

## Step 8: Extract Method in the race commands (F15, F17)

**Smell:** Duplicated Code, literal. `ClaimTicketCommand` and `BookPmSlotCommand` had the same five-line "sleep until `--start-at`" loop.

**Remedy:** it is now the trait `App\Console\Commands\Concerns\WaitsForStartSignal`.

---

## Smell → remedy summary (slide 40)

| Code smell | Where it was | Remedy used |
|---|---|---|
| Inappropriate Naming | `SlaEngine` interval maths, `$t`, `$c`, `$l`, `$r`, `minute()` | Rename Variable / Rename Method |
| Comments | "leaving waiting ends the pause", "rank only vendors with enough…" | Extract Method (the name replaces the comment) |
| Long Method | `assertBookable`, `escalateTicket`, `scorecard`, `elapsedMinutes`, `move`, `claim`, `reclassify`, `pause` | Extract Method, Decompose Conditional |
| Long Parameter List | `record()` (8 values), `$start` / `$end` pairs | Introduce Parameter Object (`SeverityChange`, `TimeSlot`) |
| Duplicated Code (literal) | ticket lock ×8, start-signal loop ×2, booking create / close | Extract Method |
| Duplicated Code (data) | `['response', 'resolution']`, audit timestamp format | One constant / one helper |
| Feature Envy | history-row building in two services | Move Method → `TicketEvent::record()` |

## Deliberately not changed

These were left alone because they belong to teammates, or because changing them would change behaviour.

- **Controllers and views for F15–F21.** A teammate changed them in PR #15 (real login instead of the "acting as" dropdown).
- **`EscalationController`.** It still has its own copies of `actor()` and `attempt()` that duplicate the shared trait. Merging them would delete a teammate's lines, and it would also add old-input flashing on errors, which is a visible change.
- **`VendorService`'s `->first()` ticket lookup.** It is not the same as `lockTicket()` (see step 2).
- **All tests.** Unchanged on purpose, so they are the proof that behaviour is the same.
