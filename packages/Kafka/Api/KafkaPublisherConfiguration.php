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
    public const ACKNOWLEDGE_TIMEOUT = '20000';

    private const REQUEST_TIMEOUT = '10000';

    private const KAFKA_TIMEOUT_SCAN_INTERVAL = 1000;

    private const DELIVERY_TIMEOUTS = ['message.timeout.ms', 'request.timeout.ms'];

    private const BATCH_PUBLISHING_LINGER = '20';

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

    public function verifyDeliveryTimeouts(): void
    {
        if (isset($this->configuration['message.timeout.ms']) && (int) $this->configuration['message.timeout.ms'] === 0) {
            throw ConfigurationException::create(sprintf(
                'Kafka publisher `%s` sets message.timeout.ms to 0, so Kafka never stops trying to deliver a message and never reports a failure Ecotone could wait for: a publish reported as failed could still be delivered, and a retry would store it twice. Set message.timeout.ms to a positive number of milliseconds with setConfiguration(), or remove it to use the default of %s ms.',
                $this->referenceName,
                self::ACKNOWLEDGE_TIMEOUT,
            ), KafkaErrorCode::MessageTimeoutNeverEnds);
        }

        $timeoutsSet = array_intersect_key($this->configuration, array_flip(self::DELIVERY_TIMEOUTS));
        $leastConfirmationTimeout = array_sum(array_map('intval', $timeoutsSet)) + (count($timeoutsSet) < count(self::DELIVERY_TIMEOUTS) ? 1 : 0);
        if ($this->confirmationTimeout !== null && $timeoutsSet !== [] && $this->confirmationTimeout < $leastConfirmationTimeout) {
            throw ConfigurationException::create(sprintf(
                'Kafka publisher `%s` waits %d ms for delivery confirmation, but the Kafka timeouts set for it (%s) leave Kafka no time to report within it whether the message was stored, so a publish could be reported as failed and retried while Kafka still delivers it. Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing() to at least %d, lower %s, or leave the confirmation timeout out to wait as long as the Kafka timeouts.',
                $this->referenceName,
                $this->confirmationTimeout,
                implode(', ', array_map(fn (string $key, string $value): string => "{$key} {$value} ms", array_keys($timeoutsSet), $timeoutsSet)),
                $leastConfirmationTimeout,
                implode(' and ', array_keys($timeoutsSet)),
            ), KafkaErrorCode::ConfirmationTimeoutShorterThanDeliveryTimeouts);
        }

        $lingerKey = isset($this->configuration['queue.buffering.max.ms']) && ! isset($this->configuration['linger.ms']) ? 'queue.buffering.max.ms' : 'linger.ms';
        $linger = (int) ($this->configuration[$lingerKey] ?? ($this->batchPublishing ? self::BATCH_PUBLISHING_LINGER : (new Conf())->dump()['queue.buffering.max.ms']));
        if ($this->getMessageTimeout() <= $linger) {
            throw ConfigurationException::create(sprintf(
                'Kafka publisher `%s` gives Kafka %d ms to deliver a message (message.timeout.ms), which is not longer than the %d ms Kafka waits to batch messages before it sends them (%s), so Kafka would refuse every publish. %sset message.timeout.ms above %d ms with setConfiguration(), or lower %s with setConfiguration().',
                $this->referenceName,
                $this->getMessageTimeout(),
                $linger,
                $lingerKey,
                isset($this->configuration['message.timeout.ms']) ? 'Either ' : 'Raise confirmationTimeoutInMilliseconds of withHighThroughputPublishing(), ',
                $linger,
                $lingerKey,
            ), KafkaErrorCode::MessageTimeoutNotLongerThanLinger);
        }
    }

    /**
     * @return array<string, string>
     */
    public function getConfiguration(): array
    {
        return $this->configuration;
    }

    public function getMessageTimeout(): int
    {
        return $this->getDeliveryTimeouts()['message.timeout.ms'];
    }

    public function getRequestTimeout(): int
    {
        return $this->getDeliveryTimeouts()['request.timeout.ms'];
    }

    /**
     * @return array{'message.timeout.ms': int, 'request.timeout.ms': int}
     */
    private function getDeliveryTimeouts(): array
    {
        $messageTimeout = isset($this->configuration['message.timeout.ms']) ? (int) $this->configuration['message.timeout.ms'] : null;
        $requestTimeout = isset($this->configuration['request.timeout.ms']) ? (int) $this->configuration['request.timeout.ms'] : null;

        if ($this->confirmationTimeout === null) {
            return ['message.timeout.ms' => $messageTimeout ?? (int) self::ACKNOWLEDGE_TIMEOUT, 'request.timeout.ms' => $requestTimeout ?? (int) self::REQUEST_TIMEOUT];
        }
        if ($messageTimeout === null && $requestTimeout === null) {
            return ['message.timeout.ms' => max(1, intdiv($this->confirmationTimeout * 2, 3)), 'request.timeout.ms' => max(1, intdiv($this->confirmationTimeout, 3))];
        }

        return [
            'message.timeout.ms' => $messageTimeout ?? max(1, $this->confirmationTimeout - (int) $requestTimeout),
            'request.timeout.ms' => $requestTimeout ?? max(1, $this->confirmationTimeout - (int) $messageTimeout),
        ];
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
            $configuration['linger.ms'] = self::BATCH_PUBLISHING_LINGER;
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
