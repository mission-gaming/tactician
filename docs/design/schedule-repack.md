# Design note: Schedule Repacking

**Status: IMPLEMENTED** in 0.2.0, with the additions under
[API additions](#api-additions-022) in 0.2.2, the fixes under
[Placement fixes](#placement-fixes-023) in 0.2.3 and the changes under
[Order and contiguity](#order-and-contiguity-030) and
[Objectives](#objectives-030) in 0.3.0. It was built from an external
brief (v2, the revision with an empty pinned set on the reference
instance). This note doubles as the decisions log of that
implementation: every judgement call made while building it is recorded
here, in the order it was made, so a later entry can replace an earlier
one. Where that happened the earlier entry says so.

## Position

Tactician can generate a schedule and decorate it with kickoffs; it cannot
repair one. The repack component takes events that already exist — some
immovable — and assigns every movable event a `(session, slot)` colour on a
declared irregular grid such that nobody is double-booked and each
participant's events within a session run back to back. Formally: interval
edge colouring of a multigraph, restricted per session, with pre-coloured
(pinned) edges. Proper colouring is always achievable (Vizing) modulo pins;
contiguity is NP-complete to decide and therefore *reported* when
unsatisfiable, never silently relaxed.

Deliberate deviation from house style, per the brief: infeasibility returns
an outcome carrying the schedule plus structured violations instead of
throwing. The operator needs "here is the schedule and its four
compromises", not an exception. `RepackOptions(throwOnViolations: true)`
exists as a convenience.

## Decisions log

1. **Brief validated before building.** Fixture v2 checked internally and
   against the prose: 14 participants, 71 movable events (59 pairings, 12
   doubled), 0 pins, 20 evacuated defaulted events; mis-pinned variant
   arithmetic confirmed (Fallowmead 15 events vs 12 free colours → shortfall
   3; Cinder Row's only free session-0 colour is slot 0; 4 pin-only outsider
   participants). Claims about `TimelineAssigner`/`TimelineDefinition`
   verified against source. No discrepancies found.
2. **Namespace and naming.** New top-level `src/Repack/`
   (`MissionGaming\Tactician\Repack`), sibling of `Timeline` per the brief's
   "new component alongside the timeline family". `SessionGrid` accepted as
   proposed; glossary gains **session** ("sitting" rejected — "session" is
   already natural English for a match night and does not collide with
   "round"). Graph-theory vocabulary ("colour") stays in docs/comments;
   the API speaks session/slot.
3. **`TimelineDefinition` untouched.** No shared abstraction extracted: the
   only genuinely shared logic is zoned-time parsing (`ZonedTime`) and ISO
   interval parsing (`TimelineDefinition::parseInterval`/`formatInterval`,
   already public static), which `SessionGrid` reuses directly.
4. **Event ids are strings** (like `Participant` ids). The fixture's
   integer ids are cast by the test/caller. Internal ordering is `strcmp`,
   used only for determinism, never exposed as meaning. **Replaced by
   decision 39**: the internal order is made from the request, and
   `strcmp` orders only what an outcome returns.
5. **Pins consume capacity and colours but are not re-emitted**:
   `RepackOutcome::getAssignments()` contains movable events only. Corrupt
   pin input (two pins double-booking a participant, pins overflowing slot
   capacity, pins off the grid) throws `InvalidConfigurationException` (the
   first as its subclass `PinConflictException`, which names the two events;
   capacity is checked before it, so two pins that also overflow their slot
   are reported as the overflow) —
   that is broken *input*, not an unsatisfiable *instance*.
6. **Violation scoping.** `ContiguityBroken`/`LateStart` are reported only
   for `(participant, session)` cells where the participant has at least one
   *movable* assignment; pinned slots count toward the occupancy pattern but
   purely-pinned sessions are historical fact the repacker cannot influence
   and are not reported as its compromises.
7. **`CapacityExceeded` is scoped structurally**: the nullable participant
   covers the two shapes the planner actually produces (a participant's
   demand vs its free positions — the Fallowmead case — and global grid
   overflow), with `demand`, `capacity`, and derived `shortfall`.
   Session-level exhaustion surfaces as `EventUnplaced`, not as a third
   scope.
8. **Over-capacity drop rule** (which events go unplaced when a participant
   needs more colours than exist): drop that participant's events against
   the opponents with the most slack (free colours minus load), tie-broken
   by event id descending. Deterministic and least damaging to everyone
   else's feasibility. Over-capacity participants are processed by largest
   shortfall first, then id. **Amended by decisions 34 and 35**: events
   between two over-capacity participants are dropped first, and every
   over-capacity participant is reported with its demand before any drop.
9. **Objectives 5 vs 6 trade** (consolidate vs finish early) is explicit:
   `RepackOptions(consolidationWeight: 3, earlyFillWeight: 1)` — integer
   weights, consolidation deliberately dominant by default because its
   absence is the documented failure of the caller-side implementation the
   brief replaces.
10. **Step budget**: single shared integer budget
    (`RepackOptions(stepBudget: 200_000)` default) counted in elementary
    search steps across Phase A improvement, Phase B backtracking nodes,
    and Phase C repair attempts. Bounded by steps, not wall clock, for
    reproducibility. **Amended by decision 36**: the last placement step
    has a second budget of the same size. **Amended by decision 49**: a
    budget below the default also shortens the searches that count their
    own work.
11. **Algorithm** follows the brief's three-phase shape:
    - **Phase A** assigns events to sessions (greedy by tightest
      participant first, scored by the two weights, capacity- and
      pin-aware) then improves by bounded single-event moves, then repairs
      slot-level parity (|{v : d_v > c}| must be even) by further moves —
      computed against pin-adjusted target sets, so pins are consulted
      *before* loads are fixed (the Cinder Row trap).
    - **Phase B**, as first built, packed each session by prefix-target
      matching: each participant's ideal slot set was computed around its
      pins (bridge internal gaps first, extend downward toward slot 0, then
      upward), and a bounded depth-first search placed one perfect matching
      per slot, so that success meant zero gaps and zero late starts.
      **Replaced by decision 16**: the shipped Phase B places each
      participant on a gap-free run that need not start at slot 0, tries
      the placements with the least total late start first, and still
      places one perfect matching per slot. Success means zero gaps; a
      late start is reported.
    - **Phase C** falls back to prioritized greedy packing
      (critical-participant-first) plus bounded repair moves within the
      session (direct moves, then two-colour alternating-chain (Kempe)
      swaps that preserve properness; chains containing a pinned event are
      unswappable), then a final cross-session sweep tries any remaining
      free colour anywhere before an event is declared unplaced.
      **Extended by decision 33**: what the sweep leaves over goes to a
      last placement step that moves placed events.
12. **Audit is a separate final pass** over pins + assignments producing
    the violation list from observed occupancy, so reported violations are
    facts about the returned schedule, not solver intentions. Double-booking
    is audited too even though the algorithm cannot produce it — the brief
    calls it "should be unreachable", and the audit is the proof.
13. **Fixture placement**: `repack-scenario.json` lives in
    `tests/Fixtures/` as a synthetic instance with the brief's structure
    (brief §9: fixture built from the file, tables must not drift). The
    regression test derives both the clean reference run and the
    mis-pinned variant (pins built from `evacuatedDefaultedEvents`) from
    that one file, and pins the fixture's own tables (counts, loads,
    labels, the mis-pinned arithmetic) so a hand edit cannot drift them
    silently. Slot concurrency for the fixture grid is 7 (14 participants
    ⇒ 7 simultaneous events).
14. **`RepackViolationsException`** (new, extends `SchedulingException`)
    carries the full `RepackOutcome` so opting into throw-on-violations
    loses nothing.
15. **Integer index normalization.** The fixture's numeric-string ids hit
    PHP's array-key coercion ("13371" becomes int 13371 as a key), which
    silently breaks strict comparisons. Rather than sprinkle casts, the
    orchestrator maps every event and participant id to a dense integer
    index at the boundary (index order = sorted-id order, so index
    tie-breaks are id tie-breaks) and the internal phases are purely
    integer-keyed. **Amended by decision 39**: the indexes are still
    dense integers, in an order that is no longer the id order.
16. **Intervals, not prefixes.** The brief's Phase B sketch (participant
    with load d occupies slots 0..d−1) turned out too strict on the real
    instance: a session holding an odd number of participants can never
    be prefix-packed (someone must sit out every slot), but sitting out
    the *first* slot is only a `LateStart` — an objective, not the hard
    constraint. The shipped model places each unpinned participant on a
    contiguous *run* of free position; run-placement parity reduces to a
    boundary-flip bitmask DP (`IntervalPlacement`), which gives Phase A a
    cheap infeasibility score and Phase B an enumerator of concrete
    placements ordered by total late-start depth, so
    gap-free-and-from-the-top is still tried first. Phase A's parity
    repair needed whole-participant eviction moves for exactly the
    odd-participant-count case (single-event moves cannot express "one of
    the thirteen has to go"), plus cross-session swaps.
17. **Late starts are not "unclean" failures.** The brief's acceptance bar
    is "zero and zero" = zero double-bookings, zero interior gaps
    (§9.5 lists late starts nowhere). The shipped result on the
    reference instance: 71/71 placed, 0 double-booked, 0 gaps, 7 late
    starts of depth 1–2 — several provably forced (odd participant count
    in a session ⇒ someone cannot start at slot 0). The regression test
    asserts the kinds separately rather than `isClean()`, which remains
    strict (any violation, late starts included, makes it false).
18. **Mis-pinned variant residue.** Beyond the specified expectations
    (`CapacityExceeded` Fallowmead shortfall 3, exactly those 3 unplaced,
    zero double-bookings, pins immobile), the variant leaves two 1-slot
    interior gaps caused by the pins — reported honestly, asserted
    loosely (the brief demands the capacity story, not gap-freeness,
    from the deliberately-wrong instance).
19. **`examples/index.php` was not updated** for example 19 at the time:
    it listed examples 1–12 only, and examples 13–18 had shipped without
    index entries. **No longer true**: since 0.2.1 the index and
    `examples/README.md` list every example, and
    `tests/Feature/ExamplesTest.php` fails when either is missing one.

## API additions (0.2.2)

Decisions made when the API was extended for a downstream consumer that
works in local wall-clock time and has no shared resource limiting a slot.
No placement, drop rule or reported number changed, and the golden
fixtures are untouched. Two decisions reject input that was accepted
before (31 and 32); the changelog lists them as output changes.

20. **A shape-only grid is the same class, not a second one.** The
    repacker reads slot counts and a capacity and nothing else, so a grid
    without instants needs no new algorithm, only a grid that can say "I
    have no instants". `SessionGrid::shapeOnly()` builds one. A second
    class would have needed an interface over both and a change to the
    type `RepackRequest` accepts; a flag on the one class changes no
    signature. The constructor's first two parameters were widened to
    carry the form (`array|int` session starts, a nullable interval),
    because a `readonly` class has one constructor and no other way to
    initialise its properties that static analysis accepts.
21. **A shape-only grid never invents an instant.** `getSessionStart()`,
    `getSlotInterval()`, `getSlotTime()` and `positionOf()` given an
    instant throw, and an assignment made on such a grid has a null
    kickoff, which `SlotAssignment::getStartsAt()` refuses to return.
    Returning a placeholder time was rejected: the consumer this is for
    was fabricating instants and ignoring the kickoffs, and a placeholder
    that looks like a time is how a wrong time reaches a user. What is
    thrown is an `UnavailableValueException`, a `\LogicException`, here
    and in decision 25. Asking is the caller's mistake, which
    `hasInstants()`, `hasStartsAt()` or `hasUnboundedCapacity()` would
    have prevented, not a configuration that cannot work. An
    `InvalidConfigurationException` was the first choice and was
    rejected for what it does to code that already exists: it is a
    checked exception, so `getStartsAt()`, `getSlotInterval()` and
    `getCapacityPerSlot()` would each have declared one, and static
    analysis would have reported every existing call to them after a
    patch upgrade, in code that never sees a shape-only grid.
22. **Wire shapes of existing grids do not change.** A shape-only grid
    serializes with `session_count` in place of `sessions`, `timezone`
    and `slot_interval`, and `fromArray()` reads that form only when there
    is no `sessions` key: that input threw before, so no input that
    worked reads differently. `session_count` beside `sessions` is still not
    read, as it was. It is a key of the grid, so it is not refused as an
    unknown one now that unknown keys are.
23. **Unbounded capacity is `null` in PHP and the word `unbounded` in
    plain data.** A null `capacity_per_slot` in plain data has always
    meant "not given, use 1", so null could not be given a second meaning
    without changing what existing configuration does; a string there
    threw before. The default stays 1 in this release.
24. **Unbounded means the number of events in the request, internally.**
    No slot can hold more events than the request has (movable and
    pinned), so that number never binds, and the planner's capacity sums
    cannot overflow as they would with `PHP_INT_MAX`. The result is the
    one any larger finite capacity gives (an invariant test holds the
    repacker to that). `intdiv(participants, 2)`, the value a caller
    would compute, is also never binding per slot, and was not used
    because with an odd number of participants it makes the planner
    report the grid as too small when what stops an event is its
    participants.
25. **`getCapacityPerSlot()` throws on an unbounded grid**
    (an `UnavailableValueException`); `getCapacityLimit()` returns the nullable
    value. The return type of the existing method is `int`, and any
    integer it returned for "no limit" would be used in arithmetic.
26. **`positionOf()` takes an ordinal or an instant.** A caller with its
    own slot records needs position ⇄ index; a caller with instants needs
    instant → position. Both are reverse lookups of the same grid, so one
    method takes either, and `ordinalOf()` is the forward direction of
    the first. A lookup that finds nothing returns null; only asking a
    shape-only grid about an instant throws.
27. **The budget flag is recorded where the budget is asked.** Every
    search learns that the budget is gone in one of two ways:
    `StepBudget::consume()` refuses a step, or `isExhausted()` answers
    true. Both set the record, so no phase has to remember to. The sites,
    for the record: `LoadPlanner` (`placeWithRelocation()`, `improve()`,
    `repairParity()` and its three move kinds), `IntervalPlacement`
    (`enumerate()` and `search()`), and `SessionPacker` (`matchNext()`,
    which raises the internal `BudgetExhausted`, and `repair()`). Every
    caller of `isExhausted()` asks only while it has more to search, which
    is what makes a true answer a search cut short; spending the last
    step on a search that then finishes is not exhaustion.
    `hasStepsLeft()` is the same question asked without recording
    anything, for the one caller that asks before it knows whether there
    is a search to stop: `IntervalPlacement::enumerate()`, which with no
    step left decides only whether a placement exists, and calls
    `isExhausted()` when one does.
28. **What the flag means.** False: the budget stopped nothing, so the
    run is the run any larger budget gives (an invariant test checks
    that). True: a search was cut short and a larger budget may differ.
    It is not in `toArray()`, because existing wire output may not gain a
    key in a patch release. Decision 36 says how the last placement step
    keeps this meaning, and decision 49 how the work limits that a budget
    below the default makes smaller do.
29. **The fingerprint is over named keys of `toArray()`.** The three
    lists are what an outcome is, and `toArray()` is already the pinned
    wire shape, so the values come from there. The keys do not: scheme
    `v1` lists the keys of each record class, and the fingerprint reads
    those and no others. Hashing whatever `toArray()` returns was
    rejected, because a key added to a wire shape in a later release
    would then change every `v1` fingerprint without a new scheme, and a
    specification that says "what `toArray()` returns" cannot be
    implemented from the page. A violation class from outside the
    library has no such list and is covered by its whole `toArray()`.
    The encoding is specified on `RepackOutcome::fingerprint()`:
    length-prefixed strings and counted lists (no value can be mistaken
    for two), map entries and the three record lists in byte order (so
    construction order cannot reach the hash), floats as their IEEE 754
    bytes (so no formatting setting can), SHA-256, and a scheme (`v1`)
    both in the hashed document and in front of the digest. `serialize()`
    and `json_encode()` were rejected: the first is a PHP-internal format,
    and the second writes floats by `serialize_precision`.
30. **The budget flag is not in the fingerprint.** The fingerprint
    answers "is this the plan that was shown?". Two outcomes with the
    same assignments, unplaced events and violations are the same plan,
    whichever budget produced them. Kickoffs are in it: the same
    positions at other times are not the same plan.
31. **Weights are bounded where the objective stops being an integer.**
    The planner's score is at most
    `earlyFillWeight × (sessions − 1) + 2 × consolidationWeight` in
    magnitude. Past `PHP_INT_MAX` PHP computes it as a float, where the
    smaller weight is lost to rounding. `RepackOptions` rejects a
    consolidation weight above half of `PHP_INT_MAX`; `RepackRequest`
    rejects the whole expression for its grid. Both reject on the range
    the objective can reach, without running it, so a request whose
    events happen never to reach the largest term is rejected as well.
32. **A malformed `RepackOutcome` is an `InvalidInputException`.** A list
    holding something else died with a PHP `Error` on the first method
    call. It is input to a value object, not a configuration, so it is
    reported the way the other value objects report theirs.

## Placement fixes (0.2.3)

Decisions made when three kinds of broken output were fixed in a patch
release: events left unplaced although a placement held them, an
over-capacity drop rule that dropped more events than needed, and
`CapacityExceeded` violations that understated demand or left a
participant out. No public signature changed. An outcome with no unplaced
event and no `CapacityExceeded` is byte-identical to the one 0.2.2
returned; the changelog lists what changed for the others.

33. **A last placement step moves placed events.** Phase A's single-move
    relocation and the final sweep never move an event that is placed, so
    an event they leave over stays unplaced however large the budget.
    `LeftoverRecolourer` runs after the sweep, only when an event is still
    unplaced, so an outcome with nothing unplaced is untouched by
    construction. It searches alternating paths (ejection chains: the
    event takes a position where one placed event is in its way, that
    event moves on in the same way, until one lands where nothing is in
    its way; where both participants are in the way, both events move and
    the path branches), the edge-colouring counterpart of an augmenting
    path, with a Kempe chain as one case. Each event moves at most once per
    search, so a search is linear in the placed events. Where no path
    exists, it tries an exchange: an unplaced event takes the position of
    one placed event, which leaves the schedule, and the exchange stands
    only when an alternating path, or one more exchange, then places
    another event. Every move is journalled and taken back unless the
    count of placed events rises, and every intermediate state is proper,
    respects pins and respects capacity. Placement comes before contiguity
    here, as it already did in the sweep: moved events can leave gaps and
    late starts, which the audit reports. Lifted events try their own
    session's slots first, to keep the planner's loads. A full exact
    search (an integer program, or a matching formulation over all
    positions) was rejected: it would not be bounded in steps, and the
    alternating paths reach the optimum on every instance tested (below).
    Two limits of the step's own, independent of the budget, bound the
    exchange search: two levels of exchange, and 2,000 exchanges per
    search; and no exchange is searched for once the placed count reaches
    a ceiling no placement can pass. The ceiling is the smallest of four
    bounds: all the events less the number no placement can hold (the
    planner's drop count when its search for shared drops finished, and
    otherwise the shortfalls less a bound on the shared drops that needs
    no search, decision 35); half the sum, over
    participants, of the smaller of event count and unpinned positions;
    the grid's places; and, position by position, half of each connected
    group of participants not pinned there, rounded down, and no more than
    the position's places. Without the first and the last, a request whose
    leftovers no placement can hold (only over-capacity drops left over, or
    a group with an odd number of participants, which leaves one of them
    out of every position) ran a hopeless exchange search: it spent the
    whole second budget, took a second or more where 0.2.2 took
    milliseconds, and reported the budget exhausted on an outcome 0.2.2
    reported without, identical otherwise. The ceiling does not see every
    request whose leftovers cannot be placed (a group of five linked to
    the next by one event makes the last bound count a pair at every
    position that only one position can hold), and on those the exchange
    search ran to its limits on every round: up to eight seconds on
    requests of 300 to 800 events that 0.2.2 repacked in under half a
    second. So the whole step also stops searching after 500,000 position
    checks (`WORK_LIMIT`, about a sixth of a second; more on a large
    request since 0.3.0, decision 48), a limit of its own
    like the others. It is about 25 times what the complete round robins
    of up to 40 participants and the small corpus need, which still reach
    their optimum; on a few requests it leaves an event unplaced that a
    longer search would have placed: on over-capacity requests near a
    full grid it cost one or two events on 20 of 120 requests measured,
    and on one request of 84 events it placed 65 where an unlimited search
    placed 67, always at least what 0.2.2 placed.
    Direct placements continue after it, so `no_slot_available` stays
    literally true.
34. **The over-capacity drops are offered to the last step too.** A
    participant can never hold more positions than it has free, so placing
    a dropped event cannot break its capacity; it only changes which of
    its events is the one that does not fit. Which events to drop decides
    what fits around them, and no rule on the event list alone gets it
    right every time (the small corpus has instances where dropping by
    opponent slack leaves an event over that dropping another would have
    placed). When the step places a dropped event, the reasons are given
    again from the events still unplaced, by the rule of decision 35;
    while every drop is still unplaced, the planner's reasons stand.
35. **Shared drops first, and demand before any drop.** An event between
    two over-capacity participants counts towards both shortfalls, so as
    many of those as can count twice are dropped first: a maximum
    b-matching on those events, each participant's b its shortfall. It is
    found by a depth-first search started from a greedy set, bounded by a
    fixed 100,000 nodes and not by the step budget, so that which events
    are dropped never depends on the budget (at the default budget and
    above, since decision 49: a smaller budget leaves the search its
    share of the nodes). The bound is not always
    enough: a dozen over-capacity participants sharing some forty events
    reach it, and the set found can then be smaller than the largest
    (18 where 20 exist), so the planner drops more events than the
    shortfalls need. The search reports whether it finished, or found a
    set as large as a bound that needs no search allows; only then does
    the last placement step take the drop count as the number of events
    no placement can hold, and otherwise it uses the shortfalls less that
    bound (half the sum, over the participants, of the smaller of the
    shortfall and the shared events). The step is offered the drops, so
    it places what the extra drops left out where it can. This search,
    run once by the planner and once more when the step relabels, is
    bounded by its nodes only, not by a step budget: about 40 to 65
    milliseconds each on 400 to 700 shared events. Each
    participant still short then drops by opponent slack, as decision 8
    said. A dropped event between two over-capacity participants names the
    one with the larger shortfall, then the lower id. Every over-capacity
    participant is reported, with the demand it had before any drop,
    largest shortfall first, then id: the order in which the planner always
    processed them, so an outcome with one over-capacity participant, or
    several that do not meet, reports exactly what it did. The grid's
    `CapacityExceeded` keeps its documented meaning (the events left after
    the participants' drops); it was not understated.
36. **The last step has a budget of its own, the same size.** On the
    largest requests the packing searches spend the whole budget before
    the sweep (the complete round robins of 24 and 40 in issue #48 did),
    so a step that drew on the same budget would never run where it is
    needed most. A second `StepBudget` of `RepackOptions::$stepBudget`
    steps is made for it, and every alternating-path node and every
    exchange spends one step. The searches before it stop exactly where
    they stopped in 0.2.2, because nothing they draw on changed. When the
    first budget is already spent the step runs anyway, on its own
    budget; when its own budget runs out it stops, keeps what it has
    placed, takes back the move it was in, and only direct placements
    (which are not a search) are made after that. `isBudgetExhausted()` is
    true when either budget stopped a search. Its documented meaning
    holds: when no budget stopped a search, every search ran to its own
    end, the step's limits of its own (depth, exchanges, ceiling, position
    checks) do not
    depend on the budget, and so a larger budget gives the same outcome;
    an invariant test checks it on the small corpus. (Since decision 49
    the limit on position checks does depend on a budget below the
    default, and a search that such a smaller limit stops is counted as
    one the budget stopped, which keeps the meaning.) The cost is that a
    repack can spend up to twice `stepBudget`, which the usage guide, the
    `RepackOptions` docblock and the `StepBudget` docblock state. An
    option to switch the step off, or to size its budget, was not added:
    a patch release adds nothing to the public signature. (Since decision
    90 the two budgets are the two pools of `Internal\RepackEffort`, and
    its docblock, not `StepBudget`'s, states the bound.)

## Grid correctness (0.3.0)

37. **Sessions that overlap are a configuration error.** The grid checked
    only that session starts ascend. Sessions at 20:00 and 20:25 with two
    slots 25 minutes apart put two positions at 20:25, and the repacker,
    for which collision is exact (session, slot) identity, placed one
    participant in both and reported no double booking. A grid is now refused
    at construction when the last slot of a session is at or after the
    start of the next (`OverlappingTime`). It throws, where the repacker
    reports: an unsatisfiable request is an outcome with violations, and
    a grid that contradicts itself is broken input, like a pin off the
    grid (decision 5). The check is on the slots a session declares, not
    on the ones a repack happens to fill, so a grid is valid or not
    whatever is placed on it. A shape-only grid has no instants and is
    not checked: its caller owns the times. The slots within a session
    are checked in the same pass (each after the one before it), because
    a slot interval that PHP adds as local time, one that `diff()`
    returned, puts two slots at one instant where the clocks skip an
    hour. The grid keeps the instants it computed there, so
    `getSlotTime()` and `positionOf()` read them and compute nothing.
38. **A slot is computed from its session's start.** `getSlotTime()` added
    the slot interval once per slot, each addition from the slot before,
    so a slot that landed in the hour the clocks skip moved every slot
    after it. It now adds the slots as one step from the session start,
    with the arithmetic the timeline uses
    (`Timeline\IntervalArithmetic`, internal). Slot intervals of hours
    and minutes, which is what a session has, are unchanged.

**The counts of a grid have stated limits** (0.3.0, with decision 37). A
grid that checks and keeps the instant of every position costs time and
memory in proportion to its positions, and the counts that make them up
are integers a caller gives: a `session_count` at the largest integer
raised a `ValueError` from `array_fill()` (as it did in 0.2.3), and a
slot count there looped without end in the check decision 37 added,
where 0.2.3 had built the grid at once and failed later, when the
positions of two such sessions were counted. No arithmetic replaces the check: where two slots
fall on one instant depends on the timezone's clocks. So the positions
are limited (`SessionGrid::MAX_POSITIONS`, 100,000 in 0.3.0 and
200,000 from 0.4.0) and every count is
refused above the limit before anything of its size is allocated or
visited. The value is set by the instant-based grid, some 80 MB and a
quarter to half a second at the limit, and applies to the shape-only one too,
so that one number describes a grid; one limit on the positions was
chosen over a limit for each count because the positions are what is
paid for. 0.4.0 doubled the limit (#175): a slot every five minutes for
a year is 105,120 positions (105,408 in a leap year), which 100,000
refused. Measured at one, two, five and ten times the old limit, every
cost rises in proportion to the positions: building an instant-based
grid takes about 0.4 KB a position and a repack about 1.2 KB, so 200,000
is some 80 MB for the grid and 250 MB for a repack of it, against 400 MB
and 1.1 GB at a million. 200,000 is the round number that covers a year
of five-minute slots with room to spare while a grid at the limit still
fits PHP's default memory limit of 128 MB; a repack of a grid of 100,000
positions or more needs a higher one, which was already so at the old
limit. The capacity has a limit for another reason
(`MAX_CAPACITY_PER_SLOT`, a million million): the planner adds it up
over the positions, and that sum left PHP's integers for a capacity near
the largest integer (a `TypeError` inside the repacker, in 0.2.3 as
well). The limit is the largest round number whose sum over the most
positions is far inside the integers, and it is far above the numbers
written to mean "no limit", which therefore keep working; a lower one
would have refused grids that 0.2.3 repacked. Within a session, the
slots of an interval made from a relative date string are now each
computed from the one before, which is what that interval's steps are:
computing each from the session's start cost the square of the slot
count in additions.

## Order and contiguity (0.3.0)

Decisions made when two things were changed in a minor release (issue
#49): the quality of a repack depended on how the caller named its
events and participants, and the session of each event was chosen by the
two weights before any slot was looked at, so a gap was reported where a
placement without one existed. Almost every outcome changes. No public
signature changed.

39. **The internal order is made from the request, not from the ids.**
    `StructuralOrder` orders the participants by their number of movable
    events (more first), then by the positions they are pinned at, then
    by the same facts about their opponents as far as that tells them
    apart (colour refinement, with the number of events against each
    opponent and the positions of the pins), and by id last. The events
    are ordered by their two participants and by id only between events
    of the same two. The issue asked for "degree, then id". That is not
    enough: in a round robin with rounds played every participant has
    the same degree and the same pinned positions, and on those requests
    an order by degree and id gave different counts under other
    participant ids (measured on round robins of 20 to 40 with five
    rounds played). So where refinement leaves a class of several
    participants, each of them is tried as the one to put first, and the
    one whose choice gives the refined classes the smallest description
    is taken; a class whose members can simply be exchanged (each has
    the same events against every third participant, as in a complete
    round robin) is put in id order without a trial. What this gives,
    stated exactly: the outcome is a function of the request written in
    that order, so two requests that differ only in their ids have the
    same outcome up to the names whenever they are written alike, and
    that is whenever the id only decided between participants a symmetry
    of the request exchanges. Then the number of events at every
    position, the unplaced counts by reason and the violations but for
    their names are equal, and the schedules are equal participant for
    participant up to such a symmetry (which of two like participants
    gets which part of the schedule follows the ids; it cannot follow
    anything else). It is not a canonical labelling, and no such thing is
    claimed. There are two exceptions, and a request is known for each
    on which the counts differ under other participant ids. Two
    participants that differ but have equal descriptions while the
    classes are still larger than one are ordered by id: take the
    Shrikhande graph and the four-by-four rook's graph side by side as
    one request (32 participants with six events each, 96 events), which
    refinement cannot tell apart and no symmetry exchanges; on 32
    sessions of three slots with one event to a slot it came back with
    83 late starts under one naming and 84 under another (every event
    placed, no gap, no budget spent), and on tighter grids with other
    numbers of gaps. No request that was not built for the purpose has
    shown this (none of 31,000 relabellings of 10,000 generated
    requests). And past the work limit of the ordering the classes left
    are split no further and are put in id order. The limit is 1,500,000,
    counted as one for every participant looked at and one for each of
    its opponents, and it is sized for the hardest request of 40
    participants: a complete round robin with one round played, where
    everybody is alike and no two can simply be exchanged, needs
    1,330,000 (under a tenth of a second), with 36 participants 870,000
    and with 42 participants 1,620,000, which is past it. The limit was
    600,000 at first, on the reasoning that five rounds played need
    100,000 to 500,000; with one round played a round robin of 36, 38 or
    40 then came back with other counts under other ids (40 on sessions
    of four, five and six slots: no gap, nine gaps and ten gaps under
    three namings), which is a request a season one round old makes. The
    refinement itself also stops at the limit: a chain of participants
    takes one pass for every two of them, and without that a chain of
    3,000 took 1.5 seconds to order where it now takes 0.15. This limit
    is the one work limit that no step budget makes smaller (decision
    49). A full canonical
    labelling (individualisation and refinement with a search over every
    choice, pruned by the symmetries found) was rejected: on a request
    where everybody is alike and no two can simply be exchanged, its
    search tree without that pruning has a factorial number of leaves,
    and with it the work is more than the repack it serves. An event id
    decides only which of the events between the same two participants
    is which, with no exception. What an outcome returns is ordered as
    before: assignments and unplaced events by event id, violations by
    kind and then participant id and session, over-capacity participants
    by shortfall and then id (the audit and the orchestrator sort for
    that, since the indexes no longer do). Two ties changed with the
    indexes: an event dropped between two over-capacity participants of
    the same shortfall names the one first in the structural order, not
    the lower id; and of an over-capacity participant's events against
    opponents of the same slack (decision 8) the one dropped is the last
    in the repacker's order of events, not the one with the highest id.
40. **The events are split into rounds before any session is chosen.**
    A round is a set of events that can share a slot. `RoundColouring`
    lays the rounds on the grid's positions in grid order, around the
    pins: it is a proper edge colouring onto positions, with the pinned
    events already coloured. The planner then takes the events round by
    round. Its greedy choice by the weights is the same code as before;
    what changed is that the session it prefers is now one that packs,
    because it is filled with whole rounds (every participant of a round
    has an event in every slot) and not with everything a few
    participants have between them, which is what an order by
    participant gave. The number of rounds aimed at is the
    fewest there can be (the most events any participant has, or the
    events over the capacity if that is more). Each event first tries
    those rounds, starting at the one its two indexes add up to: on a
    complete round robin of an even number that is the circle method and
    leaves nothing to search for. Several events between the same two
    participants start in successive blocks of rounds, which makes a
    round robin of several legs one circle per leg. What is left over is
    placed by `LeftoverRecolourer`, first on those rounds alone and then
    on the whole grid. Searching the first rounds alone before the rest
    of the grid matters: without it an event that did not fit at once
    went to a spare position at the end, and the rounds had holes (1,166
    gap slots in the raw layout over 84 season-like requests, against
    205 with it). The search has no step budget, only its own limit on
    position checks, so the order of the events never depends on the
    caller's budget (true as written until decision 49, and since then
    of the default budget and every larger one: a smaller budget leaves
    the search its share of the limit). Cutting that limit to under a third for speed was
    measured and rejected (191 gaps over the same 84 requests against
    93).
41. **The rounds are a schedule too, and it is returned when it is
    better.** The planned schedule is compared with the rounds as they
    were laid out: the rounds are returned when they leave fewer events
    unplaced, or as many with fewer gap slots. That is where "contiguity
    ahead of consolidation" is decided: the planned schedule is the
    weights' choice, the rounds are made with no regard to them, and gap
    slots decide between the two. On a tie the planned schedule stands,
    so the weights still decide whenever they cost no gap. Late starts
    are not compared: they are an objective like the weights. Passing
    the rounds to the packer as a starting point for its fallback was
    tried and dropped: the planner moves enough events between sessions
    that the starting point no longer fits.
42. **A schedule that still has a gap is searched for a better one.**
    `GapSearch` is a depth-first search over placements, each event
    tried where it is, then everywhere else, then (while no more events
    are left out than were) nowhere, cut where the gap slots a
    participant can no longer close reach the best found. It takes a
    placement only with strictly fewer gap slots, as many events placed,
    and no event left out that a free position holds, so
    `no_slot_available` stays literally true. The events that have to do
    with a gap are decided last, so the search changes them first: on a
    large request it searches the neighbourhood of the gaps, and on a
    small one every placement. It spends from the second budget and
    stops after 200,000 position checks of its own (about a tenth of a
    second; twice as many closed no further gap on the 84 season-like
    requests; a share of them below the default budget, decision 49).
    Against an exhaustive search
    (`RepackBruteForce::fewestGapSlots()`), 3,000 random requests of up
    to seven events and eight positions all came back with the fewest
    gap slots any placement of as many events has; half of the limit
    was enough for all of them. A local search by alternating
    chains between any two positions was considered first and not
    built: it cannot change which event is left out, and it stops at a
    schedule one exchange cannot improve, which on small requests is
    not the best one.
43. **One session's exact search has a share of the budget.** A session
    with no gap-free packing can keep its search going to the last step,
    and every session after it was then packed greedily. The search of
    a session now gets a quarter of the steps left when it starts.
    A search its share stops is recorded as a search the budget stopped.
    It had a cost the budget did not show: with a share each, every
    session of a request whose sessions do not pack did work that one
    session used to do, some of it not counted in steps. On 800 events
    among 200 participants a repack took 3 seconds on sessions of 12
    slots where 0.2.3 took 0.3, and 10 seconds at 16 slots where it took
    3.7 (with 767 and 1,104 gap slots for 1,336 and 1,703). Decision 47
    says what that work was and what was done about it. A complete round
    robin on sessions that wide packs without a search and takes
    milliseconds.
44. **What did not get better.** Late starts are not an aim of any of
    this, and the reference scenario has 10 where it had 7 (no gap
    either way). Requests with many pins and sessions of unequal length
    still end with gaps and a spent budget more often than not at 30 to
    40 participants: the planner still decides sessions before slots,
    and the rounds only make its choices better. The searches are
    heuristics on another order of events, so a request can come back
    worse than it did. Of 11,860 generated requests compared with 0.2.3
    one by one, none places fewer events (decisions 45 to 48; 23 did
    before them) and 146 place as many with more gap slots (241 before
    them), 380 gap slots more between them, against 3,385 that are
    better by events placed, then gap slots, then late starts; the
    changelog has the table. Of the 146, 63 are runs a budget stopped.
    Round robins of an odd number of participants gain next to nothing
    in sum (376 gap slots for 372 on 142 of them without pins, more on
    27 and fewer on 34; 408 before the third schedule): a round of an
    odd number leaves one participant out, and where that is in the
    middle of a session the round laid out as it stands has a gap, so
    the rounds are no schedule there and it has to come from the
    planner, whose order of events 0.2.3 happened to be given at random
    by the ids of these requests. Taking the number of rounds
    from the participants as well as from the capacity (no round holds
    more events than half the participants, so an odd round robin needs
    one round more than its participants have events) was measured: the
    layout was quicker and the gaps were the same, and it was left out.
    One of the four repack
    benchmarks is slower (70 ms to 154 ms): 0.2.3 packed that request
    without a search, and the layout leaves 35 of its 770 events over
    after the first pass, which the search then fits into the same 39
    rounds with 260,000 position checks, 0.1 seconds. That work is what
    gives the planner whole rounds, so it was not cut. Putting the positions first throughout, and deciding
    sessions from them, is the design this points to and was not
    attempted here.
45. **The last placement step searches further, because the events
    placed come first.** Compared request by request with 0.2.3 (11,860
    generated requests), the change of order as it first stood placed
    fewer events on 23 of them, and on a round robin of 40 with ten pins
    on a grid it fills exactly (768 of 770). All but a few are requests
    in which participants have more events than positions, or the grid
    fewer places than events: 0.2.3 filled every place, and the new plan
    ended one place short with nothing the step could do about it. Which
    events of an over-capacity participant are left out decides whether
    the rest can fill the grid, the order of the events decides which
    are dropped first, and the step could change that by one exchange at
    a time and no further. Four things changed in it. Every single
    exchange is tried before any chain of two (the search went depth
    first, and spent its 2,000 nodes under the first few unplaced events,
    several of them copies of one pairing; a copy is now skipped, and so
    is an exchange of an event for another of the same two
    participants). Between the two it tries an exchange that takes two
    events out: the unplaced event takes a position where both its
    participants have an event, both leave, and two of the events
    waiting must then be placed; that is what leaves a state in which
    every unplaced event has two events in its way wherever it goes,
    which is where the round robin of 40 stood. Before either, a
    position with room takes one more event along an augmenting path
    among the events placed there and the unplaced ones, as a matching
    is augmented: any number of events out and one more in, at one
    position. And an alternating path may move an event an exchange
    brought in (it could not, and on a request of six events that left
    one out that fits). The moves spend steps of the second budget and
    count towards the step's own limit of position checks, as the others
    do. A swap of the chain between two positions, tried for every pair
    of positions an unplaced event's participants are free at, was built
    and taken out again: on the 11,860 requests no request placed fewer
    events than 0.2.3 with it or without it once the augmenting path was
    there, and the totals differed by one event and four gap slots.
    Without both, two requests of 30 and 36 participants placed one
    event fewer than 0.2.3.
    A move that rearranges placed events without placing one more, so as
    to make room for a later move, was not built: it has no measure to
    steer by, and the third schedule (decision 46) is the cheaper way to
    start from somewhere else.
46. **A third schedule, in the order of the participants, where the
    first two leave something to gain.** The stronger step alone still
    left five of the 11,860 requests with fewer events than 0.2.3 placed
    (three of them new ones: the round layout uses the same step, so its
    rounds changed, and with them the order of every event). No order of
    the events is best for every request: with the step as it was, the
    events taken round by round placed fewer than 0.2.3 on all 24
    requests (that is how they were found), taken by their participants
    on 8 of them, and in a third order made from the request on 10, not
    the same ones. So
    where the schedule chosen from the first two places fewer events
    than the ceiling of the last placement step (a bound no placement
    passes), or has a gap after the search for fewer gap slots, the
    events are planned, packed and swept once more in the order of their
    two participants, the last placement step and the search for fewer
    gap slots are run on the result, and it is returned when it places
    more events, or as many with fewer gap slots; on a tie the earlier
    schedule stands. That order is what 0.2.3 had in effect, with the
    structural order of the participants in place of their ids, so the
    outcome is still a function of the request written in that order
    and depends on the ids exactly as far as decision 39 says. It is
    made on what the two budgets have left and has none of its own: a
    repack still spends at most twice `stepBudget`, and a request whose
    searches spent the first budget gets a third schedule from the
    greedy packing only. A schedule that is already clean, or that
    places as many events as the ceiling and has no gap, costs nothing
    more. With both changes, none of the 11,860 requests places fewer
    events than 0.2.3 did, 52 place more, and the requests that place as
    many with more gap slots went from 241 to 148; the round robin of 40
    places all 770. The cost is time on the requests that are not clean:
    the 11,860 took 281 seconds in all where they took 220 (0.2.3: 106),
    and the 84 season-like requests of decision 40 took 16.8 seconds
    where they took 11.0 (0.2.3: 20.6), with 79 gaps for 93. Decision 48
    has the figures as they are with that decision too. More orders
    would be more of the same trade and were not added. What is still
    worse than 0.2.3 is in decision 44.
47. **The table of a session's exact search is paid for in steps.**
    Before it enumerates run placements a session works out, for every
    participant, the cheapest way to each parity mask: a table of up to
    two to the power of its slot count entries a row, which was not
    counted in steps. With a share of the budget for each session
    (decision 43) every session built one. A row now costs 16 steps for
    every full 1,024 entries, charged to the search's share before the
    row is made, and a table the share cannot pay for is given up: the
    session is packed greedily, and the outcome says a budget stopped a
    search. A row of fewer than 1,024 entries is free, which is every
    row of a session of up to seven slots, so those sessions spend
    exactly the steps they spent and no outcome on them changes (the
    reference implementation in the tests still spends the same). At
    the default budget the rows that are paid for come to at most 12.8
    million entries in a repack. The slowness measured on wide sessions
    had a second cause, and the larger one at twelve slots: the repair
    that follows a failed search counted the events of a slot, and
    looked up a participant's event in a slot, by going through every
    event of the session at every step, so a step cost work in
    proportion to the session, and with a share for each session the
    repair ran in all of them where it used to find the budget spent.
    It keeps both up to date as it moves events now; it makes the same
    moves and the outcomes are the same. On 800 events among 200
    participants a repack takes 0.9 seconds on sessions of 12 slots, 2.6
    at 16 and 10 at 18, where the first version of this change took 3.4,
    9.9 and 21 and 0.2.3 took 0.3, 3.7 and 17; the memory at 18 slots
    went from 890 MB to 16 MB. What is left at 16 slots and more is the
    planner's parity score and the check made on a spent budget, which
    still work through every mask of a session and are not counted in
    steps; no session of more than 20 slots is reasoned about that way,
    which bounds them. Twelve slots are still three times slower than
    0.2.3 on that request, because every session's search and repair
    now run where one did, and that is what the share is for.
48. **The step's limit on position checks grows with the request.**
    The 11,860 requests are of 40 participants at most and most are much
    smaller. On 151 larger and harder ones (round robins of 39 and 40
    with up to 400 events pinned, of two legs with 100 pinned, 800
    random events among 12 to 800 participants, on grids from too small
    to roomy), decisions 45 and 46 still placed fewer events than 0.2.3
    on 11, by one to five events (13 before them). With six times the
    limit of 500,000 position checks (decision 33) they placed as many
    or more on every one of them, most with far fewer gaps: the step
    was stopped while it was still placing events. A fixed number of
    checks is not the same amount of search on every request. An
    alternating path lifts each placed event once at most and looks at
    each position for it a few times, so the events times the positions
    is about what one search that fails costs, and 500,000 checks are
    the work of some five hundred of them on 45 events and 7 positions
    and of five on 770 events and 39. The limit is now 100 checks for
    every event and position, never fewer than 500,000 (so a request of
    up to 200 events on 25 positions has the limit it had) and never
    more than 3,000,000: without the upper end a round robin of two legs
    among 40 (1,460 events on 75 positions) had 11 million each time the
    step ran, and took eight seconds. It is fixed for a request and does
    not depend on the budget, like the limit it replaces, and the round
    layout has it too (decision 49 changes that below the default
    budget, and only there). With 50 for every event and position two of the
    eleven were still short; a limit on the work since the last event
    was placed, in place of a larger one, left two short as well. On
    the 151 requests none places fewer events than 0.2.3 now and 34
    place more (104,693 events for 104,392, 9,463 gap slots for 22,166);
    three place as many with more gap slots. With decisions 45 and 46,
    the 11,860 requests place 214,357 events (0.2.3: 214,288; this
    change as it first stood: 214,314) with 2,504 gap slots (10,024;
    3,382), none places fewer events than 0.2.3 and 146 place as many
    with more gap slots (241). The cost is time on requests that leave
    events over or keep a gap. The 11,860 took 288 seconds in all (0.2.3:
    106; as it first stood: 220), the slowest 1.8; the 84 season-like
    requests of decision 40 took 19.7 seconds (20.6; 11.0), with 77 gaps
    for 93; and the 151 took 148 seconds where 0.2.3 took 79, a round
    robin of 40 with pins 0.75 seconds at the median and 3 at most, one
    of two legs a median of 2 seconds and 4.8 at most, where 0.2.3 took
    0.9 and placed ten events fewer. A repack runs the step up to four
    times (twice for the round layout, once for each planned schedule),
    so its work in this step is at most 12 million position checks,
    some four seconds. It is longest for nothing where the leftovers
    cannot be placed and the ceiling does not see it: 800 events of one
    participant against three others, of which 60 fit, took 0.2 seconds
    and takes 1.5. A bound from a set of participants that every event
    touches would see that one, and was not added here.
    A second review compared with 0.2.3 on requests made another way,
    and "none places fewer" does not hold outside the two sets above.
    Of 200 round robins of 16 to 40 participants with an eighth to a
    half of their events pinned at positions drawn at random, on a grid
    with a place for every event or one position to spare, 11 place
    fewer events than 0.2.3 (by one to three), 100 place more, and the
    200 place 55,265 for 54,946 with 904 gap slots for 1,557; they took
    0.56 seconds at the median and 3.1 at most where 0.2.3 took 0.1 and
    1.4. Of 600 larger requests of mixed kinds two place fewer and 35
    more; of 7,500 small ones of the over-capacity kinds none does and
    41 place more; of 320 seasons of 20 to 40 participants with whole
    rounds pinned none does and 144 place more. The ids of those
    requests put the events in no order, which is the order 0.2.3 took
    them in, and on nine of the eleven the step places as many as 0.2.3
    or more with forty times its limit of position checks and fifty
    times its limit of exchanges, in two to five times the time: the
    limit is a trade and those requests are where it is paid. The same
    review made the exchange search depth-first again in a copy of the
    source and compared: over 600 large requests the copy placed four
    events more in all (more on three requests, fewer on one) and over
    2,500 small ones as many on every request, so trying every single
    exchange before a chain of two is neither needed nor harmful on
    anything measured, which is why no test holds it. And it measured a
    budget of one step, where nearly all the time left is the round
    layout (decision 40), whose limit does not depend on the budget: up
    to 2 seconds on 807 events, against 0.06 with the layout's search
    switched off (and 780 events placed for 793). Giving the layout a
    share of this limit in proportion to a budget below the default
    would make `stepBudget` bound the time, and would make the rounds,
    and so the outcome, depend on the budget where the budget flag is
    false today; it was left as a decision to take, and is taken in
    decision 49.
49. **A budget below the default shortens every search, and says so.**
    `RepackOptions::$stepBudget` is the caller's one control over the
    work of a repack, and decisions 39 to 48 had put most of that work
    where it did not reach. A step is one node of a search, and a node
    of the last placement step or of the search for fewer gap slots
    looks at every position; the round layout spends no step at all.
    Each of those stops at a limit on its own work, and the limits did
    not depend on the budget. So a budget of one step shortened the
    planning and the packing and nothing else: seasons of 40
    participants over two legs with rounds played took 0.67 seconds at
    the median and 1.6 at most where 0.2.3 took 0.07 and 0.15, round
    robins with scattered pins 0.27 and 1.3 where it took 0.008 and
    0.035, and the slowest request found (two legs among 29, 807
    events) 2.0 seconds where it took 0.03. Some 97% of what was left
    was the round layout. What was decided, each point on its own:

    - **The limits are scaled, in proportion, below the default budget
      only.** A search that counts its own work gets
      `min(1, stepBudget / 200,000)` of its limit, rounded down
      (`StepBudget::workLimit()`; 200,000 is the default of the option,
      which the limits were sized with, held equal to it by a test). At
      the default and above every limit is what it was, so every
      outcome at those budgets is what it was, byte for byte: 13,293
      generated requests (662,766 movable events), repacked at the
      default by a copy of the source as it stood and by this, and
      4,533 of them also at twice the default and 2,000 at the largest
      budget there is, gave the same assignments, unplaced events,
      violations, fingerprint and flag on every one. A larger budget than the
      default was not given larger limits: that would have changed
      outcomes above the default, where the flag was false.
    - **Which limits.** The last placement step's limit on position
      checks (decision 48), wherever it runs: twice for the round
      layout, which gets a budget of its own for the purpose with steps
      that do not run out and the caller's budget for the share, and
      once for each planned schedule. The search for fewer gap slots
      (200,000 position checks, decision 42). And the planner's search
      for the events two over-capacity participants share (100,000
      nodes, decision 35), which runs once for each planned schedule and
      again when the unplaced events are given their reasons, and ran to
      its whole limit whatever the budget: giving the unplaced events
      their reasons took 34 of the 136 milliseconds a season of 40 took
      at one step. The limit of 2,000 exchanges for one exchange search
      and its depth of two (decision 33) are not scaled: an exchange
      spends a step and counts position checks, so both of the others
      already bound it.
    - **What a share of the shared-events search changes in the
      report.** Found by the last review, and a consequence of the
      point above, not a change to it. Until this decision that search
      was the same at every budget, so the capacity violations of a
      request were too. The over-capacity participants still are (their
      demand and capacity are counted before any event is dropped). The
      grid's own violation is not: it counts the events left after the
      drops for the participants (decision 35), and a search with a
      share of its nodes can drop more than the shortfalls need. A
      budget of one step leaves the search no node at all (its share of
      100,000 rounds down to none) and the greedy set stands. Of 6,000
      generated requests of 5 to 11 events with over-capacity
      participants, 201 have the grid's violation at the default; at one
      step 31 of them came back without it and one with a smaller
      demand, at 10 steps 27, at 100 steps 3, at 2,000 none. It was
      never reported where the default does not report it and never
      with a larger demand, and the flag was true on every outcome
      whose capacity violations were not the default's. The reasons of
      the unplaced events follow in the same way: with a smaller shared
      set more of them are `ParticipantOverCapacity` (on 120 of the
      6,000 at one step, where it was 14 before this decision, and on
      12 at 100 steps, where it was none). A floor of nodes for this
      search, like the one of the last placement step, was measured and
      not taken here: 100 nodes brought the 31 back on those small
      requests, but of 300 larger ones (up to five participants with
      more events than positions each, 167 with the grid's violation at
      the default) the grid's violation at one step was still not the
      default's on 18 at a floor of 1,000 nodes and on 13 at 5,000,
      where it is not on 44 without a floor: a floor mends the small
      requests and not the report. The usage guide says what a caller
      can and cannot read from an outcome below the default.
    - **The order of the participants is not scaled.** A share of its
      work limit (decision 39) would send requests back to their ids
      that the whole limit orders, and the ids would then decide more at
      a small budget than at a large one: a third exception to the
      invariance of decision 39, and one that depends on an option. It
      was tried: with a share, round robins of 8, 12, 16 and 20 with
      three rounds played came back as other schedules under other
      participant ids at a budget below the default. Left whole it costs
      what it costs at the default, at most about a tenth of a second
      whatever the request, up to about a third under `LeastChurn` (12 milliseconds on the seasons of 40 measured
      here), and the invariance holds at every budget as decision 39
      states it, with its two exceptions and no third: 2,840 requests
      at budgets of 1, 100, 2,000 and 20,000 steps, each under three
      other namings (34,080 relabellings), came back the same in
      everything that can be said without an id.
    - **A floor: one position check for every event and position.** The
      last placement step never has fewer, whatever the budget
      (`LeftoverRecolourer::workLimitAtLeast()`). With a share alone a
      budget of one step left the round layout two position checks,
      which is no search, and the layout is what the planner's order
      comes from: the seasons of 40 over two legs placed 14,336 of
      16,184 events at one step, fewer than 0.2.3 at one step (14,849).
      With the floor they place 15,517, and it is not free: 0.12 seconds
      at the median for 0.08, on the largest requests measured (a season
      of 40 over one leg takes 0.04 with it). It is about the work of
      one search that fails, and it grows with the request as the first
      pass of the layout does, so it belongs with the work no budget
      shortens. Two and four checks for every event and position placed
      15,600 and 15,630 for 0.15 and 0.20 seconds, and were not taken.
      The floor is never more than the whole limit. The order of the
      events is deterministic at every budget with or without it: it
      was not needed for that.
    - **A search that a smaller limit stops is a search the budget
      stopped.** `isBudgetExhausted()` promises that false means a
      larger budget gives the same outcome (decision 28). A limit that
      follows the budget would break that, so each of those searches
      tells its budget when it stops at its limit with something still
      to search (`StepBudget::stoppedAtWorkLimit()`), and the budget
      records it when the limit was one it had made smaller. The round
      layout's budget is read into the flag with the other two. The
      shared-events search reports only when it stops short of a set as
      large as any can be: with such a set no longer search would have
      replaced it. The last placement step asks whether a participant
      already plays in every position, which needs no search, before it
      looks at the limit, so that a limit is not reported for a search
      that was never going to be made. The flag can still be true where
      a larger budget would have changed nothing (a search cut short
      that would have found nothing): that is what true has always
      meant.
    - **A stop at a whole limit is still not a budget stop.** At the
      default budget and above no budget lifts those limits, so the
      outcome is the one every larger budget gives and the flag is
      false, as decisions 33, 36 and 48 had it and as the test of the
      34 events of four participants holds it. The contract was read
      for whether it asks for more ("the searches have limits of their
      own that the budget does not lift" was its wording): it does not,
      and the documents now say which limits a budget below the default
      makes smaller. Nothing at or above the default was untrue and
      nothing there changed.
    - **The final sweep keeps its counts.** Not a limit, and found by
      measuring what a budget of one step still cost: the sweep that
      gives every leftover event the first free position counted what
      every position held afresh for each event, work in proportion to
      the events left over times the events placed, and a small budget
      leaves most events to it (34 milliseconds of 136 on the seasons of
      40). It counts once and keeps the counts up to date; the positions
      it gives are the same.

    What it costs and gives, measured (PHP 8.4, no OPcache, one core;
    median and maximum in milliseconds, and events placed), on 160
    seasons of one and two legs among 20 to 40 participants with a fifth
    or a half of the rounds played and pinned (16 a row), and on 200
    round robins of 16 to 40 with an eighth to a half of their events
    pinned at scattered positions:

    | Request | 1 step | 2,000 (a hundredth) | 20,000 (a tenth) | 200,000 (default) |
    |---|---|---|---|---|
    | 20, one leg (1,944 events) | 9 / 30, 1,769 | 9 / 25, 1,824 | 9 / 79, 1,824 | 8 / 501, 1,824 |
    | 20, two legs (3,944) | 16 / 39, 3,714 | 24 / 56, 3,787 | 36 / 111, 3,824 | 59 / 364, 3,824 |
    | 24, one leg (2,808) | 13 / 27, 2,562 | 20 / 37, 2,639 | 19 / 70, 2,664 | 21 / 527, 2,664 |
    | 24, two legs (5,784) | 33 / 48, 5,479 | 43 / 81, 5,609 | 82 / 171, 5,640 | 127 / 393, 5,640 |
    | 30, one leg (4,464) | 22 / 38, 4,110 | 38 / 54, 4,217 | 42 / 176, 4,284 | 58 / 360, 4,284 |
    | 30, two legs (9,024) | 56 / 92, 8,608 | 95 / 123, 8,726 | 225 / 500, 8,836 | 286 / 1,043, 8,844 |
    | 36, one leg (6,504) | 35 / 59, 6,061 | 60 / 91, 6,202 | 61 / 120, 6,288 | 85 / 449, 6,288 |
    | 36, two legs (13,128) | 106 / 128, 12,569 | 142 / 189, 12,774 | 318 / 683, 12,881 | 686 / 1,460, 12,912 |
    | 40, one leg (8,024) | 43 / 67, 7,495 | 74 / 107, 7,688 | 91 / 371, 7,783 | 173 / 922, 7,784 |
    | 40, two legs (16,184) | 125 / 171, 15,517 | 183 / 259, 15,749 | 379 / 719, 15,895 | 792 / 1,762, 15,944 |
    | Scattered pins (55,573) | 17 / 57, 53,072 | 31 / 117, 53,721 | 106 / 511, 54,706 | 576 / 3,048, 55,265 |
    | Two legs among 29, 807 events | 96, 793 | 137, 793 | 504, 793 | 4,086, 793 |

    The same requests before this decision: the seasons 70 / 1,605 at
    one step and 123 / 2,069 at the default, the scattered pins 274 /
    1,342 and 569 / 3,136, the request of 807 events 1,968 and 4,195.
    And on 0.2.3: the seasons 23 / 167 at one step (64,465 of 71,808
    events placed, where this places 67,884), 33 / 229 at 2,000 (69,549;
    69,215), 60 / 351 at 20,000 (69,810; 69,919) and 78 / 895 at the
    default (69,823; 70,008); the scattered pins 8 / 35 (48,420), 34 /
    99 (54,477), 74 / 358 (54,938) and 111 / 1,407 (54,946).

    What the table does and does not show. The budget bounds the work:
    the most a search may do at a tenth of the default is a tenth of
    what it may do at the default, and the maximum falls accordingly
    (3.0 seconds to 0.5 on the scattered pins, 4.1 to 0.5 on the slowest
    request). It is not a dial that makes every repack take a tenth: a
    search that ended well inside its limit at the default is not
    shortened by a tenth of that limit, and a phase has more to do when
    the one before it was cut short (on the seasons of 40 over two legs
    the last placement step takes three times as long at a tenth of the
    budget as at the default, because the layout handed it more events
    to place), so those seasons take half their default time at a tenth
    of the budget and not a tenth. One request can even take longer at
    a smaller budget than at the default, which the last review
    measured: 4,650 generated requests at 17 budgets each and 16 large
    ones at five, the largest
    difference a request of 80 events among 11 participants, five of
    them with more events than the 12 positions, which takes 36
    milliseconds at the default, 160 to 180 at 100,000 steps, 100 at
    50,000 and 7 at 1,000 (before this decision it took about 40 at
    every budget). The round layout is the same at both budgets there;
    what differs is the plan made from a shorter search for shared
    events, which leaves the last placement step a hundred times the
    position checks and has a third schedule made where the default
    needs none. The sum of the limits is what falls with the
    budget, not the time of every request; at one step the largest
    difference was a few milliseconds (12 for 11 on a round robin of
    two legs among 16). What no budget shortens is in the
    first column: the order of the participants, the passes that are
    not searches, the floor above, and two plans where the first leaves
    something to gain. That is 0.04 seconds for a season of 40 over one
    leg and 0.12 over two (1,560 events), where 0.2.3 took 0.05 and
    0.07. And the events placed at a budget between a hundredth and a
    tenth of the default are fewer than 0.2.3 placed at the same budget
    where the pins are scattered (53,721 for 54,477 at 2,000 steps,
    fewer on 135 of the 200 requests and more on 12; 54,706 for 54,938
    at 20,000), in about the same time: 0.2.3's searches are all counted
    in steps and cost little each, and the layout this release starts
    from needs most of its limit on those requests. At one step and at
    the default it places more (53,072 for 48,420, and 55,265 for
    54,946, the 11 requests of decision 48 that place fewer among them,
    unchanged). A larger floor buys those events back for time and was
    not taken; it is a trade to revisit with the question decision 48
    leaves open, not here.

    The outcome at a budget below the default therefore differs from
    what it was before this decision, at the same budget, on most
    requests whose searches do not end at once; the golden fixture of
    budget stops shows it on three of its lines (the changelog names
    them). Hard rules are untouched and were audited at every budget:
    50,797 outcomes of 4,533 requests at budgets from one step to twice
    the default, with no participant double-booked, no pin assigned, no
    slot past its capacity, no event lost or duplicated, no exception
    and no unplaced event with a free position.

    Rejected: a third budget of steps for the layout (a step of its
    search is not a fixed amount of work, so steps would not have
    bounded it in proportion, and a repack would have spent three times
    the budget); scaling the limits above the default as well (changes
    outcomes where the flag was false); setting the flag at a whole
    limit (true would then mean nothing at the default, where a larger
    budget changes nothing); passing the planner's count of events no
    placement can hold to the layout, which would have saved its search
    for them at small budgets and changed its work, and so outcomes, at
    the default.

## Objectives (0.3.0)

Decisions made when the outcome was given figures to rank it by, a
movable event a current position, the options a list of objectives, and
the library a search for the shortest grid (issue #50). Everything here
is additive: a request that names no objective is repacked exactly as
before, whether or not its events state current positions, and the
golden fixtures are untouched.

50. **A current position is a position of the request's grid, and a
    fact.** `MovableEvent` takes a session and a slot, the two indexes a
    pinned event and an assignment have, so that "moved" is one
    comparison: an event is moved when it stated a current position and
    is assigned another one. A session alone was considered as the
    position (a move within a session is a smaller thing than a move to
    another night) and not taken: a slot is a time, a participant told
    20:00 who plays at 21:30 has been moved, and a caller who cares only
    about sessions can count those from the ids returned. It is a fact
    and never a demand, so nothing about it is refused but a negative
    index or half a position. A position the grid does not have is
    accepted, where a pin there throws (decision 5): a pin must be
    honoured and an event whose session was taken off the grid simply
    cannot stay, and refusing it would have made the search for the
    shortest grid impossible with current positions (every grid shorter
    than the present one has events beyond it). Such an event counts as
    moved wherever it is placed. A position held by pinned events (the
    slot full, or a participant pinned there) is not refused either: the
    event moves. Two events that cannot both stay where they say they
    are (one participant in both, or more events than the slot holds)
    are a current schedule that was not proper, which is the caller's
    to have and not an error of the request; one of them stays, taken in
    the repacker's order of events.
51. **Moved means placed elsewhere.** An event with no current position
    is never moved, whatever happens to it, and an unplaced event is not
    moved: it is unplaced, which is counted first. An event whose time
    is not on the grid and whose caller has no index for it states no
    position and is not counted; the caller knows those before the
    repack.
52. **Five figures, on every outcome, as accessors of the outcome.**
    Unplaced events and gap slots are counted from the lists an outcome
    already has (`getUnplacedCount()`, and `getGapSlotCount()`, which
    adds up the gap slots of the `ContiguityBroken` violations: the
    issue calls them waits, and the library already had the word).
    Lone-event sessions, idle sessions and moved events cannot be
    counted from an outcome, which holds neither the participants of an
    event nor the pinned events, so the repacker counts them
    (`Internal\PlacementMetrics`) and the outcome holds them: three
    constructor arguments after the budget flag, optional, so that an
    outcome built by hand states them as it states its lists and has
    none when it states none. A value object for the figures was
    considered and not added: the acceptance criterion asks for
    `RepackOutcome` alone, and five accessors are that.
53. **A lone-event session is a figure of the grid.** A session that
    holds exactly one event, pinned events counted, where that event is
    a movable one: a venue opened for one event. The other reading (a
    participant with a single event in a session) is what the
    consolidation weight already pursues, and it counts something else:
    a session of two events between four participants has four such
    participants and wastes no venue. A session whose one event is
    pinned is not counted, by the rule of decision 6: it is history the
    repack did not arrange. An empty session is not counted.
54. **An idle session lies strictly between a participant's first and
    last session with an event**, pinned events counted as events, and
    the figure is the sum over the participants with a placed movable
    event (decision 6 again: a participant whose events are all pinned
    is history). The sessions before the first and after the last are
    not idle: a participant whose season starts late has not waited.
    Every session between counts, although some cannot be avoided (an
    odd round robin on sessions of one round has a bye a round).
55. **The figures are counted over lists of participants.** A repack is
    pairwise by its types: `MovableEvent` and `PinnedEvent` take two
    participants each, so there is no event with more for the figures to
    answer wrongly about, and nothing to refuse (ADR 0003). The counting
    itself reads an event as a list of participants of any length, so
    that 2.0 adds a type and not a second way of counting.
56. **The figures are written, as part of version 1 of the outcome's
    form.** `toArray()` gains a last key, `metrics`, with the five. The
    form is written and never read, and 0.3.0 is the release that fixes
    what version 1 of every form is (ADR 0005), so the key is part of
    version 1 and the form takes no second version; ADR 0005 names it
    with the other keys 0.3.0 added. `RepackOptions` gains the optional
    key `objectives` on the same footing, written only when there is
    one, so that options with no objective serialize as they did. The
    fingerprint is unchanged: scheme `v1` names its keys (decision 29),
    and the figures follow from the request and the assignments, which
    it covers.
57. **Objectives are an ordered list of an enum on the options.**
    `RepackOptions(objectives: [...])`, most important first, each case
    at most once (`RepackObjective`: `LeastChurn`,
    `FewestLoneEventSessions`, `FewestIdleSessions`), and the backing
    strings in plain data. Weights were not used: the two weights the
    options already have trade one soft preference against another
    inside the planner's score, where an objective has to rank whole
    schedules, and a lexicographic order is something a caller can
    state and a test can hold the repacker to.
58. **Objectives rank after events placed and gap slots, and never cost
    either.** The schedule of the request with no objective is made
    first, on fresh budgets, exactly as a repack without objectives
    makes it. Every schedule made after it is compared with it by
    events placed, then gap slots, then the objectives in their order,
    and it stands on a tie. So a request with objectives never places
    fewer events than the same request without them, and never as many
    with more gap slots; this is a property of the construction and not
    of the searches, and a test holds it. The two weights and the late
    starts rank after every objective: the weights chose the schedule
    the objectives start from, and a late start is an objective of the
    same kind. Putting churn ahead of contiguity was considered,
    because it is what a caller with a published calendar may want; it
    was not done, the order of decisions 41 and 42 being the brief of
    this change, and what it would buy is measured below so that the
    choice can be made with numbers.
59. **Inside one schedule's making, the objectives decide only where
    nothing above them is at stake.** `solve()` is the old body of
    `repack()` from the round layout to the reasons, and it takes an
    optional score. With one, it prefers the rounds as laid out over
    the planned schedule when both place as many events and neither has
    a gap, and the third schedule over the one before it when both
    place as many with as many gap slots. In both cases the events
    placed and the gap slots of what `solve()` returns are what they
    are with no score: the first choice is made only where the search
    for fewer gap slots has nothing to do and the third schedule is
    made or not on the count of events alone.
60. **The fewest moved events are searched for by holding events in
    place.** The events that can stay at their current positions are
    held there as pins are, and the rest are placed around them by
    `solve()`: the repacker's own steps on a request with more pins.
    This is the approach that fits the usual request, a season with
    whole rounds played in which a few events have lost their position
    or been added: nearly everything is held, a handful of events is
    placed, and the result has no moved event at all. Three things
    follow where that is not enough.
    - *More events left out than the schedule with no objective leaves.*
      The last placement step is run on the schedule with the held
      events free again, and stops when as many are placed. An
      alternating path moves the few events on it and leaves the rest
      where they are, which is the least-churn way to make room that
      the library already had.
    - *As many placed, more gap slots.* The search for fewer gap slots
      is run in the same way. It changes the events around a gap first.
    - *Still worse on one of the two.* The held events that had to do
      with it are let go and the rest are held for another attempt:
      those a participant with a gap has in the session of the gap, or
      every event of those sessions when that lets go of nothing; and
      every event of the participants of an unplaced event when more
      are unplaced. Three attempts at most (`KEEP_ATTEMPTS`), stopping
      at the first that is level with the schedule with no objective on
      events and gap slots, since holding fewer events can only move
      more.

    Letting go of whole participants at the first sign of trouble was
    the first version and was replaced: on a season of 36 with five
    events re-pinned by hand it let go of 276 events to fix six gap
    slots and ended with the schedule with no objective, 1,057 events
    moved, where the version above moves 9.
    Which events are held where two cannot both stay is decided in the
    repacker's order of events, so by the structure of the request and
    by an id only between events of the same two participants. The
    unplaced events of an attempt that the last placement step or the
    gap search changed get their reasons again by the planner's rule,
    and the capacity figures of an attempt are those of the request
    once the held events are added back to the demand and the capacity
    it was planned with: a participant never has more events held than
    it has positions free, so every shortfall is what it is with
    nothing held.
61. **The other two objectives are a tie-break and a repair.** They
    decide between the schedules that are made anyway (decision 59),
    and then `Internal\ObjectivePolish` moves single events to a free
    position where the schedule is then strictly better on gap slots
    followed by the objectives in their order: the one event of a
    lone-event session to a session that has events, or an event of
    another session into it; an event of a participant with an idle
    session into another session between that participant's first and
    last; and, for churn, an event back to its current position. A
    move is refused when an unplaced event would fit the position it
    leaves, so that `no_slot_available` stays literally true (decision
    11). It is a repair, not a search: it stops at the first schedule
    no single move improves. A search for these two was not built:
    both are small on the requests the repacker is for (see the
    figures: a season on a grid sized for it has no lone-event session
    at all), and what a search would cost is the planner's choice of
    sessions made again under another score.
62. **Everything an objective adds runs on what the two budgets have
    left.** The schedule with no objective spends from fresh budgets as
    before; the attempts, the repairs they run and the polish spend
    what is left of the same two, as the third schedule does (decision
    46), so a repack still spends at most twice `stepBudget`. The
    polish counts the moves it weighs against a limit of its own
    (2,000, a share of it below the default budget, as decision 49 has
    every such limit) and each costs a step of the second budget. The
    budget flag keeps its meaning: it is true when any search of any
    schedule was stopped by a budget. What no budget covers is the work
    that is not counted in steps, done once for each schedule made: the
    round layout of an attempt runs on its own limit as every layout
    does. Making the first attempt before the schedule with no
    objective, and skipping that schedule when the attempt comes back
    with every event placed and no gap, would make the usual request
    cheaper than a repack with no objective. It was not done, because
    the attempt would then spend from the budgets the schedule with no
    objective needs whole, or a repack would spend up to four times the
    budget; the figures below say what it would save.
63. **The shortest grid is searched one number at a time.**
    `ShortestGridFinder::find()` takes the events, a function from a
    number of sessions to a grid, and the range to search, and returns
    the first number, going up, on which a repack leaves nothing
    unplaced. A bisection was not used because it needs "places
    everything" to be monotone in the number of sessions, and it is
    not known to be: the caller's function need not make a larger grid
    a superset of a smaller one, and the repacker is a bounded search.
    It was measured (below) and held on every request tried, which is
    not a proof. Going up one at a time is right whatever the truth is,
    and costs little, because the numbers that cannot work are skipped
    without a repack: a grid is ruled out when a pin is off it, when it
    has fewer places than the request has events, or when a participant
    has more events than it has positions. The result says which
    numbers were ruled out (a proof) and which were repacked and left
    events unplaced (the repacker found no placement, which is not
    one), and `isProvenShortest()` is true only when no repack failed
    below the number found. The search is bounded by the largest number
    the caller allows, and says when it reached it without a result.
    "Places everything" is no unplaced event; gaps are reported on the
    outcome and are the caller's to judge.
64. **Under the fewest moved events, the current positions decide where
    an id would.** Decision 39 leaves the ids to decide between
    participants the request does not tell apart, and between events of
    the same two participants; with current positions those are not
    alike for churn, so under `LeastChurn` the held events, and with
    them every figure, followed the ids (measured below). Under that
    objective, and only under it, `StructuralOrder` is given the current
    positions and reads them at the two places an id decides between
    participants after refinement: the order of a class whose members
    can be exchanged, and the choice between trials with equal
    descriptions. There the classes are refined once more with the
    current positions read as well, each position in grid order with the
    class of the opponent at it, so that nothing names a participant: in
    a class whose members can be exchanged, each member still alike is
    put first in turn and the refinement with the smallest description
    kept, until no member is alike; between trials with equal
    descriptions, the one whose classes refine with the positions to the
    smaller description is chosen. That refinement counts its work
    apart, against a limit of its own (below), and settles nothing but the choice;
    one cut short by the limit decides nothing, and the trial chosen
    before it stays (when an empty description counted as the smallest,
    the trial under way at the limit was chosen, whichever it was). It
    takes about twice the work of the refinement without positions: a
    complete round robin with one round played and every other event
    where it was laid out takes 1,720,000 at 36 participants, 2,610,000
    at 40 and 3,180,000 at 42. Its limit is therefore twice the other,
    3,000,000, so that both are sized for that round robin of 40. With
    the same limit as the other, the positions stopped deciding partway
    through the order from 36 participants, and the moved events of
    such a request followed the ids again: one of 36 with a few events
    elsewhere moved 85 to 147 under four namings, one of 40 112 to 197.
    With twice the limit, three such requests each of 36, 38 and 40,
    renamed eight times, gave the same figures every time (61 to 322
    moved events); from 42, past both limits, they differ (224 to 241
    under four namings of one of 42). The ordering of that round robin
    takes about 0.3 seconds then, against 0.2 with the same limit and
    0.1 without positions, at 40 to 60 participants; requests whose
    classes split sooner take what they took.
    In a class whose members can be exchanged, the trial with the
    smallest description is kept rather than the first in id order.
    That is what makes the choice independent of the ids in general,
    but no request found tells the two apart (9,000 complete graphs
    with random current positions, renamed three times each, among
    them): it is a safeguard no test shows to be needed.
    Events of the same two participants are ordered by
    current position before id (an event that states none last). The
    refinement itself does not read them, so the classes, and the order
    up to which participant of a class goes where, are those of the
    request without objectives: the schedule made first, the one no
    other may be worse than (decision 58), is the schedule with no
    objective up to a symmetry of the request wherever the ids would
    decide only between participants a symmetry exchanges. That is the
    condition of decision 39, and outside it (its two exceptions) the
    schedule made first can be another one, with no promise on events
    placed or gap slots against the repack with no objective; on 560
    generated requests and 2,895 of a review it was never that, with the
    same events placed, gap slots, events at every position and
    violations on every one.
    Reading the positions only where the trials leave every class with
    one participant, where equal descriptions are known to be a
    symmetry, was tried and left 10 of 400 seasons with other figures
    under other ids: the choice between equal descriptions with larger
    classes is the one that decides them. Comparing each participant's
    own positions against the classes as they stood, with no further
    refinement, was the first form of this decision, and left 9 of the
    2,895 requests of the review with other figures under other ids: in
    a round robin everybody is at every position, so those keys were
    equal and the id chose the participant put first, where meeting it
    at different positions tells the others apart once it is. Reading
    the positions in the refinement the order is made from was not
    tried: it would change the classes, and with them the schedule made
    first, for every request with current positions.

What was measured (PHP 8.4, no OPcache, on a machine that was doing
other work at the time, so the times are indications), with a
reference written outside the repository that shares no code with the
library or its tests.

*The figures and the hard rules.* 1,640 generated requests of 8 to 40
participants, each with and without its current positions and under
five settings of the objectives (none, each one alone, all three),
14,760 outcomes: 1,200 seasons (a round robin of one or two legs laid
out round by round on sessions of one to four slots, its first rounds
played and pinned, every other event at its place, and then one of six
changes: nothing, one or two rounds postponed, a session a slot
shorter, new events, the last session taken away, up to three events
re-pinned by hand elsewhere) and 440 round robins with an eighth to a
half of their events pinned at positions drawn at random and the rest
saying where a random proper schedule had them. Every figure of every
outcome equalled its definition counted by brute force; no participant
was double-booked, no slot was past its capacity, no event was lost or
duplicated and no unplaced event fitted a free position; no outcome
with an objective placed fewer events than the one with none, or as
many with more gap slots; and a request with current positions and no
churn objective had the fingerprint of the same request without them.
Against a copy of the source as it stood before the change, 1,000 of
those kinds of request at the default budget and 300 at 2,000 steps
came back with the same assignments, unplaced events, violations,
fingerprint and budget flag, with current positions stated and no
objective.

*What the objectives achieve*, in sums over the requests with current
positions (events placed, gap slots, lone-event sessions, idle
sessions, moved events):

| Requests | Setting | Placed | Gap slots | Lone | Idle | Moved |
|---|---|---|---|---|---|---|
| 1,200 seasons (322,566 events) | none | 320,863 | 1,556 | 13 | 6,340 | 302,521 |
| | fewest moved | 320,864 | 1,150 | 20 | 3,779 | 40,856 |
| | fewest lone-event sessions | 320,863 | 1,556 | 0 | 6,327 | 302,520 |
| | fewest idle sessions | 320,863 | 1,530 | 12 | 4,940 | 302,421 |
| | all three, in that order | 320,864 | 1,143 | 2 | 3,688 | 40,848 |
| 440 scattered (95,356 events) | none | 95,356 | 3,665 | 0 | 263 | 81,394 |
| | fewest moved | 95,356 | 3,192 | 0 | 200 | 50,071 |
| | fewest idle sessions | 95,356 | 3,661 | 0 | 6 | 81,405 |
| | all three | 95,356 | 3,191 | 0 | 175 | 50,061 |

By the change made to a season, the events moved with no objective and
with the fewest moved asked for: nothing changed 52,498 and 7,192; a
round postponed 51,496 and 5,819; a slot lost 53,150 and 5,241; new
events 47,568 and 4,412; the last session taken away 49,120 and 7,264;
events re-pinned by hand 48,689 and 10,928. The seasons in which
nothing changed and events still move are the ones whose calendar has a
gap that another schedule avoids (a field of odd size has a bye in the
middle of a session): contiguity ranks first, so those events move.

*Against every placement.* 6,000 requests of three to six events
between three to six participants on up to six positions, with up to
two pins and current positions on most events, some colliding and some
off the grid. The repacker reached the most events placed and the
fewest gap slots on all of them. Among the placements with both, it
reached the fewest moved events on 5,578 (93.0%), with a mean excess of
0.076 events and a worst of 3 (with no objective: 35.3%, 1.155 and 6);
the fewest lone-event sessions on 5,807 (96.8%), mean excess 0.032,
worst 1 (88.2%, 0.125, 3); the fewest idle sessions on 5,746 (95.8%),
mean excess 0.045, worst 2 (90.3%, 0.136, 4). Where the fewest moved
events are missed on these, it is often because another event could
have been the one left out (three of the first six such requests looked
at): which events stay unplaced is decided by
the placement steps and not by an objective, and an exchange of an
unplaced event for a moved one would need its reasons given again and
was not built.

*Time*, median and 90th percentile in milliseconds, by number of
participants, with no objective and with the fewest moved events (the
other two objectives take about what none takes): seasons of 8 to 15, 4
/ 261 and 6 / 463; of 16 to 23, 32 / 389 and 48 / 766; of 24 to 31, 211
/ 1,010 and 258 / 1,354; of 32 to 40, 562 / 2,162 and 611 / 2,393.
Scattered pins of 8 to 15, 39 / 421 and 329 / 1,278; of 16 to 23, 275 /
486 and 811 / 1,554; of 24 to 31, 477 / 893 and 1,172 / 2,126; of 32 to
40, 1,076 / 1,820 and 1,928 / 3,483.

*The ids.* Renaming every participant and event (and exchanging the
two participants of every event) changed nothing that decision 39
promises (the events at every position, the unplaced counts, the
violations) on 280 requests with no objective, and on the same 280 with
the two objectives that are not churn. It does change the count of
moved events there: the schedule is the same only up to a symmetry of
the request, and the current positions are not symmetric (a review
counted 32 of 150 seasons and 5 of 60 scattered requests with another
count of moved events and nothing else changed, with no objective).
With the fewest moved events it changed something else as well (the
count of idle sessions or of late starts, the events at a position) on
11 of 200 seasons and 4 of 80 scattered requests. The cause was
decision 39 meeting decision 50: the order of the participants was made
from the request without its current positions, an id decided between
participants that order cannot tell apart, and two such participants
can have different current positions. Decision 64 mends it. Measured
on another generator (400 seasons of 8 to 40 participants under six
changes, 160 round robins with a twentieth to under a third of their
events pinned at scattered positions, every participant and event
renamed by a seeded bijection): before it, renaming changed a figure
on 10 seasons and 9 round robins under `LeastChurn` (10 and 9 with all
three objectives), and after it on none, the schedule mapped back by
event being the same on every one. The events moved, `LeastChurn`
alone: 5,757 on the seasons and 5,159 on the round robins before,
5,918 and 5,117 after (10,916 and 11,035 in all), with the same events
placed, and gap slots 89 and 116 before, 92 and 116 after. A review's
generator (2,895 requests: double round robins with their rounds in
order or shuffled, some played, a few events lost or moved; small
requests with events at the same or off-grid positions; pairs that meet
several times), renamed three times each with ids of other lengths:
after it no figure changed on any, under `LeastChurn` alone or with all
three, and the moved events came to 10,762 for 10,924 with the first
form of the decision. With no objective nothing changed: the 560
outcomes are byte for byte those of the code before, and 1,200 requests
without current positions those of the code before the objectives were
added. On 9,000 small requests against every placement, the fewest
moved events were reached on 8,281 (8,296 before), worst excess 3 on
both.

*Two choices that were not taken, in numbers* (400 of the seasons, 150
of the scattered requests). Holding every event that can stay and
placing the rest, with no repair and no comparison, which is what churn
ahead of contiguity and of events placed would mean: the seasons move
1,364 events (12,271 with the objective as built, 94,169 with none) and
pay for it with 87 events fewer placed (100,117 of 100,790 for 100,204)
and 872 gap slots for 367; the scattered requests place 2,287 events
fewer. Churn ahead of contiguity only, with events placed still first,
lies between the two and was not measured separately. And making that
held schedule first: it places everything with no gap on 206 of the
400 seasons, where it takes 3 milliseconds at the median and 14 at the
90th percentile against 20 and 425 for the repack with the objective as
built, because the schedule with no objective is never made; on the
scattered requests it does so on 1 of 150.

*The shortest grid.* 320 requests (seasons with their played rounds
pinned, scattered pins, random multigraphs with unequal loads, and
round robins of an odd number with a few events on top, for which
counting allows one session fewer than a placement needs), each on a
grid of sessions of one to five slots. The first number of sessions
that counting did not rule out placed everything on 319, and the next
one on the last, so `isProvenShortest()` was true on 319; a search took
27 milliseconds at the median, 372 at the 90th percentile and 1.6
seconds at most. The four numbers above the one found placed
everything too on every request: no case against monotonicity was
found, and none is needed for the search to be right.

No benchmark subject was added for an objective: `composer
bench-compare` runs one benchmark class against two copies of the
source, and a subject that states a current position or an objective
does not run against a copy from before this change.

## Objectives ahead of gap slots (0.4.0)

Decisions made when a caller was let rank an objective ahead of gap
slots (issues #176 and #209) and the outcome was given the lone
participant-sessions. Decision 58 put gap slots ahead of every objective
and measured what churn ahead of contiguity would buy; two callers then
asked for it with numbers. A league that plays match nights asked for a
round robin with no participant turning up for one event (#209), which
the repacker's habit of filling the sessions from the first on defeats:
the rounds that do not divide into the sessions end up together in the
last, one round on its own, where every participant has one event. And
a caller with a published calendar asked that an event stay where it
is at the price of a wait (#176): on seasons in which nothing had
changed, `LeastChurn` still moved 7,192 of 54,922 events, nearly all of
them to close the gaps of a round robin of an odd number. Everything
here is opt-in: a list that does not name `FewestGapSlots` is repacked
exactly as before, the default among them, and the golden fixtures are
untouched.

65. **Gap slots are an objective the list may name.** The one mechanism
    for both issues is a fifth case, `RepackObjective::FewestGapSlots`,
    which says where gap slots rank: what the list names before it
    ranks ahead of them, what it names after it behind. A list that
    does not name it ranks gap slots first, as decision 58 has them, so
    every list a caller could write before keeps its meaning, and a
    list that starts with it is the same list without it (a test holds
    both). Two other shapes were considered and not chosen. A second
    list on the options (`aheadOfGapSlots: [...]`) says the same thing
    in two places, needs a rule that a case is in one list only, and
    makes the order between the two lists something the reader has to
    know; and a count or a flag (`objectivesAheadOfGapSlots: 1`, or a
    bool for each objective) is a number whose meaning depends on the
    list beside it. With the case, the ranking is the list, read from
    the left, which is how decision 57 already has it.
66. **Events placed stay first, and the schedule with no objective
    stays the floor.** Whatever the list, the schedule of the request
    with no objective is made first, and nothing made after it is
    returned unless it is better on events placed and then on the
    figures in the order the list ranks them. Where something ranks
    ahead of gap slots that schedule is made with no score at all, not
    with the objectives as a tie-break inside it as decision 59 does
    for a list after gap slots, so that it is exactly the repack with
    no objective and the guarantee is against that repack: an outcome
    places at least as many events, and where it places as many it is
    no worse by its own ranking. The ranking is held in one place
    (`Repack\Internal\Ranking`), which the repacker, the attempts for
    the fewest moved events and the polish all read, so that no two of
    them can rank differently.
67. **Ranked ahead, an objective is searched for, not only a
    tie-break.** A tie-break would change nothing on the requests the
    issues are about: the schedule with no gap is the one the repacker
    makes, and nothing level with it on gap slots has fewer lone
    participant-sessions. So inside the making of every schedule after
    the first, the choices `solve()` makes (the rounds as laid out or
    the planned schedule, whether to make the third schedule, whether to
    keep what the search for fewer gap slots found) are made on the key
    of events placed and then the ranking, and the search for fewer gap
    slots is kept only where it is better on that key.
68. **The lone participant-sessions, the lone-event sessions and the
    idle sessions are searched for by reshaping the grid.** The events
    are placed again, each time on the first sessions of the grid with
    their slots cut: to as many slots in all as the events need (the
    busiest participant's events, or the events over the most that fit
    in one slot, whichever is more, and one more where no shape of
    that many places every event), spread evenly over the fewest sessions that hold
    them and over one and two more. A session with a pinned event
    keeps all its slots, the sessions up to the last pinned one are
    kept, and a shape that leaves a session fewer than two slots is not
    tried, because a session of one slot is a lone participant-session
    for everyone in it. Each shape is made without the search for fewer
    gap slots, and the search runs once, on the best shape by the
    ranking; a shape counts only where it places every event with no
    capacity violation, and the search stops at the first shape whose
    ranked figures are all 0. Nothing is reshaped where the schedule
    with no objective leaves an event unplaced, because a cut grid
    holds no more. At most six shapes are made, each on what the two
    budgets have left, so the bound of decision 62 holds. A search over
    the decomposition of the round robin itself (an edge colouring
    chosen for the sessions, as the issue's comparison does) was the
    alternative; reshaping gets there with the placement the repacker
    already has, and on the requests measured it is never worse than
    the colouring (below).
69. **The fewest moved events ahead of gap slots are held to what ranks
    before them only.** The attempts of decision 60 hold every event
    that can stay where it is and place the others around them; an
    attempt that placed fewer events or left more gap slots than the
    schedule with no objective was repaired, through the last placement
    step and the search for fewer gap slots, and that search is what
    moved the events around a gap. Ahead of gap slots an attempt is
    compared with that schedule on events placed and on the figures the
    list ranks before `LeastChurn`, the gap search runs on an attempt
    only where gap slots are among those, and the events let go between
    attempts are the ones around the gaps and around the lone
    participant-sessions, then the ones of the lone-event sessions. So
    `[LeastChurn, FewestGapSlots]` leaves a schedule whose only fault is
    its gaps where it is.
70. **A lone participant-session is a figure of a participant.** For
    each participant, the sessions in which it has exactly one event,
    pinned events counted, where that event is a movable one; summed
    over the participants. As for the lone-event sessions (decision 53),
    a participant whose one event in a session is pinned is history the
    repack did not arrange and is not counted. It is a figure of every
    outcome, whatever the options, because a caller ranking outcomes
    (decision 52) needs it for outcomes made without the objective as
    much as with it.
71. **The options stay version 1; the outcome takes version 2.** The
    repack options gain two identifiers of the `objectives` key, and no
    key. A reader that does not know an identifier refuses it as
    unknown, loudly, and never misreads it, so the options stay version
    1, as `balanced_where_possible` stayed in version 1 of round-robin
    options (ADR 0005, which now says so of every new identifier).
    Version 2 of the options was considered and not taken: 0.3.x would
    refuse every options array 0.4.0 writes, the default ones included,
    where now it refuses only the ones that name a new objective. The
    outcome's `metrics` gain a key, so the outcome is version 2, though
    it has no `fromArray()`, and 0.3.x refuses it. It is the first form
    of the library to reach version 2, so the tests of the forms now
    read each form's newest version from
    `tests/Support/PlainDataForms.php`.

*Measurements.* Run outside the suite with scripts that are not shipped,
PHP 8.4, no OPcache, on a machine doing other work (so read the times as
proportions). "Ahead" is `[FewestLoneParticipantSessions,
FewestIdleSessions, FewestGapSlots]`.

The comparison #209 asks for: every complete single round robin of 4 to
24 participants with nothing pinned, on sessions of four slots, from the
fewest sessions that hold its rounds up to two more (63 requests),
compared on (events placed, lone participant-sessions, idle sessions,
gap slots) with a reference edge colouring: the rounds of the circle
method, whole rounds to a session, in the composition of rounds over
the sessions with the fewest lone participant-sessions and then the
fewest gap slots. The application's own colouring was not available;
the issue's two data points are checked separately below.

| Capacity of a slot | Setting | Lone participant-sessions | Idle sessions | Gap slots | Against the reference (better / level / worse) | Median / 90th percentile / slowest, ms |
|---|---|---|---|---|---|---|
| No limit | No objective | 406 | 91 | 20 | 5 / 18 / 40 | 2 / 126 / 234 |
| No limit | Ahead | 0 | 0 | 150 | 8 / 55 / 0 | 7 / 210 / 419 |
| Half the participants | No objective | 300 | 0 | 0 | 18 / 18 / 27 | 1 / 4 / 30 |
| Half the participants | Ahead | 0 | 0 | 74 | 18 / 45 / 0 | 4 / 62 / 124 |
| Either | Reference | 6 | 0 | 164 | | |

Every event was placed in every case. The issue's data points, with no
limit on a slot: 14 participants on four sessions, no lone
participant-session and no idle session (the colouring had 0 and 5
waits); 22 participants on eight sessions, 0 and 0 (the colouring had 0
and 14).

Seasons in progress: 200 single and double round robins of 8 to 30
participants laid out round by round on sessions of one to four slots,
two events to a slot for each four participants, their first rounds
pinned in order and every other event at its place, then one of four
changes (nothing, a round postponed into a session added for it, a few
new events on a session added for them, the last session taken away).
And 120 round robins with a fifth of the events pinned at scattered
positions (nothing changed, some events said to be elsewhere, a quarter
of them with no position).

| Requests | Setting | Unplaced | Gap slots | Lone participant-sessions | Idle sessions | Moved | Median / 90th percentile, ms |
|---|---|---|---|---|---|---|---|
| Seasons | No objective | 679 | 184 | 18,956 | 1,076 | 34,146 of 37,119 | 26 / 267 |
| Seasons | Ahead | 679 | 554 | 18,173 | 986 | 34,179 | 40 / 413 |
| Seasons | `[LeastChurn]` | 679 | 123 | 18,794 | 509 | 4,060 | 34 / 442 |
| Seasons | `[LeastChurn, FewestGapSlots]` | 679 | 449 | 18,578 | 493 | 6 | 26 / 284 |
| Scattered pins | No objective | 2 | 265 | 15,436 | 333 | 25,277 of 28,354 | 87 / 702 |
| Scattered pins | Ahead | 2 | 409 | 15,187 | 354 | 25,286 | 82 / 666 |
| Scattered pins | `[LeastChurn]` | 2 | 174 | 15,466 | 323 | 3,817 | 101 / 800 |
| Scattered pins | `[LeastChurn, FewestGapSlots]` | 2 | 287 | 15,437 | 322 | 2,130 | 94 / 821 |

No setting placed fewer events than the repack with no objective on any
request, and none was worse by its own ranking than that repack on any
request: ahead was better by its ranking on 87 of the seasons and 38 of
the scattered requests and level on the rest, `[LeastChurn,
FewestGapSlots]` better on all 320. Ahead gains little on these
requests, and that is the shape of them, not the search: a session of
one slot is a lone participant-session for everyone in it, and the
seasons pinned in order keep the rounds already played where they are,
so most of the lone participant-sessions there cannot be removed.

#176's case: the 200 seasons with nothing changed (39,296 movable
events). The repack with no objective moved 37,453 and `LeastChurn`
4,427 with 100 gap slots; `[LeastChurn, FewestGapSlots]` moved none and
left 360 gap slots, the waits of the schedule as it was. Its median was
50 ms and its 90th percentile 620, against 80 and 953 for `LeastChurn`
alone, because the first attempt holds every event and nothing needs
repairing.

*The search for fewer gap slots (#169).* Its cost is what makes a large
repack slow, and reshaping meets it six times where it would run it on
every shape; running it once, on the shape kept, is what holds the
reshape to less than twice the time of a repack with no objective at
the 90th percentile of the round robins (210 ms for 126), where the
median, a few milliseconds either way, is mostly the shapes themselves. A lower
bound on the gap slots a session can reach, from the parity of each
participant's events in it, would let both stop early; it was not
needed for this change and is left to #169 (decision 72 takes such a
bound, of the whole request).

## Hard requests (0.4.0)

Decisions made when the search for fewer gap slots was given a lower
bound (#169).

72. **The search for fewer gap slots stops at a lower bound.** It ran to
    its limit wherever no placement without a gap exists: three events
    among three participants on one session (each plays two of them, and
    no three slots are each next to the other two) took half a second on
    1,000 slots and a second on 100,000, where 0.2.3 took milliseconds,
    and below the default the time followed `stepBudget`. `GapLowerBound`
    works out, from the request alone, a number of gap slots that no
    placement of every event goes below; the search does not start where
    the schedule it is given has no more, and stops at the first
    placement it finds with that few. The bound is a sum over sessions.
    The events that can be played in one session alone (a slot of it has
    room once the pins are counted and neither participant is pinned
    there, and no slot of another session has) are split into groups that
    share participants, and a group counts where its participants have
    nothing else in the session (no pin, no event that could go there or
    elsewhere), so that their events there are the group's whatever the
    rest of the schedule is. Of such a group three things are known.
    *Parity*: a participant whose slots in a session are one run plays as
    many even slots as odd ones, give or take one, and each gap slot can
    change that by one more; a group in which every participant has an
    even number of events and the group an odd number has no colouring of
    its events by the parity of their slots that balances every
    participant, so it has a gap slot, and every other group has such a
    colouring, so parity gives it nothing. *One event to a slot*: a
    session is then a sequence, a participant is without a gap only where
    its events follow each other, and two events in a row share one
    participant (two when they are between the same two), so m events
    among v participants with p repeated pairings leave at least
    m - v + 1 - p gap slots. *Exactly*, for a group of up to 12 events:
    the fewest gap slots of the group alone on a session of its length,
    by a search that leaves out the slots none of its events plays (such
    a slot inside a participant's run is a gap slot of that participant,
    so a placement without them is never worse) and cuts a branch on the
    gap slots it can no longer close. It has a limit of 20,000 slot checks
    for all the groups of one bound, and a group it does not finish gets
    the larger of the other two. Leaving out the room the group shares
    with other events and pins makes the bound smaller, never wrong. A
    placement that may leave events out has no bound here (leaving one
    out can break a group), so the search asks for one only when every
    event is placed.

    *What it changes.* Nothing the search returns: it took a placement
    only with strictly fewer gap slots, and none has fewer than the
    bound, so stopping there drops only the part of the search that could
    find nothing. It spends fewer steps, which leaves more to the steps
    after it and could in principle change what they do; on 6,000 small
    random requests (up to seven participants and ten events on one to
    three sessions) at 100 steps, at 2,000 and at the default, on 200
    round robins of 16 to 40 with an eighth to a half of their events
    pinned at random, and on 160 seasons of 20 to 40 with their first
    rounds pinned in order, every assignment came back the same as
    without the bound. The budget flag did not: 19 of the small requests
    at 100 steps and 3 at 2,000 are now false where the budget stopped the
    search before (never the other way), which is what the flag promises,
    since a larger budget gives them the same outcome. The large requests
    never reach the bound (on them the search stops at its limit without
    a better placement, and the bound is 0), so their time is what it was.

    *Measured* (milliseconds, one event to a slot, one session; before /
    after / 0.2.3):

    | Request | Slots | 2,000 steps | 20,000 | 200,000 (default) |
    |---|---|---|---|---|
    | Three who all meet | 100 | 6 / 0.3 / 0.1 | 53 / 0.3 / 0.1 | 79 / 0.2 / 0.1 |
    | Three who all meet | 1,000 | 10 / 1.7 / 0.8 | 54 / 1.7 / 0.8 | 527 / 1.7 / 0.8 |
    | Three who all meet | 100,000 | 453 / 166 / 80 | 448 / 164 / 73 | 970 / 167 / 81 |
    | A ring of five | 100 | 6 / 1.1 / 0.3 | 56 / 1.1 / 0.3 | 540 / 1.1 / 0.3 |
    | A ring of five | 1,000 | 13 / 4.8 / 2.2 | 60 / 4.7 / 2.2 | 570 / 4.9 / 2.2 |
    | Four who all meet | 1,000 | 10 / 18 / 2.6 | 64 / 12 / 3.2 | 578 / 7.6 / 2.2 |
    | Four who all meet | 100,000 | 1,002 / 622 / 287 | 1,008 / 590 / 304 | 1,008 / 522 / 268 |

    The ring needs three gap slots and the four who all meet five, both
    found by the exact bound. Before, the search reported a stopped
    budget at 2,000 and 20,000 steps on all of these, and now on none.
    What is left at 100,000 slots is the work of the other phases, which
    look at every position once or a few times, and not this search.

    Considered and not taken: cutting the search where a session with no
    pin has its events anywhere but in its first slots (every placement
    there has one as good that starts at the first slot and leaves no
    slot empty). It would end the search on wide sessions without a
    bound, but it drops branches the search takes today in its order, so
    it would change which of several placements with as many gap slots is
    returned, where the bound changes nothing. A bound for events that can
    go to more than one session was not attempted: where a group can be
    split over sessions it usually can be without a gap, and the search
    then finds a placement without one and stops there already.

## Ranked choices (0.4.0)

Decisions made when the choice by the ranking between the search for
fewer gap slots and the schedule it started from was made to keep both
sides (#231). They follow decisions 66 to 69.

73. **What a ranked choice turns down is polished too.** With an
    objective ahead of gap slots, the search for fewer gap slots is kept
    only where its result ranks better (decision 67), and the polish then
    works from the schedule kept. That choice is greedy: the polish can
    make the schedule turned down the better of the two, and a repack
    could return a schedule worse by its own ranking than one it had in
    hand. In 4,000 small random requests, always keeping the search's
    result changed five outcomes, three for the worse and two for the
    better (#231). Where a ranked choice has both schedules in hand and
    the one turned down places every event, that one is kept aside: the
    other schedule of the search run on the reshaped layout (decision 68),
    and, for the fewest moved events (decision 69), the other schedule of
    each search for fewer gap slots inside an attempt and of the search
    run on the attempt, each with the held events added. After the
    schedule chosen is polished, each of those is polished in turn, with
    what the second budget has left, and replaces it where it then ranks
    better by events placed and then the ranking; on a tie the schedule
    chosen stands, and a schedule already tried is not polished twice,
    nor one that is the schedule chosen before either is polished (it
    could only polish to the same schedule). So
    the outcome is never worse than before by its own ranking, and the
    schedule chosen and its polish are made exactly as before, which keeps
    decision 66's guarantee as it was. With gap slots first nothing is
    turned down (the search's result is always kept), so no outcome of a
    list that ranks gap slots first, the default among them, changes.
    The extra polishes spend steps of the second budget like the first,
    so below the default budget one of them can be the search the budget
    stops, and `isBudgetExhausted()` is then true where it was false
    before (never the other way): a larger budget may let that polish
    finish and give a schedule that ranks better.

    Carried no further than the polish, and why. Each schedule kept aside
    could also be carried through the steps between its choice and the
    polish: the third schedule of `solve()`, the comparison of the
    attempts for the fewest moved events, and the attempts after it. Each
    of those makes its own choices by the ranking and would then have to
    make them for two schedules, and the attempts let go of held events
    by what the one before went wrong around, which has no meaning for
    two; it would be a search over every combination of choices, not two
    candidates. The polish is the last step and the one that can change
    what the ranking says of a schedule without a search, so it is where
    the two are compared.

    *Measured*, with #169's bound in place on both sides (times as
    proportions, as above):

    | Requests | Ranking | Better | Worse | Median / 90th percentile / slowest, ms (before) |
    |---|---|---|---|---|
    | 3,583 small random requests | `[FewestLoneParticipantSessions, FewestGapSlots]`, `[FewestIdleSessions, FewestGapSlots]` | 25 of 7,166 | 0 | under 1 |
    | 2,693 small random requests with current positions | three lists with `LeastChurn` and an objective ahead of gap slots | 173 of 8,079 | 0 | under 1 |
    | The 63 round robins, no limit on a slot | Ahead | 0 | 0 | 6 / 231 / 383 (6 / 229 / 362) |
    | The 63 round robins, half the participants to a slot | Ahead | 0 | 0 | 4 / 72 / 150 (5 / 64 / 150) |
    | 200 seasons | Ahead | 5 | 0 | 35 / 261 / 2,375 (32 / 252 / 2,312) |
    | 200 seasons | `[LeastChurn]`, `[LeastChurn, FewestGapSlots]` | 0 | 0 | 26 / 342 / 1,244 and 21 / 224 / 906 (25 / 309 / 1,217 and 23 / 213 / 1,078) |
    | 120 round robins with scattered pins | Ahead, `[LeastChurn]`, `[LeastChurn, FewestGapSlots]` | 0 | 0 | 89 / 457 / 2,190, 128 / 615 / 2,225, 96 / 543 / 2,188 (88 / 456 / 2,596, 125 / 619 / 2,341, 95 / 594 / 2,397) |

    "Ahead" is `[FewestLoneParticipantSessions, FewestIdleSessions,
    FewestGapSlots]`; the lists with `LeastChurn` on the small requests
    are `[FewestLoneParticipantSessions, FewestGapSlots, LeastChurn]`,
    `[FewestIdleSessions, FewestGapSlots, LeastChurn]` and
    `[FewestLoneParticipantSessions, LeastChurn, FewestGapSlots]`. With
    no objective every outcome is the same. The gain is on small
    requests, where the polish moves a large share of the events; on the
    large ones the schedule turned down rarely polishes past the one
    kept, and the extra polish costs a few per cent of the time.

## More schedules for hard requests (0.4.0)

Decisions made when seasons with their first rounds pinned in order were
found to leave gap slots that 0.2.3 did not (#238), and when requests
with scattered pins were brought closer to the events 0.2.3 placed
(#162).

74. **The rounds are laid out a second time, on the positions with room,
    as a fourth schedule.** The round layout (`RoundColouring`) works
    out how many rounds the events need, the most events of any
    participant or the events over the capacity of a slot, and lays
    them on that many positions from the first in grid order. A
    position its pins fill was counted among them. Where the rounds
    already played are pinned in order, those are the first positions
    of the grid, so the layout had too few rounds with room, searched
    the leftover to its limit, and lost to the planned schedule, whose
    gaps the search for fewer gap slots then could not all close. Asked
    to, the layout now leaves out every position its pins fill, lays
    the rounds on that many of the positions with room, and searches
    what is left over first on the grid up to the last of them; where no
    position is full the two layouts are the same
    (`RoundColouring::fillsAPosition()`, `RepackProblem::fillsAPosition()`
    since #262). `solve()` makes the second
    layout after the third schedule, only where the schedule it has
    leaves an event unplaced or a gap and a position is full of pins,
    on the layout's own work limit; it runs the search for fewer gap
    slots on it, with what the second budget has left, only where the
    layout is already better than the schedule in hand; and it returns
    it only where it is better on events placed, then gap slots and then
    the objectives' score after them (or, ranked ahead of gap slots, on
    the ranking), so it never replaces a schedule it does not beat.

    It is offered only for the schedule of the whole request that every
    outcome is first made from and held to (decisions 59 and 66), not
    for the schedules the objectives make after it (the attempts of the
    fewest moved events, the reshaped layouts). Offered there too, it
    was better in each such schedule it replaced, but the later choices,
    which are greedy, then came out worse on 4 of the 960 repacks with
    an objective of the sets with current positions below, by the
    outcome's own ranking (one to five gap slots more with as many of
    everything ranked before them). Offered
    only for the first schedule, no request of those sets is worse.

    Two other forms were tried first (#238). Laying the rounds only on
    the positions with room, in place of the present layout, removed the
    regression but was worse on 12 of 200 seasons with current positions
    by up to 10 gap slots. Taking the second layout ahead of the search
    for fewer gap slots where it ranked better made one request worse by
    a gap slot, because the third schedule would have beaten the
    schedule it replaced. Taking it early only where it places every
    event with no gap, which nothing can beat, saved little time
    (the time of these seasons goes to the packing of the planned
    schedule, which spends the whole first budget on 83 of the 160, not
    to the gap search) and returned another schedule as good as the one
    before on 12 seasons, an output change with nothing gained, so it was
    not kept.

    *Measured* at the default budget, no objective, PHP 8.5, on a machine
    doing other work (times as proportions). "Seasons" are 160 single
    or double round robins of 20 to 40 with a fifth or a half of their
    rounds pinned in order, the rest movable with no current position,
    on a grid of the rounds' size; "scattered" are #162's 200 round
    robins of 16 to 40 with an eighth to a half of the events pinned at
    random.

    | Requests | Version | Placed | Gap slots | Stopped budget | Median / 90th percentile / slowest, ms |
    |---|---|---|---|---|---|
    | Seasons | 0.2.3 | 72,804 of 72,804 | 0 | 0 | 5 / 14 / 37 |
    | Seasons | before | 72,804 | 244 | 83 | 96 / 364 / 1,067 |
    | Seasons | after | 72,804 | 6 | 83 | 95 / 375 / 1,313 |
    | Scattered | before and after | 53,299 of 53,744 | 445 | 5 | 254 / 1,096 / 1,876 and 255 / 1,096 / 1,956 |

    The 50 seasons that change all have fewer gap slots and none more;
    the six left are one request repeated (40 participants in two legs
    on sessions of four slots, 16 rounds played), whose second layout
    has two gap slots that the search, on what the budget has left, does
    not close. The scattered requests come out the same in every
    assignment: their pins rarely fill a position. With current
    positions, 200 seasons in progress and 120 round robins with
    scattered pins under four settings (no objective, ahead,
    `[LeastChurn]`, `[LeastChurn, FewestGapSlots]`), no request is worse
    by its own ranking, and 9 seasons are better (5 with no objective, 4
    ahead); the 63 round robins of decision 68 have nothing pinned and
    are unchanged.

    Below the default budget that held only once decision 77 was made.
    On 1,200 small seasons and round robins (4 to 14 participants, one or
    two legs, sessions of two to four slots, some with positions full of
    pins and half with current positions) under no objective and five
    lists, 5 of the 5,974 outcomes at 2,000 steps came out worse by their
    own ranking, each by one to four of a figure and none by an event
    placed, all with the budget reported stopped and all under a list
    with an objective ahead of gap slots. The first schedule of such a
    list is chosen on events placed and gap slots alone, so a fourth
    schedule with fewer gap slots handed the steps of the ranking (the
    reshaped layouts, the polish) another schedule to start from, and on
    what the budget had left, part of it spent by the fourth schedule's
    search, they did not get it as far. Below the default budget the
    fourth schedule is now made on a work limit of its own and, under
    such a list, kept only where it places more events (decision 77), and
    none of those outcomes is worse (#244).

    What this leaves: these seasons still take some 20 times what they
    took in 0.2.3, and the budget is still reported stopped on 83 of
    them, because the session packer of the planned schedule spends the
    whole first budget there. That is the time half of #162.

75. **Where events are still short of the ceiling, they are planned once
    more in a scrambled order.** On #162's 200 round robins with scattered
    pins (16 to 40 participants, an eighth to a half of the events pinned
    at random legal positions, a grid exactly full or with one spare
    position), 0.4.0 so far placed fewer events than 0.2.3 on 8 requests,
    by 1 or 2 each. No single order of the events is the best one, and
    the last placement step (`LeftoverRecolourer`), which places what the
    planner and the packer left over, finds other room from another
    start. So where the schedule in hand, after the fourth, still places
    fewer events than the ceiling of that step, `solve()` plans the events
    once more, in an order scrambled from the order of the rounds: each
    event's place in it times 2,654,435,761 (2^32 over the golden ratio),
    modulo 4,294,967,291 (the largest prime below 2^32), ascending. That
    spreads the events of a round over the whole list. The order is fixed
    and made from the order of the rounds, so it depends on the ids no
    more than they do. It is a fifth schedule, made on what the two
    budgets have left, with no search for fewer gap slots of its own, and
    returned on the third's terms. As with the fourth, only the schedule
    every outcome is held to is offered it. A request whose events are all
    placed never reaches it, so the seasons of decision 74 pay nothing.

    Considered and not taken. A sixth and a seventh order (the round
    order reversed, other multipliers) placed nothing more: by then the
    recolourer's work limit is spent. A floor of 500,000 checks (0.2.3's
    fixed limit) under the recolourer's limit at every budget, with the
    fifth schedule, placed 52,982 events at 2,000 steps, above 0.2.3's
    total at that budget, but left 11 requests short and took the median
    from 17 ms to 280 ms, which defeats a small budget. It was not taken.

    *Measured* at the default budget, no objective, times as proportions,
    with the 0.2.3 figures from the same corpus run on its own:

    | Requests | Version | Placed | Gap slots | Stopped budget | Median / 90th percentile / slowest, ms |
    |---|---|---|---|---|---|
    | Scattered | 0.2.3 | 53,002 of 53,744 | 888 | 0 | 34 / 123 / 173 |
    | Scattered | before | 53,299 | 445 | 5 | 248 / 1,034 / 1,836 |
    | Scattered | after | 53,368 | 414 | 5 | 252 / 1,290 / 2,344 |
    | Scattered at 2,000 steps | 0.2.3 | 52,637 | 1,048 | 138 | 19 / 39 / 52 |
    | Scattered at 2,000 steps | before | 51,916 | 1,151 | 200 | 21 / 47 / 71 |
    | Scattered at 2,000 steps | after | 52,027 | 1,137 | 200 | 24 / 52 / 78 |
    | Seasons (decision 74) | before and after | 72,804 of 72,804 | 6 | 83 | 100 / 384 / 1,377 and 101 / 375 / 1,426 |

    At the default budget 24 requests place more events than before and
    none fewer, and 3 more place as many with fewer gap slots. Of the 8
    that were short of 0.2.3, 4 now reach it (seeds 4, 51, 55 and 182).
    The seasons come out the same in every assignment, and so do the 63
    round robins of decision 68. With current positions under the four
    settings of decision 74, nothing is worse by its own ranking, and one
    round robin with scattered pins places two more events with no
    objective and one ahead.

    Below the default budget an outcome with an objective came out worse
    than before by its own ranking, as with the fourth schedule. On the
    1,200 small requests of decision 74 at 2,000 steps, 5 of the 5,974
    outcomes were worse than with the fourth schedule alone, all with the
    budget reported stopped and all under a list with `LeastChurn`: in
    four the schedule every outcome is held to placed one to two more
    events, and the fewest moved events, held to it, then moved 1 to 21
    more; in one the fifth schedule, made and not kept, spent the steps
    with which the attempts of the fewest moved events had placed two
    events more than that schedule, and they then placed as many as it
    (9 events unplaced where 7 were). Decision 77 removes them: below the
    default budget the fifth schedule no longer spends from the two
    budgets (#244).

    *Still short* (#162). At the default budget, 4 requests place fewer
    events than 0.2.3 did: seeds 47 (414 against 415), 64 (260 against
    261), 77 (152 against 153) and 161 (361 against 363). More orders do
    not reach them. That seems to need the recolourer itself to find what
    0.2.3's order found by luck. At 2,000 steps the corpus places 52,027
    events against 0.2.3's 52,637, because the recolourer's limit is a
    share of the budget there (some 10,000 position checks, where 0.2.3
    had a fixed 500,000). The scattered requests also take several times
    what they took in 0.2.3, and the fifth schedule adds to the slowest
    ones (100 to 300 ms each, on requests below the ceiling).

## The packer's exact search (0.4.0)

76. **The exact search of a session goes part by part.** On the seasons
    of decision 74 the packer spent the whole first budget (#242): 83 of
    the 160 reported a stopped budget, all from `SessionPacker`'s exact
    search, though every event was placed. Two kinds of session were
    the cause. Most were the last sessions of the planned schedule, which
    hold the events the round layout could not place (#238): a few dozen
    events of small, separate groups of participants, many with one or
    two events each. The search tries placements of every participant's
    run, cheapest total late start first, and every combination of the
    groups' runs is a placement of its own, so it spent its share of the
    budget on combinations that differ only in groups that pack anyway.
    One session of 16 events in eight groups took 73,363 steps to pack
    (the share was 50,000). The others had a slot whose participants
    split, by the events they can play there, into a set of an odd
    number, which no matching covers, and the matching search found that
    out only by searching.

    So the exact search now looks at the session's independent parts,
    the sets of participants its events connect. Only a slot's room ties
    them: an event's two participants are in one part, so a slot's
    matching is one matching per part, and a placement that packs leaves
    every slot an even number of each part's participants. The placements
    that pack the session at the least total late start are therefore the
    combinations of each part's placements that pack it at that part's
    least, wherever the combination leaves every slot room. The first of
    them in the order the whole search tries them (participant by
    participant, earliest start first) is the combination of each part's
    first, and the matching the whole search finds for it is the
    combination of the matchings each part's search finds, because the
    whole search branches on one part's participants at a time and each
    of its dead ends is in one part. Each part is searched alone, with the
    session's share, and the parts' packings are combined; where they
    overfill a slot, the session is searched whole as before. A part no
    placement of whose runs leaves its slots even ends the search at no
    step. And a placement with a slot whose participants fall into an odd
    set is turned down before its matching is searched, at no step.

    Both changes find what the whole search finds, in fewer steps, where
    it finds anything: replayed on every exact search the 160 seasons and
    the 200 round robins with scattered pins of decision 75 made (6,402
    searches, each on the budget it had), the 2,358 that packed pack the
    same way, 105 that stopped now pack, and the steps fall from 10.3
    million to 5.3 million. They change the output only where the whole
    search ran out, and then the session is packed without a gap where
    the greedy fallback packed it.

    That is not monotone further on. With a budget below the default, the
    steps after the packing (the last placement step and the search for
    fewer gap slots) run on shortened work limits, and a schedule packed
    better can lead them to place fewer events: on the 1,200 small
    requests of decision 74, at 2,000 and 300 steps, 92 of 11,948 outcomes
    came out worse by their own ranking, some with an event fewer placed,
    and 115 better. So below the default budget the session is searched
    whole, as before, and those outcomes are the same as before in every
    assignment (`StepBudget::limitsAreWhole()`). At the default budget
    none of the 5,974 changes.

    Considered and not taken. A second, event-by-event search that proves
    there is no packing, or finds one to fall back on, before the
    placements are tried: it placed what the whole search could not, but
    finding the cheapest placement needs it to prove that cheaper ones
    have no packing, which took longer than the search it was to shorten.
    Searching each slot's matching for odd sets at every node rather than
    once a placement: more sessions packed, at several times the time of
    a step.

    *Measured* at the default budget, no objective, on a busy machine:

    | Requests | Version | Placed | Gap slots | Late starts | Stopped budget | Median / 90th percentile / slowest, ms |
    |---|---|---|---|---|---|---|
    | Seasons | 0.2.3 | 72,804 of 72,804 | 0 | 0 | 0 | 4 / 12 / 24 |
    | Seasons | before | 72,804 | 6 | 564 | 83 | 94 / 370 / 1,296 |
    | Seasons | after, part by part | 72,804 | 6 | 680 | 41 | 50 / 346 / 1,313 |
    | Seasons | after, with late starts | 72,804 | 6 | 6 | 41 | 88 / 377 / 1,345 |
    | Scattered | before | 53,368 of 53,744 | 414 | 923 | 5 | 250 / 1,291 / 2,375 |
    | Scattered | after, part by part | 53,368 | 414 | 923 | 2 | 255 / 1,280 / 2,351 |
    | Scattered | after, with late starts | 53,368 | 414 | 912 | 2 | 247 / 1,292 / 2,339 |

    With the search part by part alone, 40 of the 160 seasons changed: the
    planned schedule packed without a gap where it had not, and the later
    schedules that used to replace it were no longer made, because they
    are made only where the schedule so far leaves an event or a gap.
    Events placed and gap slots were the same in every one, but late
    starts, which no ranking counts, rose in 21 and fell in 2: the later
    schedules, the rounds laid on the positions with room above all, had
    none. That is the shape of a season in progress, so late starts may
    not rise there. So a schedule with late starts and nothing else to
    gain (every event placed, no gap) is now offered the fourth schedule
    too, at every budget. Where no objective acts after the schedule of
    the request (no objective, `FewestGapSlots` alone, or `LeastChurn`
    with no event that states a current position), late starts break the
    ties of everything else between the schedules of `solve()`: the
    third, the fourth and the fifth against the schedule so far. Where an
    objective acts, the fourth, when it was laid for late starts alone,
    is not chosen there but handed to the polish as a schedule turned
    down, which takes it where it then ranks better. Chosen there, with
    late starts breaking the ties, it gave the objectives' steps another
    schedule to start from, and 17 of the 5,974 outcomes of the 1,200
    small requests came out worse at the default budget by their own
    ranking than the repacker of decision 73. The third schedule is not
    offered for late starts: it took the median to 143 ms and gave the
    seasons nothing the fourth does not. Nor is any of this limited to
    the default budget: the fourth's layout spends no step, and an
    outcome that differs by budget where no budget stopped a search
    would make `isBudgetExhausted()` false where a larger budget changes
    the outcome.

    Against the search part by part alone: at the default budget, 86 of
    the 160 seasons change (67 against the repacker before this
    decision), every one with as many events placed and gap slots and
    fewer late starts, and 6 of the scattered requests the same way; at
    2,000 and 300 steps 15 and 24 seasons and 3 scattered requests (at
    300) change the same way. In example 29 the repack with no objective
    moves 8 games where it moved 12. With an objective, of the 5,974
    outcomes none is worse by its own ranking at 200,000, 2,000 or 300
    steps and 226, 193 and 153 are better; of the settings with current
    positions of decision 74, 36 outcomes under the list ahead of gap
    slots are better and the rest the same; and 20 of the 3,200 outcomes
    whose digest pins decision 73's polish are better. The 63 round
    robins of decision 68 come out the same. A season of 36 with half its
    rounds pinned (the benchmark `bench36TwoLegsWithLeadingRoundsPinned`)
    takes 33 ms where it took 215 ms; 0.2.3 took 9.

    *Still short of 0.2.3* (#242). The seasons take some 20 times what
    they took in 0.2.3 at the median (88 ms against 4; 50 ms with the
    search part by part alone, which kept the late starts). Of what is left, about a quarter is the
    first round layout running to its work limit where pins fill its
    positions (#238), a sixth the second layout of decision 74, a third
    the exact search of sessions it still cannot pack in its share (one
    part of 40 participants with a few hundred thousand placements, or a
    session of four whole rounds whose slots the matching search cannot
    decompose in time), and the rest the planner, the structural order
    and the search for fewer gap slots.

## The extra schedules below the default budget (0.4.0)

77. **Below the default budget the fourth and the fifth schedule run on a
    work limit of their own.** Decisions 74 and 75 left outcomes worse by
    their own ranking below the default budget (#244): on the 1,200 small
    requests of decision 74, under no objective and five lists (5,974
    outcomes a budget), 10 at 2,000 steps and 19 at 300, two of them with
    an event fewer placed, against the repacker without the two
    schedules (that of decision 73). Two things made them. A schedule
    made and not kept had spent steps of the two budgets that the
    objectives' steps after it then lacked; and a schedule kept for
    fewer gap slots, with as many events placed, handed the objectives
    another schedule to start from, which on shortened work limits they
    got less far than the one in hand.

    So below the default budget (`StepBudget::limitsAreWhole()` false)
    the two schedules are made on copies of what the two budgets have
    left (`share(1)`), a work limit of their own as the round layout has,
    and the steps they spend are not spent from the two budgets; a search
    a copy stopped is recorded as one the budget stopped
    (`StepBudget::recordStopsOf()`), whether or not its schedule is kept.
    (As first written, only a kept schedule's stops were recorded. Once
    the fourth schedule was also laid for late starts (decision 76), 18
    of 387 outcomes of seasons with rounds pinned in order at budgets
    from 1,000 to 20,000 reported no stopped budget where a larger budget
    gave another outcome: the layout's share of its work limit cut the
    fourth short, it was not kept, and at the larger budget it was. Only
    the flag changes with the record.) A schedule not kept leaves the
    repack as it would be without it, the schedules its search for fewer
    gap slots turned down included. And where an objective ranks ahead
    of gap slots, the two are kept only where they place more events. At
    the default budget and above nothing changes: they spend from the two
    budgets and are kept on the ranking, as decisions 74 and 75 say.
    (That rule left a list ranked ahead of gap slots able to rank below
    the repack with no objective, which keeps the two for fewer gap slots
    too: #284. Since decision 104 the repack with no objective is made
    again wherever the floor's choices could differ from its own, and
    returned where it ranks better, so the rule stays and the outcome no
    longer ranks below it.)
    (Since decision 93 the copies, the layout's allowance of their own and
    the record of their stops are `RepackEffort::trial()`, which replaced
    `StepBudget::recordStopsOf()`; the rule that what their searches
    turned down counts only where one of them is kept is
    `RepackEffort::turnedDownCounts()`.)
    Below it a repack can now do up to twice the steps of either budget,
    the second time on work whose result is kept only where it is better;
    each copy is bounded by what its budget had left. That is up to four
    times `stepBudget` in all, where decision 36 put the bound at twice:
    the usage guide, the `RepackOptions` docblock and the `StepBudget`
    docblock state the bound of each side of the default (the
    `RepackEffort` docblock since decision 90). Keeping the
    bound at twice would mean taking the copies' steps from the two
    budgets, which is what left the steps after them short.

    *Measured* on those 1,200 requests, against the repacker of decision
    73 (better and worse by each outcome's own ranking):

    | Budget | Before: better / worse | After: better / worse |
    |---|---|---|
    | 200,000 | 8 / 0 | 8 / 0 (the same outcomes) |
    | 2,000 | 79 / 10 | 58 / 0 |
    | 300 | 173 / 19 | 123 / 0 |

    With no objective, the seasons of decision 74 and the round robins
    with scattered pins of decision 75 place as many events with as many
    gap slots as before at 2,000 and at 300 steps (seasons 72,596 and
    72,511 of 72,804, with 618 and 972 gap slots, where decision 73's
    repacker placed 72,517 and 72,425 with 918 and 1,755; scattered
    52,027 and 51,676 of 53,744, where it placed 51,916 and 51,674), and
    the scattered requests take half the time they did at 2,000 steps
    (22 ms at the median, 54 at the 90th percentile, where they took 44
    and 110). The outcomes worse than before are those of the lists
    ahead of gap slots that the two schedules had made better than
    decision 73's repacker did: 71, none with an event fewer placed.

    Considered and not taken. The copies alone, kept on the ranking
    under every list: 15 outcomes were still worse, all under a list
    with an objective ahead of gap slots and none by an event placed.
    Keeping the two schedules only where they place more events under
    every list: nothing worse, but the seasons at 2,000 steps kept 898
    gap slots where decision 74 had brought them to 618.

## The indexed problem (0.5.0)

Decisions made when the problem the repack works on was given a type
(#262). A change of structure only: no outcome, figure or flag changed,
and the golden fixtures are untouched.

78. **The problem has a type, and it knows no ids.**
    `Internal\RepackProblem` holds who meets whom, what is pinned where,
    the slot counts, the capacity of a position and the current positions,
    all in dense integer indexes. Until then `repack()` built these as
    loose arrays and passed them by position to every step: up to 19
    parameters on a private method, and the pins in four shapes built in
    four places. No search reads an id, and the type now says so.
    `Internal\IndexedRequest` is made from a `RepackRequest` and holds the
    problem, the event ids, the participants and the pinned events, which
    are what takes an answer back to the caller's terms. The normalisation
    that `repack()` did inline (decisions 15 and 39) moved into it
    unchanged, with one exception, in decision 82. The unit tests make a
    problem with the same named constructor from plain integers
    (`RepackProblem::of()`), so there is no second way to build one that
    could drift from the first. That constructor refuses what no request
    can give: an event or a pin of fewer than two participants, and a pin
    that is not at a position of the grid.
79. **Movable events are lists of participants, with a pairwise view.**
    The pins were already lists of participants, and the figures
    (`PlacementMetrics`, `ObjectivePolish`) are counted over lists, with a
    test of an event of three. The problem holds the movable events as
    lists too, and computes a pairwise view (`list<array{int, int}>`)
    that is null when an event has more than two participants. The
    searches that place events (`RoundColouring`, `GapSearch`,
    `GapLowerBound`, `LeftoverRecolourer`) are pairwise by nature: they
    read the view through `pairwise()`, which refuses such a problem with
    an `InvalidInputException` (ADR 0003). A repack never makes one,
    because a `MovableEvent` takes two participants. Holding only pairs
    was the alternative. It would have kept the figures pairwise by type,
    and the test of an event of three could not have been made through
    the named constructor.
80. **The pins are one list, and every view of them is computed once.**
    The problem computes everything the steps read from its list of pins
    when it is made, as plain arrays: each participant's pinned slots in a
    session (sorted), the pins at a position, each participant's pinned
    slots by session for the figures, and the empty board. The board is
    the positions in grid order, the index of each position, the room
    each has after its pins, each session's positions, and who is pinned
    at each position. `GapSearch`, `RoundColouring` and
    `LeftoverRecolourer` built near-identical boards on every call and
    now take this one. `LoadPlanner`, `SessionPacker`,
    `IntervalPlacement` and `ContiguityTargets` were left as they are,
    and are given the problem's arrays.
81. **The board is not an object.** The searches change the room and who
    is where on every node, in their innermost loops. A board with
    methods would put a call there, which costs more than the array read
    it replaces, and a board shared between searches would let one leave
    its changes in another. So each search copies the arrays it changes
    into its own fields when it starts (`RoundColouring`, which is static,
    into its own variables). PHP copies an array only when it
    is first written, so a search that changes nothing pays nothing. Its
    loops then read and write its own copy exactly as before.
82. **Smaller problems are made by the problem, indexed as before.** Four
    methods make a problem from another. `withEvents()` takes some of the
    events in an order: the subset a schedule is made of, the events in
    the order of the rounds, and the orders of the third and fifth
    schedules. `holding()` holds the events that stay where they are as
    pins, after the request's own. `withSlotCounts()` gives the reshaped
    grids, and `firstPositions()` cuts the grid to the positions the
    rounds reach. Each indexes the events exactly as the code it replaces
    did, because every tie-break of a search is an index tie-break and
    another indexing could change an outcome. The exception is the order
    of the pins. They were listed in id order, and are now listed by
    position and then by participants, each pin's participants ascending.
    Every step reads the pins only through lookups and sets, so this
    order reaches no outcome. 2,000 generated requests, under five
    budgets and six lists of objectives, gave the same outcome, fingerprint
    and budget flag with the copy of the source before this change. In
    this order two requests that differ only in their ids are made into
    the same problem wherever the ids decide nothing (decision 39), and a
    test of `IndexedRequest` checks that directly. Before, it could be
    tested only through a whole repack.
83. **Gap slots and late starts have one definition each.** The gap
    slots of one participant's session were counted in four places (the
    repacker, `PlacementMetrics`, `GapSearch` and the audit), and its
    late starts in two (the repacker and the audit).
    `PlacementMetrics::gapSlotsOfSession()` and
    `PlacementMetrics::startsLateInSession()` now define them, and
    `PlacementMetrics` counts a schedule with them for the repacker's
    choices as for the objectives. They are static functions of the
    class of the figures, so a count makes no object and calls no
    method of a problem. `GapSearch` keeps its own count, brought up to
    date move by move, because counting afresh at every node is the cost
    it exists to avoid; its unit test makes any sequence of its moves on
    300 generated problems and checks after every move that its counts
    and its bound are those of the definition. The audit stays apart and
    reads the request's own events, so that it can still find what the
    searches get wrong; `tests/Feature/RepackFiguresAgreeWithTheAuditTest.php`
    repacks generated requests and checks that the definition, on the
    schedule returned, gives the gap slots and the late starts the
    outcome reports, participant by participant and session by session.
    Two counts of the same shape were left as they are: the pattern score
    of `SessionPacker`, on one session, which adds up the depth of late
    starts rather than counting them, and the exact search of
    `GapLowerBound`, which counts placements of a group on slots of its
    own.

## One chooser between candidate schedules (0.5.0)

Decisions made when the choices between the schedules a repack makes
were put in one place (#263). A change of structure only: no outcome,
figure or flag changed, and the golden fixtures are untouched.

84. **A schedule a step makes is a candidate, and one chooser ranks
    candidates.** Before, `ScheduleRepacker` decided which schedule wins
    in five places (the planned schedule against the rounds as laid out,
    the search for fewer gap slots, the third to fifth schedules, the
    reshaped layouts, the schedules around the events held in place) and
    in the polish, each in a form of its own, with six flags, two
    closures and a list of schedules turned down passed back by
    reference. `Internal\Candidate` is a schedule as a step made it: its
    positions, the events it leaves out, and which step made it
    (`Internal\Producer`). `Internal\CandidateChooser` ranks two
    candidates by a key, the events left out and then the figures,
    compared as PHP compares two lists of equal length, and a challenger
    wins only on a lower key: the schedule in hand stays on a tie. The
    chooser has two kinds, which are the two kinds of choice the
    repacker made: on a ranking (`onRanking()`), where an objective ranks
    ahead of gap slots and for every choice after the schedule of the
    request; and with gap slots first (`gapSlotsFirst()`), with the
    objectives after them and late starts as tie-breaks where the
    repacker said so (decision 76). The chooser is unit-tested with
    hand-made candidates; before, these rules could be tested only
    through `repack()`, on requests found by search.
85. **The chooser holds every rule of a choice; a step holds when it runs.**
    The chooser holds: the first choice, between the planned schedule
    and the rounds as laid out, which with gap slots first is made on
    events placed and gap slots, the objectives deciding only between
    two schedules with no gap (`opening()`); whether the search for
    fewer gap slots is taken as found or has to win, and which of the two
    it turns down (`afterSearch()`); the rule that a schedule made on a
    work limit of its own is kept below the default budget only where it
    places more events, with an objective ahead of gap slots (decision
    77, `takes()`); that a schedule made for late starts alone is kept
    aside and not chosen where they decide nothing (`onlyLateStartsToGain()`);
    which schedules turned down are kept aside, those that place every
    event, in ascending event order (`setAside()`); and the polish of the
    schedule chosen and of every one kept aside, each tried once
    (`afterPolish()`). The repacker keeps what decides whether a step
    runs (fewer events placed than the ceiling, a gap, a position full of
    pins) and on which budget. The rule that what the schedules made on
    copies of the budgets turned down counts only where one of them is
    kept stays beside the copies in the repacker: it is part of the
    budgets' protocol, which #264 moves behind one object, and keeping it
    out of the chooser keeps the chooser free of budgets. (#264 moved it
    to `RepackEffort::turnedDownCounts()`, decision 93.) Where the search
    found the schedule it was given, `afterSearch()` turns nothing down;
    it puts both schedules' positions and events left out in ascending
    event order before it compares them (#278), since a candidate's lists
    promise no order. Asserting the order was the alternative: it would
    fail loudly, but on a property no type states.
86. **The figures are counted by the caller, in its own indexes.** The
    steps of one schedule work on the events in the order of the rounds;
    the score and the ranking count on the events of the request. The
    chooser is given closures that count a schedule in the indexes of
    the candidates it compares, made by the repacker from the same
    `PlacementMetrics` calls and index conversions it made before, so a
    choice counts exactly what it counted before. The figures of the
    schedule in hand are counted afresh at each choice rather than
    reused from the test that decided whether a step runs, which counts
    the gap slots of that schedule once or twice more on the third and
    fourth schedules; a count reads the schedule and changes nothing.
    Converting
    every candidate to the request's indexes before it reaches the
    chooser was the alternative: one index space for every choice, but
    another conversion and another count on every choice, in the
    repacker's hottest loop after the searches.
87. **The chooser does not hold the schedule in hand.** It compares two
    candidates and keeps the list of schedules turned down; the step that
    offers a candidate keeps the one in hand, with what goes with it
    (its plan, its unplaced events and their reasons). The search for
    fewer gap slots runs on a challenger before it is offered (the third
    and fourth schedules), and a step that holds the plan of its schedule
    beside it would otherwise have had to ask the chooser which one it
    holds. `afterSearch()` returns the schedule it turns down, and the
    caller keeps it aside on the chooser whose list the polish reads:
    the schedules around the events held in place compare the search on
    the figures ahead of the fewest moved events, and keep what it turns
    down on the chooser of the whole ranking.
88. **A step can be switched off in a test.** `Internal\Producers` says
    which steps run; `repack()` runs them all through a private
    `repackWith()`, which a test calls by reflection, as the tests of
    `ShortestGridFinder` and of the pre-drawn Swiss schedule call private
    methods. The planned schedule always runs, since every other is
    offered against it. A test switches off the rounds laid on the
    positions with room and finds that a season of six with its first
    two rounds pinned in order then places every event but keeps two
    late starts, which the rounds laid on the positions with room avoid,
    and
    another switches off every step but the planned schedule and finds
    every event accounted for. A constructor parameter of
    `ScheduleRepacker` was the alternative, and is a change of public
    signature; moving the steps into an internal class was another, a
    far larger move. An exact mode (#64) is one more `Producer` case
    whose candidate is offered like any other.
89. **Checked against the code before the change.** Beside the golden
    fixtures and the suite, 3,000 requests made by the generator of
    `tests/Feature/RepackFiguresAgreeWithTheAuditTest.php` (seasons of
    3 to 12 participants, none, some or their first rounds pinned,
    budgets from one step to the default, objectives in an order at
    random or none) gave the same fingerprint and budget flag as with
    the source before this change.

## One effort per repack (0.5.0)

Decisions made when the step budget's protocol was put behind one object
(#264). A change of structure only: no outcome, figure or flag changed,
the steps are charged where and as often as before, and the golden
fixtures are untouched.

90. **One effort per repack holds the budget's protocol.** What a caller
    had to know to spend the budget correctly was spread over the
    repacker and its searches: which of two budgets a phase spends and
    that the round layout gets an allowance of its own; that a schedule
    made apart is made on `share(1)` copies whose stops are then taken
    on with `recordStopsOf()`; that `returnShare()` needs the size the
    share was made with; and that "stopped?" is the OR of the two
    budgets and a flag passed by reference through `solve()`,
    `reshaped()` and `keepingCurrentPositions()`. Fixes to the budget
    had each to edit both `StepBudget` and `ScheduleRepacker`.
    `Internal\RepackEffort` is made once per repack from
    `RepackOptions::$stepBudget` and holds all of it: the planning pool
    (`planning()`: the load planning, the packing, and the planner's
    search for shared events, also when the reasons are given again),
    the pool of the steps after the packing (`afterPacking()`: the last
    placement step, the search for fewer gap slots, the polish), the
    layout's allowance (`layout()`), the trials (decision 93), and one
    answer to whether anything stopped a search (`stopped()`), which is
    what `RepackOutcome::isBudgetExhausted()` reports. The repacker
    passes the effort where it passed two budgets and a flag, and hands
    each search the meter of its phase. The by-reference flag is gone.
    The effort is unit-tested on its own: the pools and their
    independence, the allowance, the trials at and below the default,
    the record of a trial's stops, the work limits of every meter, and
    the one answer.
91. **`StepBudget` is the meter a search spends, and it carries the
    search's work limit.** A search is handed one meter and reads from it
    both its steps and its work limit (`workLimit()`), as before; the
    meter knows nothing of phases. `GapSearch` and `LeftoverRecolourer`
    each took a `?int $workLimit` beside the meter, which only the unit
    tests passed; the meter now takes it (`new StepBudget($steps,
    workLimit: 3)`), so a search has one source for its limit and the
    tests that stop a search at a small limit hand it a meter that says
    so. The last placement step's floor (`workLimitAtLeast()`) became an
    argument of `workLimit()`, which takes the larger of the share and
    the floor below the default, exactly as the step did. A share the
    packer gives one session's exact search remembers how many steps it
    was made with, so `returnShare()` no longer needs the caller to read
    `stepsLeft()` before the search and pass it back. The two questions a
    search asks of a meter stay apart: `isExhausted()` records a stop and
    `hasStepsLeft()` does not (decision 27), because they are two
    questions and one caller needs the second.
92. **`GapLowerBound` keeps its own limit.** Its limit is not the
    budget's: it spends no step, records no stop, and the search for
    fewer gap slots asks it for its whole limit at every budget. A meter
    would carry nothing it reads but a number, and its unit tests pass
    that number inside their assertions, which a pure restructuring does
    not edit.
93. **A trial runs apart below the default budget, and its stops count
    here.** `RepackEffort::trial()` is the effort the fourth and the
    fifth schedule are made on (decision 77). At the default budget and
    above it is the effort itself, so they spend from the two pools. Below
    it, it is a new effort on copies of what the two pools have left and
    with a layout allowance of its own, made where `solve()` made the
    copies, so its steps are not spent from the pools; the effort keeps
    every trial it made and `stopped()` answers for them too, whether or
    not their schedule is kept. The rule #263 left beside the copies,
    that what the searches of a trial apart turned down counts only where
    one of its schedules is kept, is the trial's
    (`turnedDownCounts()`). Whether the trial runs apart
    (`runsApart()`) is what the chooser's rule of decision 77 is given;
    the rule itself stays in `CandidateChooser::takes()`, which needs no
    budget to apply it. A closure that runs work apart
    (`$effort->apart(fn () => ...)`) was considered: the two schedules
    interleave with the chooser and the schedule in hand over most of
    `solve()`, and the closure would have captured most of its state.
94. **One layout allowance per effort.** `solve()` made a fresh allowance
    on every call, and the repacker ORed their records into the flag
    passed by reference. The effort holds one for all of them. Its steps
    never run out (`PHP_INT_MAX`; a repack spends a tiny part of them), so
    no search on it sees a different answer, and its record, like every
    meter's, is read only once the repack is done, so one record of all
    the calls says what the ORed records said.
95. **Checked against the code before the change.** Beside the golden
    fixtures and the suite, 6,000 requests (seasons of 3 to 16
    participants over one or two legs; 2,977 with whole first rounds
    pinned in order, 1,163 with pins scattered, 1,860 with none; current
    positions for most events of four requests in five; no objective,
    eight fixed orders, among them `FewestGapSlots` after others, or an
    order at random; budgets from 50 steps to the default, 3,256 of them
    stopped by the budget), and the shortest grid of one in eight of them
    (750 searches), gave the same `RepackOutcome::toArray()`, budget flag
    and `ShortestGridFinder` result with the source before this change,
    each run in a process of its own. Two deliberate faults showed the
    comparison could see a difference: a trial that never ran apart
    changed 13 of the first 1,350 results, and an effort that forgot its
    trials' stops changed 4 of all 6,750.

## Nothing left to gain (0.5.0)

Decisions made when seasons with their first rounds pinned in order were
made to stop spending their budget on schedules that could gain nothing
(#242). They follow decisions 74 and 76.

96. **With no objective, the rounds laid on the positions with room are
    tried first, and a schedule nothing can better ends the repack.**
    Decision 76 left these seasons at some 20 times their time in 0.2.3,
    with the budget reported stopped on 41 of 160, although every event
    was placed. The time went to three schedules made one after the
    other: the round layout over every position, which runs its search to
    its work limit where pins fill the positions it counts among its
    rounds (#238); the planned schedule, whose packing spent the whole
    first budget (`SessionPacker`'s exact search, in `matchNext()`, on
    sessions it could not pack in its share); and the rounds laid on the
    positions with room (decision 74), which was the outcome on most of
    them. Making the packer stop sooner would still have left the other
    two, and it cannot know from inside one session that the schedule it
    is part of will lose.

    So where no objective acts after the schedule of the request (the
    one case in which late starts break its ties, decision 76) and the
    pins close a position (decision 97), `solve()` lays the rounds on the
    positions with room before anything else. Where that layout places
    every event with no gap and no late start, its key in the chooser is
    all zeros, which no candidate can go below
    (`CandidateChooser::cannotBeBeaten()`), so it is returned and nothing
    else is made: not the round layout over every position, not the
    planned schedule and its packing, not the third or fifth schedule.
    Where it leaves something to gain, everything is made as before, and
    the layout is the fourth schedule, laid once: it is laid on the
    layout's allowance (`RepackEffort::layout()`), whose work limit is the
    one a trial's allowance has, so it is the layout the fourth schedule
    would have been, and a search it stops is one the effort stopped.

    What it changes. The outcome is never worse: the schedule returned is
    one no other ranks above. Where the repack returned another schedule
    as good (every event, no gap, no late start: the planned schedule, or
    the rounds over every position), it now returns the rounds laid on the
    positions with room instead; that is an output change with the same
    figures. Where an objective acts, the objectives' steps still start
    from the schedule chosen as before, since a different start could take
    them somewhere worse (decision 76); but a layout that leaves nothing to
    gain is kept aside for their polish (decision 73), which takes it where
    it then ranks better. Without that, a request whose outcome with no
    objective is now this layout could come out worse by an objective's
    own ranking with the objective than without it, which the tests of
    objectives forbid (the outcome without one moved, the one with one
    did not). Of the 3,200 outcomes the polish's digest pins, 16 are
    better by their own ranking for it and none is worse. Nothing changes
    where no position is closed. At the default budget the flag can turn
    true only where the layout's search stops and before the layout was
    not made, which no request measured did; it is false on all 160
    seasons. Below the default budget the layout has the share of its
    work limit that the budget is of the default, as before, so a layout
    cut short there is recorded and leaves the repack to the other
    schedules.

    Considered and not taken. Making the packer stop where it can gain
    nothing: a session's packing cannot know that, only the whole
    schedule's key can, and the packing was a third of the time.
    Offering the layout first where an objective acts too, with every
    figure of the ranking at zero as the test: on the seasons with current
    positions below, the fewest moved events are never zero for a layout
    made with no regard to where the events are, so it would never have
    ended the repack. The layout is made there all the same, for the
    polish (above); on the seasons in progress below, that took the median
    from 3.6 to 3.8 ms and the 90th percentile from 16 to 23. Trying the layout
    first where no position is closed: there it is the round layout over
    every position, which already competes with the planned schedule in
    `opening()`, and returning it first would have changed outcomes on
    requests with no pins for no time worth having (the 63 round robins
    take 3 ms at the median).
97. **A position is closed where no movable event can take it, whether or
    not its slot has places to spare.** Decision 74 laid the second layout
    only where pins fill a position. A round of a season pinned in order
    on a slot with more places than a round fills (a spare pitch, a third
    court) leaves places, but every participant plays in that round, so
    no event can take them: the layout over every position counted those
    positions among its rounds exactly as #238 describes, and no second
    layout was offered. On the 160 seasons of decision 96 with one place
    to spare in each slot the repack kept 80 gap slots and 644 late
    starts, where 0.2.3 left none, and reported a stopped budget on 26.
    `RepackProblem::closedPositions()` now gives the positions the pins
    fill and those with room where every movable event has a participant
    pinned; the second layout leaves out both, and
    `RepackProblem::closesAPosition()` (which replaced `fillsAPosition()`)
    is what decides whether it is made. A position no event can take
    holds no event of a round either way, so the rounds laid on the others
    are those the events can use. Where every closed position is one the
    pins fill, nothing changes; on the seasons, the scattered pins and the
    round robins measured below nothing changes by it.
98. **The last placement step's position check is written out where it
    runs most.** `LeftoverRecolourer::insert()` and `placeDirectly()`
    called `blocking()` at every position of every node of an alternating
    path, and `candidatePositions()` built the order of the positions
    afresh at every node. The check is now written out in those two loops,
    with the same answers and the same count of checks against the work
    limit, and the order is made once per session a call of `place()`
    lifts from. It is the innermost loop of the round layouts' search and
    of the last placement step, and this takes a fifth to a third off a
    search that runs long (the scattered pins below, whose outcomes are
    all the same as before). Nothing it returns changes.
99. **Measured.** At the default budget, no objective, PHP 8.5 on a
    machine doing other work, four requests at a time (times as
    proportions). "Seasons" are 160 single or double round robins of 22
    to 40 by the circle method, every even size, on sessions of one to
    four slots, with a fifth or a half of their rounds pinned in order,
    the rest movable with no current position, on a grid of the rounds'
    size with half the field to a slot (so a pinned round fills its
    position); "seasons with a place to spare" are the same with one
    place more to a slot; "scattered" are #162's 200 round robins
    (decision 75); "round robins" are the 63 of decision 68, under no
    limit on a slot and under half the participants to a slot (126
    requests); "seasons by rounds played" are 186 seasons of 20, 26, 32,
    36 and 40 in one or two legs on sessions of two to four slots with
    every third count of rounds played from one to two fifths of them.

    | Requests | Version | Placed | Gap slots | Late starts | Stopped budget | Median / 90th percentile / slowest, ms |
    |---|---|---|---|---|---|---|
    | Seasons | 0.2.3 | 75,936 of 75,936 | 0 | 0 | 0 | 6 / 16 / 45 |
    | Seasons | before | 75,936 | 0 | 6 | 26 | 60 / 388 / 1,059 |
    | Seasons | after | 75,936 | 0 | 6 | 0 | 21 / 139 / 635 |
    | Seasons with a place to spare | 0.2.3 | 75,936 of 75,936 | 0 | 0 | 0 | 7 / 18 / 50 |
    | Seasons with a place to spare | before | 75,936 | 80 | 644 | 26 | 65 / 408 / 993 |
    | Seasons with a place to spare | after | 75,936 | 0 | 6 | 0 | 22 / 145 / 779 |
    | Seasons by rounds played | 0.2.3 | 132,300 of 132,300 | 0 | 0 | 0 | 9 / 21 / 31 |
    | Seasons by rounds played | before | 132,300 | 20 | 24 | 53 | 287 / 997 / 1,703 |
    | Seasons by rounds played | after | 132,300 | 20 | 24 | 6 | 97 / 561 / 1,572 |
    | Scattered | 0.2.3 | 53,002 of 53,744 | 888 | 1,115 | 1 | 33 / 117 / 140 |
    | Scattered | before | 53,368 | 414 | 912 | 2 | 197 / 994 / 1,853 |
    | Scattered | after | 53,368 | 414 | 912 | 2 | 154 / 664 / 1,316 |
    | Round robins | 0.2.3 | 13,776 of 13,776 | 75 | 369 | 2 | 2 / 16 / 311 |
    | Round robins | before and after | 13,776 | 20 | 344 | 0 | 3 / 14 / 185 and 3 / 12 / 182 |

    No request of any of these places an event fewer or has a gap slot or
    a late start more. Of the seasons, 77 come back as another schedule
    with the same figures (decision 96) and the rest as before; of those
    with a place to spare, 22 have fewer gap slots and 80 fewer late
    starts and none more; the scattered requests and the round robins
    come back the same in every assignment. At 2,000 steps the seasons
    place as many events with as many gap slots and late starts as before
    (75,543, 398 and 701), 11 as another schedule with the same figures,
    and the budget is reported stopped on 118 where it was on 153.

    With objectives, 400 seasons in progress of 6 to 18 participants (one
    or two legs, sessions of one to four slots, none to two places to
    spare in a slot, three in four with current positions, the first
    rounds pinned in order, then nothing changed, a round postponed or the
    last session taken away) were repacked under no objective,
    `[LeastChurn]`, `[LeastChurn, FewestGapSlots]`,
    `[FewestLoneParticipantSessions, FewestIdleSessions, FewestGapSlots]`
    and `[FewestIdleSessions]`, 2,000 outcomes a budget. By each
    outcome's own ranking none is worse at the default budget, at 2,000
    or at 300 steps, and 144, 132 and 167 are better; an outcome whose
    budget flag is false is the outcome of every larger budget of the
    three. Below the default the flag moves both ways. At 2,000 steps 138
    outcomes report a stopped budget that did not (133 of them with the
    outcome they had) and 65 no longer do; at 300 steps, 61 and 91. Those
    that turned have places to spare in a slot, where the fourth schedule
    is now made and its layout's share of the work limit can stop it, or
    a closed position, where the layout is now made first and was cut
    short. At the default budget 5 no longer do, and none turned true.

    *Still short of 0.2.3.* The seasons take some three times what they
    took in 0.2.3 at the median, and the time is now the rounds laid on
    the positions with room themselves: on a season with a fifth of its
    rounds played in two legs, what is left is part of the first leg and
    the whole second, which the layout's first pass does not lay whole,
    and its search places the rest. 0.2.3 was fast on these because it
    took the events in the order of their ids, which here was the order
    of the rounds, and an order that depends on the ids was given up for
    good reason (decision 39). Six of the seasons by rounds played
    (36 and 40 in two legs on sessions of four slots, with few rounds
    played) still leave gap slots or late starts on that layout and run
    every schedule as before, with the budget reported stopped.
100. **The fourth schedule is searched for fewer gap slots where it ties
    the schedule in hand on them, where gap slots rank first.** Decision
    74 ran the search on the rounds laid on the positions with room only
    where they were already better than the schedule in hand. Where the
    two place as many events with as many gap slots, what decides
    "better" is the tie-break: late starts with no objective (decision
    76), the objectives' score with one. Decision 97 offers that layout
    to every season pinned in order on slots with places to spare, and
    there the two tie-breaks often disagree: with no objective the layout
    had fewer late starts, was searched and closed a gap slot; with an
    objective it scored no better, was not searched, and the outcome kept
    the gap slot. A repack with an objective then had more gap slots than
    the same request with none, which the usage guide rules out at every
    budget ("Where objectives rank"). On 2,400 small seasons of 4 to 9
    participants in one or two legs, with their first rounds pinned in
    order on slots with one or two places to spare, half of them with
    current positions, at budgets of 30, 100, 300, 1,000 and 3,000 steps,
    under `[LeastChurn]`, `[FewestLoneEventSessions]`,
    `[FewestLoneParticipantSessions]` and `[FewestIdleSessions]`, 63
    outcomes had more gap slots than the repack with no objective (14 at
    100 steps, 27 at 300, 16 at 1,000 and 6 at 3,000); before decisions
    96 and 97 none did.

    So where gap slots rank ahead of every objective (no objective, or a
    list that does not name `FewestGapSlots` after another) and the
    schedule in hand has a gap, the search now also runs on the layout
    where it places as many events with no more gap slots, whatever
    breaks the tie; it is still kept only where the chooser takes it.
    After the change none of the 63 has more gap slots than the repack
    with no objective. A list that ranks an objective ahead of gap slots
    is not promised that, and the search changed none of its outcomes
    measured, so it does not run there: on seasons in progress under
    such lists at the default budget it had taken the 90th percentile
    from 179 ms to 202 and the total by 5%.

    Measured against decisions 96 to 98 alone, on the corpora of a review
    written apart from the library (seasons of 6 to 40 pinned in order,
    exactly full, with places to spare and roomy, with and without
    current positions; round robins with scattered pins; seasons in
    progress under no objective and twelve lists, `FewestGapSlots` after
    others among them; the shortest grid; at the default budget, 20,000,
    2,000 and 300 steps) and on the polish's digest of 3,200 outcomes,
    every outcome is the same but 8, which are better by their own
    ranking: 6 seasons in progress and one request with scattered pins at
    300 steps, and another with scattered pins at 2,000. Nothing changes
    at the default budget or at 20,000 steps on those corpora, and the
    digest does not change. A second review, of 450 requests under seven
    lists at four budgets, found one outcome worse by its own ranking:
    at 300 steps, under `[FewestLoneParticipantSessions]`, with as many
    events and gap slots and one lone participant-session more. A
    schedule kept for fewer gap slots hands the objectives' steps another
    start, which at a small budget they can take less far (decision 77),
    so below the default budget an outcome can be worse by its own
    objective for this; the gap slots it promises come first.

    Not changed by this: where an objective ranks ahead of gap slots,
    below the default budget the fourth and fifth schedules are kept only
    where they place more events (decision 77), so an outcome there can
    still rank below the repack with no objective by its own ranking,
    which since decision 96 can take the layout where it could not
    before. On the seasons in progress of that review, at 300 steps, 16
    of 450 such outcomes did (2 before decisions 96 and 97), and at 2,000
    steps 1 (none before); the second review found one at 20,000 steps,
    which came out the same before. Decision 104 keeps the promise there
    now (#284).

## Short paths (0.5.0)

Decisions made when the last four requests of #162's corpus that placed
fewer events than 0.2.3 were brought up to it. They follow decision 75.

101. **The last placement step of a planned schedule makes its moves once
    more with short paths only.** On #162's 200 round robins with
    scattered pins, the last placement step (`LeftoverRecolourer`) ran to
    its work limit in every planned schedule of the requests still short
    of 0.2.3 (seeds 47, 64, 77 and 161), and on them nine tenths of that
    work and more went to alternating paths that failed: a path that
    placed an event lifted 6 to 8 events at the median and fewer than 50
    in nine of ten, while one that failed lifted nearly every placed
    event, some 400 on a request of 431 events, at 25,000 to 35,000
    position checks each. The exchanges, which try a path for every event
    waiting after each exchange, got through one to five exchanges before
    the limit. 0.2.3 reached more from its own start by luck of the order
    of the ids, and no further order of the events reached it (decision
    75).

    So where the moves end with events unplaced and fewer placed than the
    ceiling, `ScheduleRepacker::planned()` has them made once more, from
    where they ended, with every search given up once it has lifted
    `SHORT_PATH_LIFTS` (16) events. A failed search then costs a few
    hundred checks at most, and the exchanges get through dozens per call
    where they got through a handful. The pass has a
    work limit of its own, as large as the first pass's, and below the
    default budget the same share of it as the budget is of the default,
    and never less than three checks for every event and position
    (`WORK_PER_EVENT_AND_POSITION_SHORT_PATHS`). It spends no step:
    spending from the pool after the packing would leave the third, fourth
    and fifth schedules and the search for fewer gap slots fewer steps
    than before, and they could then place fewer events. Like
    `GapLowerBound` (decision 92) it is bounded by its own limit, which
    the budget scales. It starts from what the first pass placed and keeps
    only moves that place one more event, so a planned schedule never
    places fewer than before, and the chooser takes it on the same terms
    as before. The round layouts (`RoundColouring`) and the schedule
    around the events held in place do not ask for it: they are left as
    they were, and on the seasons pinned in order the pass never runs at
    the default budget, since their planned schedules place every event
    or are never made (decision 96).

    Considered and not taken. Short paths first and the whole search
    after (instead of after): 53,514 placed at the default budget against
    53,552, and 9 requests placing fewer than before, since the first pass
    then starts elsewhere (that was with a limit of 32). A limit of 32
    lifted events for this pass placed 53,530. Half the first pass's work limit for this pass left seed 64 one
    event short of 0.2.3. Without the fifth schedule, now that this pass
    places more, 23 requests placed fewer: the fifth stays. At one check
    for every event and position below the default (the floor of the
    first pass), 2,000 steps placed 52,599 events against 0.2.3's 52,637;
    at three, 52,971 in about the same time; at ten, 53,256 with the 90th
    percentile doubled. Remembering the searches that failed on an
    unchanged schedule, to make the first pass cheaper with the same
    outcome, would have saved 1% to 12% of its work.

    *Measured*, main before this change against after, each chunk of the
    corpus run on both in turn on a machine doing other work (times as
    proportions); 0.2.3 from the same corpora run on its own. "Seasons"
    and "round robins" are those of decision 99.

    | Requests | Budget | Version | Placed | Gap slots | Late starts | Median / 90th percentile / slowest, ms |
    |---|---|---|---|---|---|---|
    | Scattered | default | 0.2.3 | 53,002 of 53,744 | 888 | 1,115 | 45 / 231 / 324 |
    | Scattered | default | before | 53,368 | 414 | 912 | 209 / 939 / 1,866 |
    | Scattered | default | after | 53,552 | 346 | 800 | 211 / 1,518 / 2,794 |
    | Scattered | 20,000 | 0.2.3 | 53,001 | 894 | 1,102 | 35 / 148 / 243 |
    | Scattered | 20,000 | before | 52,816 | 733 | 1,293 | 51 / 137 / 247 |
    | Scattered | 20,000 | after | 53,317 | 508 | 998 | 56 / 205 / 556 |
    | Scattered | 2,000 | 0.2.3 | 52,637 | 1,048 | 1,330 | 24 / 53 / 124 |
    | Scattered | 2,000 | before | 52,027 | 1,137 | 1,673 | 25 / 48 / 81 |
    | Scattered | 2,000 | after | 52,971 | 757 | 1,182 | 29 / 69 / 112 |
    | Seasons | default | before and after | 75,936 of 75,936 | 0 | 6 | 25 / 139 / 902 and 27 / 149 / 811 |
    | Seasons | 20,000 | before | 75,887 | 89 | 251 | 27 / 219 / 805 |
    | Seasons | 20,000 | after | 75,934 | 89 | 234 | 28 / 181 / 905 |
    | Seasons | 2,000 | before | 75,543 | 398 | 701 | 33 / 110 / 226 |
    | Seasons | 2,000 | after | 75,929 | 368 | 572 | 29 / 124 / 444 |
    | Round robins | each | before and after | 13,776 of 13,776 | 20, 34 and 57 | 344, 349 and 352 | the same |

    No request of these places an event fewer than before at any of the
    three budgets, and none has more gap slots with as many placed. At the
    default budget 54 scattered requests place more, and no request of the
    corpus places fewer than 0.2.3, where four did; the seasons, the
    seasons with a place to spare and the round robins come back the same
    in every assignment. At 20,000 and 2,000 steps the corpus places more
    than 0.2.3 in total (11 and 25 requests place fewer than 0.2.3 did at
    that budget), and at 5,000, 10,000, 50,000 and 100,000 steps too
    (53,028, 53,133, 53,457 and 53,520 against 52,867, 52,986, 52,999 and
    53,002). The budget flag changes on no request of these at the three budgets.

    *Below the default, a gap slot more* (found in review). On another
    corpus, of 140 round robins of 10 to 40 with an eighth to a half of
    their events pinned at random on sessions of two to four slots, a
    round to a slot, at 300, 2,000, 5,000, 10,000, 20,000, 50,000 and
    100,000 steps and the default, no request places an event fewer, and
    three of the 980 below the default place as many with more gap slots,
    each with the budget reported stopped both times: one at 20,000 steps
    (4 against 3) and two at 10,000 (22 against 17, 5 against 4). Against
    them, 415 of the 980 rank better, and the corpus has fewer gap slots
    at every budget. The pass is the cause only at one remove: the planned
    schedule, or the third, now places every event, so it is the one the
    search for fewer gap slots starts from, or the fifth schedule, which
    is made only below the ceiling, is not made, and the schedule it
    would have given had fewer gap slots. Making the fifth schedule also
    where the schedule in hand has a gap brought back one of the three and
    not the other two, so it was not taken. The repack before this change
    was not monotone in the budget either (the request at 20,000 steps has
    4 gap slots at 25,000 steps and 6 at the default, before and after).

    *Still short* (#162). Time: the scattered requests below the ceiling
    now spend a second work limit, so their 90th percentile and slowest
    repack at the default budget are about half as long again as before,
    and several times 0.2.3's. The first pass's work on paths that fail
    is the cause, and cutting it short changes where the first pass ends,
    which placed fewer events on 9 requests; a search that finds the same
    paths for less work is what is left to do.

## The first choice's tie-breaks (0.5.0)

102. **The first choice breaks ties as the later ones do, except that
    nothing ranked after gap slots decides it between two schedules with
    a gap.** (#277) With gap slots first, the choice between the planned
    schedule and the rounds as laid out (`CandidateChooser::opening()`)
    was made on events placed and gap slots alone. The objectives broke
    its tie only where neither schedule had a gap (decision 59), and late
    starts never broke it (decision 41). Every later choice is made on the
    whole key: the objectives break any tie of gap slots, and late starts
    break the ties of everything else where no objective acts after the
    schedule of the request. Now the first choice is made on the whole
    key too, with one exception: two schedules that place as many events
    with as many gap slots above zero still tie, and the planned one
    stays, whatever the objectives after gap slots or the late starts
    say. So late starts now break the first choice's tie between two
    schedules with no gap, where no objective acts.

    The exception is decision 59's reason, now measured, and the reason
    decision 100 gives for the fourth schedule. The search for fewer gap
    slots starts from the schedule chosen here, and from one start it can
    end with more gap slots than from the other. Two ways of letting what
    ranks after gap slots decide were measured, each against the code
    before this change, with oracles that ran both copies of `src/` in
    separate processes through the public API:

    - **The objectives at any number of gap slots.** Three outcomes under
      `[LeastChurn, FewestLoneEventSessions]` had more gap slots than the
      same request with no objective, all below the default budget: one
      request at 20,000 and at 2,000 steps, and another at 300. The usage
      guide rules that out at every budget ("Where objectives rank").
    - **Late starts at any number of gap slots**, with no objective (the
      rule this change was first written with). On
      the corpus below, 6 outcomes were worse by their own ranking, 2 of
      them at the default budget: four repacks with no objective and one
      under `[LeastChurn]` with no current position had one gap slot more
      (5 where there were 4 on a round robin of 14 with scattered pins,
      at the default budget and at 20,000 steps, with 27 late starts
      where there were 37), and one
      with no objective had as many gap slots and two late starts more,
      at the default budget. And on one request, at 20,000 and at 2,000
      steps, `[FewestLoneParticipantSessions, FewestIdleSessions]` kept a
      gap slot that the repack with no objective now closed: that repack
      took the rounds on their late starts and its search closed every
      gap from them, while the list, which does not decide on late
      starts, kept the planned schedule and its search left one. The test
      "keeps that guarantee where the planned schedule and the rounds as
      laid out tie on gap slots above zero" is that request. Three
      repacks with no objective had a gap slot fewer.

    Between two schedules with no gap the search for fewer gap slots has
    nothing to do, so the choice there decides nothing it starts from.

    Where an objective ranks ahead of gap slots, the schedule of the
    request is made as with no objective but for the late starts, which
    do not break its ties there, since the objectives' steps start from
    it (decision 76). Their outcome must not be worse by its own ranking
    than the repack with no objective, and that repack now takes the
    other schedule where both have no gap and it has fewer late starts.
    Five datasets of the tests of objectives ranked ahead of gap slots
    failed that rule, three of them at the default budget. Where the
    repack with no objective would take the other schedule on its late
    starts, that schedule is now kept aside for the polish (decision 73),
    which takes it where it then ranks better, as decision 96 does for
    the rounds laid on the positions with room. Of the 3,200 outcomes the
    polish's digest pins, 32 are better by their own ranking for it, and
    none is worse. A schedule is kept aside only where it places every
    event, since the polish takes no schedule that leaves one out, so on
    a request that does not fit the outcome stays as it was while the
    repack with no objective can gain: in the corpus below, 13 runs of
    such lists (3 at the default budget, all with events left out) rank
    below the repack with no objective where they did not before. The
    promise of the usage guide's "What stays" already failed on that
    corpus before this change, at the default budget too (13 runs there,
    6 of them with every event placed; 16 with it). Why it fails where
    every event is placed is not yet known. (Decision 104 keeps the
    promise at every budget, #291; what it found of why is there.)

    *Measured* with an oracle that shares no code with `src/` or the
    tests, against the code before this change: 2,981 requests at each
    of the default budget, 20,000, 2,000 and 300 steps, 11,924 repacks,
    and 528 `ShortestGridFinder` searches. The requests were

    - 1,911 seasons of 4 to 24 participants in one or two legs with whole
      first rounds pinned in order, on grids that are exactly full (308),
      have a place (295) or a session (242) to spare, are roomy (239) or
      are a session short (298), or are seasons in progress with a round
      postponed (235) or the last session taken away (294)
    - 706 round robins with scattered pins
    - 364 with no pins

    Four requests in five had current positions. Each was repacked with
    no objective, under a list that names `FewestGapSlots` after one to
    four other objectives, under a list with gap slots first, and under
    random lists: 1,237 runs at each budget rank an objective ahead of
    gap slots. An outcome was compared on events placed, then the
    objectives in order (gap slots first unless the list names them
    later), then late starts where no objective acts, each figure counted
    by the oracle from the assignments and checked against the outcome's
    own.

    | Budget | Same outcome | Other schedule, same figures | Better | Worse |
    |---|---|---|---|---|
    | Default | 2,946 | 5 | 30 | 0 |
    | 20,000 | 2,947 | 5 | 29 | 0 |
    | 2,000 | 2,949 | 4 | 28 | 0 |
    | 300 | 2,950 | 4 | 27 | 0 |

    No outcome places an event fewer, and none under an objective after
    gap slots has more gap slots than the same request with none. Of the
    better outcomes, 90 have no objective and fewer late starts with as
    many gap slots, and 24 rank an objective ahead of gap slots and gain
    on it through the polish. No outcome under an objective after gap
    slots changed. The budget flag turned true on 14 runs of lists ahead
    of gap slots, all below the default budget, where the polish has one
    schedule more to start from, and changed nowhere else. Of the 528
    `ShortestGridFinder` searches, 14 return another schedule on the same
    number of sessions, none worse by its ranking. The golden fixtures
    do not change. Measured again once decision 101 had changed the code
    before this change (it changed 401 of the corpus's outcomes), the
    table and every count above came out the same.

## The third schedule's turned-down schedules (0.5.0)

103. **What the third schedule's search turns down stays with the polish,
    whether or not the third schedule is kept.** (#279) Where an
    objective ranks ahead of gap slots, the search for fewer gap slots
    run on the third schedule (the events planned in the order of their
    participants) is kept only where it ranks better, and the schedule it
    loses to is kept aside for the polish (decision 73). That happens
    before the third schedule is offered against the one in hand, so
    what its search turned down is kept aside even when the third
    schedule then loses. The fourth and fifth schedules follow another
    rule below the default budget: what their search turned down counts
    only where one of them is kept (decision 93,
    `RepackEffort::turnedDownCounts()`), so that a schedule not kept
    leaves the repack as it would be without it.

    The rule of the fourth and fifth schedules was tried on the third:
    what its search turned down was kept aside only where the third
    schedule was kept. It was measured twice. The first oracle ran it
    against the code before decision 102 on 3,000 requests at each of
    the default budget, 20,000, 2,000 and 300 steps (seasons with whole
    first rounds pinned in order, scattered pins, seasons in progress, no
    pins), more than a third of them under lists that name
    `FewestGapSlots` after other objectives
    (no other request reaches the rule: with gap slots first the search
    is always taken and turns nothing down). 11,998 of the 12,000
    outcomes were the same. Two were worse by their own ranking, with as
    many events placed and as many gap slots and more moved events, which
    ranked last in both lists:

    - one at the default budget under `[FewestLoneParticipantSessions,
      FewestIdleSessions, FewestGapSlots, LeastChurn]`, with 3 moved
      events where it had 1
    - one at 2,000 steps under `[FewestLoneEventSessions,
      FewestGapSlots, LeastChurn]`, with 19 where it had 17

    None was better. On the 4,000 runs of those lists, with decision 102
    as first written in place, the same two came out worse and nothing
    else changed. The second oracle, which shares no code with `src/` or
    the tests, ran it on the 4,948 runs of decision 102's corpus whose
    lists name `FewestGapSlots` after other objectives, against the code
    before decision 102, against decision 102 as it ships, and against
    decision 102 with decision 101's short paths in: on all three, 39
    outcomes were worse by their own ranking (17 at the default budget,
    16 at 20,000 steps, 6 at 2,000, none at 300) and none better, all
    with as many events placed, 7 of them on the list's first objective.
    By the first figure they were worse on: gap slots ranked after
    another objective in 7, moved events in 7, and lone
    participant-sessions or idle sessions in the other 25. A
    schedule turned down by a losing third schedule
    is still a schedule of every event, and the polish can make it the
    best. Dropping it saves the polish of one schedule, which changed
    the budget flag on one request of the 12,000 (at 2,000 steps, from
    stopped to not). So the inconsistency stays. The fourth and fifth
    schedules keep their own rule for the reason decision 77 gives:
    below the default budget they are made apart from the two pools, and
    the rule keeps a schedule not kept from changing anything after it.
    The third schedule is made on the pools at every budget, so what
    it spends is spent either way.

## The repack with no objective at every budget (0.5.0)

104. **Where the floor's choices could differ from the repack with no
    objective's, that repack is made too, and returned where it ranks
    better.** (#284, #291) The usage guide promises that an outcome under
    a list with an objective ranked ahead of gap slots ranks no lower on
    that list's order than the same request with no objective. Decision
    66 made the floor of such a list exactly the repack with no
    objective, and the decisions since made it differ in three ways. Late
    starts break none of its ties (decision 76), so where the repack with
    no objective takes the rounds as laid out at the first choice
    (decision 102), or the third or the fourth schedule, on fewer late
    starts, the floor keeps the schedule in hand. Below the default
    budget the fourth and the fifth schedules are kept for it only where
    they place more events (decision 77). And what the floor turns down
    is kept aside for the polish (decisions 73, 96, 102) only where it
    places every event, and as it was turned down, before the steps that
    the repack with no objective then runs on it. The objectives' steps
    start from the floor and every one of them is held to it, so the
    outcome never ranks below the floor; it can rank below the repack with
    no objective. On #291's round robin of nine, every event placed, the
    floor parts from it at the third schedule, which ties the schedule in
    hand on events placed and gap slots and has fewer late starts: the
    repack with no objective takes it, with 8 lone participant-sessions,
    and the objectives' steps from the floor end with 10. On the small
    round robins below the default budget that the tests hold, the third
    schedule is where they part too; on requests that leave events out
    it is mostly the first choice, whose rounds are not kept aside
    because they leave an event out.

    The issue named two ways to keep the promise: hand the repack with no
    objective's schedule to the polish even where it leaves events out,
    or compare the outcome with it at the end. Either needs that schedule,
    which the floor is not, so either costs one repack more. The second is
    taken: it keeps the promise by construction, and everything made
    before is made as before, so the result is the better of the outcome
    as it was and the repack with no objective, and no outcome ranks
    lower than before. The first would also polish that schedule, which
    could rank better still, but the polish would have to carry events
    left out and their reasons, and it costs a polish more; it was not
    tried.

    So `solve()`, making the floor of such a list, asks at each choice
    where the two can part what the repack with no objective would choose
    there, with that repack's chooser (gap slots, then late starts): the
    rounds laid on the positions with room returned at once, the first
    choice, the third schedule, the fourth schedule laid for late starts
    alone and set aside, whether the search for fewer gap slots runs on
    the fourth, and whether the fourth and the fifth are kept. Where every
    choice is the same, the floor is that repack, made from a fresh effort
    on the same steps, and nothing more is made. Otherwise, after the
    polish, the repacker makes that repack on a `RepackEffort` of its
    own, exactly as a request with no objective makes it, unless the
    outcome places every event with every figure at zero, and returns it
    where it ranks better on events placed and then the list's order; on
    a tie the outcome stands. A search the budget stops in it is reported
    by `isBudgetExhausted()`, since a larger budget could end that search
    and make it the better schedule. Made every time, with the shortcut
    taken out, the outcomes below came out the same in every assignment.
    On the 3,600 runs ahead of gap slots below, the floor made every
    choice as the repack with no objective on 2,091 at the default budget
    (2,241 at 300 steps). Where it did not, it parted first at the rounds
    laid on the positions with room that leave nothing to gain (729; the
    repack with no objective then returns them at once, which costs
    little), at the fourth schedule laid for late starts alone (438), at
    the first choice (285), at whether the search runs on the fourth (33)
    and at the third (24); at 300 steps the fourth kept only where it
    places more events (decision 77) was the first parting on 87.

    The bound of decision 77 grows for such lists: a repack can spend as
    much again, up to four times `stepBudget` at the default budget and
    above and up to eight times below it.

    *With `LeastChurn` and current positions, held to that repack up to a
    symmetry.* The repack with no objective is made in the repacker's
    order of the events, and with `LeastChurn` that order reads the
    current positions (decision 64), so that the outcome is the same
    whatever the ids. It is then the repack with no objective up to a
    symmetry of the request, with the same figures but the moved events,
    whose count there follows the ids. Made in the order of the request
    with no objective instead, the promise held on every run of the corpus
    below, but the outcome followed the ids: two cases of "The fewest
    moved events under other ids" failed (60 moved events under one
    naming and 64 under another). The id-independence of `LeastChurn`
    stays, and the promise holds there on the figures the list ranks
    before `LeastChurn`. That exception is not rare: the review's oracle
    (1,000 requests under four lists ahead of gap slots, 4,000 outcomes a
    budget) found 24, 26, 27 and 37 on main and 25, 27, 27 and 36 here at
    the default, 20,000, 2,000 and 300 steps, every one with current
    positions and none differing on a figure ranked before `LeastChurn`,
    mostly on requests with nothing pinned.

    *Time on seasons pinned in order.* The same review measured lists
    ahead of gap slots at the default budget family by family: seasons
    pinned in order took 19% more in total (p99 143 to 222 ms, some
    seasons up to two and a half times as long), scattered pins 3% and no
    pins 1%.

    *Measured* with an oracle that shares no code with `src/` or the
    tests, against main before this change, each copy of `src/` run in
    processes of its own through the public API, three of each side at a
    time on a machine doing other work (times as proportions). 1,200
    requests: 600 seasons of 4 to 16 participants in one or two legs with
    their first fifth to half of the rounds pinned in order (exactly full,
    a place or a session to spare, roomy, a session short, a round
    postponed, the last session taken away), 360 round robins of 6 to 13
    with scattered pins and 240 complete round robins with no pin on
    grids of 2 to 5 sessions of 2 to 4 slots; four in five with current
    positions. Each was repacked with no objective, under one list with
    gap slots first, and under three of seven lists that rank an
    objective ahead of gap slots (`[FewestLoneParticipantSessions,
    FewestIdleSessions, LeastChurn, FewestLoneEventSessions,
    FewestGapSlots]` of #291 among them): 6,000 repacks at each budget,
    3,600 of them ahead of gap slots.

    | Budget | Ahead: same / better / worse | Promise failures before / after | Fewer placed | Total time ahead, s (before) |
    |---|---|---|---|---|
    | Default | 3,558 / 42 / 0 | 43 / 0 (+1 on moved events) | 0 | 149.4 (137.9) |
    | 20,000 | 3,551 / 49 / 0 | 50 / 0 (+1) | 0 | 39.4 (36.3) |
    | 2,000 | 3,542 / 58 / 0 | 59 / 0 (+2) | 0 | 16.8 (15.0) |
    | 300 | 3,515 / 85 / 0 | 94 / 0 (+10) | 0 | 13.6 (11.7) |

    Every repack with no objective or with gap slots first came out the
    same, fingerprint for fingerprint, at every budget. Of the seasons
    pinned in order ahead of gap slots, 21, 27, 35 and 62 are better at
    the four budgets, and the 90th percentile of their time at the
    default budget is 158 ms where it was 134 (the median 5 ms both). The
    "+n on moved events" are failures against the repack with no
    objective that first differ at `LeastChurn` or after it, all with
    current positions: the qualification above. The budget flag turned
    true where it was false on 6, 18 and 12 runs of lists ahead of gap
    slots at 20,000, 2,000 and 300 steps, and changed nowhere else.

## Testing

Per the brief: property tests over seeded random multigraphs (properness,
pin immobility, exact assignment/unplaced reconciliation), byte-identical
determinism under input shuffling, K₈ exactness (must come back with zero
violations), K₅ honesty (no interval colouring exists; must be reported,
not mangled), and the reference fixture both ways round (clean; and
mis-pinned ⇒ `CapacityExceeded` naming Fallowmead, shortfall exactly 3).

The 0.2.2 additions extend the property tests: fingerprints are equal for
the same request in any input order and for the same records in any order,
and change under every single-field mutation of every record class; a
shape-only grid gives every event the position the instant-based grid of
its shape gives it; unbounded capacity never reports the grid as too small
and equals every capacity too large to matter; and an outcome whose budget
flag is false is unchanged by a larger budget. Literal fingerprints for
fixed outcomes are pinned in `tests/Unit/Repack/RepackOutcomeTest.php`;
they were computed by an implementation written apart from the library's,
from the documented scheme.

The 0.2.3 fixes add two sweeps. Every complete round robin of an even
number of participants from 6 to 40, on ⌈n/4⌉ four-slot sessions of
capacity n/2, places every event, with ids `1`… in pair order, ids from
`1000`, and non-numeric ids in an unrelated order. A corpus of five named
instances (one-slot sessions, shared over-capacity events, pins holding
capacity, capacity 1) and 300 random tiny ones is compared with an
exhaustive search (`tests/Support/RepackBruteForce.php`), which the
repacker must match exactly; on the first 3,000 random seeds it matched
every one, where 0.2.2 fell short on 458. A complete round robin of 40 in
that shape took 0.5 to 0.7 seconds on the machine it was measured on. One
test takes a request on which the planner's search for shared drops
stops at its node limit, and checks that the step still places the most
events there can be, worked out from an exhaustive b-matching; another
checks that a request whose search ends at the step's position-check
limit reports no exhausted budget and is unchanged by any larger budget.

The 0.3.0 changes add three kinds of test. Relabelling: 40 random
requests with pins, the small corpus and round robins with three rounds
pinned are repacked under other participant and event ids, with the two
participants of every event exchanged at random and the lists in another
order, and must come back the same in everything that can be said without
an id; where the request has ten participants or fewer, the test also
finds every symmetry of the request by trial and requires the two
schedules to be equal participant for participant under one of them. Every
complete round robin of an even number from 6 to 40 must come back with no
violation, and as the same schedule, under each of three event id schemes.
Gaps: on the small corpus the gap slots reported must equal the fewest any
placement of as many events has (`RepackBruteForce::fewestGapSlots()`, an
exhaustive search with no bound on gaps); the four-event request of the
issue and a complete round robin of six on one session of 5 to 30 slots
must come back without a gap. The three new internal classes have unit
tests of their own, among them that `StructuralOrder` writes a request the
same way under any numbering of its participants, on named requests (a
ring, two rings of different lengths, a round robin with a round taken out
or pinned) and on 60 random ones.

The review of that change added the cases it had not looked at. Round
robins of 36 and 40 with one round played must come back with the same
counts under other participant ids (they did not, at the ordering's first
work limit), and `StructuralOrder` must order the one of 40 within its
limit as it does without one, and must stop splitting a chain of
participants once it is past the limit. Two tests of the budget were
restated, because the rounds changed what they could show. The second
budget is no longer seen in the number of events placed (the rounds are a
schedule made without a step, and they are returned when the planned
schedule places fewer), so its test is now a request of three events that
comes back without a gap only when the search for fewer gap slots has
steps of its own. And the test that the last placement step spends nothing
when only over-capacity drops are left over is on sessions of one slot,
where no schedule has a gap: on the one session it was on, the search for
fewer gap slots spends some 1,400 steps of the same budget, and a budget
large enough for that no longer noticed an exchange search of 74. The
relabelling tests compare schedules participant for participant on 733 of
their 742 comparisons, 539 of them on requests with no symmetry at all,
where the two schedules must simply be equal; the other nine are the round
robins of 12, 16 and 20, which have too many participants for the
symmetries to be found by trial and are compared by their counts.

The comparison with 0.2.3 request by request (decisions 45 to 48) added
the tests for what it found. "Places at least as many events as the last
release" has no oracle but that release, so 29 requests are kept as plain
data with the counts 0.2.3 placed, measured with a copy of its source
(`tests/Fixtures/repack/placed-by-0.2.3.json`), and the repacker must
place at least as many on each: the 24 on which the change placed fewer
as it first stood, two that a version of the fix between lost an event on,
and three of the large ones (round robins of 40 with 60, 200 and 400
events pinned). Against the change as it first stood 26 of the 29 fail:
all but the two from the version between and the one with 400 events
pinned. Seen with each thing switched off in a
copy of the final source: without the exchange for two events one request
of 30 participants fails, without the path that moves an exchanged event
the request of six events, without the third schedule two requests,
without the limit that grows with the request the last three. Where a
request is small enough there is a real oracle: 800 requests in which up
to three participants have most of six to eleven events are compared with
the exhaustive search, and three of them were one event short before (one
of them still is without the exchange for two, another without the path
that moves an exchanged event). The last placement step has a unit test
for each of its new moves on a state small enough to read (an exchange for
two events on five events, an augmenting path that takes three events out
of one slot, a path that moves an exchanged event), each seen to fail with
that move taken out. The cost table is tested from both sides: a session
of twelve slots is given up on a budget that cannot pay for its table, and
a session of seven slots spends the steps the reference implementation
spends, which does not count the table at all. One thing has no test that
fails without it: that every single exchange is tried before a chain of
two. It mattered while the step's limit was 500,000 position checks (the
round robin of 40 on a full grid came out two events short with the
search depth first), and with the limit of decision 48 every request of
the fixture passes either way. The augmenting path fails its unit test
when it is taken out and no request of the fixture, for the same reason.
Both are kept: they find at a cost of a few steps what the exchanges
find late or not at all.

Decision 49 changed what the budget tests have to hold. The property
"when the flag is false, a larger budget gives the same outcome" is
checked at fourteen budgets from one step to seven times the default
(it was checked at eight, and against two larger budgets where it is
now checked against every larger one), and on six round robins of 8 to
12 with pins at scattered positions, where the round layout has to
search and a budget's share of a work limit is what stops it and not
its steps. With the report of such a stop taken out, that sweep fails
on five of its six requests and the one over the small corpus on one;
the twelve random requests of the first test are too small for a share
of a limit to stop what the steps do not. On 4,533 generated requests
at nine budgets or more each, 25,439 outcomes have the flag false and
no larger budget gives another outcome for any of them (426 of 8,141
on 1,600 of those requests with the report taken out).
Against the source as it stood before the decision the property holds
too (its limits did not follow the budget: 29,464 outcomes with the
flag false on the same requests, none contradicted by a larger
budget), so the test that fails against it is another one: a
request of eleven events on which a budget of 100 steps refuses no step
and shortens the layout's search, where the flag must be true and the
outcome is not the default's. Before the decision that request came
back with the default's outcome and the flag false at 100 steps. Each
search has a unit test of its share and of its report (the last
placement step, the search for fewer gap slots, the round layout, the
shared-events search and the planner's use of it), and `StepBudget` of
the arithmetic, of a share that carries the caller's budget, and of the
default it takes from the options. The relabelling tests repeat at
budgets of 1, 100, 2,000 and 20,000 steps; they fail when the order of
the participants is given a share of its limit. And one request of
eleven events holds what the capacity violations may say below the
default (decision 49): the four over-capacity participants alike at
nine budgets, the grid's own violation never with more than the five
events for four places that are true of it, and the flag true wherever
the report is not the default's. It fails at 100 steps when the
shared-events search does not tell its budget that a smaller limit
stopped it.

One test changed its request. "Spends no budget on the last placement
step when only the over-capacity drops are left over" showed, by the
flag at a budget of 60 steps, that the step is told how many events no
placement can hold and so searches for no exchange. At any budget small
enough to notice that search (below 154 steps on its request) the round
layout's own search for the same drops is now cut short, and that is
what the flag reports, so the test was taken out with the decision and
its two halves tested where they are made: the planner's count on that
request, and the step's use of a count it is given. That left the
passing of the one to the other without a test. The last review found
that it does show in an outcome, on other requests: with the count not
passed in a copy, the flag was true where it is false on 15 of 3,000
outcomes of over-capacity requests and on 124 of 100,000 of very small
ones, the outcome the same. The test is back on one of those: seven
events on one session of three slots, five of them of one participant,
at 100 steps, where every search ends by 75 steps and a needless
exchange search keeps the flag true up to 160. It fails with the count
not passed.

The lower bound of decision 72 has a unit test of its own
(`tests/Unit/Repack/GapLowerBoundTest.php`): each of its three bounds on a
group a reader can check (three who all meet, a ring of five, four who all
meet, with one and two events to a slot), the bounds that need no search
when the exact one is given a limit of one check, a group that is split or
has something else in its session, and 300 random requests of one or two
sessions on which the bound must never be more than the exhaustive search
(`RepackBruteForce::fewestGapSlots()`) finds, and must be reached on some.
The search itself is tested on a schedule at the bound (it spends no step)
and on one above it (it stops at the bound in under 100 steps); both tests
fail with the bound taken out. A feature test repacks three who all meet
and a ring of five on sessions of 100 and 1,000 slots at three budgets,
where the budget flag must be false; before the bound it was true at 2,000
and 20,000 steps.

One thing has no test: that the search for shared events follows the
budget when the unplaced events are given their reasons, as it does in
the planner. It shows in time, and in which reason an unplaced event has
below the default: with that one search left at its whole limit in a
copy, 666 of 35,700 outcomes of 2,100 over-capacity requests at 17
budgets were other outcomes, and 206 the same outcome with another flag
(the smallest request found on which it shows has seven events: at one
step the share gives one unplaced event the reason
`ParticipantOverCapacity` where the whole search gives it
`NoSlotAvailable`).
Both are outcomes the contract allows, and which of them the share
gives depends on the greedy set the search starts from, which follows
the repacker's own order of the events: a test could only repeat what
the code returns, and none was written. The test file says so where
the search is tested.

The objectives (decisions 50 to 63) have a feature test of their own
(`tests/Feature/RepackObjectivesTest.php`), on seasons of 6 to 13
participants and on requests small enough to try every placement of.
The figures of every outcome must equal their definitions counted from
the request and the assignments (`tests/Support/RepackFigures.php`,
written apart from `PlacementMetrics` and reading no violation, so it
checks the audit's gap slots too), under six settings of the
objectives. No setting may place fewer events than none or as many with
more gap slots; a request with no objective must have the assignments,
violations and fingerprint of the same request without its current
positions; the outcome must not depend on the order of the lists; an
outcome whose budget flag is false must be the outcome of every larger
budget, with objectives too; and the hard rules are checked from the
assignments. The fewest moved events are stated on cases a reader can
check (a season in which nothing changed moves nothing, at four sizes
up to 40; a postponed round goes to the session added for it), and
held to a floor against `RepackBruteForce::fewestGapSlotsThenMoved()`
on 150 small requests: the optimum on nine in ten and never more than
two events from it, which is what the wider measurement above supports
and not a property the search guarantees. The other two objectives
have one stated case each. The
pairwise limit is tested where it lives: `MovableEvent` and
`PinnedEvent` take two participants and no list, and
`PlacementMetrics` counts an event of three. The two internal classes
and the finder have unit tests, among them each refusal of the repair
(a gap it would open, a position held by an event, by a pin or full,
and an unplaced event that would fit the position left). A mutation
run of each of the two (`composer mutation -- --path=<file>`, with the
tests of `phpunit.mutation.xml`) reported 89 of 105 changes noticed in
`PlacementMetrics` and 148 of 176 in `ObjectivePolish`. Most of the
changes left are equivalent (a sort of a list already in order, a
shortcut that skips no result, a value stored where only its key is
read); the rest narrow the moves the repair tries for the two objectives
that are not churn (a slot or a session fewer in a loop), which no unit
test states and the feature test does not run under that configuration.

Decisions 96 to 98 add three things. A feature test repacks five seasons
with their first rounds pinned in order at the default budget (22 and 40
in two legs with a fifth played, 22 in one leg with half played, and two
with a place to spare in each slot) and requires every event placed with
no gap slot, no late start and no stopped budget; before the change all
five reported a stopped budget, and the two with a place to spare kept
gap slots or late starts too. `RepackProblem`'s unit test states which
positions are closed (one the pins fill, one with room that no event can
take, and one with room that an event can), and `RoundColouring`'s that
the second layout lays no round on a position with room no event can
take. The benchmark `bench40TwoLegsWithAFifthOfRoundsPinned` pins the time
of the season of decision 96's slowest kind: about a second before the
change, a fifth of that after. The written-out check of decision 98 has
no test of its own, since it changes no answer: the unit tests of
`LeftoverRecolourer` (among them those that stop it at a work limit of a
few checks, which see the count of checks) and the corpora above, which
came back the same in every assignment, hold it to what it did.

Decision 104 adds three tests. Five requests a reader can check (complete
round robins of six to nine with nothing pinned, #291's among them, at the
default budget, 300 and 100 steps) and a sweep of 32 round robins at five
budgets under three lists must rank no lower on the list's order than the
same request with no objective; 13 of them failed before the change. And
with the repack with no objective switched off (`Producer::WithoutObjective`),
#291's request ranks below it. The shortcut that skips that repack where
the floor made every choice as it does has no test that fails without it:
taking it out changes no assignment, only time and at most the budget
flag (it is what makes the repack with no
objective only where it can differ), so what holds it is the oracle of the
decision, which found every outcome the same with the repack made every
time.
