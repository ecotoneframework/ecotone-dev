---
description: "Using a unit's result in the application, and a command from the unit back to the application"
tags: [ecotone-composable-setup]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our `shop` application (Ecotone 2.0 Enterprise, RabbitMQ) has a composable unit named `image-renderer`, booted with `EcotoneLite::composableUnit()`. The unit has this handler, on its queue `image_renderer`:

```php
#[Asynchronous('image_renderer')]
#[InternalHandler('image.render', endpointId: 'image.render.endpoint')]
public function render(array $product): array
{
    return ['productId' => $product['productId'], 'thumbnailUrl' => $this->renderThumbnail($product['imageUrl'])];
}
```

I need two things:

1. When the shop handles `product.add_image`, the unit renders the thumbnail and afterwards the shop stores `thumbnailUrl` on the product.
2. A second handler in the unit finds broken images and has to call this synchronous handler of the shop:

```php
#[CommandHandler('product.hide', endpointId: 'product.hide.endpoint')]
public function hide(HideProduct $command): void
```

Show the code and configuration on both sides and the commands to run. Don't ask questions.
