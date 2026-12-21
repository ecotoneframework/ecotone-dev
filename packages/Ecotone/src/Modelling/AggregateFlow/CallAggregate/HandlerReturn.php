<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow\CallAggregate;

use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundMethodInterceptor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\MethodInvocationConverter;

/**
 * licence Apache-2.0
 */
final class HandlerReturn
{
    private bool $returnedResult = false;

    public function record(MethodInvocation $methodInvocation): mixed
    {
        $result = $methodInvocation->proceed();
        $this->returnedResult = $result !== null;

        return $result;
    }

    public function hasResult(): bool
    {
        return $this->returnedResult;
    }

    public function asInnermostInterceptor(): AroundMethodInterceptor
    {
        return new AroundMethodInterceptor(
            referenceToCall: $this,
            methodName: 'record',
            parameterConverters: [new MethodInvocationConverter()],
            hasMethodInvocation: true,
        );
    }
}
