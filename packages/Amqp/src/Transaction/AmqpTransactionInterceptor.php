<?php

namespace Ecotone\Amqp\Transaction;

use AMQPChannel;
use AMQPConnectionException;
use Ecotone\Api\Amqp\AmqpTransaction;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Execution\ExecutionFlag;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Recoverability\RetryRunner;
use Enqueue\AmqpExt\AmqpContext as AmqpExtContext;
use Enqueue\AmqpLib\AmqpContext as AmqpLibContext;
use Interop\Queue\Context;
use PhpAmqpLib\Channel\AMQPChannel as LibAmqpChannel;
use Throwable;
use WeakMap;

/**
 * https://www.rabbitmq.com/blog/2011/02/10/introducing-publisher-confirms/
 *
 * The confirm.select method enables publisher confirms on a channel.Â Â Note that a transactional channel cannot be put into confirm mode and a confirm mode channel cannot be made transactional.
 */
/**
 * licence Apache-2.0
 */
class AmqpTransactionInterceptor
{
    /** @var WeakMap<Context, true> */
    private WeakMap $channelsInTransactionMode;

    /**
     * @param array<string, CachedConnectionFactory> $connectionFactories
     */
    public function __construct(private array $connectionFactories, private LoggingGateway $logger, private RetryRunner $retryRunner)
    {
        $this->channelsInTransactionMode = new WeakMap();
    }

    public function transactional(
        MethodInvocation $methodInvocation,
        Message $message,
        ?AmqpTransaction $amqpTransaction,
    ) {
        if ($amqpTransaction) {
            $connectionFactories = array_map(fn (string $connectionReferenceName) => $this->connectionFactories[$connectionReferenceName], $amqpTransaction->connectionReferenceNames);
        } else {
            $connectionFactories = $this->connectionFactories;
        }

        if ($this->runningTransaction()->isRaised) {
            return $methodInvocation->proceed();
        }

        try {
            $this->runningTransaction()->isRaised = true;
            foreach ($connectionFactories as $connectionFactory) {
                $retryStrategy = RetryTemplateBuilder::exponentialBackOffWithMaxDelay(10, 10, 1000)
                    ->maxRetries(2)
                    ->build();

                $this->retryRunner->runWithRetry(function () use ($connectionFactory) {
                    $context = $connectionFactory->createContext();
                    if ($context instanceof AmqpLibContext) {
                        /** @var LibAmqpChannel $libChannel */
                        $libChannel = $context->getLibChannel();
                        $libChannel->tx_select();
                        $this->channelsInTransactionMode[$context] = true;
                    } elseif ($context instanceof AmqpExtContext) {
                        /** @var AMQPChannel $extChannel */
                        $extChannel = $context->getExtChannel();
                        $extChannel->startTransaction();
                        $this->channelsInTransactionMode[$context] = true;
                    }
                }, $retryStrategy, $message, AMQPConnectionException::class, 'Starting AMQP transaction has failed due to network work, retrying in order to self heal.');
                $this->logger->info(
                    'AMQP transaction started',
                    $message
                );
            }
            try {
                $result = $methodInvocation->proceed();

                foreach ($connectionFactories as $connectionFactory) {
                    $context = $connectionFactory->createContext();
                    if ($context instanceof AmqpLibContext) {
                        /** @var LibAmqpChannel $libChannel */
                        $libChannel = $context->getLibChannel();
                        $libChannel->tx_commit();
                    } elseif ($context instanceof AmqpExtContext) {
                        /** @var AMQPChannel $extChannel */
                        $extChannel = $context->getExtChannel();
                        $extChannel->commitTransaction();
                    }
                }
                $this->logger->info(
                    'AMQP transaction was committed',
                    $message
                );
            } catch (Throwable $exception) {
                foreach ($connectionFactories as $connectionFactory) {
                    $context = $connectionFactory->createContext();
                    if ($context instanceof AmqpLibContext) {
                        /** @var LibAmqpChannel $libChannel */
                        $libChannel = $context->getLibChannel();
                        try {
                            $libChannel->tx_rollback();
                        } catch (Throwable) {
                        }
                        unset($this->channelsInTransactionMode[$context]);
                        $libChannel->close(); // Has to be closed in amqp_lib, as if channel is transactional does not allow for sending outside of transaction
                    } elseif ($context instanceof AmqpExtContext) {
                        /** @var AMQPChannel $extChannel */
                        $extChannel = $context->getExtChannel();
                        try {
                            $extChannel->rollbackTransaction();
                        } catch (Throwable) {
                        }
                    }
                }

                $this->logger->info(
                    'AMQP transaction was roll backed',
                    $message,
                    [
                        'exception' => $exception,
                    ]
                );

                throw $exception;
            }
        } catch (Throwable $exception) {
            $this->runningTransaction()->isRaised = false;

            throw $exception;
        }

        $this->runningTransaction()->isRaised = false;
        return $result;
    }

    public function commitWhenPublishedOutsideOfTransaction(Context $context): void
    {
        if ($this->runningTransaction()->isRaised || ! isset($this->channelsInTransactionMode[$context])) {
            return;
        }

        if ($context instanceof AmqpLibContext) {
            $context->getLibChannel()->tx_commit();
        } elseif ($context instanceof AmqpExtContext) {
            $context->getExtChannel()->commitTransaction();
        }
    }

    public function isRunningInTransaction(): bool
    {
        return $this->runningTransaction()->isRaised;
    }

    private function runningTransaction(): ExecutionFlag
    {
        return ExecutionScope::stateOf($this, static fn () => new ExecutionFlag(false));
    }
}
