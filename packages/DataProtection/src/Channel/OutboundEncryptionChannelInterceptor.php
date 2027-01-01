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

namespace Ecotone\DataProtection\Channel;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\DataProtection\Protection\DataProtector;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\MessageWithLeftOutHeaders;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Support\Assert;
use Stringable;

class OutboundEncryptionChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(
        private DataProtector $dataProtector,
        private ?string $keyName,
        private bool $isPayloadSensitive,
        private array $sensitiveHeaders,
        private MessageBuilder $messageBuilder,
        private LoggingGateway $logger,
        private string $channelName,
    ) {
        Assert::allStrings($this->sensitiveHeaders, 'Sensitive headers should be array of strings', code: DataProtectionErrorCode::SensitiveHeadersNotStrings);
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();

        if ($this->isPayloadSensitive) {
            $payload = $this->dataProtector->encrypt($payload, $this->keyName);
        }

        $headers = $message->getHeaders()->headers();
        foreach ($this->sensitiveHeaders as $sensitiveHeader) {
            if (array_key_exists($sensitiveHeader, $headers)) {
                $headers[$sensitiveHeader] = $this->dataProtector->encrypt((string) $headers[$sensitiveHeader], $this->keyName);
            }
        }

        return MessageWithLeftOutHeaders::keepingBeside(
            $this->messageBuilder->withPayload($payload)->setMultipleHeaders($headers)->build(),
            $this->encryptSensitiveHeadersLeftOutOf($message),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function encryptSensitiveHeadersLeftOutOf(Message $message): array
    {
        $leftOutHeaders = MessageWithLeftOutHeaders::leftOutHeadersOf($message);
        foreach (array_intersect($this->sensitiveHeaders, array_keys($leftOutHeaders)) as $sensitiveHeader) {
            $value = $leftOutHeaders[$sensitiveHeader];
            unset($leftOutHeaders[$sensitiveHeader]);
            if (! is_scalar($value) && ! $value instanceof Stringable) {
                $this->logger->info("Sensitive header `{$sensitiveHeader}`, which the header mapping of the channel `{$this->channelName}` left out, is not a scalar and could not be encrypted. If sending fails, the Message is sent to the Error Channel without this header.");

                continue;
            }
            $leftOutHeaders[$sensitiveHeader] = $this->dataProtector->encrypt((string) $value, $this->keyName);
        }

        return $leftOutHeaders;
    }
}
