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

final class FieldProtection
{
    /**
     * @param array<class-string, array{keyId: ?string, keyIdOfEcotone1Values: ?string, sensitive: array<string, bool>, nested: array<string, array{class: class-string, isCollection: bool}>}> $protectedTypes
     */
    public function __construct(private DataProtector $dataProtector, private array $protectedTypes)
    {
    }

    public function encrypt(array $data, string $type): array
    {
        $protectedType = $this->protectedTypes[$type];
        foreach ($protectedType['sensitive'] as $field => $isScalar) {
            if (! isset($data[$field]) || $this->dataProtector->isEncrypted($data[$field])) {
                continue;
            }

            $data[$field] = $this->dataProtector->encrypt(json_encode($data[$field], JSON_THROW_ON_ERROR), $protectedType['keyId']);
        }

        return $this->withNested($data, $protectedType['nested'], $this->encrypt(...));
    }

    public function decrypt(array $data, string $type): array
    {
        $protectedType = $this->protectedTypes[$type];
        foreach ($protectedType['sensitive'] as $field => $isScalar) {
            if (! isset($data[$field]) || ! $this->dataProtector->isEncrypted($data[$field])) {
                continue;
            }

            $isStoredAsIs = $isScalar && $this->dataProtector->isEncryptedByEcotone1($data[$field]);
            $decrypted = $this->dataProtector->decrypt($data[$field], $protectedType['keyIdOfEcotone1Values']);
            $data[$field] = $isStoredAsIs ? $decrypted : json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
        }

        return $this->withNested($data, $protectedType['nested'], $this->decrypt(...));
    }

    /**
     * @param array<string, array{class: class-string, isCollection: bool}> $nested
     * @param callable(array, string): array $protect
     */
    private function withNested(array $data, array $nested, callable $protect): array
    {
        foreach ($nested as $field => $nestedType) {
            if (! isset($data[$field]) || ! is_array($data[$field])) {
                continue;
            }

            $data[$field] = $nestedType['isCollection']
                ? array_map(static fn (mixed $element): mixed => is_array($element) ? $protect($element, $nestedType['class']) : $element, $data[$field])
                : $protect($data[$field], $nestedType['class']);
        }

        return $data;
    }
}
