<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;

use function sha1;

/**
 * licence Apache-2.0
 */
final class StreamConfiguration
{
    private function __construct(
        public readonly string $streamName,
        public readonly string $tableName,
        public readonly bool $isCreatedByEcotone1 = false,
        public readonly bool $isForDefault = false,
        public readonly ?string $connection = null,
    ) {
    }

    public static function create(string $streamName): self
    {
        if ($streamName === '') {
            throw ConfigurationException::create("StreamConfiguration::create('') names no stream. Pass the name the stream has in #[Stream], such as StreamConfiguration::create('orders'); the default stream is configured with StreamConfiguration::forDefault().", DbalEventSourcingErrorCode::StreamNameEmpty);
        }

        return new self(streamName: $streamName, tableName: $streamName);
    }

    public static function createdByEcotone1(string $streamName): self
    {
        if ($streamName === '') {
            throw ConfigurationException::create("StreamConfiguration::createdByEcotone1('') names no stream. Pass the name the stream had in Ecotone 1.x, such as StreamConfiguration::createdByEcotone1('App\\Order'); its table is found by it.", DbalEventSourcingErrorCode::LegacyStreamNameEmpty);
        }

        return new self(streamName: $streamName, tableName: '_' . sha1($streamName), isCreatedByEcotone1: true);
    }

    public static function forDefault(?string $connection = null, string $tableName = EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME): self
    {
        if ($tableName === '') {
            throw ConfigurationException::create("StreamConfiguration::forDefault(tableName: '') names no table for the default stream. Pass the name of its table, or leave tableName out to keep '" . EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME . "'.", DbalEventSourcingErrorCode::DefaultStreamTableNameEmpty);
        }

        return new self(streamName: EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, tableName: $tableName, isForDefault: true, connection: $connection);
    }

    public function withConnection(string $connection): self
    {
        return new self(...[...get_object_vars($this), 'connection' => $connection]);
    }
}
