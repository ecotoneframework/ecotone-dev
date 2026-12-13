<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DOMElement;
use Symfony\Component\DomCrawler\Crawler;

final class Diagram
{
    public const SOLID = 'solid';
    public const DASHED = 'dashed';
    public const THICK = 'thick';

    /**
     * @var array<string, array{service: string, name: string, secondary: ?string, async: ?string, box: ?string, boxId: ?string, label: string, kind: string, state: ?string, greyed: bool, focused: bool, current: bool, href: ?string, title: ?string, detail: ?string, peers: list<array{string, ?string}>, step: ?int}>
     */
    public array $nodes = [];

    /**
     * @var list<array{from: string, to: string, arrow: string, label: string, via: ?string, highlighted: bool}>
     */
    public array $edges = [];

    /**
     * @var list<string>
     */
    public array $services = [];

    /**
     * @var list<array{id: string, service: string, kind: string, title: string, href: ?string, focused: bool, note: ?string}>
     */
    public array $boxes = [];

    public readonly string $text;

    public function __construct(Crawler $diagram)
    {
        $this->text = $diagram->text();
        foreach ($diagram->filter('[data-diagram-group]') as $group) {
            assert($group instanceof DOMElement);
            $this->services[] = $group->getAttribute('data-service');
        }
        foreach ($diagram->filter('[data-diagram-box]') as $box) {
            assert($box instanceof DOMElement);
            $crawler = new Crawler($box);
            $link = $crawler->filter('[data-diagram-box-title]');
            $this->boxes[] = [
                'id' => $box->getAttribute('data-diagram-box'),
                'service' => (string) $crawler->closest('[data-diagram-group]')?->attr('data-service'),
                'kind' => $box->getAttribute('data-kind'),
                'title' => $box->getAttribute('data-title'),
                'href' => $link->count() === 0 || $link->attr('href') === null ? null : (string) $link->attr('href'),
                'focused' => $box->hasAttribute('data-focused'),
                'note' => $crawler->filter('[data-diagram-box-note]')->count() === 0 ? null : $crawler->filter('[data-diagram-box-note]')->text(),
            ];
        }
        foreach ($diagram->filter('[data-diagram-node]') as $node) {
            assert($node instanceof DOMElement);
            $crawler = new Crawler($node);
            $group = $crawler->closest('[data-diagram-group]');
            $kind = $node->getAttribute('data-kind');
            $prefix = match (true) {
                str_ends_with($kind, 'Handler') || in_array($kind, ['router', 'splitter', 'transformer', 'orchestrator'], true) => ucfirst($kind) . ' ',
                $kind === 'channel' => 'Channel ',
                default => '',
            };
            $note = $crawler->filter('[data-diagram-note]');
            $secondary = $crawler->filter('[data-diagram-secondary]');
            $main = $crawler->filter('[data-diagram-main]');
            $box = $crawler->closest('[data-diagram-box]');
            $handler = $secondary->count() === 0 ? null : $secondary->text();
            $method = $handler ?? ($box === null ? null : $crawler->filter('[data-diagram-label]')->text());
            $qualified = $box === null || $method === null ? $handler : $box->attr('data-title') . '::' . $method;
            $step = $crawler->filter('[data-diagram-step]');
            $this->nodes[$node->getAttribute('data-diagram-node')] = [
                'service' => $group === null ? '' : (string) $group->attr('data-service'),
                'name' => $crawler->filter('[data-diagram-label]')->text(),
                'secondary' => $secondary->count() === 0 ? null : $secondary->text(),
                'async' => $crawler->filter('[data-diagram-async]')->count() === 0 ? null : $crawler->filter('[data-diagram-async]')->attr('data-diagram-async'),
                'box' => $box === null ? null : (string) $box->attr('data-title'),
                'boxId' => $box === null ? null : (string) $box->attr('data-diagram-box'),
                'label' => $prefix . ($box !== null && $handler === null ? (string) $qualified : $crawler->filter('[data-diagram-label]')->text() . ($qualified === null ? '' : ' ' . $qualified)) . ($note->count() === 0 ? '' : ' ' . $note->text()),
                'kind' => $kind,
                'state' => $node->hasAttribute('data-trace-state') ? $node->getAttribute('data-trace-state') : null,
                'greyed' => $node->hasAttribute('data-greyed'),
                'focused' => $node->hasAttribute('data-focused'),
                'current' => $node->getAttribute('aria-current') === 'true' || ($main->count() === 1 && $main->attr('aria-current') === 'true'),
                'href' => $node->hasAttribute('href') ? $node->getAttribute('href') : ($main->count() === 0 ? null : $main->attr('href')),
                'title' => $node->hasAttribute('title') ? $node->getAttribute('title') : ($main->count() === 0 ? null : $main->attr('title')),
                'detail' => $crawler->filter('[data-diagram-detail]')->count() === 0 ? null : $crawler->filter('[data-diagram-detail]')->text(),
                'peers' => $crawler->filter('[data-diagram-peer]')->each(static fn (Crawler $peer): array => [$peer->text(), $peer->attr('href')]),
                'step' => $step->count() === 0 ? null : (int) $step->text(),
            ];
        }
        foreach ($diagram->filter('[data-diagram-edge]') as $edge) {
            assert($edge instanceof DOMElement);
            $this->edges[] = [
                'from' => $edge->getAttribute('data-from'),
                'to' => $edge->getAttribute('data-to'),
                'arrow' => $edge->getAttribute('data-arrow'),
                'label' => $edge->getAttribute('data-label'),
                'via' => $edge->hasAttribute('data-via') ? $edge->getAttribute('data-via') : null,
                'highlighted' => $edge->hasAttribute('data-highlighted'),
            ];
        }
    }

