<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow\CallAggregate;

use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInvoker;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function sprintf;

/**
 * licence Apache-2.0
 */
final class NextStateHandlerProcessor implements MessageProcessor
{
    public function __construct(
        private MethodInvoker $handlerInvoker,
        private NextStateToMessageConverter $nextStateToMessageConverter,
        private string $handlerName,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $handlerReturn = new HandlerReturn();
        $nextState = $this->handlerInvoker->execute($message, $handlerReturn->asInnermostInterceptor());

        if ($nextState === null && $handlerReturn->hasResult()) {
            throw InvalidArgumentException::create(sprintf(
                '%s returned a result that has to be saved, but an #[Around] interceptor calling proceed() did not return it. Return the result of proceed() from every #[Around] interceptor of this handler.',
                $this->handlerName,
            ), ModellingErrorCode::NextStateNotReturnedByAroundInterceptor);
        }

        return $this->nextStateToMessageConverter->convertToMessage($message, $nextState);
    }
}
