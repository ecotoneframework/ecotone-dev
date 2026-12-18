<?php

declare(strict_types=1);

namespace App\DeadLetter;

use App\Graph\ServiceFlow;
use App\Graph\ShortLabel;
use App\Snapshot\ServiceScope;
use App\Ui\DeadLetterDetail;
use App\Ui\StackTrace;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final readonly class FailedMessage
{
    private function __construct(
        public string $scope,
        public string $service,
        public string $messageId,
        public string $messageName,
        public string $exceptionClass,
        public FlowNode $handler,
    ) {
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param array<string, mixed> $entry
     */
    public static function of(array $flows, string $scope, array $entry): ?self
    {
        $service = ServiceScope::fromKey($scope)->service;
        $flow = array_find($flows, static fn (ServiceFlow $flow): bool => $flow->name === $service);
        $handler = $flow === null ? null : self::handlerThatFailed($flow, $entry);

        return $handler === null ? null : new self(
            scope: $scope,
            service: $service,
            messageId: (string) ($entry['messageId'] ?? ''),
            messageName: ShortLabel::ofClass((string) ($entry['messageName'] ?? '')),
            exceptionClass: ShortLabel::ofClass((string) ($entry['exceptionClass'] ?? '')),
            handler: $handler,
        );
    }

    public function isHandledBy(string $service, string $nodeId): bool
    {
        return $this->service === $service && $this->handler->id === $nodeId;
    }

    public function sentence(): string
    {
        return sprintf(
            '%s failed in %s while handling %s: %s.',
            ShortLabel::of($this->handler->label),
            $this->scope,
            $this->messageName === '' ? 'an unnamed message' : $this->messageName,
            $this->exceptionClass === '' ? 'an exception of an unreported class' : $this->exceptionClass,
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function handlerThatFailed(ServiceFlow $flow, array $entry): ?FlowNode
    {
        $handlers = array_values(array_filter($flow->graph->nodes(), static fn (FlowNode $node): bool => $node->kind->isHandler()));
        $endpoint = DeadLetterDetail::endpointOf($entry['headers'] ?? null);
        $onEndpoint = static fn (FlowNode $handler): bool => $endpoint !== null && ($handler->attributes['endpointId'] ?? null) === $endpoint;
        $takesTheMessage = self::takingMessage($flow, (string) ($entry['messageName'] ?? ''));

        $stackTrace = StackTrace::of(stackTrace: is_string($entry['stackTrace'] ?? null) ? $entry['stackTrace'] : null, thrownInFile: '', thrownAtLine: 0);
        foreach ($stackTrace->invokedMethods() as $method) {
            $invoked = array_values(array_filter($handlers, static fn (FlowNode $handler): bool => ($handler->attributes['class'] ?? '') . '::' . ($handler->attributes['method'] ?? '') === $method));
            if ($invoked !== []) {
                return self::only($invoked) ?? self::only(array_filter($invoked, $onEndpoint)) ?? self::only(array_filter($invoked, $takesTheMessage));
            }
        }

        return $endpoint === null ? self::only(array_filter($handlers, $takesTheMessage)) : self::only(array_filter($handlers, $onEndpoint));
    }

    /**
     * @return callable(FlowNode): bool
     */
    private static function takingMessage(ServiceFlow $flow, string $messageName): callable
    {
        $messages = $messageName === '' ? [] : array_filter(
            $flow->graph->nodesOfKind(FlowNodeKind::COMMAND, FlowNodeKind::EVENT, FlowNodeKind::QUERY),
            static fn (FlowNode $message): bool => ServiceFlow::routingKeyOf($message) === $messageName,
        );
        $handlerIds = [];
        foreach ($messages as $message) {
            array_push($handlerIds, ...array_map(static fn (FlowEdge $edge): string => $edge->to, $flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id)));
        }

        return static fn (FlowNode $handler): bool => in_array($handler->id, $handlerIds, true);
    }

    /**
     * @param array<FlowNode> $handlers
     */
    private static function only(array $handlers): ?FlowNode
    {
        return count($handlers) === 1 ? array_values($handlers)[0] : null;
    }
}
