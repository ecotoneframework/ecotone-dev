<?php

declare(strict_types=1);

namespace Ecotone\Amqp;

use AMQPQueueException;
use Ecotone\Amqp\Transaction\AmqpTransactionInterceptor;
use Ecotone\Api\Amqp\ErrorCode\AmqpErrorCode;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\DestinationDoesNotExistException;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Channel\DeliveryConfirmation\FailedDelivery;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PendingDeliveryRegistry;
use Ecotone\Messaging\Channel\DeliveryConfirmation\PublishingFailedException;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\MessageHandler;
use Ecotone\Messaging\MessagingException;
use Ecotone\Messaging\Support\Assert;
use Enqueue\AmqpExt\AmqpContext as AmqpExtContext;
use Enqueue\AmqpLib\AmqpContext as AmqpLibContext;
use Enqueue\AmqpTools\DelayStrategy;
use Interop\Amqp\AmqpContext as InteropAmqpContext;
use Interop\Amqp\AmqpMessage;
use Interop\Amqp\Impl\AmqpQueue;
use Interop\Amqp\Impl\AmqpTopic;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Message\AMQPMessage as LibAMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * @author  Dariusz Gafka <support@simplycodedsoftware.com>
 * @licence Apache-2.0
 */
/**
 * licence Apache-2.0
 */
class AmqpOutboundChannelAdapter implements MessageHandler
{
    private const NOT_FOUND_REPLY_CODE = 404;

    /**
     * @var bool
     */
    private $initialized = false;

    public function __construct(
        private CachedConnectionFactory    $connectionFactory,
        private AmqpAdmin                  $amqpAdmin,
        private string                     $exchangeName,
        private ?string                    $routingKey,
        private ?string                    $routingKeyFromHeaderName,
        private ?string                    $exchangeFromHeaderName,
        private bool                       $defaultPersistentDelivery,
        private bool                       $autoDeclare,
        private bool                       $publisherConfirms,
        private OutboundMessageConverter   $outboundMessageConverter,
        private ConversionService          $conversionService,
        private AmqpTransactionInterceptor $amqpTransactionInterceptor,
        private PendingDeliveryRegistry    $pendingDeliveryRegistry,
        private MessageBuilder             $messageBuilder,
        private DelayStrategy              $delayStrategy = new HeadersExchangeDelayStrategy(),
        private bool                       $batchPublishing = false,
        private bool                       $nonBlockingConfirmation = false,
        private int                        $confirmationTimeout = AmqpOutboundChannelAdapterBuilder::DEFAULT_CONFIRMATION_TIMEOUT,
        private string                     $channelName = '',
        private bool                       $requireExistingDestination = false,
        private string                     $connectionReferenceName = '',
    ) {
    }

    /**
     * @inheritDoc
     */
    public function handle(Message $message): void
    {
        $payload = $message->getPayload();
        if ($payload instanceof BatchMessage && ! $this->batchPublishing) {
            throw ConfigurationException::create(sprintf('Sending BatchMessage over `%s` requires batch publishing to be enabled. Enable it with withHighThroughputPublishing(), available as part of Ecotone Enterprise.', $this->channelName !== '' ? $this->channelName : $this->exchangeName), MessagingErrorCode::BatchPublishingNotEnabled);
        }

        $messagesToPublish = $payload instanceof BatchMessage
            ? array_map(
                fn (array $entry): Message => MessageWithLeftOutHeaders::fromBatchEntry($entry, $this->messageBuilder),
                $payload->entries,
            )
            : [$message];

        if ($messagesToPublish === []) {
            return;
        }

        $this->verifyDestinationExists();

        $this->reopenConnectionTheBrokerClosedWhileItStayedIdle();
        $context = $this->connectionFactory->createContext();
        $confirmations = $this->publisherConfirmationsOf($context);
        $prePublishConfirmationsEpoch = $confirmations?->getEpoch() ?? 0;

        $publishRecords = $this->publishMessages($messagesToPublish, $context, $confirmations);
        $this->recordPublish();
        $this->amqpTransactionInterceptor->commitWhenPublishedOutsideOfTransaction($context);

        if ($publishRecords !== [] && $confirmations !== null && $this->canDeferConfirmation()) {
            $this->registerPendingDelivery($publishRecords, $context, $confirmations, $prePublishConfirmationsEpoch);

            return;
        }

        $this->awaitPublisherConfirmsSynchronously($publishRecords, $context, $confirmations, $prePublishConfirmationsEpoch);
    }

