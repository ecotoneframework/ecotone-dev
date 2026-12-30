<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Configuration;

use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use RdKafka\TopicConf;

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
 *
 * @link https://docs.confluent.io/platform/current/installation/configuration/topic-configs.html
 */
final class TopicConfiguration implements DefinedObject
{
    /**
     * @param array<string, string> $configuration
     */
    public function __construct(
        public readonly string $referenceName,
        private string $topicName,
        private array  $configuration,
    ) {

    }

    public static function createWithDefaults(string $topicName): self
    {
        return new self(
            $topicName,
            $topicName,
            [

            ]
        );
    }

    public static function createWithReferenceName(string $referenceName, string $topicName): self
    {
        return new self(
            $referenceName,
            $topicName,
            [

            ]
        );
    }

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

    public function getConfig(): TopicConf
    {
        $conf = new TopicConf();
        foreach ($this->configuration as $key => $value) {
            $conf->set($key, $value);
        }

        return $conf;
    }

    /**
     * @return array<string, string>
     */
    public function getConfiguration(): array
    {
        return $this->configuration;
    }

    public function getTopicName(): string
    {
        return $this->topicName;
    }

    public function getDefinition(): Definition
    {
        return Definition::createFor(static::class, [
            $this->referenceName,
            $this->topicName,
            $this->configuration,
        ]);
    }
}
