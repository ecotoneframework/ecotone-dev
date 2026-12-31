<?php

namespace Ecotone\Api\Gateway;

use Ecotone\Api\ExtensionObject\MediaType;

/**
 * licence Apache-2.0
 */
interface DistributedBus
{
    public function sendCommand(string $targetServiceName, string $routingKey, string $command, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = [], string|int|null $targetTenant = null): void;

    public function convertAndSendCommand(string $targetServiceName, string $routingKey, object|array $command, array $metadata = [], string|int|null $targetTenant = null): void;

    public function publishEvent(string $routingKey, string $event, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = [], string|int|null $targetTenant = null): void;

    public function convertAndPublishEvent(string $routingKey, object|array $event, array $metadata = [], string|int|null $targetTenant = null): void;

    /**
     * @internal
     */
    public function sendMessage(string $targetServiceName, string $routingKey, string $payload, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = [], ?string $replyRoutingKey = null, string|int|null $targetTenant = null): void;
}
