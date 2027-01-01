<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\Serialization;

use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Channel\ChannelInterceptorBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\PrecedenceChannelInterceptor;

/**
 * licence Apache-2.0
 */
final class BatchEntriesChannelInterceptorBuilder implements ChannelInterceptorBuilder
{
    public function __construct(private string $relatedChannel)
    {
    }

    public function relatedChannelName(): string
    {
        return $this->relatedChannel;
    }

    public function getPrecedence(): int
    {
        return PrecedenceChannelInterceptor::MESSAGE_SERIALIZATION;
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        return new Definition(BatchEntriesChannelInterceptor::class, [
            new Definition(BatchEntriesWithHeadersOfBatch::class, [Reference::to(MessageBuilder::class)]),
        ]);
    }
}
