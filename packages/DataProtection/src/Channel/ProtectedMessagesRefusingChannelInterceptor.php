<?php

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
declare(strict_types=1);

namespace Ecotone\DataProtection\Channel;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\DataProtection\Protection\FieldProtection;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class ProtectedMessagesRefusingChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(private FieldProtection $fieldProtection, private string $channelName)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();
        if (is_object($payload) && $this->fieldProtection->protects($payload::class)) {
            throw InvalidArgumentException::create(sprintf(
                '%s has sensitive fields and was sent to the Symfony Messenger channel `%s`. A Symfony Messenger channel leaves serialization to its Symfony transport, so those fields would be stored unencrypted there and a data subject could not be forgotten. Send %s through a channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.',
                $payload::class,
                $this->channelName,
                $payload::class,
            ), DataProtectionErrorCode::SensitiveMessageSentToSymfonyMessengerChannel);
        }

        return $message;
    }
}
