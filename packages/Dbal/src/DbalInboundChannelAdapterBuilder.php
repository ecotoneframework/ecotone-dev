<?php

namespace Ecotone\Dbal;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Dbal\Database\EnqueueTableManager;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Enqueue\EnqueueHeader;
use Ecotone\Enqueue\EnqueueInboundChannelAdapterBuilder;
use Ecotone\Enqueue\InboundMessageConverter;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;

/**
 * licence Apache-2.0
 */
class DbalInboundChannelAdapterBuilder extends EnqueueInboundChannelAdapterBuilder
{
    public static function createWith(string $endpointId, string $queueName, ?string $requestChannelName, string $connectionReferenceName = DbalConnectionReference::DEFAULT): self
    {
        return new self($queueName, $endpointId, $requestChannelName, $connectionReferenceName);
    }

    public static function receivedMessageListenerFor(string $connectionReferenceName): string
    {
        return ReceivedMessageListener::class . '.' . $connectionReferenceName;
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        $connectionFactory = CachedConnectionFactory::compileIn($builder, $this->connectionReferenceName, DbalReconnectableConnectionFactory::definitionFor($this->connectionReferenceName));
        $inboundMessageConverter = new Definition(InboundMessageConverter::class, [
            $this->endpointId,
            $this->acknowledgeMode,
            DefaultHeaderMapper::createWith($this->headerMapper, []),
            EnqueueHeader::HEADER_ACKNOWLEDGE,
            Reference::to(LoggingGateway::class),
            Reference::to(MessageBuilder::class),
            $this->finalFailureStrategy,
        ]);

        $receivedMessageListener = self::receivedMessageListenerFor($this->connectionReferenceName);

        return new Definition(DbalInboundChannelAdapter::class, [
            $connectionFactory,
            $this->declareOnStartup,
            $this->messageChannelName,
            $this->receiveTimeoutInMilliseconds,
            $inboundMessageConverter,
            new Reference(ConversionService::REFERENCE_NAME),
            new Reference(EnqueueTableManager::referenceFor($this->connectionReferenceName)),
            $builder->has($receivedMessageListener) ? new Reference($receivedMessageListener) : new Definition(NoReceivedMessageListener::class),
        ]);
    }
}