    public function isNonBlockingConfirmationEnabled(): bool
    {
        return $this->nonBlockingConfirmation;
    }

    /**
     * @param Message[] $messages
     * @return array<int, array{message: Message, deliveryTag: int, correlationId: string}>
     */
    private function publishMessages(array $messages, InteropAmqpContext $context, ?AmqpPublisherConfirmations $confirmations): array
    {
        if ($context instanceof AmqpLibContext) {
            return $this->publishThroughSingleBatchWrite($messages, $context, $confirmations);
        }

        $publishRecords = [];
        foreach ($messages as $message) {
            $publishRecords[] = $this->publish($message, $context, $confirmations);
        }

        return array_values(array_filter($publishRecords));
    }

    /**
     * @param Message[] $messages
     * @return array<int, array{message: Message, deliveryTag: int, correlationId: string}>
     */
    private function publishThroughSingleBatchWrite(array $messages, AmqpLibContext $context, ?AmqpPublisherConfirmations $confirmations): array
    {
        $preparedEntries = [];
        $delayedMessages = [];
        foreach ($messages as $message) {
            [$interopMessage, $exchangeName, $deliveryDelay] = $this->prepareInteropMessage($message);

            if ($deliveryDelay) {
                $delayedMessages[] = $message;

                continue;
            }

            $preparedEntries[] = [$message, $interopMessage, $exchangeName];
        }

        $publishRecords = [];
        foreach ($delayedMessages as $delayedMessage) {
            $publishRecords[] = $this->publish($delayedMessage, $context, $confirmations);
        }

        $libChannel = $context->getLibChannel();
        foreach ($preparedEntries as [$message, $interopMessage, $exchangeName]) {
            $libChannel->batch_basic_publish(
                $this->convertToLibMessage($interopMessage),
                $exchangeName,
                $interopMessage->getRoutingKey() ?? '',
                mandatory: (bool) ($interopMessage->getFlags() & AmqpMessage::FLAG_MANDATORY),
            );
            $publishRecords[] = $this->recordPublishedMessage($message, $interopMessage, $context, $confirmations);
        }

        if ($preparedEntries !== []) {
            $libChannel->publish_batch();
        }

        return array_values(array_filter($publishRecords));
    }

    private function convertToLibMessage(AmqpMessage $interopMessage): LibAMQPMessage
    {
        $amqpProperties = $interopMessage->getHeaders();
        if ($applicationProperties = $interopMessage->getProperties()) {
            $amqpProperties['application_headers'] = new AMQPTable($applicationProperties);
        }

        return new LibAMQPMessage($interopMessage->getBody(), $amqpProperties);
    }

    /**
     * @return array{message: Message, deliveryTag: int, correlationId: string}|null
     */
    private function publish(Message $message, InteropAmqpContext $context, ?AmqpPublisherConfirmations $confirmations): ?array
    {
        [$messageToSend, $exchangeName, $deliveryDelay, $timeToLive] = $this->prepareInteropMessage($message);

        $this->connectionFactory->getProducer()
            ->setTimeToLive($timeToLive)
            ->setDelayStrategy($this->delayStrategy)
            ->setDeliveryDelay($deliveryDelay)
//            this allow for having queue per delay instead of queue per delay + exchangeName
            ->send(new AmqpTopic($exchangeName), $messageToSend);

        return $this->recordPublishedMessage($message, $messageToSend, $context, $confirmations);
    }

