<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka;

use RuntimeException;
use Symfony\Component\Uid\Uuid;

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
 *
 * @internal
 */
final class KafkaTopicWithPartitions
{
    private const CREATE_TOPICS_API_KEY = 19;
    private const TOPIC_ALREADY_EXISTS = 36;

    public static function create(string $namePrefix, int $partitions): string
    {
        $topicName = $namePrefix . '_' . Uuid::v7()->toRfc4122();
        $bootstrapServer = getenv('KAFKA_DSN') ?: 'localhost:9094';
        $connection = stream_socket_client('tcp://' . $bootstrapServer, $errorCode, $errorMessage, 10);
        if ($connection === false) {
            throw new RuntimeException("Cannot connect to Kafka at {$bootstrapServer} to create topic {$topicName}: {$errorMessage}");
        }

        try {
            $request = pack('nnN', self::CREATE_TOPICS_API_KEY, 0, 1) . self::string('ecotone-tests')
                . pack('N', 1) . self::string($topicName) . pack('Nn', $partitions, 1) . pack('N', 0) . pack('N', 0)
                . pack('N', 10000);
            fwrite($connection, pack('N', strlen($request)) . $request);

            $size = unpack('N', self::read($connection, 4))[1];
            $response = self::read($connection, $size);
            $nameLength = unpack('n', substr($response, 8, 2))[1];
            $errorCode = unpack('n', substr($response, 10 + $nameLength, 2))[1];
            if ($errorCode !== 0 && $errorCode !== self::TOPIC_ALREADY_EXISTS) {
                throw new RuntimeException("Kafka refused to create topic {$topicName} with {$partitions} partitions, error code {$errorCode}");
            }
        } finally {
            fclose($connection);
        }

        return $topicName;
    }

    private static function string(string $value): string
    {
        return pack('n', strlen($value)) . $value;
    }

    /**
     * @param resource $connection
     */
    private static function read($connection, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($connection, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Kafka closed the connection before answering the CreateTopics request');
            }
            $data .= $chunk;
        }

        return $data;
    }
}
