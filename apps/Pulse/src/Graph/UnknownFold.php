<?php

declare(strict_types=1);

namespace App\Graph;

use InvalidArgumentException;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

#[WithHttpStatus(404)]
final class UnknownFold extends InvalidArgumentException
{
    public function __construct(string $requested)
    {
        parent::__construct(sprintf('Cannot fold "%s": only channels could be folded, and they are hidden without it now. Remove the fold parameter to keep channels hidden, or use channels=show to draw every channel.', $requested));
    }
}
