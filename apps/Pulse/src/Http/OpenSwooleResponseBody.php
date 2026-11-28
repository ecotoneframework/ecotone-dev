<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class OpenSwooleResponseBody
{
    private function __construct(
        public ?string $file,
        public string $content,
    ) {
    }

    public static function of(Response $response): self
    {
        if ($response instanceof BinaryFileResponse) {
            return new self($response->getFile()->getPathname(), '');
        }

        $content = $response->getContent();
        if ($content === false) {
            ob_start();
            $response->sendContent();
            $content = (string) ob_get_clean();
        }

        return new self(null, $content);
    }
}
