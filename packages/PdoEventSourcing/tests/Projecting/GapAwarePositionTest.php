<?php

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\EventSourcing\Projecting\StreamSource\GapAwarePosition;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class GapAwarePositionTest extends TestCase
{
    public function test_from_string_parses_empty_and_with_gaps(): void
    {
        $p1 = GapAwarePosition::fromString(null);
        $this->assertSame(0, $p1->getPosition());
        $this->assertSame([], $p1->getGaps());

        $p2 = GapAwarePosition::fromString('10:');
        $this->assertSame(10, $p2->getPosition());
        $this->assertSame([], $p2->getGaps());

        $p3 = GapAwarePosition::fromString('7:3,5,6');
        $this->assertSame(7, $p3->getPosition());
        $this->assertSame([3, 5, 6], $p3->getGaps());
    }

    public function test_to_string_serializes_position_and_sorted_unique_gaps(): void
    {
        $gapAware = new GapAwarePosition(7, [6, 3, 5, 3]);
        $this->assertSame('7:3,5,6', (string) $gapAware);
    }

    public function test_advance_sequential_increments_position(): void
    {
        $gapAware = new GapAwarePosition(0);
        $gapAware->advanceTo(1);
        $this->assertSame(1, $gapAware->getPosition());
        $this->assertSame([], $gapAware->getGaps());
    }

    public function test_advance_skipping_creates_gaps_and_sets_position(): void
    {
        $gapAware = new GapAwarePosition(0);
        $gapAware->advanceTo(4);
        $this->assertSame(4, $gapAware->getPosition());
        $this->assertSame([1, 2, 3], $gapAware->getGaps());
    }

    public function test_advance_to_existing_gap_removes_it(): void
    {
        $gapAware = new GapAwarePosition(0);
        $gapAware->advanceTo(5); // gaps: 1,2,3,4
        $gapAware->advanceTo(3); // fills gap 3
        $this->assertSame(5, $gapAware->getPosition());
        $this->assertSame([1, 2, 4], $gapAware->getGaps());
    }

    public function test_advance_to_lower_or_equal_position_throws(): void
    {
        $gapAware = new GapAwarePosition(5);
        $this->expectExceptionCode(DbalProjectingErrorCode::PositionNotAdvancing->value);
        $gapAware->advanceTo(5);
    }

    public function test_clean_by_max_offset_removes_old_gaps_efficiently(): void
    {
        $gapAware = new GapAwarePosition(0);
        $gapAware->advanceTo(10); // gaps [1..9]
        // position = 10, threshold = 10 - 4 = 6 -> remove gaps < 6 => keep [6,7,8,9]
        $gapAware->cutOffGapsFurtherBehindThan(4);
        $this->assertSame([6, 7, 8, 9], $gapAware->getGaps());
        // Ensure idempotency
        $gapAware->cutOffGapsFurtherBehindThan(4);
        $this->assertSame([6, 7, 8, 9], $gapAware->getGaps());
    }

    public function test_clean_by_max_offset_noop_when_non_positive(): void
    {
        $gapAware = new GapAwarePosition(10, [2, 5, 9]);
        $gapAware->cutOffGapsFurtherBehindThan(0);
        $this->assertSame([2, 5, 9], $gapAware->getGaps());
        $gapAware->cutOffGapsFurtherBehindThan(-10);
        $this->assertSame([2, 5, 9], $gapAware->getGaps());
    }

    public function test_cutoff_gaps_below_removes_gaps_below_cutoff(): void
    {
        $gapAware = new GapAwarePosition(15, [2, 5, 7, 9, 12]);
        $gapAware->cutoffGapsBelow(6);
        $this->assertSame([7, 9, 12], $gapAware->getGaps());
    }

    public function test_cutoff_gaps_below_removes_all_when_cutoff_above_max_gap(): void
    {
        $gapAware = new GapAwarePosition(10, [2, 5, 7, 9]);
        $gapAware->cutoffGapsBelow(15);
        $this->assertSame([], $gapAware->getGaps());
    }

    public function test_cutoff_gaps_below_keeps_all_when_cutoff_below_min_gap(): void
    {
        $gapAware = new GapAwarePosition(15, [5, 7, 9, 12]);
        $gapAware->cutoffGapsBelow(3);
        $this->assertSame([5, 7, 9, 12], $gapAware->getGaps());
    }

    public function test_advance_to_without_inserting_gaps_can_process_existent_gap(): void
    {
        $gapAware = new GapAwarePosition(0);
        $gapAware->advanceTo(5); // gaps: 1,2,3,4
        $gapAware->advanceTo(3, false);
        $this->assertSame(5, $gapAware->getPosition());
        $this->assertSame([1, 2, 4], $gapAware->getGaps());
    }
}
