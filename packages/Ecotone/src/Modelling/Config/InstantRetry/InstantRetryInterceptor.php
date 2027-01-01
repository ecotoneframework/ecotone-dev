<?php

namespace Ecotone\Modelling\Config\InstantRetry;

use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\InvalidMessageHeaderException;
use Ecotone\Modelling\Config\DatabaseTransaction\TransactionStatusTracker;
use Exception;

/**
 * licence Apache-2.0
 */
class InstantRetryInterceptor
{
    private const FAILED_INSIDE_OPEN_TRANSACTION = 'Message failed inside a database transaction that was already open (one of the application, an outer command, a console command, an asynchronous message handler or a projection), so it was attempted once and not retried instantly. Let its exception leave the code that opened the transaction, so that the transaction is rolled back, and retry the whole transaction. The message of an asynchronous message handler is then left to the error handling of its consumer.';

    public function __construct(
        private int                      $maxRetryAttempts,
        private array                    $exceptions,
        private RetryStatusTracker       $retryStatusTracker,
        private TransactionStatusTracker $transactionStatusTracker,
        private ?string                  $relatedEndpointId = null,
    ) {
    }

    public function retry(MethodInvocation $methodInvocation, Message $message, #[Reference] LoggingGateway $logger, ?PollingMetadata $pollingMetadata)
    {
        if (! is_null($this->relatedEndpointId)) {
            if (! $pollingMetadata || $pollingMetadata->getEndpointId() !== $this->relatedEndpointId) {
                return $methodInvocation->proceed();
            }
        }

        if ($this->retryStatusTracker->isCurrentlyWrappedByRetry()) {
            return $methodInvocation->proceed();
        }

        if ($this->transactionStatusTracker->isInsideTransaction()) {
            return $this->attemptOnce(methodInvocation: $methodInvocation, message: $message, logger: $logger);
        }

        try {
            $isSuccessful = false;
            $retries = 0;
            $this->retryStatusTracker->markAsWrapped();

            $result = null;
            while (! $isSuccessful) {
                $retryableInvocationState = $methodInvocation->cloneCurrentState();

                try {
                    $result = $methodInvocation->proceed();
                    $isSuccessful = true;
                } catch (Exception $exception) {
                    if (! $this->canRetryThrownException($exception) || $retries >= $this->maxRetryAttempts) {
                        $logger->info(
                            sprintf('Instant retry have exceed %d/%d retry limit. No more retries will be done', $retries, $this->maxRetryAttempts),
                            $message,
                            ['exception' => $exception],
                        );
                        throw $exception;
                    }

                    $retries++;
                    $logger->info(
                        sprintf(
                            'Exception happened. Trying to self-heal by doing instant try %d out of %d. Due to %s',
                            $retries,
                            $this->maxRetryAttempts,
                            $exception->getMessage()
                        ),
                        $message,
                        ['exception' => $exception]
                    );
                    $methodInvocation = $retryableInvocationState;
                }
            }
        } finally {
            $this->retryStatusTracker->markAsUnwrapped();
        }

        return $result;
    }

    private function canRetryThrownException(Exception $thrownException): bool
    {
        if ($thrownException instanceof ConfigurationException || $thrownException instanceof InvalidMessageHeaderException) {
            return false;
        }
        if ($this->exceptions === []) {
            return true;
        }

        foreach ($this->exceptions as $exception) {
            if ($thrownException instanceof $exception) {
                return true;
            }
        }

        return false;
    }

    private function attemptOnce(MethodInvocation $methodInvocation, Message $message, LoggingGateway $logger): mixed
    {
        $this->retryStatusTracker->markAsWrapped();

        try {
            return $methodInvocation->proceed();
        } catch (Exception $exception) {
            if ($this->maxRetryAttempts > 0 && $this->canRetryThrownException($exception)) {
                $logger->info(message: self::FAILED_INSIDE_OPEN_TRANSACTION, context: $message, additionalContext: ['exception' => $exception]);
            }

            throw $exception;
        } finally {
            $this->retryStatusTracker->markAsUnwrapped();
        }
    }
}
