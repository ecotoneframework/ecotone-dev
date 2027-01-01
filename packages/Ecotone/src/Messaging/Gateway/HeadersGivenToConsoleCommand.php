<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Gateway;

use Closure;
use Ecotone\Messaging\Execution\ExecutionList;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;

/**
 * licence Apache-2.0
 */
final class HeadersGivenToConsoleCommand
{
    public function __construct(private MessageHeadersPropagatorInterceptor $headersPropagator)
    {
    }

    /**
     * @param array<string, string> $headers
     */
    public function during(array $headers, Closure $command): mixed
    {
        $given = $this->given();
        $given->items[] = $headers;
        try {
            return $command();
        } finally {
            array_pop($given->items);
        }
    }

    /**
     * @return array<string, string>
     */
    public function stillInForce(): array
    {
        $headersInHandling = $this->headersPropagator->getLastHeaders();
        $headersOfCommand = end($this->given()->items);

        return array_filter(
            $headersOfCommand === false ? [] : $headersOfCommand,
            static fn (string $value, string $name): bool => ($headersInHandling[$name] ?? null) === $value,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function given(): ExecutionList
    {
        return ExecutionScope::stateOf($this, static fn () => new ExecutionList());
    }
}
