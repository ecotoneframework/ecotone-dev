<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Channel\Collector\BatchesOfCollectedMessages;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Support\InvalidArgumentException;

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
final class BatchOfOneTenant extends AbstractChannelInterceptor
{
    public function __construct(private string $tenantHeaderName, private HeaderBasedMultiTenantConnectionFactory $tenants, private BatchesOfCollectedMessages $batchesOfCollectedMessages)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();
        if (! $payload instanceof BatchMessage || $this->batchesOfCollectedMessages->isCombined($message)) {
            return $message;
        }

        $tenant = $this->tenants->tenantNamedIn(MessageWithLeftOutHeaders::everyHeaderOf($message)) ?? $this->runningTenant();
        foreach ($tenant === null ? [] : $payload->entries as $entry) {
            $tenantOfEntry = $this->tenants->tenantNamedIn(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry)) ?? $tenant;
            if ($tenantOfEntry !== $tenant) {
                throw new InvalidArgumentException("The batch is sent for tenant {$this->tenants->shown($tenant)}, but one of its entries names tenant {$this->tenants->shown($tenantOfEntry)}. A batch is stored in the database of one tenant. Send one batch for each tenant, or leave the `{$this->tenantHeaderName}` header out of the entries.", DatabaseErrorCode::MultiTenantAnotherTenantActive);
            }
        }

        return $message;
    }

    private function runningTenant(): ?string
    {
        return $this->tenants->hasActiveTenant() ? $this->tenants->currentActiveTenant() : null;
    }
}
