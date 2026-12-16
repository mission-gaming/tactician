<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\EarlyReturn\Rector\Return_\PreparedValueToEarlyReturnRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAnyRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    // Every PHP set up to 8.4, the Composer floor. Named, not read from the
    // running PHP, so that the gate proposes the same changes on 8.4 and
    // 8.5 and never syntax from a later version.
    ->withPhpSets(php84: true)
    // The prepared sets that are enabled. Code quality and type declarations
    // are not: the first rewrites null checks and loop bounds across the
    // generators for style alone, the second adds closure types taken from
    // PHPDoc, which turns a value that is tolerated today into a TypeError.
    ->withPreparedSets(deadCode: true)
    // The early return rules, by name. Rector emptied its early return set
    // (every rule left in it moved to the code quality set, the others were
    // deprecated), so the set no longer applies anything; these are the
    // three rules of the EarlyReturn namespace that still exist.
    ->withRules([
        ChangeIfElseValueAssignToEarlyReturnRector::class,
        PreparedValueToEarlyReturnRector::class,
        RemoveAlwaysElseRector::class,
    ])
    // Parallel workers, as by default, but a batch of files may take ten
    // minutes, not two: on a busy CI runner the default limit of 120 seconds
    // was reached, and Rector then failed the gate without having found
    // anything. The time limit does not change what Rector checks.
    ->withParallel(timeoutSeconds: 600)
    // A rule is skipped where it would change what a consumer of the library
    // can see. Each entry says what the change would be.
    ->withSkip([
        // Promotion renames the constructor parameter to the property name,
        // which breaks a caller that passes the argument by name. These are
        // the classes where the two names differ: SlotAssignment keeps its
        // parameter `kickoff` until 1.0.0 and holds the time as `startsAt`.
        ClassPropertyAssignToConstructorPromotionRector::class => [
            __DIR__ . '/src/Repack/Internal/StepBudget.php',
            __DIR__ . '/src/Repack/SlotAssignment.php',
        ],
        // These hold public constants. A type on a public constant changes
        // its declaration, so it waits for a release that may change one.
        AddTypeToConstRector::class => [
            __DIR__ . '/src/Repack/Internal/IntervalPlacement.php',
            __DIR__ . '/src/Scheduling/BacktrackingRoundRobinGenerator.php',
            __DIR__ . '/src/Stage/TieDecision.php',
        ],
        // A loop on a hot path stays a loop: the callback array_any() calls
        // for each element made Event::hasParticipant() about 1.6 times
        // slower, and generation asks it for every candidate event.
        ForeachToArrayAnyRector::class => [
            __DIR__ . '/src/DTO/Event.php',
        ],
        // These name class members in strings on purpose: the pinned list of
        // deprecated members is one string per member, and the mutator
        // constants are looked up by a name built at run time. Rector 2.9.3
        // rewrites the class part of such a string into `::class`
        // concatenation, which splits one name in two.
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/tests/Feature/CiConfigurationTest.php',
            __DIR__ . '/tests/Feature/DeprecationsTest.php',
        ],
        // The dead code rules below remove what is written on purpose.
        // Trusts a declared return type and drops the cast that PHPStan
        // asks for, on `(string) ini_get(...)` for example.
        RecastingRemovalRector::class,
        // Drops the cast from `'text' . (string) $value`; the explicit cast
        // is what says the conversion is intended.
        RemoveConcatAutocastRector::class,
        // An explicit `null` argument states what the call means, in a test
        // above all.
        RemoveNullArgOnNullDefaultParamRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
    ]);
