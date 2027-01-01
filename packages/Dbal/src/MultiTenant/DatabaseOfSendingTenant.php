<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Channel\SendRetryPreparingChannelInterceptor;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersKeptInThisService;
use Throwable;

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
final class DatabaseOfSendingTenant extends AbstractChannelInterceptor implements SendRetryPreparingChannelInterceptor
{
    public function __construct(private HeaderBasedMultiTenantConnectionFactory $tenants)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $this->tenants->beginSendOfTenant($this->tenantKeptWith($message));

        return $message;
    }

    public function afterSendCompletion(Message $message, MessageChannel $messageChannel, ?Throwable $exception): bool
    {
        $this->tenants->endSendOfTenant();

        return false;
    }

    private function tenantKeptWith(Message $message): mixed
    {
        $tenant = $this->tenantKeptIn(MessageWithLeftOutHeaders::everyHeaderOf($message));
        $payload = $message->getPayload();
        if ($tenant !== null || ! $payload instanceof BatchMessage) {
            return $tenant;
        }

        $tenantsOfEntries = array_map(
            fn (array $entry): mixed => $this->tenantKeptIn(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry)),
            $payload->entries,
        );
        $tenantOfFirstEntry = $tenantsOfEntries[0] ?? null;

        return array_filter($tenantsOfEntries, static fn (mixed $tenantOfEntry): bool => $tenantOfEntry !== $tenantOfFirstEntry) === [] ? $tenantOfFirstEntry : null;
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function tenantKeptIn(array $headers): mixed
    {
        $tenant = $this->tenants->readableTenantIn(HeadersKeptInThisService::namedWithTheirMarkIn($headers));

        return is_int($tenant) ? (string) $tenant : $tenant;
    }
}
