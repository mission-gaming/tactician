<?php

declare(strict_types=1);

namespace MissionGaming\Tactician\Scheduling;

use MissionGaming\Tactician\Constraints\ConsecutiveRoleConstraint;
use MissionGaming\Tactician\Constraints\ConstraintInterface;
use MissionGaming\Tactician\Constraints\ConstraintSet;
use MissionGaming\Tactician\Constraints\MinimumRestPeriodsConstraint;
use MissionGaming\Tactician\Constraints\NoRepeatPairings;
use MissionGaming\Tactician\Constraints\RoleBalanceConstraint;
use MissionGaming\Tactician\Constraints\SeedProtectionConstraint;
use MissionGaming\Tactician\RoleAssignment\LegBalanceRule;

/**
 * Says whether a constraint set may be asked a question fewer times, more
 * times, or in another order than it used to be, with nobody able to tell.
 *
 * Nothing states that a constraint is a predicate. A constraint of the
 * caller's may count its calls, read a randomizer, or throw for an event it
 * cannot judge, and then how often and in which order it is asked decides
 * what the caller gets back. Three shortcuts ask differently: the
 * round-robin retry loop builds no failure analysis for an ordering it goes
 * on from, the Swiss round search skips branches that hold no pairing, and
 * the failure analysis (SchedulingDiagnostics) asks each constraint once per
 * role order, and once in all for one that reads no position
 * (constraintIgnoresRoles()). All three are taken only for a set this class
 * knows; for any other set the constraints are asked exactly as they were
 * before those shortcuts existed.
 *
 * A set is known when it holds only objects of the classes in KNOWN, and
 * ConsecutiveRoleConstraint objects built by one of its factories
 * (byPosition(), position() and the deprecated homeAway()), whose role extractor is the library's own
 * (ConsecutiveRoleConstraint::extractsRolesByPosition()). Each of those:
 *
 * - runs no code of the caller's. That is what keeps out
 *   MetadataConstraint and CallableConstraint, which hold a callable they
 *   were given, a ConsecutiveRoleConstraint given a role extractor of the
 *   caller's, and every class this library did not write;
 * - keeps no state, so the same event and context give the same verdict
 *   however often they are asked;
 * - reads, besides the candidate event, the plan and the participant list,
 *   only context events that one of the candidate's own participants takes
 *   part in (getEventsForParticipant(), getEventsBetween()). The verdict on
 *   a pair is therefore the same whatever events of other participants the
 *   context holds, which is what the Swiss round search relies on:
 *   the round's other pairings involve neither participant of the pair.
 *   `tests/Unit/Scheduling/SwissRoundSearchTest.php` checks this for each
 *   class.
 *
 * Adding a class to KNOWN is a claim that all three hold for it. For a
 * ConsecutiveRoleConstraint the first two hold for the extractor of its
 * factories, which reads the position of the participant in the event it
 * is given, and the third holds for the class whatever its extractor (see
 * readsOwnEventsOnly()); `tests/Unit/Scheduling/SwissRoundSearchTest.php`
 * checks the third for the factory-built limits as well.
 *
 * @internal Not public API.
 */
final class ConstraintPurity
{
    /** @var list<class-string> */
    public const array KNOWN = [
        NoRepeatPairings::class,
        MinimumRestPeriodsConstraint::class,
        RoleBalanceConstraint::class,
        SeedProtectionConstraint::class,
    ];

    /**
     * The known classes that read no position of an event
     * (constraintIgnoresRoles()).
     *
     * @var list<class-string>
     */
    public const array IGNORES_ROLES = [
        NoRepeatPairings::class,
        MinimumRestPeriodsConstraint::class,
        SeedProtectionConstraint::class,
    ];

    /**
     * Whether the set is known in the sense of the class comment. No set at
     * all is known: there is nothing to ask.
     */
    public static function isKnown(?ConstraintSet $constraints): bool
    {
        if ($constraints === null) {
            return true;
        }

        return array_all($constraints->getConstraints(), fn($constraint) => self::constraintIsKnown($constraint));
    }

    /**
     * Whether this one constraint is known in the sense of the class
     * comment: an object of exactly one of the classes in KNOWN, or a
     * ConsecutiveRoleConstraint whose role extractor is the one its
     * factories give.
     */
    public static function constraintIsKnown(ConstraintInterface $constraint): bool
    {
        if ($constraint instanceof ConsecutiveRoleConstraint) {
            return $constraint->extractsRolesByPosition();
        }

        return in_array($constraint::class, self::KNOWN, true);
    }

    /**
     * Whether the verdict of the set on an event can depend, among the
     * events of the context, only on those one of the event's own
     * participants takes part in. No set at all does: there is nothing to
     * ask.
     *
     * That is the third property of the class comment by itself, and it
     * is what lets a search of roles go straight back to an event that
     * shares a participant with the one the constraints rejected
     * (LegRoleSearch): no other event can change the verdict. It holds
     * for a known set, and for one that also holds
     * ConsecutiveRoleConstraint objects given a role extractor of the
     * caller's. That class reads the events of the
     * candidate's own participants and nothing else, and hands each of them
     * to the caller's role extractor with the participant; an extractor
     * that answers from anything but its two arguments breaks the rule
     * every constraint is under (docs/USAGE.md, "What a constraint may
     * rely on"), and the search may then miss roles that exist.
     *
     * Unlike isKnown(), a false answer changes no result that was there
     * before the search was: the search then goes back one event at a
     * time, which finds the same roles or none within its bound.
     */
    public static function readsOwnEventsOnly(?ConstraintSet $constraints): bool
    {
        if ($constraints === null) {
            return true;
        }

        return array_all($constraints->getConstraints(), fn($constraint) => self::constraintReadsOwnEventsOnly($constraint));
    }

    /**
     * Whether the verdict of this one constraint on an event can depend,
     * among the events of the context, only on those one of the event's own
     * participants takes part in: an object of exactly one of the classes
     * in KNOWN, or of ConsecutiveRoleConstraint (see readsOwnEventsOnly()
     * for what that class is taken on trust for).
     */
    public static function constraintReadsOwnEventsOnly(ConstraintInterface $constraint): bool
    {
        return $constraint::class === ConsecutiveRoleConstraint::class || in_array($constraint::class, self::KNOWN, true);
    }

    /**
     * Whether the verdict of this one constraint on an event is the same
     * whichever of the event's participants is first-named, and whichever
     * is in the events of the context: it reads who meets whom and in which
     * round, and no position. An object of exactly one of the classes in
     * IGNORES_ROLES.
     *
     * An event such a constraint rejects is rejected under every choice of
     * roles for a layout, since a layout fixes the pairings and their
     * rounds: a search of roles has nothing to find there, and the
     * scheduler does not start one (RoundRobinScheduler). Adding a class to
     * IGNORES_ROLES is a claim that it reads no position.
     */
    public static function constraintIgnoresRoles(ConstraintInterface $constraint): bool
    {
        return in_array($constraint::class, self::IGNORES_ROLES, true);
    }

    /**
     * Whether the rule a role assignment states for the first leg
     * (RoleAssignmentInterface::rule()) reads only the events of the
     * candidate's own participants. No rule does: there is nothing to ask.
     * Of the rules there are, the library knows that of its own
     * LegBalanceRule, which counts the roles of the two participants in
     * their leg; a rule of the caller's says nothing about what it reads,
     * and a search under one goes back one event at a time.
     */
    public static function ruleReadsOwnEventsOnly(?ConstraintInterface $rule): bool
    {
        return !$rule instanceof ConstraintInterface || $rule::class === LegBalanceRule::class;
    }
}
