<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow\CallAggregate;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptable;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundMethodInterceptor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundMethodInvocation;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function sprintf;

/**
 * licence Apache-2.0
 */
final class NextStateHandlerProcessor implements MessageProcessor
{
    /**
     * @param AroundMethodInterceptor[] $aroundInterceptors
     */
    public function __construct(
        private AroundInterceptable $handler,
        private NextStateToMessageConverter $nextStateToMessageConverter,
        private array $aroundInterceptors,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $handlerReturn = new HandlerReturn();
        $invocation = new AroundMethodInvocation(
            requestMessage: $message,
            aroundMethodInterceptors: [...$this->aroundInterceptors, $handlerReturn->asInnermostInterceptor()],
            interceptedMethodInvocation: $this->handler,
        );
        $nextState = $invocation->proceed();

        if ($nextState === null && $handlerReturn->hasResult()) {
            throw InvalidArgumentException::create(sprintf(
                '%s returned a result that has to be saved, but an #[Around] interceptor calling proceed() did not return it. Return the result of proceed() from every #[Around] interceptor of this handler.',
                $invocation->getName(),
            ));
        }

        return $this->nextStateToMessageConverter->convertToMessage($message, $nextState);
    }
}
