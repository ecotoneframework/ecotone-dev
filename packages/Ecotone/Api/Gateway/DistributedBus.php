<?php

namespace Ecotone\Api\Gateway;

use Ecotone\Api\ExtensionObject\MediaType;

/**
 * licence Apache-2.0
 */
interface DistributedBus
{
    public function sendCommand(string $targetServiceName, string $routingKey, string $command, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = []): void;

    public function convertAndSendCommand(string $targetServiceName, string $routingKey, object|array $command, array $metadata = []): void;

    public function publishEvent(string $routingKey, string $event, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = []): void;

    public function convertAndPublishEvent(string $routingKey, object|array $event, array $metadata = []): void;

    /**
     * @internal Ecotone's own use (Ecotone Pulse asks services through it). An application sends commands and publishes events; calling it is at the caller's own risk, as it may change without notice.
     */
    public function sendMessage(string $targetServiceName, string $routingKey, string $payload, string $sourceMediaType = MediaType::TEXT_PLAIN, array $metadata = [], ?string $replyRoutingKey = null): void;
}
