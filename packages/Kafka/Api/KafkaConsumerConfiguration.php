<?php

declare(strict_types=1);

namespace Ecotone\Api\Kafka;

use Ecotone\Kafka\Inbound\KafkaAcknowledgementCallback;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\MessageConverter\HeaderMapper;
use RdKafka\Conf;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 *
 * @link https://docs.confluent.io/platform/current/installation/configuration/consumer-configs.html
 */
final class KafkaConsumerConfiguration implements DefinedObject
{
    public const DEFAULT_RECEIVE_TIMEOUT = 10000;

    /**
     * @param array<string, string> $configuration
     */
    public function __construct(
        private string $endpointId,
        private array $configuration,
        private string $brokerConfigurationReference,
        private HeaderMapper $headerMapper,
        private int $receiveTimeoutInMilliseconds = self::DEFAULT_RECEIVE_TIMEOUT,
    ) {

    }

    public static function createWithDefaults(
        string $endpointId,
        string $brokerConfigurationReference = KafkaBrokerConfiguration::class
    ): self {
        return new self($endpointId, [
            'enable.auto.commit' => 'false',
            'enable.partition.eof' => 'true',
            'auto.offset.reset' => 'earliest',
            'session.timeout.ms' => '30000',
        ], $brokerConfigurationReference, DefaultHeaderMapper::createAllHeadersMapping());
    }

    public function enableAutoCommit(string $intervalMilliseconds = '100'): self
    {
        $this->configuration['enable.auto.commit'] = 'true';
        $this->configuration['auto.commit.interval.ms'] = $intervalMilliseconds;

        return $this;
    }

    /**
     * @link https://github.com/confluentinc/librdkafka/blob/master/CONFIGURATION.md
     */
    public function setConfiguration(string $key, string $value): self
    {
        $this->configuration[$key] = $value;

        return $this;
    }

    public function isConfigured(string $key): bool
    {
        return array_key_exists($key, $this->configuration);
    }

    public function getConfig(): Conf
    {
        $conf = new Conf();
        foreach ($this->configuration as $key => $value) {
            $conf->set($key, $value);
        }

        return $conf;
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
    public function withHeaderMapper(string $headerMapper): self
    {
        $this->headerMapper = DefaultHeaderMapper::createWith(explode(',', $headerMapper), []);

        return $this;
    }

    public function withReceiveTimeoutInMilliseconds(int $receiveTimeoutInMilliseconds): self
    {
        $this->receiveTimeoutInMilliseconds = $receiveTimeoutInMilliseconds;

        return $this;
    }

    public function resolveReceiveTimeoutInMilliseconds(?int $channelTimeoutInMilliseconds): int
    {
        return $channelTimeoutInMilliseconds ?? $this->receiveTimeoutInMilliseconds;
    }

    public function getAcknowledgeMode(): string
    {
        return $this->configuration['enable.auto.commit'] === 'false'
            ? KafkaAcknowledgementCallback::AUTO_ACK
            : KafkaAcknowledgementCallback::NONE;
    }

    public function getBrokerConfigurationReference(): string
    {
        return $this->brokerConfigurationReference;
    }

    public function getEndpointId(): string
    {
        return $this->endpointId;
    }

    public function getHeaderMapper(): HeaderMapper
    {
        return $this->headerMapper;
    }

    public function getDefinition(): Definition
    {
        return Definition::createFor(static::class, [
            $this->endpointId,
            $this->configuration,
            $this->brokerConfigurationReference,
            $this->headerMapper->getDefinition(),
            $this->receiveTimeoutInMilliseconds,
        ]);
    }
}
