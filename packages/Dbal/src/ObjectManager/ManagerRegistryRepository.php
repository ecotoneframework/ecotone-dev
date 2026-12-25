<?php

declare(strict_types=1);

namespace Ecotone\Dbal\ObjectManager;

use Doctrine\ORM\Exception\EntityIdentityCollisionException;
use Doctrine\Persistence\ObjectManager;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateIdString;
use Interop\Queue\ConnectionFactory;

use function sprintf;

/**
 * licence Apache-2.0
 */
class ManagerRegistryRepository implements StateStoredRepository
{
    public function __construct(
        private ConnectionFactory $connectionFactory,
        private ?array $relatedClasses,
        private bool $autoFlushOnCommand
    ) {
    }

    public function canHandle(string $aggregateClassName): bool
    {
        if (is_null($this->relatedClasses)) {
            return $this->getManagerRegistry($aggregateClassName) !== null;
        }

        return in_array($aggregateClassName, $this->relatedClasses);
    }

    public function findBy(string $aggregateClassName, array $identifiers): ?object
    {
        return $this->getManagerRegistry($aggregateClassName)->find($aggregateClassName, $identifiers);
    }

    public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
    {
        $objectManager = $this->getManagerRegistry(get_class($aggregate));

        try {
            $objectManager->persist($aggregate);
        } catch (EntityIdentityCollisionException $exception) {
            throw InvalidArgumentException::createFromPreviousException($this->anotherObjectOfTheSameIdentity($aggregate, $identifiers), code: DatabaseErrorCode::ObjectManagerIdentityCollision, throwable: $exception);
        }
        if ($this->autoFlushOnCommand) {
            $objectManager->flush();
        }
    }

    /**
     * @param array<string, mixed> $identifiers
     */
    private function anotherObjectOfTheSameIdentity(object $aggregate, array $identifiers): string
    {
        return sprintf(
            '%1$s %2$s was loaded with %3$s, but another object of the same identity was given to save. %3$s saves the changes made to the object it loaded and cannot replace it with another one. Return void on a class that is not readonly and change $this instead, or store it elsewhere: %4$s, then use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)) or your own #[Repository]. If you meant to create another aggregate, give it an identifier that is not used yet.',
            $aggregate::class,
            AggregateIdString::from($identifiers),
            DoctrineORMRepositoryBuilder::STORAGE_NAME,
            DoctrineORMRepositoryBuilder::howToTakeAClassOut(areClassesNamed: $this->relatedClasses !== null),
        );
    }

    private function getManagerRegistry(string $aggregateClass): ?ObjectManager
    {
        $connectionFactory = $this->connectionFactory;
        if ($connectionFactory instanceof MultiTenantConnectionFactory) {
            return $connectionFactory->getManager();
        }

        if ($connectionFactory instanceof EcotoneManagerRegistryConnectionFactory) {
            return $connectionFactory->getRegistry()->getManagerForClass($aggregateClass);
        }

        throw new InvalidArgumentException('To make use of Doctrine ORM based Aggregates, you need to construct your Connection using DbalConnection::createForManagerRegistry() method (https://docs.ecotone.tech/modules/dbal-support).', DatabaseErrorCode::ObjectManagerConnectionNotManagerRegistry);
    }
}
