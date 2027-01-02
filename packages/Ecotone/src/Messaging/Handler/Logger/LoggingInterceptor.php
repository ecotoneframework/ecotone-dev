<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\Attribute\LogBefore;
use Ecotone\Api\Attribute\LogError;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Endpoint\ConsumedChannelName;
use Throwable;

/**
 * Class LoggingInterceptor
 * @package Ecotone\Messaging\Handler\Logger
 * @author Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class LoggingInterceptor
{
    public function __construct(
        private LoggingGateway $loggingGateway,
        private LoggedPayload $loggedPayload,
        private FailedMessageDescription $failedMessageDescription,
        private FailureLogPayload $failureLogPayload,
    ) {
    }

    public function logBefore(Message $message, LogBefore $logAnnotation): void
    {
        $this->doLog($message, $logAnnotation);
    }

    public function logAfter(Message $message, LogAfter $logAnnotation): void
    {
        $this->doLog($message, $logAnnotation);
    }

    private function doLog(Message $message, Logger $logAnnotation): void
    {
        $payload = $this->loggedPayload->asString($message);

        $this->loggingGateway->log(level: $logAnnotation->logLevel, message: $payload, context: $logAnnotation->logFullMessage ? ['headers' => (string)$message->getHeaders()] : []);
    }

    public function logError(MethodInvocation $methodInvocation, Message $message, LogError $logAnnotation): mixed
    {
        try {
            return $methodInvocation->proceed();
        } catch (Throwable $exception) {
            $context = ['payload' => $this->loggedPayload->asString($message), 'exception' => $exception];

            if ($logAnnotation->isLogFullMessage()) {
                $context['headers'] = (string)$message->getHeaders();
            }

            $this->loggingGateway->log(level: $logAnnotation->logLevel, message: $exception->getMessage(), context: $context);

            throw $exception;
        }
    }

    public function logException(MethodInvocation $methodInvocation, Message $message, AsynchronousRunningEndpoint $asynchronousRunningEndpoint): mixed
    {
        try {
            return $methodInvocation->proceed();
        } catch (Throwable $exception) {
            $this->loggingGateway->critical(message: $exception->getMessage(), context: $message, additionalContext: [
                'exception' => $exception,
                'channel' => ConsumedChannelName::of($message),
                'endpoint_id' => $asynchronousRunningEndpoint->getEndpointId(),
                ...$this->failedMessageDescription->of($message),
                ...$this->failureLogPayload->contextFor($message),
            ]);

            throw $exception;
        }
    }
}
