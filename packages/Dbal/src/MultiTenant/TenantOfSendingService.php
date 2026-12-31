<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;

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
final class TenantOfSendingService extends AbstractChannelInterceptor
{
    public function __construct(
        private string $tenantHeaderName,
        private MultiTenantConnectionFactory $tenants,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function nameOnDistributedMessage(Message $message): Message
    {
        $tenant = $this->tenants->hasActiveTenant()
            ? $this->tenants->currentActiveTenant()
            : $this->tenantGivenWith($message);
        if ($tenant === null) {
            return $message;
        }

        return $this->withoutTenant($message)->setHeader($this->tenantHeaderName, $tenant)->build();
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        return $this->withoutTenant($message)->build();
    }

    private function tenantGivenWith(Message $message): mixed
    {
        return $message->getHeaders()->containsKey($this->tenantHeaderName) ? $message->getHeaders()->get($this->tenantHeaderName) : null;
    }

    private function withoutTenant(Message $message): MessageBuilder
    {
        $withoutTenant = $this->messageBuilder->fromMessage($message)->removeHeader($this->tenantHeaderName);
        $payload = $message->getPayload();
        if (! $payload instanceof BatchMessage) {
            return $withoutTenant;
        }

        return $withoutTenant->setPayload(BatchMessage::fromEntries(array_map(
            fn (array $entry): array => [...$entry, 'headers' => array_diff_key($entry['headers'], [$this->tenantHeaderName => true])],
            $payload->entries,
        )));
    }
}
