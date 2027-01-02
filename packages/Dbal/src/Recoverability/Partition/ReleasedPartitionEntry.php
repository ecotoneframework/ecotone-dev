<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Partition;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Support\FrameworkHeaders;
use ReflectionReference;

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
final class ReleasedPartitionEntry
{
    private function __construct(
        public readonly string $id,
        public readonly DeadLetterPartition $partition,
        public readonly int $position,
        private readonly ?string $expectedEntry,
    ) {
    }

    public static function from(Message $message, DeadLetterPartition $partition): self
    {
        $headers = $message->getHeaders();

        return new self(
            id: (string) $headers->get(MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID),
            partition: $partition,
            position: (int) $headers->get(MessageHeaders::DEAD_LETTER_PARTITION_RELEASE),
            expectedEntry: $headers->headers()[MessageHeaders::DEAD_LETTER_PARTITION_EXPECTED_ENTRY] ?? null,
        );
    }

    public static function fingerprint(Message $stored): string
    {
        $headers = $stored->getHeaders();
        $metadata = FrameworkHeaders::unsetAllFrameworkHeaders($headers->headers());
        ksort($metadata);

        return hash('sha256', serialize([
            $headers->getMessageId(),
            $headers->getTimestamp(),
            $headers->getCorrelationId(),
            self::comparableValue($metadata),
            self::comparableValue($stored->getPayload()),
        ]));
    }

    private static function comparableValue(mixed $value, array $parents = []): mixed
    {
        if (is_object($value)) {
            return (object) ['objectId' => spl_object_id($value)];
        }
        if (! is_array($value)) {
            return $value;
        }

        $items = [];
        foreach ($value as $key => $item) {
            $reference = is_array($item) ? ReflectionReference::fromArrayElement($value, $key)?->getId() : null;
            if ($reference === null) {
                $items[$key] = self::comparableValue($item, $parents);
            } elseif (isset($parents[$reference])) {
                $items[$key] = (object) ['recursiveReference' => $reference];
            } else {
                $items[$key] = self::comparableValue($item, $parents + [$reference => true]);
            }
        }

        return $items;
    }

    public function matches(Message $stored): bool
    {
        return $this->expectedEntry === null || $this->expectedEntry === self::fingerprint($stored);
    }
}
