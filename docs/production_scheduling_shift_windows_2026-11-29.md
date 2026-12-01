# Production Scheduling — Overnight / Shift-Window Fixes (2026-11-29)

Scope: how the scheduler turns shifts into working time when a shift runs past midnight
(e.g. 22:00–06:00, 19:00–04:00, 14:00–00:00). Found by reading the code, then fixed on the user's
request ("log and properly fix them") on 2026-11-29.

File: `app/Domains/Production/Services/SchedulingService.php` (only this file changed).

Status key: **Open** = found, no decision · **Applied** = coded, `php -l` clean, not run in the app ·
**Verified** = checked by the user (only the user sets this).

---

## The rule the code now follows (one rule, all three places)

1. **A shift belongs to the day it starts on.** A 22:00–06:00 shift on Monday is Monday's shift;
   its 00:00–06:00 part falls on Tuesday's calendar date. Whether it is worked is decided by
   **Monday's** calendar (working day / holiday) — unchanged from before.
2. **End earlier than start = overnight**: the end moves to the next day. `14:00–00:00` ends at
   midnight. The break comes off the end of the window (unchanged).
3. **Windows are always taken in time order** (earliest start first), never in database order.
4. **Start = end is a 24-hour shift** (SW-06).
5. **Time is counted per resource, overlaps once** (SW-05): a machine's section shifts are merged
   where they overlap; a manual batch has only its own shift, so two batches never merge.
   Time a night shift of the day before still covers after midnight belongs to that day, so every
   minute is counted exactly once — the same windows are used by the slot finder, both
   working-minute walks, daily capacity and the overload minutes.

Private helpers (final lines after round 3; "old L…" below = before any fix):

