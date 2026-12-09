<?php

declare(strict_types=1);

use MissionGaming\Tactician\Repack\Internal\RepackEffort;
use MissionGaming\Tactician\Repack\Internal\StepBudget;

describe('RepackEffort', function (): void {
    it('has two pools of the budget, which spend apart, and a layout allowance that never runs out', function (): void {
        $effort = RepackEffort::of(100);

        expect($effort->planning()->stepsLeft())->toBe(100)
            ->and($effort->afterPacking()->stepsLeft())->toBe(100)
            ->and($effort->layout()->stepsLeft())->toBe(PHP_INT_MAX);

        // Spending the first pool to the last step leaves the second whole,
        // so the steps after the packing still run
        expect($effort->planning()->consume(100))->toBeTrue()
            ->and($effort->afterPacking()->stepsLeft())->toBe(100)
            ->and($effort->layout()->consume(1_000_000))->toBeTrue()
            ->and($effort->planning()->stepsLeft())->toBe(0)
            ->and($effort->afterPacking()->stepsLeft())->toBe(100);
    });

    it('hands each phase the same meter on every call', function (): void {
        $effort = RepackEffort::of(100);

        expect($effort->planning())->toBe($effort->planning())
            ->and($effort->afterPacking())->toBe($effort->afterPacking())
            ->and($effort->layout())->toBe($effort->layout())
            ->and($effort->planning())->not->toBe($effort->afterPacking());
    });

    it('gives every meter the work limits of the budget', function (int $stepBudget, int $limit, bool $whole): void {
        $effort = RepackEffort::of($stepBudget);
        $trial = $effort->trial();

        foreach ([$effort->planning(), $effort->afterPacking(), $effort->layout(), $trial->planning(), $trial->afterPacking(), $trial->layout()] as $meter) {
            expect($meter->workLimit(500_000))->toBe($limit)
                ->and($meter->limitsAreWhole())->toBe($whole);
        }
    })->with([
        'a hundredth of the default' => [2_000, 5_000, false],
        'the default' => [StepBudget::DEFAULT_STEPS, 500_000, true],
        'above the default' => [StepBudget::DEFAULT_STEPS * 10, 500_000, true],
    ]);

    it('has stopped nothing until a meter stops a search', function (): void {
        $effort = RepackEffort::of(10);
        $effort->planning()->consume(10);
        $effort->afterPacking()->consume(10);

        // Spending the last step is not a search cut short
        expect($effort->stopped())->toBeFalse();
    });

    it('answers that it stopped a search when any of its meters did', function (string $phase): void {
        $effort = RepackEffort::of(10);
        $meter = match ($phase) {
            'planning' => $effort->planning(),
            'afterPacking' => $effort->afterPacking(),
            default => $effort->layout(),
        };
        if ($phase === 'layout') {
            // Its steps never run out: a work limit the budget made smaller
            // is how it stops a search
            $meter->stoppedAtWorkLimit();
        } else {
            $meter->consume(11);
        }

        expect($effort->stopped())->toBeTrue();
    })->with(['planning', 'afterPacking', 'layout']);

    it('does not count a search stopped at the whole work limit of the default budget', function (): void {
        $effort = RepackEffort::of(StepBudget::DEFAULT_STEPS);
        $effort->layout()->stoppedAtWorkLimit();
        $effort->afterPacking()->stoppedAtWorkLimit();

        expect($effort->stopped())->toBeFalse();
    });

    it('runs a trial on itself at the default budget and above', function (int $stepBudget): void {
        $effort = RepackEffort::of($stepBudget);
        $effort->planning()->consume(30);
        $trial = $effort->trial();

        expect($trial)->toBe($effort)
            ->and($trial->runsApart())->toBeFalse()
            ->and($trial->turnedDownCounts(false))->toBeTrue()
            ->and($trial->turnedDownCounts(true))->toBeTrue();

        // Its steps are the effort's steps
        $trial->planning()->consume(20);
        expect($effort->planning()->stepsLeft())->toBe($stepBudget - 50);
    })->with([
        'the default' => [StepBudget::DEFAULT_STEPS],
        'above the default' => [StepBudget::DEFAULT_STEPS + 1],
    ]);

    it('runs a trial apart below the default budget, on copies of what the pools have left', function (): void {
        $effort = RepackEffort::of(100);
        $effort->planning()->consume(30);
        $effort->afterPacking()->consume(90);
        $trial = $effort->trial();

        expect($trial)->not->toBe($effort)
            ->and($trial->runsApart())->toBeTrue()
            ->and($trial->planning()->stepsLeft())->toBe(70)
            ->and($trial->afterPacking()->stepsLeft())->toBe(10)
            ->and($trial->layout())->not->toBe($effort->layout())
            ->and($trial->layout()->stepsLeft())->toBe(PHP_INT_MAX);

        // What the trial spends is not spent from the pools
        $trial->planning()->consume(70);
        $trial->afterPacking()->consume(10);
        $trial->layout()->consume(5);
        expect($effort->planning()->stepsLeft())->toBe(70)
            ->and($effort->afterPacking()->stepsLeft())->toBe(10)
            ->and($effort->layout()->stepsLeft())->toBe(PHP_INT_MAX)
            ->and($effort->stopped())->toBeFalse();
    });

    it('gives a trial apart no step of a pool that has none left', function (): void {
        $effort = RepackEffort::of(100);
        $effort->afterPacking()->consume(101);
        $trial = $effort->trial();

        expect($trial->afterPacking()->stepsLeft())->toBe(0)
            ->and($trial->planning()->stepsLeft())->toBe(100);
    });

    it('takes on the searches a trial apart stopped and none of its steps', function (string $phase): void {
        $effort = RepackEffort::of(10);
        $trial = $effort->trial();
        $meter = match ($phase) {
            'planning' => $trial->planning(),
            'afterPacking' => $trial->afterPacking(),
            default => $trial->layout(),
        };

        if ($phase === 'layout') {
            $meter->stoppedAtWorkLimit();
        } else {
            expect($meter->stepsLeft())->toBe(10)
                ->and($meter->consume(11))->toBeFalse();
        }

        expect($effort->stopped())->toBeTrue()
            ->and($effort->planning()->stepsLeft())->toBe(10)
            ->and($effort->afterPacking()->stepsLeft())->toBe(10)
            // A record, not a stop of the effort's own meters
            ->and($effort->planning()->stoppedASearch())->toBeFalse()
            ->and($effort->afterPacking()->stoppedASearch())->toBeFalse();
    })->with(['planning', 'afterPacking', 'layout']);

    it('records a stop of every trial apart, not only the last one', function (): void {
        $effort = RepackEffort::of(10);
        $first = $effort->trial();
        $effort->trial();
        $first->planning()->consume(11);

        expect($effort->stopped())->toBeTrue();
    });

    it('counts what a trial apart turned down only where one of its schedules is kept', function (): void {
        $trial = RepackEffort::of(100)->trial();

        expect($trial->turnedDownCounts(false))->toBeFalse()
            ->and($trial->turnedDownCounts(true))->toBeTrue();
    });

    it('counts what the effort itself turned down whether or not a schedule is kept', function (): void {
        $effort = RepackEffort::of(100);

        expect($effort->runsApart())->toBeFalse()
            ->and($effort->turnedDownCounts(false))->toBeTrue();
    });
});
