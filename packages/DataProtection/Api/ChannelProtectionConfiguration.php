<?php

namespace Ecotone\Api\DataProtection;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final readonly class ChannelProtectionConfiguration
{
    /**
     * @param string[] $sensitiveHeaders
     */
    private function __construct(
        public string  $channelName,
        public ?string $encryptionKey,
        public bool    $isPayloadSensitive,
        public array   $sensitiveHeaders,
        public bool    $isEncryptionRequired,
    ) {
    }

    /**
     * @param string[] $sensitiveHeaders
     */
    public static function create(string $channelName, ?string $encryptionKey = null, bool $isPayloadSensitive = true, array $sensitiveHeaders = []): self
    {
        return new self(channelName: $channelName, encryptionKey: $encryptionKey, isPayloadSensitive: $isPayloadSensitive, sensitiveHeaders: $sensitiveHeaders, isEncryptionRequired: false);
    }

    public function withEncryptionKey(string $encryptionKey): self
    {
        return new self(...[...get_object_vars($this), 'encryptionKey' => $encryptionKey]);
    }

    public function withSensitivePayload(bool $isPayloadSensitive): self
    {
        return new self(...[...get_object_vars($this), 'isPayloadSensitive' => $isPayloadSensitive]);
    }

    public function withSensitiveHeader(string $sensitiveHeader): self
    {
        return new self(...[...get_object_vars($this), 'sensitiveHeaders' => [...$this->sensitiveHeaders, $sensitiveHeader]]);
    }

    public function withRequiredEncryption(bool $isEncryptionRequired = true): self
    {
        return new self(...[...get_object_vars($this), 'isEncryptionRequired' => $isEncryptionRequired]);
    }
}
