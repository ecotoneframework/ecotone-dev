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

class OutboundEncryptionChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(
        private DataProtector $dataProtector,
        private ?string $keyName,
        private bool $isPayloadSensitive,
        private array $sensitiveHeaders,
        private MessageBuilder $messageBuilder,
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

        return $this->messageBuilder->withPayload($payload)
            ->setMultipleHeaders($headers)
            ->build()
        ;
    }
}