| Helper | What it returns |
|---|---|
| `shiftWindowsOn($shifts, $day)` L1864 | Raw windows of the shifts that start on `$day` (overnight end +1 day, start = end = 24 h, break off the end, empty windows dropped), sorted by start. |
| `resourceWindowsOn($shifts, $calendar, $day, $tenantId, &$workingDays)` L1906 | The windows one resource has on `$day`: empty on a non-working day; overlapping windows merged (back-to-back shifts stay separate); minus what the day before's shifts still cover after midnight. Disjoint, sorted. Used for **planning** (slot finder, working-minute walks). |
| `resourceWindowsInDay(…)` L1964 | The part of those windows that runs inside one calendar day 00:00–24:00 (day before's night tail + this day up to midnight). Used for **counting per day** (capacity, job minutes) — SW-08. |
| `resourceMinutesInDay(…)` L142 | Minutes of `resourceWindowsInDay()` for one resource; `resourceDailyMinutes()` L134 and `calculateCapacity()` use it. |
| `isWorkingDayCached(…)` L1984 | `isWorkingDay()` looked up once per date for one walk / one work center. |

Changed methods (final lines): `resourceDailyMinutes` L134, `calculateAvailableSlot` L927,
`calculateCapacity` L1373, `addWorkingMinutes` L1749, `subtractWorkingMinutes` L1803,
`calculateOperationScheduledMinutesOnDate` L2677.

`workingIntervalsOnDate()` (added in round 1) was removed in round 2 — `resourceWindowsOn()`
replaces it.

---

## SW-01 — Slot finder: a start after midnight missed the rest of last night's shift · **Applied**

**Where:** `calculateAvailableSlot()` (forward), old L1050 / L1075–1085 / L1104.

**What was wrong:** the day loop started on `$from`'s own date, and windows were built only on that
date. With a 19:00–04:00 shift and `$from` = Tue 01:00, the only window was Tue 19:00 → Wed 04:00;
Tue 01:00–04:00 (Monday's shift, still running) was never offered. The operation waited for the
first window built on Tuesday's date (a 06:00 day shift if there is one, otherwise 19:00).

**Fix:** in forward mode the loop starts **one day early** (`$from − 1 day`, start of day) and runs
366 days instead of 365, so the reach is the same. Monday's day shifts end before `$from` and drop
out by the existing `searchStart >= searchFinish` check; only Monday's overnight window reaches past
`$from`. That look-back day never adds a `HOLIDAY_SKIPPED` warning (it is not a date the operation
was being scheduled on). Window building now goes through `shiftWindowsOn()` (same result as the
old inline code; backward mode still walks the windows latest first).

**Backward mode** was already right (windows are capped at the fixed `$from`, so an overnight
window of the day before is used up to `$from`) — not changed.

**Example after the fix:** shift 19:00–04:00, 2 h operation, earliest start Tue 01:00 → planned
Tue 01:00–03:00 (before: Tue 19:00–21:00).

## SW-02 — `addWorkingMinutes()` walked shifts in database order · **Applied**

**Where:** old L1790–1814.

**What was wrong:** `foreach ($shifts as $shift)` had no sort. Shifts come from
`whereIn('id', …)->get()` with no `orderBy` (`resolveResourceShifts()` L186,
`WorkCenterSection::shifts()` L145, merged per section in `WorkCenter::getEffectiveShifts()`), so in
practice they come by id. After each shift the cursor jumped to that shift's end, so with order
[Evening 14–22, Morning 06–14] and a start of Mon 07:00 the evening shift was used first and
Mon 07:00–14:00 was skipped (result too late).

**Fix:** rewritten on `workingIntervalsOnDate()` — intervals are sorted and merged, so database
order no longer matters.

**Used by (all now get the corrected time):** transfer-overlap ready time
(`calculateTransferReadyAt`), predecessor / successor gaps
(`calculateEarliestStartFromPredecessors`, `calculateLatestFinishFromSuccessors`), planner moves
(`CapacityPlanningService` L795 / 847 / 908 / 1021), capacity levelling
(`CapacityLevelingService` L169–203), what-if scenarios (`ProductionScheduleScenarioService`
L178–875), calendar drag (`SchedulingCalendarService` L673). Calls with no work centre
(`addWorkingMinutes(null, …)` — subcontract / calendar time) are unchanged.

## SW-03 — `addWorkingMinutes()` skipped a whole day after an overnight shift · **Applied**

**Where:** old L1813 + L1816.

**What was wrong:** after using an overnight shift the cursor became its end (e.g. Tue 06:00), then
the day step did `addDay()->startOfDay()` → **Wed 00:00**, so every Tuesday shift was skipped.
Any shift after the overnight one in the same loop was also built on Tuesday's date, because the
cursor's date had already changed mid-loop. Same "start after midnight" gap as SW-01 too.

Example: shift 22:00–06:00, start Mon 22:00, 10 h of work → returned **Thu 00:00** (should be
Tue 24:00 = Wed 00:00).

**Fix:** the walk now steps over **calendar days** (`$from`'s date first) with a separate time
cursor that only moves forward; the day being looked at never changes inside the loop. The
after-midnight tail of the day before is part of each day's intervals, so a Tue 01:00 start uses
Monday's night shift.

## SW-04 — `subtractWorkingMinutes()` never counted the after-midnight part of a shift · **Applied**

**Where:** old L1856 / L1870 / L1884.

**What was wrong:** each earlier day was entered at `subDay()->endOfDay()` (23:59:59), and the
overnight window was capped with `min($searchDate)`, so a Tue 22:00–06:00 shift only counted
22:00–23:59; Wed 00:00–06:00 was lost on every backward walk. It also relied on database order
through `$shifts->reverse()`.

**Fix:** same calendar-day walk as SW-03, backwards: latest interval first, cursor only moves back.
Used by `calculateLatestFinishFromSuccessors()` (now L2052).

---

## Applied — 2026-11-29

* Only `SchedulingService.php` changed (~216 lines touched). `php -l` clean.
* **Not run:** no tests, no schedule generated in the app (per your rule — you check it yourself).
  Existing tests that call these helpers: `tests/Feature/ProductionBackwardOverlapSchedulingTest.php`
  L293–351 (08:00–16:00 shift, day shifts only — same result expected) and
  `tests/Feature/Production/EnterpriseSchedulingTest.php` L986–989 (no work centre — unchanged path).
* No migration, no config, no view change.

## Applied — round 2, 2026-11-29 (SW-05, SW-06)

* Again only `SchedulingService.php` (now 175 insertions / 122 deletions against the last commit,
  rounds 1 + 2 together). `php -l` clean. No tests run, nothing run in the app, nothing committed.
* Traced by hand on the new code:
  * shifts 06–14 + 12–20, 12 h machine job from Mon 06:00 → finish **18:00** (was 16:00);
  * night 22:00–06:30 + morning 06:00–14:00, 2 h job from Tue 05:00 → **05:00–07:00** (was 06:30,
    the handover counted twice);
  * 24 h shift 06:00–06:00, 2000 min from Mon 10:00 → **Tue 19:20** (was: no time at all);
  * Batch A 08–16 and Batch B 10–18 on one section: a Batch A job 08–16 now counts **8 h** for
    overload (was 14 h); two batches on the same shift both start at 08:00 in parallel;
  * night 22–06, backward 120 min from Wed 03:00 → **Wed 01:00**;
  * existing test case (08–16, backward 55 min from Tue 08:30) → Mon 15:35, unchanged.
* **What can move in existing schedules / screens** when you regenerate or reload:
  * capacity of a machine whose section shifts overlap goes **down** to the union (e.g. 16 h → 14 h);
  * capacity of a section with a 24 h shift goes **up** from 0;
  * overload / batch-capacity screens stop showing false overloads for batches whose shift
    overlaps another batch's shift;
  * jobs on overlapping or 24 h shifts get earlier / correct finish times. Saved schedules are not
    changed until they are regenerated or moved.

## Applied — round 3, 2026-11-29 (SW-07 closed, SW-08)

* Only `SchedulingService.php` (231 insertions / 135 deletions against the last commit, rounds 1–3
  together). `php -l` clean. No tests run, nothing run in the app, nothing committed.
* Traced by hand (night shift 22:00–06:00, Mon–Fri calendar): job Mon 23:00 → Tue 03:00 → Mon 1 h,
  Tue 3 h; job Sat 02:00–04:00 → Sat 2 h, Fri 0; capacity Mon 2 h / Tue 8 h / Sat 6 h; day shift
  08–16 unchanged (job 09–11 → 2 h that day).
* **Check:** night-shift section → Capacity Planning daily grid / scheduling calendar: a job across
  midnight shows its hours split over the two days, no day shows more load than the job's own part,
  and the Saturday after a Friday night shift shows the 6 h of capacity it actually has.

## How to check SW-05 / SW-06 (for the user)

* Section with two overlapping shifts and a machine: schedule a long job — no hour of the overlap is
  used twice (finish later than before), capacity screen shows the union.
* Section with two manual batches on the same or overlapping shift: two operations, one per batch,
  at the same time — both planned in parallel, no conflict, Capacity Planning → batch view shows each
  batch with its own full shift and no false overload.
* A shift 06:00–06:00 assigned to a section: the scheduler plans on it around the clock; capacity
  for that section is 24 h minus break.

---

## SW-05 / SW-06 — decided 2026-11-29 (user: "fix both")

**User's rule for SW-05:** *"for machine it is fine, for manual batch there can be 2 diff batches
with same timing or overlapping so make sure they are planned properly."*

What that means in the code:

* **Overlap counts once only inside ONE resource.** A machine works its section's shifts → those
  shifts are merged (a 06:00–14:00 and a 12:00–20:00 shift give one 06:00–20:00 window).
* **Two manual batches are two resources** (two crews). Each batch works only its own shift, so two
  batches with the same or overlapping timing are **never merged and never block each other**:
  bookings, conflicts, capacity and overload are all counted per batch. Capacity of a section with
  two 08:00–16:00 batches = 8 h + 8 h.
* Checked and already per resource (no change needed): slot-finder bookings
  (`section_manual_production_id = batch`, L979–987 + in-memory L1018–1034), conflict detection
  (grouped per machine / per batch, L1473), capacity (`calculateCapacity` sums
  `resourceDailyMinutes` per machine and per batch), capacity levelling (`CapacityLevelingService`
  L113 `m…` / `b…` key), scenarios (`ProductionScheduleScenarioOperation::resourceKey()`), schedule
  lanes (`resourceKey()` L259, `Batch_<id>`).
* **Found and fixed (batch bug):** `calculateOperationScheduledMinutesOnDate()` measured every
  operation against **all** shifts of the work center. With Batch A on 08:00–16:00 and Batch B on
  10:00–18:00, a Batch A job 08:00–16:00 counted 8 h (A's shift) + 6 h (B's shift) = 14 h, and the
  batch capacity screen (`CapacityPlanningService` L354–371) showed Batch A overloaded. It now uses
  the operation's own resource shifts.

### SW-05 — Overlapping shifts of one resource counted twice · **Applied**

**Where:** slot finder, `resourceDailyMinutes()`, `calculateCapacity()` (no-resource fallback),
`calculateOperationScheduledMinutesOnDate()`.

**What was wrong:** each shift was its own window; overlapping shifts both offered the overlap.
A 12 h machine operation from Mon 06:00 on shifts 06:00–14:00 + 12:00–20:00 finished **16:00**
(should be 18:00). Daily capacity added both shifts in full (8 h + 8 h instead of 14 h). A night
shift 22:00–06:30 with a 06:00 morning shift (30 min handover) counted 06:00–06:30 twice.

**Fix:** new helper `resourceWindowsOn()` = the windows one resource has on one day:
1. the shifts that start on that day (`shiftWindowsOn()`), only on a working day;
2. **overlapping** windows merged into one (back-to-back shifts such as 06–14 + 14–22 stay two
   windows, so the existing "don't split a job around a booking" check behaves as before);
3. any part already covered by a night shift of the day before is left to that day (the earlier
   shift owns the minute). So every minute belongs to exactly one day and is counted once, and the
   windows never overlap — within a day or across midnight.

Used by the slot finder (forward and backward), `addWorkingMinutes`, `subtractWorkingMinutes`,
`resourceDailyMinutes`, the no-resource capacity fallback and the overload minutes. The
calendar-day helper `workingIntervalsOnDate()` added for SW-02..04 is replaced by it (same results
for SW-02..04, one rule everywhere).

### SW-06 — A shift with start = end (24-hour shift) gave zero time · **Applied**

Business rule WC-03 / `production_business_rules.md` L67: *start = end is a 24-hour shift.*
`shiftWindowsOn()` now uses `end <= start → +1 day`, so `06:00–06:00` is a 24 h window
(06:00 → next day 06:00). Because every scheduler builder now goes through that helper, this covers
the slot finder, both working-minute walks, `resourceDailyMinutes()`, `calculateCapacity()` and
`calculateOperationScheduledMinutesOnDate()`. Consecutive 24 h days join without a gap.

**Not changed (other modules):** `ProductionShift::isOvernight()` / `durationHours()` /
`working_hours` also treat start = end as 0 h, but `isOvernight()` and `durationHours()` are used by
**HRMS** attendance (`HrmsDashboardController` L603, `ProcessBiometricAttendance` L42/62), HRMS
overtime (`OvertimeRequestRepository` L502) and **Projects** (`ProjectMemberService` L148).
Production's own figure `clock_hours` (L100–113) already gives 24 h.

---

## Open — found while fixing, not changed (need your decision)

### SW-07 — The scheduler takes breaks out of shift time · **Closed — intended (user, 2026-11-29)**

The scheduler ends every window `break_minutes` early (`shiftWindowsOn()`), so a 08:00–16:00 shift
with a 30 min break gives 7 h 30 m of schedulable time and capacity. **User: "SW07 is not a bug, it
is intended."** No change. (WC-02 — breaks count as production time — applies to the Work Center
output / cost / labor figures in `SectionCalculationService`, not to scheduling.)

### SW-08 — A job across midnight on a night shift was counted on two days in full · **Applied (2026-11-29)**

**User's rule:** *"Only the parts that are able to run should be counted on each day. So technically
it will be counted on both days, but partly, not completely."* **Decision (user, 2026-11-29):
capacity is counted per calendar day as well**, so load and capacity match every day.

**What was wrong (checked in the code — it was NOT partial):** `calculateOperationScheduledMinutesOnDate()`
gave a night shift entirely to the day it starts on. A job Mon 23:00 → Tue 03:00 on a Mon 22:00–06:00
shift counted **4 h on Monday** (the whole job), and on Tuesday it touched no Tuesday window, so the
"outside shifts" fallback counted **3 h again** → 7 h of load for a 4 h job. A job Tue 02:00–04:00
counted 2 h on Monday + 2 h on Tuesday. Capacity also put the whole 8 h night shift on Monday and
0 h on Tuesday.

**Fix — every day counts only its own part (00:00–24:00):**
* New helper `resourceWindowsInDay()`: the resource's windows that run inside one calendar day =
  the after-midnight part of the day before's night shift + this day's shifts up to midnight.
  Mon 22:00–06:00 → Monday 22:00–24:00, Tuesday 00:00–06:00.
* **Job minutes** (`calculateOperationScheduledMinutesOnDate`): the part of the job inside this
  day's working time. Mon 23:00 → Tue 03:00 = **Mon 1 h, Tue 3 h**. Tue 02:00–04:00 = **Tue 2 h,
  Mon 0**. The "outside shifts" fallback now only fires when the job touches no working time of the
  day, and still only on a working day (unchanged rule).
* **Capacity** (`resourceDailyMinutes`, `calculateCapacity`): same split. A night-only section
  Mon–Fri: Mon 2 h, Tue–Fri 8 h, **Sat 6 h** (Friday's shift running into Saturday). Before:
  Mon–Fri 8 h, Sat 0.
* A shift is still worked only when the day it **starts** on is a working day. Its after-midnight
  part is counted on the next date **even if that date is a holiday** (the old "holiday = 0" early
  return in both methods is removed for that reason).
* Screens that use these (all loop day by day, none skip days on their own): overload detection,
  schedule capacity details, Capacity Planning (work center / machine / batch / daily grid),
  scheduling calendar heat-map, Production dashboard and Work Center dashboard "today".
  Multi-day totals stay the same except at the range edges (a night shift that starts on the last
  day of the range now counts only its part up to midnight).

---

## Sub-assembly (semi-material) operations in the scheduler — review 2026-11-29

User asked how the scheduler handles orders where a semi is missing and operations are added to
make it (scheduler only; MES checked in another session). **Generation is right:** every maker is
linked to each operation it serves (`syncPlannedTree` L2403–2428 / `SubAssemblyDependencyService`),
operations are planned in dependency order (`sortOperationsTopologically`), the consumer can start
only after **all** its makers finished (no transfer-batch early start — forward L2194–2200,
backward L2090), makers are timed for their own semi quantity, and planner moves / scenarios /
pre-release / calendar drag use the same strict rule. Three gaps — user: **"Log and fix all three."**

### SW-09 — "Change schedule start date" ignored the sub-assembly links · **Applied (2026-11-29)**

**Where:** `SchedulingService::reschedule()` (old L795–911), called by
`ProductionScheduleController::rescheduleStart` (route `schedules.reschedule-start`, menu item
in `schedules/show.blade.php` L28).

**What was wrong:** operations were taken in **sequence-number order** and
`calculateEarliestStartFromPredecessors()` got **no operation**, so it fell back to "every operation
with a lower sequence number is a predecessor" — the real links were never read. Sequence numbers
repeat on every BOM level, so a level-1 Op 20 could be planned before its level-2 maker Op 30, and
the strict finish-to-start rule for sub-assemblies did not apply. Frozen operations were put in the
list without their operation, so links to them could not be matched either.

**Fix:** same pattern as `partialReschedule()`: make sure the links exist
(`SubAssemblyDependencyService::ensure`), sort the schedule operations topologically
(`sortScheduleOperationsTopologically`), pass the order operation to
`calculateEarliestStartFromPredecessors()`, and give frozen entries their order operation. Duration,
frozen rule, machine check and the rest of the method stay as they are.

**Backward schedules (user's rule, 2026-11-29):** *"either do not show btn or make the error a
business rule."* → the menu item is **hidden** on a backward schedule, and the controller answers
with a plain business-rule message instead of the technical exception if the route is called anyway.

### SW-10 — Backward overlap used the order quantity instead of the operation's own quantity · **Applied (2026-11-29)**

**Where:** `calculateLatestFinishFromSuccessors()` overlap branch (old L2100–2123).

**What was wrong:** with overlap / transfer batches on, the first-batch size was
`min(batch, ORDER qty)` and the operation's full time was worked out for the **order** quantity. A
sub-assembly maker runs its own semi quantity (`target_produced_qty`, e.g. 9,469 for an order of 5),
so its latest finish was wrong: too early when the semi quantity is larger, too late when smaller (the
next maker could then start a batch that is not made yet). With no batch size set, backward took a
0-unit first batch (≈ full overlap) while forward takes the whole quantity (≈ finish-to-start).

**Fix:** the same rule as forward (`calculateEarliestStartFromPredecessors` L2210–2218 /
`calculateTransferReadyAt` L2011–2012): quantity = the operation's own target (order quantity only
when it has none); first batch = `min(batch, target)`, or the whole target when no batch size is set.

*Corrected from the review:* the overlap **flag** is not a difference — the `overlap_enabled`
accessor (`ProductionOrderOperation::getOverlapEnabledAttribute` L286–289) already reads
`queue_threshold_enabled` first, exactly like forward.

### SW-11 — A reschedule could plan an operation in the past · **Applied (2026-11-29)**

**Where:** `calculateEarliestStartFromPredecessors()` (old L2189–2235).

**What was wrong:** when an operation had predecessors it returned the latest predecessor time and
never compared it with the start date it was given. In a partial reschedule (work already started)
the completed makers keep their old planned finish — if that is in the past, the operation that
needs the semi was planned at that past time instead of from the new start date.

**Fix:** the result is never earlier than the start date passed in (`max(start date, predecessors)`).
Checked all callers: normal forward generation, planner moves (`CapacityPlanningService` L986) and
scenarios (`ProductionScheduleScenarioService` L840) — there every predecessor is already on or
after that date, so their results do not change; only the reschedule paths are affected.

### Applied — SW-09..11, 2026-11-29

| Item | File : line (after the change) |
|---|---|
| SW-09 links + topological order | `SchedulingService::reschedule()` L804–843 (ensure links L806–808, sort L809, frozen entries carry `order_op` L829, operation passed L842) |
| SW-09 business rule | `ProductionScheduleController::rescheduleStart` L427–430 — message: *"The start date can only be changed on a forward-planned schedule. This schedule is planned backward from its due date — generate it again to change its dates."* |
| SW-09 menu item hidden | `schedules/show.blade.php` L27–34 |
| SW-10 | `calculateLatestFinishFromSuccessors()` L2113–2131 |
| SW-11 | `calculateEarliestStartFromPredecessors()` L2248–2251 |

* The menu item / rule check is "schedule is not forward-planned" — that also covers the `manual`
  schedule type, which hit the same "only forward" error.
* `php -l` clean on both PHP files, `view:clear` done. No tests run, nothing run in the app,
  nothing committed.
* **Check:** (1) forward schedule of an order with semi makers → ⋮ → Change schedule start date →
  makers still before the operation that needs them, that operation starts only after the LAST maker
  finished; (2) a backward schedule → the menu item is gone; (3) backward schedule of an order whose
  maker operations have transfer batches → the makers' finish times line up with the next maker's
  start for the semi quantity; (4) order with finished makers → regenerate after a later date → the
  operation that needs the semi starts on / after the new date, not in the past.

*Seen, not changed (mirror case, not part of the three):* `calculateLatestFinishFromSuccessors()` does
not cap at the due date it is given either (backward partial reschedule with a frozen successor).

### Also seen (display only, not scheduler)

`WorkCenterDashboardController` L88–100 sums every shift of the work center per machine (no merge,
breaks taken off, start = end = 0) for today's "per-machine capacity" figure.

---

## How to check (for the user)

* Section with a 22:00–06:00 shift, order operation released after midnight (e.g. earliest start
  01:00): forward schedule should start at 01:00 inside the night shift, not at the next shift.
* Two shifts on a section where the later one was created first (higher id = earlier time), with a
  transfer-overlap operation: the successor's ready time should not skip the morning.
* Night shift 22:00–06:00, operation longer than one night: the next part continues the
  following night, not two nights later.
* Backward schedule on a night shift: the predecessor's latest finish should be able to fall at
  e.g. 04:00 (after midnight).
