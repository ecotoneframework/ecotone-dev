<?php

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */

namespace Ecotone\Api\DataProtection;

use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\Assert;

final class DataProtectionConfiguration
{
    /**
     * @param array<string, Key> $keys
     */
    /**
     * @param array<string, Key> $keys
     */
    private function __construct(
        public readonly array $keys,
        public readonly ?string $defaultKey,
        public readonly ?string $keyOfEcotone1Values,
        public readonly ?string $encryptionKeysReference,
        public readonly bool $areSubjectKeysKept = false,
        public readonly bool $areSubjectKeysInMemory = false,
        public readonly ?string $subjectKeysConnectionReference = null,
    ) {
    }

    public static function create(string $name, Key $key): self
    {
        return new self(keys: [$name => $key], defaultKey: $name, keyOfEcotone1Values: $name, encryptionKeysReference: null);
    }

    public static function createWithKeysFrom(string $encryptionKeysReference): self
    {
        return new self(keys: [], defaultKey: null, keyOfEcotone1Values: null, encryptionKeysReference: $encryptionKeysReference);
    }

    public function withSubjectKeys(?string $connectionReference = null, bool $inMemory = false): self
    {
        return new self(...[...get_object_vars($this), 'areSubjectKeysKept' => true, 'areSubjectKeysInMemory' => $inMemory, 'subjectKeysConnectionReference' => $connectionReference]);
    }

    public function withKeyOfEcotone1Values(string $name): self
    {
        return new self(...[...get_object_vars($this), 'keyOfEcotone1Values' => $name]);
    }

    public function withKey(string $name, Key $key, bool $asDefault = false): self
    {
        if ($this->encryptionKeysReference !== null) {
            throw ConfigurationException::create(sprintf(
                'DataProtectionConfiguration::withKey(\'%s\', ...) was called on a configuration that takes its keys from the service `%s`. Return the key `%s` from that service\'s key() method, or configure every key here with DataProtectionConfiguration::create().',
                $name,
                $this->encryptionKeysReference,
                $name,
            ));
        }
        Assert::keyNotExists($this->keys, $name, sprintf('Encryption key name `%s` already exists', $name));

        return new self(...[...get_object_vars($this), 'keys' => array_replace($this->keys, [$name => $key]), 'defaultKey' => $asDefault ? $name : $this->defaultKey]);
    }

    public function keyNamed(?string $name, string $namedBy): ?string
    {
        if ($name === null || $this->encryptionKeysReference !== null) {
            return $name;
        }
        if (! array_key_exists($name, $this->keys)) {
            throw ConfigurationException::create(sprintf(
                "%s names the encryption key `%s`, which is not configured (configured keys: %s). Add it with DataProtectionConfiguration::withKey('%s', ...), or name one of the configured keys.",
                $namedBy,
                $name,
                implode(', ', array_keys($this->keys)),
                $name,
            ));
        }

        return $name;
    }
}
