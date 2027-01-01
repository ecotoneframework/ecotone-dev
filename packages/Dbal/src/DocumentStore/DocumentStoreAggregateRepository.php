<?php

namespace Ecotone\Dbal\DocumentStore;

use function array_pop;

use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\AggregateIdString;

use function implode;
use function in_array;
use function mb_strlen;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class DocumentStoreAggregateRepository implements StateStoredRepository
{
    private const COLLECTION_NAME = 'aggregates_';
    private const DOCUMENT_ID_COLUMN_LENGTH = 255;

    /**
     * @param class-string[]|null $relatedAggregates
     */
    public function __construct(
        private DocumentStore $documentStore,
        private AggregateDefinitionRegistry $aggregateDefinitionRegistry,
        private ?array $relatedAggregates,
    ) {
    }

    public function canHandle(string $aggregateClassName): bool
    {
        if ($this->relatedAggregates === null) {
            return $this->aggregateDefinitionRegistry->has($aggregateClassName)
                && ! $this->aggregateDefinitionRegistry->getFor($aggregateClassName)->isEventSourced();
        }

        return in_array($aggregateClassName, $this->relatedAggregates);
    }

    public function findBy(string $aggregateClassName, array $identifiers): ?object
    {
        $documentId = $this->documentIdOf($aggregateClassName, $identifiers);

        return $this->documentStore->findDocument($this->getCollectionName($aggregateClassName), $documentId);
    }

    public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
    {
        $documentId = $this->documentIdOf($aggregate::class, $identifiers);
        $collectionName = $this->getCollectionName($aggregate::class);
        $expectedVersion = $versionBeforeHandling ?? DocumentStore::LAST_WRITE_WINS;

        try {
            $this->documentStore->upsertDocument($collectionName, $documentId, $aggregate, $expectedVersion);
        } catch (ConcurrencyException) {
            throw ConcurrencyException::forStaleAggregate($aggregate::class, (string) $documentId, $expectedVersion, $this->documentStore->getDocumentVersion($collectionName, $documentId));
        }
    }

    /**
     * @param array<string|int, mixed> $identifiers
     */
    private function documentIdOf(string $aggregateClassName, array $identifiers): mixed
    {
        $aggregateDefinition = $this->aggregateDefinitionRegistry->getFor($aggregateClassName);
        if (! $aggregateDefinition->hasSeveralIdentifiers()) {
            return array_pop($identifiers);
        }

        $documentId = AggregateIdString::ofAggregate($aggregateClassName, $identifiers);
        $characterCount = mb_strlen($documentId, 'UTF-8');
        if ($characterCount > self::DOCUMENT_ID_COLUMN_LENGTH) {
            throw InvalidArgumentException::create(sprintf(
                'The identifiers of aggregate %s (%s) make a document id of %d characters, and the document_id column of the document store holds at most %d. The document id is a JSON object of every identifier name and value. '
                . 'Use shorter identifier values or shorter names of the #[Identifier] properties, or keep one #[Identifier] whose value stands for all of them, for example a hash or a UUID, and the values themselves as plain properties.',
                $aggregateClassName,
                implode(', ', $aggregateDefinition->getIdentifierNames()),
                $characterCount,
                self::DOCUMENT_ID_COLUMN_LENGTH,
            ), DatabaseErrorCode::DocumentStoreAggregateIdTooLong);
        }

        return $documentId;
    }

    private function getCollectionName(string $aggregateClassName): string
    {
        return self::COLLECTION_NAME . $aggregateClassName;
    }
}
