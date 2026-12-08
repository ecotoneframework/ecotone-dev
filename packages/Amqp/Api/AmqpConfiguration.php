<?php

namespace Ecotone\Api\Amqp;

/**
 * licence Apache-2.0
 */
class AmqpConfiguration
{
    public const DEFAULT_TRANSACTION_ON_ASYNCHRONOUS_ENDPOINTS = false;
    public const DEFAULT_TRANSACTION_ON_COMMAND_BUS            = false;
    public const DEFAULT_TRANSACTION_ON_CONSOLE_COMMANDS = false;

    private function __construct(
        public readonly bool $transactionOnAsynchronousEndpoints = self::DEFAULT_TRANSACTION_ON_ASYNCHRONOUS_ENDPOINTS,
        public readonly bool $transactionOnCommandBus = self::DEFAULT_TRANSACTION_ON_COMMAND_BUS,
        public readonly bool $transactionOnConsoleCommands = self::DEFAULT_TRANSACTION_ON_CONSOLE_COMMANDS,
        public readonly array $defaultConnectionReferenceNames = [],
    ) {
    }

    public static function createWithDefaults(): self
    {
        return new self();
    }

    public function withTransactionOnAsynchronousEndpoints(bool $isTransactionEnabled): self
    {
        return new self(...[...get_object_vars($this), 'transactionOnAsynchronousEndpoints' => $isTransactionEnabled]);
    }

    public function withTransactionOnCommandBus(bool $isTransactionEnabled): self
    {
        return new self(...[...get_object_vars($this), 'transactionOnCommandBus' => $isTransactionEnabled]);
    }

    public function withTransactionOnConsoleCommands(bool $isTransactionEnabled): self
    {
        return new self(...[...get_object_vars($this), 'transactionOnConsoleCommands' => $isTransactionEnabled]);
    }

    public function withDefaultConnectionReferenceNames(array $connectionReferenceNames = [AmqpConnectionReference::DEFAULT]): self
    {
        return new self(...[...get_object_vars($this), 'defaultConnectionReferenceNames' => $connectionReferenceNames]);
    }
}
