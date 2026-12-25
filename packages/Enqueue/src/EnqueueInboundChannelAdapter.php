<?php

declare(strict_types=1);

namespace Ecotone\Enqueue;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Endpoint\PollingConsumer\ConnectionException;
use Exception;
use Interop\Queue\Consumer;
use Interop\Queue\Message as EnqueueMessage;

use function spl_object_id;

use Throwable;

/**
 * licence Apache-2.0
 */
abstract class EnqueueInboundChannelAdapter implements MessagePoller
{
    private array $initialized = [];

    public function __construct(
        protected CachedConnectionFactory         $connectionFactory,
        protected bool                            $declareOnStartup,
        protected string                          $queueName,
        protected int                             $receiveTimeoutInMilliseconds,
        protected InboundMessageConverter         $inboundMessageConverter,
        protected ConversionService $conversionService
    ) {
    }

    abstract public function initialize(): void;

    public function enrichMessage(EnqueueMessage $sourceMessage, MessageBuilder $targetMessage): MessageBuilder
    {
        return $targetMessage;
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        try {
            $context = $this->connectionFactory->createContext();
            if ($this->declareOnStartup) {
                $contextId = spl_object_id($context);

                if (! isset($this->initialized[$contextId])) {
                    $this->initialize();
                    $this->initialized[$contextId] = true;
                }
            }

            $consumer = $this->connectionFactory->getConsumer(
                $context->createQueue($this->queueName)
            );

            /** @var EnqueueMessage|null $message */
            $message = $pollingMetadata->finishWhenNoMessages
                ? $this->receiveWithoutWaiting($consumer)
                : $consumer->receive($this->receiveTimeoutFor($pollingMetadata));

            if (! $message) {
                return null;
            }

            $convertedMessage = $this->inboundMessageConverter->toMessage($message, $consumer, $this->conversionService, $this->connectionFactory);
            $convertedMessage = $this->enrichMessage($message, $convertedMessage);

            return $convertedMessage->build();
        } catch (Exception $exception) {
            if ($this->isConnectionException($exception) || ($exception->getPrevious() && $this->isConnectionException($exception->getPrevious()))) {
                try {
                    $this->connectionFactory->reconnect();
                } catch (Exception) {
                }

                throw new ConnectionException('There was a problem while polling message channel', MessagingErrorCode::ConsumerConnectionFailed, $exception);
            }

            throw $exception;
        }
    }

    abstract public function connectionException(): array;

    protected function receiveWithoutWaiting(Consumer $consumer): ?EnqueueMessage
    {
        return $consumer->receiveNoWait();
    }

    private function receiveTimeoutFor(PollingMetadata $pollingMetadata): int
    {
        return $pollingMetadata->executionTimeLimitInMilliseconds > 0
            ? min($pollingMetadata->executionTimeLimitInMilliseconds, $this->receiveTimeoutInMilliseconds)
            : $this->receiveTimeoutInMilliseconds;
    }

    private function isConnectionException(Throwable $exception): bool
    {
        foreach ($this->connectionException() as $connectionException) {
            if (is_subclass_of($exception, $connectionException) || $exception::class === $connectionException) {
                return true;
            }
        }

        return false;
    }

    public function getQueueName(): string
    {
        return $this->queueName;
    }

    public function onConsumerStop(): void
    {

    }
}
