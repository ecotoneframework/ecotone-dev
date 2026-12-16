<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Configuration;

use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;

/**
 * licence Apache-2.0
 */
final class StorageKeptInMemory
{
    public function __construct(
        public readonly bool $deduplication,
        public readonly bool $deadLetter,
        public readonly bool $documentStore,
        public readonly bool $flowTracking,
        public readonly bool $gathering,
        public readonly bool $subjectKeys,
    ) {
    }

    public static function none(): self
    {
        return new self(deduplication: false, deadLetter: false, documentStore: false, flowTracking: false, gathering: false, subjectKeys: false);
    }

    /**
     * @param object[] $extensionObjects
     */
    public static function resolvedFrom(array $extensionObjects): self
    {
        return ExtensionObjectResolver::resolveUnique(self::class, $extensionObjects, self::none());
    }
}
