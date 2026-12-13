<?php

declare(strict_types=1);

namespace App\Graph;

use InvalidArgumentException;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

#[WithHttpStatus(404)]
final class UnknownQueriesChoice extends InvalidArgumentException
{
    public function __construct(string $requested)
    {
        parent::__construct(sprintf('Cannot draw queries "%s": queries and their handlers are hidden unless the address says queries=show. Use queries=show to draw them, or remove the queries parameter to keep them hidden.', $requested));
    }
}
