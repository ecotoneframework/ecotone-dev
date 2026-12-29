<?php

declare(strict_types=1);

namespace Ecotone\Api\Kafka;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\ErrorCode\KafkaErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\MessageConverter\HeaderMapper;
use Ecotone\Messaging\Support\Assert;
use RdKafka\Conf;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 *
 * @link https://docs.confluent.io/platform/current/installation/configuration/producer-configs.html
 */
final class KafkaPublisherConfiguration implements DefinedObject
{
    public const ACKNOWLEDGE_TIMEOUT = '30000';

    private const REQUEST_TIMEOUT = '15000';

    private const KAFKA_TIMEOUT_SCAN_INTERVAL = 1000;

    /**
     * @param array<string, string> $configuration
     */
    public function __construct(
        public readonly string $defaultTopicName,
        private string $referenceName,
        private array  $configuration,
        public readonly string $brokerConfigurationReference,
        private HeaderMapper $headerMapper,
        private ?string $outputDefaultConversionMediaType = null,
        private bool $batchPublishing = false,
        private bool $nonBlockingConfirmation = false,
        private ?int $confirmationTimeout = null,
    ) {
    }

    public static function createWithDefaults(string $topicName = '', string $referenceName = MessagePublisher::class, string $brokerConfigurationReference = KafkaBrokerConfiguration::class, ?string $outputDefaultConversionMediaType = null): self
    {
        return new self(
            $topicName,
            $referenceName,
            [
                // By default in the absence of idempotence a producer may inadvertently publish a record in duplicate our of order - if one of the queued records experiences timeout
                'enable.idempotence' => 'true',
                /**
                 * 0: The producer does not wait for any acknowledgment from the broker. This provides the lowest latency but the weakest durability guarantees (messages can be lost if the broker fails).
                 * 1: The producer waits for the leader to write the record to its local log only. This provides better durability than 0 but still risks data loss if the leader fails immediately after acknowledging the record.
                 * -1 (or all): The producer waits for the full set of in-sync replicas to acknowledge the record. This provides the strongest durability guarantees.
                 */
                'request.required.acks' => '-1',
                // This ensures more connections for the producer to send messages
                // five is maximum for idempotent producer
                'max.in.flight.requests.per.connection' => '5',
                // Enable given set of retries on producing failure
                'retries' => '5',
                // Backoff time between retries in milliseconds
                'retry.backoff.ms' => '300',
                // Disables Nagle algorithm (TCP_NODELAY) so small produce requests are not delayed. Default in librdkafka only since v2.1
                'socket.nagle.disable' => 'true',
            ],
            $brokerConfigurationReference,
            DefaultHeaderMapper::createAllHeadersMapping(),
            $outputDefaultConversionMediaType
        );
    }

    /**
     * @link https://github.com/confluentinc/librdkafka/blob/master/CONFIGURATION.md
     */
    public function setConfiguration(string $key, string $value): self
    {
        $this->configuration[$key] = $value;

        return $this;
    }

    public function enableKafkaDebugging(): self
    {
        $this->configuration['log_level'] = (string) LOG_DEBUG;
        $this->configuration['debug'] = 'all';

        return $this;
    }

    /**
     * @param string $headerMapper comma separated list of headers to be mapped.
     *                             (e.g. "\*" or "thing1*, thing2" or "*thing1")
     */
    public function withHeaderMapper(string|HeaderMapper $headerMapper): self
    {
        $this->headerMapper = is_string($headerMapper) ? DefaultHeaderMapper::createWith([], explode(',', $headerMapper)) : $headerMapper;

        return $this;
    }

    public function getHeaderMapper(): HeaderMapper
    {
        return $this->headerMapper;
    }

    /**
     * @link https://docs.ecotone.tech/modelling/microservices-php/message-publisher#high-throughput-publishing-enterprise
     */
    public function withHighThroughputPublishing(bool $batchPublishing = true, bool $nonBlockingConfirmation = true, ?int $confirmationTimeoutInMilliseconds = null): self
    {
        Assert::isTrue($confirmationTimeoutInMilliseconds === null || $confirmationTimeoutInMilliseconds > 0, 'Confirmation timeout must be a positive amount of milliseconds.', code: MessagingErrorCode::ConfirmationTimeoutNotPositive);
        $this->batchPublishing = $batchPublishing;
        $this->nonBlockingConfirmation = $nonBlockingConfirmation;
        if ($confirmationTimeoutInMilliseconds !== null) {
            $this->confirmationTimeout = $confirmationTimeoutInMilliseconds;
        }

        return $this;
    }

    public function isBatchPublishingEnabled(): bool
    {
        return $this->batchPublishing;
    }

    public function isNonBlockingConfirmationEnabled(): bool
    {
        return $this->nonBlockingConfirmation;
    }

    public function getConfirmationTimeout(): int
    {
        return $this->getMessageTimeout() + $this->getRequestTimeout() + self::KAFKA_TIMEOUT_SCAN_INTERVAL;
    }

    public function verifyConfirmationTimeout(): void
    {
        if ($this->confirmationTimeout === null || $this->getMessageTimeout() + $this->getRequestTimeout() <= $this->confirmationTimeout) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            'Kafka publisher `%s` waits %d ms for delivery confirmation, but Kafka may take message.timeout.ms (%d ms) plus request.timeout.ms (%d ms) before it reports whether the message was stored, so a publish could be reported as failed and retried while Kafka still delivers it. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing() to at least %d, lower message.timeout.ms and request.timeout.ms with setConfiguration() so they add up to at most %d, or leave the confirmation timeout out to wait as long as the Kafka timeouts.',
            $this->referenceName,
            $this->confirmationTimeout,
            $this->getMessageTimeout(),
            $this->getRequestTimeout(),
            $this->getMessageTimeout() + $this->getRequestTimeout(),
            $this->confirmationTimeout,
        ), KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts);
    }

    public function getMessageTimeout(): int
    {
        return (int) ($this->configuration['message.timeout.ms'] ?? ($this->confirmationTimeout === null ? self::ACKNOWLEDGE_TIMEOUT : max(1, intdiv($this->confirmationTimeout * 2, 3))));
    }

    public function getRequestTimeout(): int
    {
        return (int) ($this->configuration['request.timeout.ms'] ?? ($this->confirmationTimeout === null ? self::REQUEST_TIMEOUT : max(1, intdiv($this->confirmationTimeout, 3))));
    }

    public function getOutputDefaultConversionMediaType(): ?string
    {
        return $this->outputDefaultConversionMediaType;
    }

    public function getAsKafkaConfig(): Conf
    {
        $configuration = [
            ...$this->configuration,
            'message.timeout.ms' => (string) $this->getMessageTimeout(),
            'request.timeout.ms' => (string) $this->getRequestTimeout(),
        ];
        if ($this->batchPublishing && ! isset($configuration['linger.ms']) && ! isset($configuration['queue.buffering.max.ms'])) {
            $configuration['linger.ms'] = '20';
        }

        $conf = new Conf();
        foreach ($configuration as $key => $value) {
            $conf->set($key, $value);
        }

        return $conf;
    }

    public function getReferenceName(): string
    {
        return $this->referenceName;
    }

    public function getDefinition(): Definition
    {
        return Definition::createFor(static::class, [
            $this->defaultTopicName,
            $this->referenceName,
            $this->configuration,
            $this->brokerConfigurationReference,
            $this->headerMapper->getDefinition(),
            $this->outputDefaultConversionMediaType,
            $this->batchPublishing,
            $this->nonBlockingConfirmation,
            $this->confirmationTimeout,
        ]);
    }
}
