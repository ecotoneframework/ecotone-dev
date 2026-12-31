<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Outbound;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Kafka\Configuration\KafkaAdmin;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PendingDeliveryRegistry;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\MessageHandlerBuilder;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\MessageConverter\HeaderMapper;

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
class KafkaOutboundChannelAdapterBuilder implements MessageHandlerBuilder
{
    private ?MediaType $defaultConversionMediaType = null;

    private HeaderMapper $headerMapper;

    private bool $requireExistingDestination = false;

    private function __construct(
        private string $endpointId,
        private bool $sendsErrorMessages,
        private string $inputChannelName = ''
    ) {
        $this->headerMapper = DefaultHeaderMapper::createAllHeadersMapping();
    }

    public static function create(string $endpointId): self
    {
        return new self(endpointId: $endpointId, sendsErrorMessages: false);
    }

    public static function createForMessageChannel(string $channelName): self
    {
        return new self(endpointId: $channelName, sendsErrorMessages: true);
    }

    public function withInputChannelName(string $inputChannelName)
    {
        $this->inputChannelName = $inputChannelName;

        return $this;
    }

    public function getEndpointId(): ?string
    {
        return $this->endpointId;
    }

    public function withEndpointId(string $endpointId)
    {
        $this->endpointId = $endpointId;

        return $this;
    }

    public function getInputMessageChannelName(): string
    {
        return $this->inputChannelName;
    }

    public function withRequiredExistingDestination(bool $required): self
    {
        $this->requireExistingDestination = $required;

        return $this;
    }

    public function withDefaultConversionMediaType(?string $mediaType): self
    {
        $this->defaultConversionMediaType = $mediaType
            ? MediaType::parseMediaType($mediaType)
            : null
        ;

        return $this;
    }

    public function getDefaultConversionMediaType(): ?MediaType
    {
        return $this->defaultConversionMediaType;
    }

    public function withHeaderMapper(HeaderMapper $headerMapper): self
    {
        $this->headerMapper = $headerMapper;

        return $this;
    }

    public function getHeaderMapper(): HeaderMapper
    {
        return $this->headerMapper;
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        $outboundMessageConverter = new Definition(OutboundMessageConverter::class, [
            $this->headerMapper,
            new Reference(MessageBuilder::class),
            $this->defaultConversionMediaType,
        ]);

        return new Definition(KafkaOutboundChannelAdapter::class, [
            $this->endpointId,
            new Reference(KafkaAdmin::class),
            new Reference(ConversionService::REFERENCE_NAME),
            $outboundMessageConverter,
            new Reference(PendingDeliveryRegistry::class),
            new Reference(MessageBuilder::class),
            $this->sendsErrorMessages
                ? new Definition(PartitionKeyOfChannelMessage::class, [new Definition(PartitionKeyOfMessage::class), new Reference(LoggingGateway::class), $this->endpointId])
                : new Definition(PartitionKeyOfMessage::class),
            $this->requireExistingDestination,
        ]);
    }

    public function __toString(): string
    {
        return KafkaOutboundChannelAdapter::class;
    }
}
