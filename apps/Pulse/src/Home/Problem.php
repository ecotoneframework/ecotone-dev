<?php

declare(strict_types=1);

namespace App\Home;

final readonly class Problem
{
    public function __construct(
        public Severity $severity,
        public string $kind,
        public string $text,
        public string $href,
        public ?string $subject = null,
        public bool $fromLastAnswer = false,
    ) {
    }

    public function fromLastAnswer(): self
    {
        return new self(severity: $this->severity, kind: $this->kind, text: $this->text, href: $this->href, subject: $this->subject, fromLastAnswer: true);
    }
}
