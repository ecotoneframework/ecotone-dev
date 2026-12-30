---
description: "Moving a slow handler of a Symfony application to its own worker on Swoole"
tags: [ecotone-composable-setup]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our Symfony shop runs on Ecotone 2.0 Enterprise with RabbitMQ. Rendering a thumbnail mostly waits on a remote image service, and it blocks our workers:

```php
<?php

namespace App\Catalog;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;

final class RenderThumbnail
{
    public function __construct(public readonly string $productId, public readonly string $imageUrl) {}
}

final class ThumbnailRenderer
{
    #[Asynchronous('async')]
    #[CommandHandler(endpointId: 'render_thumbnail')]
    public function render(RenderThumbnail $command): void
    {
        // calls the image service and uploads the result
    }
}
```

It is sent with `$commandBus->send(new RenderThumbnail($productId, $imageUrl))`. The `async` channel is a Symfony Messenger channel.

I want to run only this work in a small separate PHP process on Swoole, handling many at once, without a framework and without rewriting the shop. Show everything needed: the new project's files, what changes in the shop, and the commands to run and deploy it. Don't ask questions.
