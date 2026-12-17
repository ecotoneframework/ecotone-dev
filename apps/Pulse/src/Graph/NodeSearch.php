<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowNode;

final readonly class NodeSearch
{
    private const NAMED_BY = ['class' => 'class', 'method' => 'method', 'endpointId' => 'endpoint ID', 'routingKey' => 'routing key', 'routingKeys' => 'routing key', 'name' => 'name', 'interface' => 'interface'];

    /**
     * @param list<array{service: string, nodeId: string, kind: string, kindLabel: string, family: string, label: string, fullLabel: string, exact: bool, named: bool, name: string, matchedBy: array{identifier: string, value: string}|null}> $results
     */
    private function __construct(public array $results)
    {
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    public static function of(array $flows, string $query): self
    {
        $words = array_values(array_filter(preg_split('/\\s+/', trim($query)) ?: []));
        $results = [];
        foreach ($words === [] ? [] : $flows as $flow) {
            foreach ($flow->graph->nodes() as $node) {
                $label = ShortLabel::of($node->label);
                $exact = mb_strtolower($label) === mb_strtolower(trim($query)) || mb_strtolower($node->label) === mb_strtolower(trim($query));
                $named = [$node->label, $node->id];
                foreach (array_keys(self::NAMED_BY) as $attribute) {
                    array_push($named, ...array_filter((array) ($node->attributes[$attribute] ?? []), is_string(...)));
                }
                $haystack = implode("\n", $named);
                if ($exact || array_all($words, static fn (string $word): bool => mb_stripos($haystack, $word) !== false)) {
                    $results[] = [
                        'service' => $flow->name,
                        'nodeId' => $node->id,
                        'kind' => $node->kind->value,
                        'kindLabel' => DiagramNode::kindLabelOf($node->kind->value),
                        'family' => DiagramNode::familyOf($node->kind->value),
                        'label' => $label,
                        'fullLabel' => $node->label,
                        'exact' => $exact,
                        'named' => array_all($words, static fn (string $word): bool => mb_stripos($label, $word) !== false),
                        'name' => self::nameOf($node->label),
                        'matchedBy' => self::matchedBy($node, $words),
                    ];
                }
            }
        }
        usort($results, static fn (array $one, array $other): int => [$other['exact'], $other['named'], $one['label'], $one['service']] <=> [$one['exact'], $one['named'], $other['label'], $other['service']]);

        return new self($results);
    }

    private static function nameOf(string $label): string
    {
        if (! str_contains($label, '::')) {
            return $label;
        }
        [$class, $method] = explode('::', $label, 2);

        return (str_contains($class, '@anonymous') ? 'class@anonymous' : (string) preg_replace('#^.*[\\\\/]#', '', $class)) . '::' . $method;
    }

    /**
     * @param list<string> $words
     * @return array{identifier: string, value: string}|null
     */
    private static function matchedBy(FlowNode $node, array $words): ?array
    {
        $name = self::nameOf($node->label);
        foreach ($words as $word) {
            if (mb_stripos($name, $word) !== false) {
                continue;
            }
            foreach (self::NAMED_BY as $attribute => $identifier) {
                foreach (array_filter((array) ($node->attributes[$attribute] ?? []), is_string(...)) as $value) {
                    if (mb_stripos($value, $word) !== false) {
                        return ['identifier' => $identifier, 'value' => $value];
                    }
                }
            }

            return mb_stripos($node->label, $word) !== false ? ['identifier' => 'full name', 'value' => $node->label] : ['identifier' => 'node ID', 'value' => $node->id];
        }

        return null;
    }

    /**
     * @return array{service: string, nodeId: string}|null
     */
    public function onlyMatch(): ?array
    {
        $exact = array_values(array_filter($this->results, static fn (array $result): bool => $result['exact']));

        return count($this->results) === 1 || count($exact) === 1 ? $this->results[0] : null;
    }
}
