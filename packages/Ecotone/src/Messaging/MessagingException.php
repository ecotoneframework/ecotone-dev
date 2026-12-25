<?php

declare(strict_types=1);

namespace Ecotone\Messaging;

use Ecotone\Api\ErrorCode\ErrorCode;
use Ecotone\Api\Messaging\Message;
use Exception;
use Throwable;

/**
 * Class MessagingException
 * @package Ecotone\Messaging\Exception
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class MessagingException extends Exception
{
    private ?Message $failedMessage = null;
    private ?Throwable $cause = null;

    private ErrorCode $errorCode;

    public function __construct(string $message, ErrorCode $code, ?Throwable $previous = null)
    {
        parent::__construct($message, $code->value, $previous);
        $this->errorCode = $code;
    }

    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public static function create(string $message, ErrorCode $code): static
    {
        /** @phpstan-ignore-next-line */
        return new static($message, $code);
    }

    public static function createWithFailedMessage(string $message, ErrorCode $code, Message $failedMessage): static
    {
        $exception = static::create($message, $code);
        $exception->setFailedMessage($failedMessage);

        return $exception;
    }

    public static function createFromPreviousException(string $message, ErrorCode $code, Throwable $throwable): static
    {
        /** @phpstan-ignore-next-line */
        return new static($message, $code, $throwable);
    }

    /**
     * @return Message|null
     */
    public function getFailedMessage(): ?Message
    {
        return $this->failedMessage;
    }

    /**
     * @param Message $message
     */
    protected function setFailedMessage(Message $message): void
    {
        $this->failedMessage = $message;
    }

    /**
     * @param Throwable $cause
     */
    protected function setCausationException(Throwable $cause): void
    {
        $this->cause = $cause;
    }

    /**
     * @return null|Throwable
     */
    public function getCause(): ?Throwable
    {
        $cause = $this->cause;
        if ($cause instanceof MessagingException && $cause->getCause()) {
            $cause = $cause->getCause();
        }

        return $cause;
    }
}
