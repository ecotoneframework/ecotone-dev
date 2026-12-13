<?php

declare(strict_types=1);

namespace App\Graph;

use InvalidArgumentException;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

#[WithHttpStatus(404)]
final class UnknownChannelsChoice extends InvalidArgumentException
{
    public function __construct(string $requested)
    {
        parent::__construct(sprintf('Cannot draw channels "%s": channels and the Distributed Bus are hidden unless the address says channels=show. Use channels=show to draw them, or remove the channels parameter to keep them hidden.', $requested));
    }
}
