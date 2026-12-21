<?php

namespace Ecotone\Messaging\Handler\Processor\MethodInvoker;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\MethodInvocationException;
use Ecotone\Messaging\Handler\ParameterConverter;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function sprintf;

use Throwable;

/**
 * @licence Apache-2.0
 */
final class MethodInvoker implements AroundInterceptable
{
    /**
     * @param ParameterConverter[] $methodParameterConverters
     * @param AroundMethodInterceptor[] $aroundInterceptors
     */
    public function __construct(
        private MethodInvokerObjectResolver $methodInvokerObjectResolver,
        private string $methodName,
        private array $methodParameterConverters,
        private array $methodParameterNames,
        private array $aroundInterceptors,
        private bool $refusesDroppedResult,
    ) {
    }

    public function execute(Message $message): mixed
    {
        if ($this->aroundInterceptors && $this->refusesDroppedResult) {
            return $this->executeKeepingResult($message);
        } elseif ($this->aroundInterceptors) {
            return (new AroundMethodInvocation(
                $message,
                $this->aroundInterceptors,
                $this,
            ))->proceed();
        } else {
            $objectToInvokeOn = $this->getObjectToInvokeOn($message);
            return is_string($objectToInvokeOn)
                ? $objectToInvokeOn::{$this->getMethodName()}(...$this->getArguments($message))
                : $objectToInvokeOn->{$this->getMethodName()}(...$this->getArguments($message));
        }
    }

    private function executeKeepingResult(Message $message): mixed
    {
        $handlerReturn = new HandlerReturn();
        $invocation = new AroundMethodInvocation(
            requestMessage: $message,
            aroundMethodInterceptors: [...$this->aroundInterceptors, $handlerReturn->asInnermostInterceptor()],
            interceptedMethodInvocation: $this,
        );
        $result = $invocation->proceed();

        if ($result === null && $handlerReturn->hasResult()) {
            throw InvalidArgumentException::create(sprintf(
                '%s returned a result that has to be saved, but an #[Around] interceptor calling proceed() did not return it. Return the result of proceed() from every #[Around] interceptor of this handler.',
                $invocation->getName(),
            ));
        }

        return $result;
    }

    public function getMethodName(): string
    {
        return $this->methodName;
    }

    public function getObjectToInvokeOn(Message $message): string|object
    {
        return $this->methodInvokerObjectResolver->resolveFor($message);
    }

    public function getArguments(Message $message): array
    {
        $methodArguments = [];
        $count = count($this->methodParameterConverters);

        for ($index = 0; $index < $count; $index++) {
            $parameterName = $this->methodParameterNames[$index];
            try {
                $data = $this->methodParameterConverters[$index]->getArgumentFrom($message);
            } catch (Throwable $exception) {
                $objectToInvokeOn = $this->getObjectToInvokeOn($message);
                $classToInvokeOn = is_string($objectToInvokeOn) ? $objectToInvokeOn : $objectToInvokeOn::class;
                throw MethodInvocationException::createFromPreviousException(
                    <<<TEXT
                        Cannot resolve parameter '{$parameterName}' while calling {$classToInvokeOn}::{$this->getMethodName()}
                        Reason: {$exception->getMessage()}
                        TEXT,
                    $exception
                );
            }

            $methodArguments[$parameterName] = $data;
        }
        return $methodArguments;
    }
}
