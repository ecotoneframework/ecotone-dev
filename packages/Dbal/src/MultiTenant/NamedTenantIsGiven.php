<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersKeptInThisService;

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
final class NamedTenantIsGiven extends AbstractChannelInterceptor
{
    public function __construct(private string $tenantHeaderName, private HeaderBasedMultiTenantConnectionFactory $tenants)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();
        $headersOfMessages = [
            MessageWithLeftOutHeaders::everyHeaderOf($message),
            ...($payload instanceof BatchMessage ? array_map(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry(...), $payload->entries) : []),
        ];
        foreach ($headersOfMessages as $headers) {
            if (in_array($this->tenantHeaderName, HeadersKeptInThisService::namesWithoutHeaderIn($headers), true)) {
                throw $this->tenants->tenantWasTakenAway();
            }
            $this->tenants->tenantNamedIn(HeadersKeptInThisService::namedWithTheirMarkIn($headers));
        }

        return $message;
    }
}
