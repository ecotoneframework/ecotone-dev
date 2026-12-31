<?php

namespace Ecotone\Dbal;

use Doctrine\DBAL\Exception\ConnectionException;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\Message;
use Ecotone\Dbal\Database\EnqueueTableManager;
use Ecotone\Dbal\Database\MissingTableFailure;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Enqueue\EnqueueInboundChannelAdapter;
use Ecotone\Enqueue\InboundMessageConverter;
use Ecotone\Messaging\Conversion\ConversionService;
use Throwable;

/**
 * licence Apache-2.0
 */
class DbalInboundChannelAdapter extends EnqueueInboundChannelAdapter
{
    public function __construct(
        CachedConnectionFactory $connectionFactory,
        bool $declareOnStartup,
        string $queueName,
        int $receiveTimeoutInMilliseconds,
        InboundMessageConverter $inboundMessageConverter,
        ConversionService $conversionService,
        private EnqueueTableManager $tableManager,
        private ReceivedMessageListener $receivedMessageListener,
    ) {
        parent::__construct($connectionFactory, $declareOnStartup, $queueName, $receiveTimeoutInMilliseconds, $inboundMessageConverter, $conversionService);
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        try {
            $message = parent::receiveWithTimeout($pollingMetadata);
        } catch (Throwable $failure) {
            throw MissingTableFailure::explained($failure, $this->tableManager);
        }

        if ($message !== null) {
            $this->receivedMessageListener->messageReceived();
        }

        return $message;
    }

    public function initialize(): void
    {
    }

    public function connectionException(): array
    {
        return [ConnectionException::class];
    }
}
