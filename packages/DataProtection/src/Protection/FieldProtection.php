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

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class FieldProtection
{
    private const REDACTED = '[sensitive]';

    /**
     * @param array<class-string, array{keyName: ?string, backwardCompatibilityKeyFor1x: ?string, subjectField: ?string, sensitive: array<string, array{isScalar: bool, replacement: mixed, isStoredAsIsByEcotone1: bool}>, nested: array<string, array{class: class-string, isCollection: bool}>, holdsDataSubject: bool, collectionOfProtectedObjects: ?string}> $protectedTypes
     */
    public function __construct(private DataProtector $dataProtector, private array $protectedTypes)
    {
    }

    public function protects(string $type): bool
    {
        return array_key_exists($type, $this->protectedTypes);
    }

    public function redact(array $data, string $type): array
    {
        $protectedType = $this->protectedTypes[$type];
        foreach ($protectedType['sensitive'] as $field => $sensitive) {
            if (isset($data[$field])) {
                $data[$field] = self::REDACTED;
            }
        }

        foreach ($protectedType['nested'] as $field => $nested) {
            if (! isset($data[$field]) || ! is_array($data[$field])) {
                continue;
            }

            $data[$field] = $nested['isCollection']
                ? array_map(fn (mixed $element): mixed => is_array($element) ? $this->redact($element, $nested['class']) : $element, $data[$field])
                : $this->redact($data[$field], $nested['class']);
        }

        return $data;
    }

    public function holdsDataSubject(string $type): bool
    {
        return $this->protectedTypes[$type]['holdsDataSubject'];
    }

    public function collectionOfProtectedObjectsIn(string $type): ?string
    {
        return $this->protectedTypes[$type]['collectionOfProtectedObjects'];
    }

    public function encrypt(array $data, string $type, ?string $subjectIdOfParent = null): array
    {
        $protectedType = $this->protectedTypes[$type];
        $subjectId = $protectedType['subjectField'] === null ? $subjectIdOfParent : $this->subjectIdIn($data, $protectedType['subjectField'], $type);
        foreach ($protectedType['sensitive'] as $field => $sensitive) {
            if (! isset($data[$field])) {
                continue;
            }

            $plaintext = json_encode($data[$field], JSON_THROW_ON_ERROR);
            $data[$field] = $subjectId === null
                ? $this->dataProtector->encrypt($plaintext, $protectedType['keyName'])
                : $this->dataProtector->encryptForSubject($plaintext, $subjectId);
        }

        foreach ($protectedType['nested'] as $field => $nested) {
            if (! isset($data[$field]) || ! is_array($data[$field])) {
                continue;
            }

            $data[$field] = $nested['isCollection']
                ? array_map(fn (mixed $element): mixed => is_array($element) ? $this->encrypt(data: $element, type: $nested['class'], subjectIdOfParent: $subjectId) : $element, $data[$field])
                : $this->encrypt(data: $data[$field], type: $nested['class'], subjectIdOfParent: $subjectId);
        }

        return $data;
    }

    public function decrypt(array $data, string $type): array
    {
        $protectedType = $this->protectedTypes[$type];
        foreach ($protectedType['sensitive'] as $field => $sensitive) {
            if (! isset($data[$field]) || ! $this->dataProtector->isEncrypted($data[$field])) {
                continue;
            }

            $isStoredAsIs = $sensitive['isStoredAsIsByEcotone1'] && $this->dataProtector->isEncryptedByEcotone1($data[$field]);
            $decrypted = $this->dataProtector->decryptUnlessForgotten($data[$field], $protectedType['backwardCompatibilityKeyFor1x']);
            $data[$field] = match (true) {
                $decrypted === null => $sensitive['replacement'],
                $isStoredAsIs => $decrypted,
                default => json_decode(json: $decrypted, associative: true, flags: JSON_THROW_ON_ERROR),
            };
        }

        foreach ($protectedType['nested'] as $field => $nested) {
            if (! isset($data[$field]) || ! is_array($data[$field])) {
                continue;
            }

            $data[$field] = $nested['isCollection']
                ? array_map(fn (mixed $element): mixed => is_array($element) ? $this->decrypt($element, $nested['class']) : $element, $data[$field])
                : $this->decrypt($data[$field], $nested['class']);
        }

        return $data;
    }

    private function subjectIdIn(array $data, string $subjectField, string $type): string
    {
        if (! isset($data[$subjectField]) || ! is_scalar($data[$subjectField]) || (string) $data[$subjectField] === '') {
            throw InvalidArgumentException::create(sprintf(
                '%s was serialized without a value in `%s`, the field of its #[DataSubjectId], so there is no data subject whose key could encrypt its sensitive fields. Give every %s a data subject id that serializes to a string or a number.',
                $type,
                $subjectField,
                $type,
            ), DataProtectionErrorCode::DataSubjectIdMissingInSerializedMessage);
        }

        return (string) $data[$subjectField];
    }
}
