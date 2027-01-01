<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\LogAfter;
use Ecotone\Api\Attribute\LogBefore;
use Ecotone\Api\Attribute\LogError;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Endpoint\ConsumedChannelName;
use Ecotone\Messaging\Handler\Type;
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
        private ConversionService $conversionService,
        private FailedMessageDescription $failedMessageDescription,
        private bool $withPayloadInFailureLogs,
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
        $payload = $this->convertPayloadToScalarType($message);

        $this->loggingGateway->log($logAnnotation->logLevel, $payload, $logAnnotation->logFullMessage ? ['headers' => (string)$message->getHeaders()] : []);
    }

    public function logError(MethodInvocation $methodInvocation, Message $message, LogError $logAnnotation): mixed
    {
        try {
            return $methodInvocation->proceed();
        } catch (Throwable $exception) {
            $context = ['payload' => $this->convertPayloadToScalarType($message), 'exception' => $exception];

            if ($logAnnotation->isLogFullMessage()) {
                $context['headers'] = (string)$message->getHeaders();
            }

            $this->loggingGateway->log($logAnnotation->logLevel, $exception->getMessage(), $context);

            throw $exception;
        }
    }

    public function logException(MethodInvocation $methodInvocation, Message $message, AsynchronousRunningEndpoint $asynchronousRunningEndpoint): mixed
    {
        try {
            return $methodInvocation->proceed();
        } catch (Throwable $exception) {
            $this->loggingGateway->critical($exception->getMessage(), $message, [
                'exception' => $exception,
                'channel' => ConsumedChannelName::of($message),
                'endpoint_id' => $asynchronousRunningEndpoint->getEndpointId(),
                ...$this->failedMessageDescription->of($message),
                ...($this->withPayloadInFailureLogs ? ['payload' => $this->convertPayloadToScalarType($message)] : []),
            ]);

            throw $exception;
        }
    }

    private function convertPayloadToScalarType(Message $message): string
    {
        $data = $message->getPayload();
        $sourceMediaType = $message->getHeaders()->hasContentType() ? $message->getHeaders()->getContentType() : MediaType::createApplicationXPHP();
        $sourceTypeDescriptor = $sourceMediaType->hasTypeParameter() ? Type::create($sourceMediaType->getParameter(MediaType::TYPE_PARAMETER)) : Type::createFromVariable($message->getPayload());

        if (is_object($data) && method_exists($data, '__toString')) {
            $data = (string)$data;
        } elseif (! Type::createFromVariable($data)->isScalar()) {
            if ($this->conversionService->canConvert($sourceTypeDescriptor, $sourceMediaType, Type::string(), MediaType::createApplicationJson())) {
                $data = $this->conversionService->convert($data, $sourceTypeDescriptor, $sourceMediaType, Type::string(), MediaType::createApplicationJson());
            } else {
                $data = $this->conversionService->convert($data, $sourceTypeDescriptor, $sourceMediaType, Type::string(), MediaType::createApplicationXPHPSerialized());
            }
        }

        return (string) $data;
    }
}