    public static function fromPage(Crawler $page): self
    {
        return new self($page->filter('[data-diagram]')->first());
    }

    public function hasEdge(string $fromService, string $fromLabel, string $label, string $toService, string $toLabel, ?string $arrow = null): bool
    {
        return $this->edge($fromService, $fromLabel, $label, $toService, $toLabel, $arrow) !== null;
    }

    public function isEdgeHighlighted(string $fromService, string $fromLabel, string $label, string $toService, string $toLabel): bool
    {
        return $this->edge($fromService, $fromLabel, $label, $toService, $toLabel, null)['highlighted'] ?? false;
    }

    /**
     * @return array{from: string, to: string, arrow: string, label: string, via: ?string, highlighted: bool}|null
     */
    public function edgeBetween(string $fromService, string $fromLabel, string $toService, string $toLabel): ?array
    {
        foreach ($this->edges as $edge) {
            $from = $this->nodes[$edge['from']] ?? null;
            $to = $this->nodes[$edge['to']] ?? null;
            if ($from !== null && $to !== null && $from['service'] === $fromService && str_contains($from['label'], $fromLabel) && $to['service'] === $toService && str_contains($to['label'], $toLabel)) {
                return $edge;
            }
        }

        return null;
    }

    public function nodesOf(string $service): int
    {
        return count(array_filter($this->nodes, fn (array $node) => $node['service'] === $service));
    }

    /**
     * @return list<string>
     */
    public function focused(): array
    {
        return array_map('strval', array_keys(array_filter($this->nodes, fn (array $node) => $node['focused'])));
    }

    /**
     * @return list<string>
     */
    public function greyed(): array
    {
        return array_map('strval', array_keys(array_filter($this->nodes, fn (array $node) => $node['greyed'])));
    }

    /**
     * @return list<string>
     */
    public function nodesInState(string $state): array
    {
        return array_values(array_map(fn (array $node) => $node['service'] . '|' . $node['label'], array_filter($this->nodes, fn (array $node) => $node['state'] === $state)));
    }

    public function hasNodeInState(string $state, string $service, string $labelFragment): bool
    {
        foreach ($this->nodesInState($state) as $node) {
            if (str_starts_with($node, $service . '|') && str_contains($node, $labelFragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{from: string, to: string, arrow: string, label: string, via: ?string, highlighted: bool}|null
     */
    private function edge(string $fromService, string $fromLabel, string $label, string $toService, string $toLabel, ?string $arrow): ?array
    {
        foreach ($this->edges as $edge) {
            $from = $this->nodes[$edge['from']] ?? null;
            $to = $this->nodes[$edge['to']] ?? null;
            if ($from !== null && $to !== null && $edge['label'] === $label && ($arrow === null || $edge['arrow'] === $arrow)
                && $from['service'] === $fromService && str_contains($from['label'], $fromLabel)
                && $to['service'] === $toService && str_contains($to['label'], $toLabel)) {
                return $edge;
            }
        }

        return null;
    }
}