    /**
     * @return array{message: Message, deliveryTag: int, correlationId: string}|null
     */
    private function recordPublishedMessage(Message $message, AmqpMessage $interopMessage, InteropAmqpContext $context, ?AmqpPublisherConfirmations $confirmations): ?array
    {
        if (! $this->publisherConfirms || $confirmations === null) {
            return null;
        }

        $correlationId = (string) $interopMessage->getProperty(AmqpPublisherConfirmations::PUBLISH_BATCH_ID_PROPERTY, '');
        $resolveTagThroughCorrelation = $context instanceof AmqpLibContext;

        return [
            'message' => $message,
            'deliveryTag' => $confirmations->recordPublishedMessage($resolveTagThroughCorrelation ? $correlationId : ''),
            'correlationId' => $correlationId,
        ];
    }

    private function reopenConnectionTheBrokerClosedWhileItStayedIdle(): void
    {
        if ($this->amqpTransactionInterceptor->isRunningInTransaction()) {
            return;
        }

        $innerConnectionFactory = $this->connectionFactory->getInnerConnectionFactory();
        if ($innerConnectionFactory instanceof AmqpReconnectableConnectionFactory && $innerConnectionFactory->hasBrokerClosedTheConnectionIdleSinceTheLastPublish()) {
            $this->connectionFactory->reconnect();
        }
    }

    private function recordPublish(): void
    {
        $innerConnectionFactory = $this->connectionFactory->getInnerConnectionFactory();
        if ($innerConnectionFactory instanceof AmqpReconnectableConnectionFactory) {
            $innerConnectionFactory->recordPublish();
        }
    }

    private function publisherConfirmationsOf(InteropAmqpContext $context): ?AmqpPublisherConfirmations
    {
        $innerConnectionFactory = $this->connectionFactory->getInnerConnectionFactory();

        return $innerConnectionFactory instanceof AmqpReconnectableConnectionFactory
            ? $innerConnectionFactory->publisherConfirmationsOf($context)
            : null;
    }

    /**
     * @return array{0: \Interop\Amqp\Impl\AmqpMessage, 1: string, 2: int|null, 3: int|null}
     */
    private function prepareInteropMessage(Message $message): array
    {
        $exchangeName = $this->exchangeName;
        if ($this->exchangeFromHeaderName) {
            $exchangeName = $message->getHeaders()->containsKey($this->exchangeFromHeaderName) ? $message->getHeaders()->get($this->exchangeFromHeaderName) : $this->exchangeName;
        }
        if (! $this->initialized && $this->autoDeclare) {
            $this->amqpAdmin->declareExchangeWithQueuesAndBindings($exchangeName, $this->connectionFactory->createContext());
            $this->initialized = true;
        }

        $outboundMessage = $this->outboundMessageConverter->prepare($message, $this->conversionService);
        $messageToSend   = new \Interop\Amqp\Impl\AmqpMessage($outboundMessage->getPayload(), $outboundMessage->getHeaders(), []);

        if ($this->routingKeyFromHeaderName) {
            $routingKey = $message->getHeaders()->containsKey($this->routingKeyFromHeaderName) ? $message->getHeaders()->get($this->routingKeyFromHeaderName) : $this->routingKey;
        } else {
            $routingKey = $this->routingKey;
        }

        if ($outboundMessage->getContentType()) {
            $messageToSend->setContentType($outboundMessage->getContentType());
        }

        if (! is_null($routingKey) && $routingKey !== '') {
            $messageToSend->setRoutingKey($routingKey);
        }

        $timeToLive = $outboundMessage->getTimeToLive();
        if ($timeToLive !== null && $messageToSend->getExpiration() === null) {
            $messageToSend->setExpiration($timeToLive);
        }

        $messageToSend
            ->setDeliveryMode($this->defaultPersistentDelivery ? AmqpMessage::DELIVERY_MODE_PERSISTENT : AmqpMessage::DELIVERY_MODE_NON_PERSISTENT);

        if ($this->publisherConfirms) {
            Assert::isFalse($this->amqpTransactionInterceptor->isRunningInTransaction(), 'Cannot use publisher acknowledgments together with transactions. Please disable one of them.', code: AmqpErrorCode::PublisherAcknowledgmentsWithTransactions);
            $messageToSend->addFlag(AmqpMessage::FLAG_MANDATORY);
            $messageToSend->setProperty(AmqpPublisherConfirmations::PUBLISH_BATCH_ID_PROPERTY, bin2hex(random_bytes(8)));
        }

        return [$messageToSend, $exchangeName, $outboundMessage->getDeliveryDelay(), $timeToLive];
    }

