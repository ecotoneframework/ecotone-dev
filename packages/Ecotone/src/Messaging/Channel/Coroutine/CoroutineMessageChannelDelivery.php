<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Coroutine;

use DateTimeInterface;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\InvalidMessageHeaderException;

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
final class CoroutineMessageChannelDelivery
{
    private const FIRST_FLOAT_OUTSIDE_OF_64_BITS = 2.0 ** 63;
    private const YEARS_THE_CLOCK_REACHES = 300_000;
    private const ACCEPTED_DELAYS = "a number of milliseconds (500, 500.0 or '500'), a boolean (true is 1 millisecond), an Ecotone\\Api\\Scheduling\\Duration such as Duration::milliseconds(500), and a DateTimeInterface with the moment to handle the message at, up to about 292000 years after 1970";
    private const ACCEPTED_PRIORITIES = 'a number such as 5, of which the whole part counts, and text, a boolean or an array, which PHP casts to a whole number; the waiting message with the highest one is handled first';

    public function __construct(private string $channelName, private EcotoneClockInterface $clock)
    {
    }

    public function refuseUndeliverable(Message $message): void
    {
        $this->dueAt($message);
    }

    public function dueAt(Message $message): ?DatePoint
    {
        $this->refuseBatch($message);
        $this->refuseUnreadablePriority($message);

        return $this->momentOf($this->headerOf($message, MessageHeaders::DELIVERY_DELAY), $this->clock->now());
    }

    private function momentOf(mixed $delay, DatePoint $now): ?DatePoint
    {
        $milliseconds = $this->millisecondsOf($delay, $now);
        if (is_float($milliseconds) && ! is_finite($milliseconds)) {
            throw $this->unreadableDelay($this->kindOf($delay) . ' that is not finite');
        }
        if ($milliseconds <= 0) {
            return null;
        }
        $microseconds = round($milliseconds * 1000);
        if ($microseconds >= self::FIRST_FLOAT_OUTSIDE_OF_64_BITS || ! is_int($now->unixTime()->inMicroseconds() + (int) $microseconds)) {
            throw $this->unreadableDelay(($delay instanceof Duration ? 'a Duration' : $this->kindOf($delay)) . ' that is too large');
        }

        return $now->add(Duration::microseconds((int) $microseconds));
    }

    private function millisecondsOf(mixed $delay, DatePoint $now): int|float
    {
        return match (true) {
            $delay === null => 0,
            is_bool($delay) => (int) $delay,
            $delay instanceof Duration => $delay->inMilliseconds(),
            $delay instanceof DateTimeInterface => $this->millisecondsUntil($delay, $now),
            is_int($delay), is_float($delay), is_numeric($delay) => $delay + 0,
            default => throw $this->unreadableDelay($this->kindOf($delay)),
        };
    }

    private function millisecondsUntil(DateTimeInterface $moment, DatePoint $now): int
    {
        $yearsAhead = (int) $moment->format('Y') - (int) $now->format('Y');
        if ($yearsAhead < -1) {
            return 0;
        }
        if ($yearsAhead > self::YEARS_THE_CLOCK_REACHES || ! is_int(($moment->getTimestamp() + 1) * 1_000_000)) {
            throw $this->unreadableDelay('a date that is too far in the future');
        }

        return DatePoint::createFromInterface($moment)->durationSince($now)->inMilliseconds();
    }

    private function refuseBatch(Message $message): void
    {
        if ($message->getPayload() instanceof BatchMessage) {
            throw ConfigurationException::create("Coroutine message channel `{$this->channelName}` cannot take a BatchMessage, because it holds and starts every message on its own, with its own delay and priority. Send the entries one by one: foreach (\$batchMessage->entries as \$entry) { \$commandBus->sendWithRouting('<routing key>', \$entry['payload'], metadata: \$entry['headers']); }. For events call \$eventBus->publishWithRouting() with the same arguments. Or publish the batch to a Message Broker with \$messagePublisher->convertAndSend(\$batchMessage).", MessagingErrorCode::CoroutineChannelTakesNoBatchMessage);
        }
    }

    private function refuseUnreadablePriority(Message $message): void
    {
        $priority = $this->headerOf($message, MessageHeaders::PRIORITY);
        $refused = match (true) {
            is_object($priority) => $this->kindOf($priority),
            is_float($priority) && ! is_finite($priority) => $this->kindOf($priority) . ' that is not finite',
            is_float($priority) && abs($priority) >= self::FIRST_FLOAT_OUTSIDE_OF_64_BITS => $this->kindOf($priority) . ' that is too large',
            default => null,
        };
        if ($refused !== null) {
            throw $this->unreadable(header: MessageHeaders::PRIORITY, given: $refused, accepted: self::ACCEPTED_PRIORITIES, withoutTheHeader: 'the default priority of ' . Priority::DEFAULT_PRIORITY);
        }
    }

    private function unreadableDelay(string $given): InvalidMessageHeaderException
    {
        return $this->unreadable(header: MessageHeaders::DELIVERY_DELAY, given: $given, accepted: self::ACCEPTED_DELAYS, withoutTheHeader: 'no delay');
    }

    private function unreadable(string $header, string $given, string $accepted, string $withoutTheHeader): InvalidMessageHeaderException
    {
        return InvalidMessageHeaderException::create(
            "Coroutine message channel `{$this->channelName}` cannot take a message whose `{$header}` header is {$given}. Accepted are {$accepted}. Leave the header out for {$withoutTheHeader}.",
            MessagingErrorCode::HeaderValueOfWrongType,
        );
    }

    private function headerOf(Message $message, string $header): mixed
    {
        return $message->getHeaders()->containsKey($header) ? $message->getHeaders()->get($header) : null;
    }

    private function kindOf(mixed $value): string
    {
        return match (true) {
            is_int($value), is_float($value) => 'a number',
            is_numeric($value) => 'the text of a number',
            is_string($value) => 'text that is not a number',
            default => 'a value of type ' . get_debug_type($value),
        };
    }
}
