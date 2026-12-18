<?php

declare(strict_types=1);

namespace App\Graph;

final readonly class DiagramNode
{
    /**
     * @param list<array{label: string, service: string, href: ?string}> $peers
     */
    public function __construct(
        public string $id,
        public ?string $group,
        public string $kind,
        public string $label,
        public ?string $note = null,
        public ?string $state = null,
        public bool $greyed = false,
        public bool $focused = false,
        public ?int $step = null,
        public ?string $href = null,
        public ?string $title = null,
        public bool $current = false,
        public ?string $change = null,
        public ?string $connection = null,
        public ?string $secondary = null,
        public ?string $async = null,
        public ?string $box = null,
        public array $peers = [],
        public ?string $detail = null,
        public bool $holdsFailedMessage = false,
    ) {
    }

    /**
     * @param array{href?: string, title?: string, current?: true} $link
     */
    public function linked(array $link): self
    {
        return new self(
            id: $this->id,
            group: $this->group,
            kind: $this->kind,
            label: $this->label,
            note: $this->note,
            state: $this->state,
            greyed: $this->greyed,
            focused: $this->focused,
            step: $this->step,
            href: $link['href'] ?? null,
            title: $link['title'] ?? null,
            current: $link['current'] ?? false,
            change: $this->change,
            connection: $this->connection,
            secondary: $this->secondary,
            async: $this->async,
            box: $this->box,
            peers: $this->peers,
            detail: $this->detail,
            holdsFailedMessage: $this->holdsFailedMessage,
        );
    }

    /**
     * @param list<array{label: string, service: string, href: ?string}> $peers
     */
    public function withPeers(array $peers): self
    {
        return new self(...[...get_object_vars($this), 'peers' => $peers]);
    }

    public function kindLabel(): string
    {
        return self::kindLabelOf($this->kind);
    }

    public function family(): string
    {
        return match (true) {
            $this->secondary !== null && in_array($this->kind, ['commandHandler', 'distributedCommandHandler'], true) => 'command',
            $this->secondary !== null && $this->kind === 'distributedEventHandler' => 'event',
            $this->secondary !== null && $this->kind === 'queryHandler' => 'query',
            default => self::familyOf($this->kind),
        };
    }

    public function messageColour(): ?string
    {
        return match ($this->kind) {
            'distributedCommand' => 'command',
            'distributedEvent' => 'event',
            default => null,
        };
    }

    public static function kindLabelOf(string $kind): string
    {
        return ucfirst(strtolower(trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $kind))));
    }

    public static function familyOf(string $kind): string
    {
        return match (true) {
            in_array($kind, ['command', 'event', 'query', 'channel', 'projection', 'service'], true) => $kind,
            in_array($kind, ['aggregate', 'saga'], true) => 'owner',
            in_array($kind, ['distributedCommand', 'distributedEvent', 'distributedMessage'], true) => 'distributed',
            $kind === 'distributedBus' => 'channel',
            default => 'handler',
        };
    }
}