    private function canDeferConfirmation(): bool
    {
        return $this->nonBlockingConfirmation
            && $this->publisherConfirms
            && $this->pendingDeliveryRegistry->isScopeActive();
    }

    /**
     * @param array<int, array{message: Message, deliveryTag: int, correlationId: string}> $publishRecords
     */
    private function registerPendingDelivery(array $publishRecords, InteropAmqpContext $context, AmqpPublisherConfirmations $confirmations, int $prePublishConfirmationsEpoch): void
    {
        $this->pendingDeliveryRegistry->register(
            $this->channelName,
            new AmqpPendingDelivery(
                $context,
                $publishRecords,
                $this->confirmationTimeout,
                $this->channelName,
                $confirmations,
                $prePublishConfirmationsEpoch,
            ),
        );
    }

    /**
     * @param array<int, array{message: Message, deliveryTag: int, correlationId: string}> $publishRecords
     */
    private function awaitPublisherConfirmsSynchronously(array $publishRecords, InteropAmqpContext $context, ?AmqpPublisherConfirmations $confirmations, int $prePublishConfirmationsEpoch): void
    {
        if (! $this->publisherConfirms || $this->amqpTransactionInterceptor->isRunningInTransaction()) {
            return;
        }

        if ($publishRecords === [] || $confirmations === null) {
            $timeoutInSeconds = $this->confirmationTimeout / 1000;
            if ($context instanceof AmqpLibContext) {
                $context->getLibChannel()->wait_for_pending_acks_returns($timeoutInSeconds);
            } elseif ($context instanceof AmqpExtContext) {
                $context->getExtChannel()->waitForConfirm($timeoutInSeconds);
            }

            return;
        }

        $deliveryResult = (new AmqpPendingDelivery(
            $context,
            $publishRecords,
            $this->confirmationTimeout,
            $this->channelName,
            $confirmations,
            $prePublishConfirmationsEpoch,
        ))->awaitDelivery();

        if ($deliveryResult->isSuccessful()) {
            return;
        }

        if ($this->nonBlockingConfirmation) {
            throw PublishingFailedException::withFailedDeliveries($deliveryResult->getFailedDeliveries());
        }

        throw MessagingException::create(implode('; ', array_unique(array_map(
            fn (FailedDelivery $failedDelivery): string => $failedDelivery->getFailureReason(),
            $deliveryResult->getFailedDeliveries(),
        ))), AmqpErrorCode::PublishingNotConfirmed);
    }

    private function verifyDestinationExists(): void
    {
        if (! $this->requireExistingDestination) {
            return;
        }

        $queueName = (string) $this->routingKey;
        /** @var InteropAmqpContext $context */
        $context = $this->connectionFactory->getInnerConnectionFactory()->createContext();
        $queue = new AmqpQueue($queueName);
        $queue->addFlag(AmqpQueue::FLAG_PASSIVE);

        try {
            $context->declareQueue($queue);
        } catch (Throwable $exception) {
            if (! self::isQueueNotFound($exception)) {
                throw $exception;
            }

            throw DestinationDoesNotExistException::forChannel(
                $this->channelName,
                'queue',
                $queueName,
                sprintf("AMQP connection '%s'", $this->connectionReferenceName),
                sprintf("AmqpBackedMessageChannelBuilder::create('%s', queueName: ...)", $this->channelName),
            );
        } finally {
            $context->close();
        }
    }

    private static function isQueueNotFound(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (($cause instanceof AMQPQueueException || $cause instanceof AMQPProtocolChannelException) && $cause->getCode() === self::NOT_FOUND_REPLY_CODE) {
                return true;
            }
        }

        return false;
    }

    public function __toString(): string
    {
        return "amqp outbound: exchange `{$this->exchangeName}`";
    }
}
