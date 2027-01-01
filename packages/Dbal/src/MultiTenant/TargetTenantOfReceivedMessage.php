<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Endpoint\PollingConsumer\HeadersOfReceivedMessage;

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
 */
final class TargetTenantOfReceivedMessage implements HeadersOfReceivedMessage
{
    public function __construct(private string $tenantHeaderName)
    {
    }

    public function addedTo(Message $message): array
    {
        return $this->hasArrivedAtTheReceivingService($message) && ! ErrorMessage::isErrorMessage($message) ? $this->asTenantOfThisService($message) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function asTenantOfThisService(Message $message): array
    {
        if (! $message->getHeaders()->containsKey(DistributedBusHeader::DISTRIBUTED_TARGET_TENANT)) {
            return [];
        }
        $targetTenant = $message->getHeaders()->get(DistributedBusHeader::DISTRIBUTED_TARGET_TENANT);

        return [$this->tenantHeaderName => is_int($targetTenant) ? (string) $targetTenant : $targetTenant];
    }

    private function hasArrivedAtTheReceivingService(Message $message): bool
    {
        $headers = $message->getHeaders();
        $routingSlip = $headers->containsKey(MessageHeaders::ROUTING_SLIP) ? (string) $headers->get(MessageHeaders::ROUTING_SLIP) : '';

        return explode(',', $routingSlip)[0] === DistributedBusHeader::DISTRIBUTED_ROUTING_SLIP_VALUE;
    }
}
