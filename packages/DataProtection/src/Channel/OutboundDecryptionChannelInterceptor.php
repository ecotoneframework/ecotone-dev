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
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\InvalidArgumentException;

class OutboundDecryptionChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(
        private DataProtector $dataProtector,
        private ?string $backwardCompatibilityKeyFor1x,
        private bool $isPayloadSensitive,
        private array $sensitiveHeaders,
        private bool $isEncryptionRequired,
        private string $channelName,
        private MessageBuilder $messageBuilder,
    ) {
        Assert::allStrings($this->sensitiveHeaders, 'Sensitive headers should be array of strings', code: DataProtectionErrorCode::SensitiveHeadersNotStrings);
    }

    public function postReceive(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();
        if ($this->isPayloadSensitive) {
            if ($this->isEncryptionRequired && ! $this->dataProtector->isEncrypted($payload)) {
                throw InvalidArgumentException::create(sprintf(
                    "Channel `%s` requires encryption, and received a message whose payload is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('%s') is still deployed, or the message was sent before the channel was protected. Protect the channel in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.",
                    $this->channelName,
                    $this->channelName,
                ), DataProtectionErrorCode::UnencryptedPayloadOnChannelRequiringEncryption);
            }
            $payload = $this->dataProtector->decrypt($payload, $this->backwardCompatibilityKeyFor1x);
        }

        $headers = $message->getHeaders()->headers();
        foreach ($this->sensitiveHeaders as $sensitiveHeader) {
            if (! array_key_exists($sensitiveHeader, $headers)) {
                continue;
            }
            if ($this->isEncryptionRequired && ! $this->dataProtector->isEncrypted($headers[$sensitiveHeader])) {
                throw InvalidArgumentException::create(sprintf(
                    "Channel `%s` requires encryption, and received a message whose header `%s` is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('%s')->withSensitiveHeader('%s') is still deployed, or the message was sent before the header was protected. Protect the header in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.",
                    $this->channelName,
                    $sensitiveHeader,
                    $this->channelName,
                    $sensitiveHeader,
                ), DataProtectionErrorCode::UnencryptedHeaderOnChannelRequiringEncryption);
            }
            $headers[$sensitiveHeader] = $this->dataProtector->decrypt((string) $headers[$sensitiveHeader], $this->backwardCompatibilityKeyFor1x);
        }

        return $this->messageBuilder->withPayload($payload)
            ->setMultipleHeaders($headers)
            ->build()
        ;
    }
}
