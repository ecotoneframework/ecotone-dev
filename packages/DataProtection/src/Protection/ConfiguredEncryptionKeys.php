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

namespace Ecotone\DataProtection\Protection;

use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Messaging\Config\ConfigurationException;

final class ConfiguredEncryptionKeys implements EncryptionKeys
{
    /**
     * @param array<string, string> $keys
     */
    public function __construct(private array $keys, private string $defaultKeyName)
    {
    }

    public function defaultKeyName(): string
    {
        return $this->defaultKeyName;
    }

    public function key(string $name): Key
    {
        if (! array_key_exists($name, $this->keys)) {
            throw ConfigurationException::create(sprintf(
                'A value was encrypted with key `%s`, which is not configured (configured keys: %s). Add it back with DataProtectionConfiguration::withKey(\'%s\', ...): a key has to stay configured for as long as values encrypted with it are stored or queued.',
                $name,
                implode(', ', array_keys($this->keys)),
                $name,
            ), DataProtectionErrorCode::KeyOfEncryptedValueNotConfigured);
        }

        return Key::loadFromAsciiSafeString($this->keys[$name]);
    }
}
