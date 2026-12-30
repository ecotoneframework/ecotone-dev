# Continuing the flow beyond a composable unit

The samples continue the `shop` service and its unit `image-renderer` from [the skill](../SKILL.md).

## Continue in the application with the unit's result

The unit's step is an `#[InternalHandler]` that returns its result:

```php
#[Asynchronous('image_renderer')]
#[InternalHandler('image.render', endpointId: 'image.render.endpoint')]
public function render(array $product): array
{
    return ['productId' => $product['productId'], 'thumbnailUrl' => $this->renderThumbnail($product['imageUrl'])];
}
```

The application lists the steps in an `#[Orchestrator]` and handles the result in an asynchronous handler of its own:

```php
final class ProductImages
{
    #[CommandHandler('product.add_image', outputChannelName: 'product.prepare_image')]
    public function addImage(array $product): array
    {
        return $product;
    }

    #[Orchestrator('product.prepare_image')]
    public function prepareImage(): array
    {
        return ['image.render', 'product.store_thumbnail'];
    }

    #[Asynchronous('shop_thumbnails')]
    #[InternalHandler('product.store_thumbnail', endpointId: 'product.store_thumbnail.endpoint')]
    public function storeThumbnail(array $thumbnail): void
    {
    }
}
```

Both applications register the channel the result returns on, here
`AmqpBackedMessageChannelBuilder::create('shop_thumbnails')`: the application to consume it, the unit to send to it.
The application consumes it like any other queue, with `ecotone:run shop_thumbnails`.

The unit does not name the step that follows. It returns its result, and the application can change the order, or put
another unit in between, without touching this one.

## Send a command from the unit to the application

The application chooses which command handlers its units may reach, each by its `endpointId`:

```php
#[ServiceContext]
public function commandsForUnits(): array
{
    return [
        AmqpBackedMessageChannelBuilder::create('shop_commands'),
        ExposedCommandHandler::create('product.publish.endpoint', 'shop_commands'),
    ];
}
```

The handler may be synchronous. It stays synchronous inside the application, and only what a unit sends arrives
through `shop_commands`. For a handler that is already `#[Asynchronous]` on a shared queue leave the channel out:
`ExposedCommandHandler::create('product.publish.endpoint')`.

Give exposed handlers a channel of their own, not one the application already uses. Messages that were waiting on a
channel when a handler is first exposed through it are refused once and go to the dead letter; replay them from there.

Print the exposed commands from the application and pass them to the unit, with the channel:

```bash
php bin/console ecotone:composable:config > ../image-renderer/config/shop-commands.json
```

```php
extensionObjects: [
    ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
    AmqpBackedMessageChannelBuilder::create('image_renderer'),
    AmqpBackedMessageChannelBuilder::create('shop_commands'),
    ApplicationCommands::fromJson(file_get_contents(dirname(__DIR__) . '/config/shop-commands.json')),
],
```

A handler of the unit then uses its ordinary `CommandBus`, and the application runs `ecotone:run shop_commands`:

```php
$commandBus->sendWithRouting('product.publish', ['productId' => $productId]);
```

## Run scheduled work in a unit

A unit may have no message handlers at all, only a scheduled method that starts something in the application. The
method's result is the command:

```php
#[Scheduled(requestChannelName: 'product.publish', endpointId: 'nightly_publishing')]
#[Poller(cron: '0 2 * * *')]
public function publishNightly(): array
{
    return ['productId' => $this->nextProduct()];
}
```

Run it with `ecotone:run nightly_publishing`. `product.publish` has to be exposed as above.

## Run a projection in a unit

Move the projection class to the unit and make it asynchronous on a queue of the unit. The application's event only
triggers it; the projection reads the events from the event store, so **the unit connects to the application's
database**:

```php
#[Projection('product_list')]
#[Partitioned]
#[Asynchronous('product_projections')]
#[FromStream('products', 'product')]
final class ProductList
{
    #[EventHandler('product.was_added')]
    public function whenAdded(array $event, #[CurrentConnection] Connection $connection): void
    {
        $connection->insert('product_list', ['product_id' => $event['productId']]);
    }
}

#[Stream('products')]
final class ProductsStream
{
}
```

`#[FromStream]` names the stream and the aggregate type the application declares with `#[Stream('products')]` and
`#[AggregateType('product')]` on its aggregate; `#[Stream('products')]` on a class of the unit tells the unit that stream
exists. It goes on a class of its own, because `#[Stream]` on a projection is refused at boot. Do not
register the aggregate's class in the unit: its command handlers belong to the application, and the unit would refuse
to boot.

- The unit requires `ecotone/pdo-event-sourcing` and `ecotone/dbal`, enables `ModulePackageList::EVENT_SOURCING_PACKAGE`
  and `ModulePackageList::DBAL_PACKAGE`, and is given the `DbalConnectionFactory` of the application's database.
- Events are named with `#[NamedEvent]` in the application.
- Before the first event, run once from the unit: `php bin/console ecotone:migration:database:setup --initialize`, which
  creates the Ecotone tables that are missing, then `php bin/console ecotone:projection:init product_list`. The table
  the projection writes to is yours to create.
- `#[Partitioned]` projects different aggregates at once, so it gains the most from `ecotone:run product_projections --coroutines=20`.
  Give the connection pool at least as many connections as coroutines. MySQL and MariaDB work on Swoole and OpenSwoole;
  PostgreSQL only on Swoole built with `--enable-swoole-pgsql`. Without it, run the consumer without `--coroutines`
  and start more processes (`ecotone-open-swoole`).
- Remove the projection from the application: one projection runs in one place.
- `#[Streaming]` and `#[FromTaggedStream]` projections cannot run in a unit; keep them in the application.

## Keep the committed file current

A test in the unit's project fails when a handler changed and the file was not printed again. The transport differs
only because the test uses an in-memory queue:

```php
public function test_the_committed_configuration_is_what_the_unit_prints(): void
{
    $unit = $this->unit();

    $unit->runConsoleCommand('ecotone:composable:config', []);

    self::assertSame(
        str_replace('"transport": "amqp"', '"transport": "in-memory"', file_get_contents(__DIR__ . '/../../shop/config/composable/image-renderer.json')),
        $unit->getInMemoryConsoleWriter()->getWrittenContent(),
    );
}
```

`$this->unit()` returns the `EcotoneLite::composableUnitFlowTesting()` application from step 6 of the skill.
