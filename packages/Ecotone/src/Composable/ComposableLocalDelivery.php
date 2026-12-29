<?php

declare(strict_types=1);

namespace Ecotone\Composable;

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
final class ComposableLocalDelivery extends AbstractChannelInterceptor
{
    public const LOCAL_HEADER = 'ecotone_composable_delivery_local';

    public function __construct(private string $participant, private MessageBuilder $messageBuilder)
    {
    }

    public static function isDeliveredBy(string $participant, Message $message): bool
    {
        return $message->getHeaders()->containsKey(self::LOCAL_HEADER) && $message->getHeaders()->get(self::LOCAL_HEADER) === $participant;
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        return $this->messageBuilder->fromMessage($message)->setHeader(self::LOCAL_HEADER, $this->participant)->build();
    }
}
