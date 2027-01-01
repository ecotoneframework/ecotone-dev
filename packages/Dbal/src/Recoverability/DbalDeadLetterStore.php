<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Ecotone\Api\Dbal\ErrorCode\DeadLetterErrorCode;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\Database\DeadLetterTableManager;
use Ecotone\Dbal\Database\MissingTableFailure;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Recoverability\RetryRunner;
use Ecotone\Messaging\MessageConverter\HeaderMapper;
use Ecotone\Messaging\MessagingException;
use Exception;
use Interop\Queue\ConnectionFactory;

use function json_decode;
use function json_encode;

use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * licence Apache-2.0
 */
final class DbalDeadLetterStore implements DeadLetterStore
{
    public const DEFAULT_DEAD_LETTER_TABLE = 'ecotone_error_messages';
    private const ROW_TYPES = [
        'message_id' => Types::STRING,
        'failed_at' => Types::DATETIME_MUTABLE,
        'payload' => Types::TEXT,
        'headers' => Types::TEXT,
    ];

    public function __construct(
        private ConnectionFactory $connectionFactory,
        private HeaderMapper $headerMapper,
        private ConversionService $conversionService,
        private RetryRunner $retryRunner,
        private DeadLetterTableManager $tableManager,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function store(Message $message): string
    {
        return $this->storeInsertedBy($message, fn (array $row, array $types): int|string => $this->getConnection()->insert(table: $this->getTableName(), data: $row, types: $types));
    }

    public function updateFailure(string $deadLetterId, Message $message): void
    {
        $row = $this->rowOf(messageId: $deadLetterId, headers: $message->getHeaders()->headers(), payload: $message->getPayload());
        unset($row['message_id']);
        $this->onTable(fn () => $this->getConnection()->update(table: $this->getTableName(), data: $row, criteria: ['message_id' => $deadLetterId], types: self::ROW_TYPES));
    }

    public function storeInsertedBy(Message $message, callable $insert): string
    {
        $retryStrategy = RetryTemplateBuilder::exponentialBackOffWithMaxDelay(10, 3, 1000)
            ->maxRetries(3)
            ->build();

        $deadLetterId = '';
        $this->retryRunner->runWithRetry(function () use ($message, $insert, &$deadLetterId) {
            try {
                $deadLetterId = $this->onTable(fn (): string => $this->insertHandledMessage(payload: $message->getPayload(), headers: $message->getHeaders()->headers(), insert: $insert));
            } catch (Exception $exception) {
                $this->getConnection()->close();

                throw $exception;
            }
        }, $retryStrategy, $message, Exception::class, 'Storing Error Message in dead letter failed. Trying to self-heal and retry.');

        return $deadLetterId;
    }

    public function list(int $limit, int $offset): array
    {
        return array_map(function (array $message) {
            return ErrorContext::fromHeaders(array_merge(
                $this->decodeHeaders($message),
                [MessageHeaders::MESSAGE_ID => $message['message_id']]
            ));
        }, $this->page($limit, $offset));
    }

    public function listMessages(int $limit, int $offset): array
    {
        return array_map(
            fn (array $message): Message => $this->toMessage($message, [MessageHeaders::MESSAGE_ID => $message['message_id']]),
            $this->page($limit, $offset)
        );
    }

    public function find(string $messageId): ?Message
    {
        $message = $this->onTable(fn () => $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($this->getTableName())
            ->andWhere('message_id = :messageId')
            ->setParameter('messageId', $messageId, Types::TEXT)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative());

        if (! $message) {
            return null;
        }

        return $this->toMessage($message);
    }

    public function count(): int
    {
        return (int) $this->onTable(fn () => $this->getConnection()->createQueryBuilder()
            ->select('count(*)')
            ->from($this->getTableName())
            ->executeQuery()
            ->fetchOne());
    }

    public function delete(string $messageId): void
    {
        $this->onTable(fn () => $this->getConnection()->createQueryBuilder()
            ->delete($this->getTableName())
            ->andWhere('message_id = :messageId')
            ->setParameter('messageId', $messageId, Types::TEXT)
            ->executeStatement());
    }

    public function deleteAll(): void
    {
        $this->onTable(fn () => $this->getConnection()->createQueryBuilder()
            ->delete($this->getTableName())
            ->executeStatement());
    }

    private function insertHandledMessage(string $payload, array $headers, callable $insert): string
    {
        $deadLetterId = (string) $headers[MessageHeaders::MESSAGE_ID];
        try {
            $rowsAffected = $insert($this->rowOf(messageId: $deadLetterId, headers: $headers, payload: $payload), self::ROW_TYPES);
        } catch (UniqueConstraintViolationException) {
            $deadLetterId = Uuid::v7()->toRfc4122();
            $rowsAffected = $insert($this->rowOf(messageId: $deadLetterId, headers: $headers, payload: $payload), self::ROW_TYPES);
        }

        if (1 !== $rowsAffected) {
            throw new MessagingException('There was a problem inserting exceptional message. Dbal did not confirm that the record is inserted.', DeadLetterErrorCode::DeadLetterRecordNotConfirmed);
        }

        return $deadLetterId;
    }

    /**
     * @return array{message_id: string, failed_at: DateTime, payload: string, headers: string}
     */
    private function rowOf(string $messageId, array $headers, string $payload): array
    {
        return [
            'message_id' => $messageId,
            'failed_at' => new DateTime(date('Y-m-d H:i:s.u', $headers[MessageHeaders::TIMESTAMP])),
            'payload' => $payload,
            'headers' => json_encode($this->headerMapper->mapFromMessageHeaders($headers, $this->conversionService), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE),
        ];
    }

    private function page(int $limit, int $offset): array
    {
        return $this->onTable(fn () => $this->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($this->getTableName())
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->orderBy('failed_at', 'DESC')
            ->addOrderBy('message_id', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative());
    }

    private function toMessage(array $message, array $headers = []): Message
    {
        return $this->messageBuilder->withPayload($message['payload'])
            ->setMultipleHeaders(array_merge($this->decodeHeaders($message), $headers))
            ->build();
    }

    private function getTableName(): string
    {
        return $this->tableManager->getTableName();
    }

    private function onTable(callable $statement): mixed
    {
        try {
            return $statement();
        } catch (Throwable $failure) {
            throw MissingTableFailure::explained($failure, $this->tableManager);
        }
    }

    private function getConnection(): Connection
    {
        /** @var DbalContext $context */
        $context = $this->connectionFactory->createContext();

        return $context->getDbalConnection();
    }

    private function decodeHeaders(array $message): array
    {
        return json_decode($message['headers'], true, 512, JSON_THROW_ON_ERROR);
    }
}
