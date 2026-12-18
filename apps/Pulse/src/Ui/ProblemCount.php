<?php

declare(strict_types=1);

namespace App\Ui;

use App\DeadLetter\DeadLetterOverview;
use App\Snapshot\ServiceSnapshot;

final readonly class ProblemCount
{
    private const FAILED_MESSAGES = ['dead-letters', 'dead-letters-growing'];

    private function __construct(public string $sentence, public bool $plural)
    {
    }

    /**
     * @param list<ProblemCard> $cards
     * @param list<ServiceSnapshot> $scopes
     */
    public static function of(array $cards, array $scopes): self
    {
        $problems = count($cards);
        $messages = DeadLetterOverview::total($scopes);
        $failures = count(array_filter($cards, static fn (ProblemCard $card): bool => in_array($card->kind, self::FAILED_MESSAGES, true)));
        $failed = sprintf('%d failed %s', $messages, $messages === 1 ? 'message' : 'messages');
        if ($messages === 0 || $failures === 0) {
            return new self(sprintf('%d %s', $problems, $problems === 1 ? 'problem' : 'problems'), $problems !== 1);
        }
        if ($failures === $problems) {
            $groups = DeadLetterOverview::failures($scopes);

            return new self(sprintf('%s in %d failure %s', $failed, $groups, $groups === 1 ? 'group' : 'groups'), $messages !== 1);
        }

        return new self(sprintf('%d problems, %s among them', $problems, $failed), true);
    }
}
