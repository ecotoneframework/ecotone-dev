<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant;

use Closure;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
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
        $isTenantRunning = $this->tenants->hasActiveTenant();
        $tenant = $isTenantRunning ? $this->tenants->currentActiveTenant() : $this->tenantIn($message->getHeaders()->headers());
        if ($tenant === null) {
            return $message;
        }

        return $this->withEntries(
            $message,
            $this->messageBuilder->fromMessage($message)->setHeader($this->tenantHeaderName, $tenant),
            fn (array $entry): array => $isTenantRunning ? $this->withoutTenant($entry) : $this->withTenantBeside($entry),
        );
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $markOfMessage = $this->markFor($this->tenantIn($message->getHeaders()->headers()));

        return $this->withEntries(
            $message,
            $this->messageBuilder->fromMessage($message)->removeHeader($this->tenantHeaderName)->setMultipleHeaders($markOfMessage),
            function (array $entry) use ($markOfMessage): array {
                $markOfEntry = $this->markFor($this->tenantIn(MessageWithLeftOutHeaders::everyHeaderOfBatchEntry($entry)));
                $sentEntry = $this->withoutTenant($entry);

                return [...$sentEntry, 'headers' => array_replace($sentEntry['headers'], $markOfEntry === [] ? $markOfMessage : $markOfEntry)];
            },
        );
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $changeEntry
     */
    private function withEntries(Message $message, MessageBuilder $changedMessage, Closure $changeEntry): Message
    {
        $payload = $message->getPayload();

        return ($payload instanceof BatchMessage ? $changedMessage->setPayload(BatchMessage::fromEntries(array_map($changeEntry, $payload->entries))) : $changedMessage)->build();
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function withoutTenant(array $entry): array
    {
        return [...$entry, 'headers' => array_diff_key($entry['headers'], [$this->tenantHeaderName => true])];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function withTenantBeside(array $entry): array
    {
        return MessageWithLeftOutHeaders::movingBesideOfBatchEntry($entry, array_intersect_key($entry['headers'], [$this->tenantHeaderName => true]));
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function tenantIn(array $headers): mixed
    {
        return $headers[$this->tenantHeaderName] ?? null;
    }

    /**
     * @return array<string, string>
     */
    private function markFor(mixed $tenant): array
    {
        return is_string($tenant) || is_int($tenant) ? HeadersKeptInThisService::markFor([$this->tenantHeaderName => $tenant]) : [];
    }
}
