---
name: ecotone-composable-setup
description: >-
  Sets up an Ecotone composable unit: moves part of an application's work to
  a small, separately deployed Ecotone Lite process while the application
  stays as it is. Covers EcotoneLite::composableUnit(), printing and
  registering the unit's configuration (ecotone:composable:config,
  ComposableUnit), getting the result back, letting the unit send commands
  to the application (ExposedCommandHandler, ApplicationCommands),
  projections in a unit, and tests. Use when creating a composable unit,
  offloading slow or heavy handlers, scheduled work or projections to a
  separate worker or to Swoole or OpenSwoole without rewriting the
  application, or fixing a composable unit that refuses to boot.
---

# Setting up a composable unit

## Overview

A composable unit is a small Ecotone Lite application that owns some of the handlers of an existing service and is
deployed on its own. The Symfony, Laravel or Lite application keeps running as it is and keeps sending commands and
events with its ordinary buses; those the unit handles travel over a queue. The unit can run on another runtime, for
example Swoole coroutines, and is scaled by itself.

A unit is part of **one** service. For messages between different services use `ecotone-distribution`.

## Applies when

- Moving slow or heavy handlers out of an application into a separate worker without rewriting the application
- Running part of an application's work on Swoole or OpenSwoole while the application stays on PHP-FPM
- Creating the Ecotone Lite project, console and configuration of a composable unit
- Sending work to a unit and continuing with its result in the application
- Letting a unit, or a scheduled method in it, send a command to the application
- Running a projection in a separate process
- A composable unit, or the application registering it, refuses to boot

## Before you start

1. **Pick what moves.** Good candidates wait a lot (HTTP calls, files, rendering), need much CPU or memory, or need to
   scale alone. Leave a handler in the application when its caller needs the result at once: a unit is reached through
   queues only and never replies to the caller.
2. **Pick the transport.** Every queue between the application and its units is on one transport both can connect to:
   RabbitMQ, Kafka, SQS, Redis or a shared database (DBAL). Symfony Messenger and Laravel Queue channels cannot be
   used for it. The application may keep them for its own handlers.
3. **Have a licence key.** Composable units are an Ecotone Enterprise feature, and both the application and the unit
   need the key. Read it from `ECOTONE_LICENCE_KEY`, never from source control. See `ecotone-enterprise`.

The steps below move thumbnail rendering out of a service named `shop`, over RabbitMQ.

## 1. Create the unit

A project of its own, or a directory beside the application with its own `composer.json`:

```bash
composer require ecotone/ecotone ecotone/amqp enqueue/amqp-lib ecotone/jms-converter symfony/console
```

`ecotone/jms-converter` turns JSON into the type a handler declares, and is needed on both sides. `enqueue/amqp-lib`
is the RabbitMQ client that also works on coroutines.

The handler is an ordinary Ecotone handler with a routing key, asynchronous on a queue of the unit:

```php
namespace ImageRenderer;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;

final class ThumbnailRenderer
{
    #[Asynchronous('image_renderer')]
    #[CommandHandler('image.render_thumbnail', endpointId: 'image.render_thumbnail.endpoint')]
    public function render(RenderThumbnail $command): void
    {
    }
}

final class RenderThumbnail
{
    public function __construct(public readonly string $productId, public readonly string $imageUrl)
    {
    }
}
```

`bin/console` boots the unit:

```php
#!/usr/bin/env php
<?php

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use ImageRenderer\ThumbnailRenderer;

require dirname(__DIR__) . '/vendor/autoload.php';

$unit = EcotoneLite::composableUnit(
    unitName: 'image-renderer',
    classesToResolve: [ThumbnailRenderer::class],
    containerOrAvailableServices: [
        new ThumbnailRenderer(),
        AmqpConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => getenv('AMQP_DSN')]),
    ],
    extensionObjects: [
        ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
        AmqpBackedMessageChannelBuilder::create('image_renderer'),
    ],
    enabledModules: [ModulePackageList::AMQP_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
    pathToRootCatalog: dirname(__DIR__),
    licenceKey: getenv('ECOTONE_LICENCE_KEY') ?: null,
);

exit($unit->console());
```

The service name is the **application's** name, because the unit belongs to that service. Pass a PSR-11 container
instead of the array when the unit has more services to wire.

## 2. Print the unit's configuration

```bash
php bin/console ecotone:composable:config > ../shop/config/composable/image-renderer.json
```

The file lists the unit's handlers and the queue of each. Commit it with the application. Do not write or edit it by
hand: print it again whenever a handler of the unit is added, renamed, removed or moved to another queue.

## 3. Register the unit in the application

```php
namespace App\Infrastructure;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;

final class ComposableConfiguration
{
    #[ServiceContext]
    public function service(): ServiceConfiguration
    {
        return ServiceConfiguration::createWithDefaults()->withServiceName('shop');
    }

    #[ServiceContext]
    public function imageRenderer(): ComposableUnit
    {
        return ComposableUnit::fromJson(file_get_contents(dirname(__DIR__, 2) . '/config/composable/image-renderer.json'));
    }

    #[ServiceContext]
    public function imageRendererQueue(): AmqpBackedMessageChannelBuilder
    {
        return AmqpBackedMessageChannelBuilder::create('image_renderer');
    }
}
```

When the application already returns a `ServiceConfiguration`, set the name there instead of adding a second one. The
application needs the transport's package (`ecotone/amqp`) and its connection factory, and registers the unit's queue
with the same builder the unit uses. It only sends to that queue: it gets no consumer for it.

Remove the handler that moved from the application: a command has exactly one handler in the whole service. Sending
stays the same:

```php
$commandBus->sendWithRouting('image.render_thumbnail', ['productId' => $productId, 'imageUrl' => $imageUrl]);
```

The command class can stay in the unit alone, because the routing key and JSON are all that crosses.

A unit can also react to events the application publishes. Listen by the event's name, given in the application with
`#[NamedEvent('product.was_added')]`, and name the endpoint:

```php
#[Asynchronous('image_renderer')]
#[EventHandler('product.was_added', endpointId: 'image_renderer.when_product_was_added')]
public function whenProductWasAdded(array $event): void
```

## 4. Run it

```bash
php bin/console ecotone:run image_renderer                    # one message at a time
php bin/console ecotone:run image_renderer --coroutines=20    # Swoole or OpenSwoole, 20 at once
```

Coroutines help while a handler waits on something the runtime can wait on; read `ecotone-open-swoole` before
choosing the client library and the number. Retries and dead letters are configured in the unit's `extensionObjects`,
as in any Ecotone application (`ecotone-resiliency`).

Deploy in this order, so no message is sent to a handler that does not exist yet:

- **Adding a handler:** the unit first, then the application with the new file.
- **Removing a handler:** the application first, then the unit once its queue is empty.

**Registering the first unit of an existing application:** asynchronous messages already waiting on the application's
own broker queues, and those old instances write during a rolling deploy, are rejected once and go to the dead letter.
Let the queues drain first, or have a dead letter configured and replay them from it; replayed messages are handled.

## 5. When the flow has to continue

Read [references/continuing-the-flow.md](references/continuing-the-flow.md) for the code of each:

| Need | Use |
|---|---|
| The application continues with the unit's result | An `#[Orchestrator]` in the application, naming the unit's handler and then its own |
| The unit, or a scheduled method in it, starts something in the application | `ExposedCommandHandler` in the application, `ApplicationCommands` in the unit |
| A read model is projected by the unit | The projection class in the unit, on the application's database |

## 6. Test it

The unit is tested alone, with an in-memory queue in place of the broker:

```php
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;

$unit = EcotoneLite::composableUnitFlowTesting(
    unitName: 'image-renderer',
    classesToResolve: [ThumbnailRenderer::class],
    containerOrAvailableServices: [new ThumbnailRenderer()],
    extensionObjects: [
        ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
        SimpleMessageChannelBuilder::createQueueChannel('image_renderer'),
    ],
    enabledModules: [ModulePackageList::JMS_CONVERTER_PACKAGE],
    licenceKey: getenv('ECOTONE_LICENCE_KEY') ?: null,
);

$unit->sendCommandWithRouting('image.render_thumbnail', ['productId' => '1', 'imageUrl' => 'https://example.com/1.png']);
$unit->run('image_renderer', ExecutionPollingMetadata::createWithTestingSetup());
```

The application's tests read the same file and need no broker. Return this for the tests, and limit the two methods of
step 3 that use RabbitMQ to every other environment:

```php
#[ServiceContext]
#[Environment(['test'])] // Symfony; 'testing' in Laravel
public function imageRendererInTests(): ComposableUnit
{
    return ComposableUnit::fromJson(file_get_contents(dirname(__DIR__, 2) . '/config/composable/image-renderer.json'))->withInMemoryTransport();
}
```

`#[Environment]` takes the names the application's framework uses. In an environment that no method lists the unit is
not registered, so its commands have no handler there. List every one that is deployed, such as `staging`:

| Application | Tests | The methods of step 3 |
|---|---|---|
| Symfony | `#[Environment(['test'])]` | `#[Environment(['dev', 'prod'])]` |
| Laravel | `#[Environment(['testing'])]` | `#[Environment(['local', 'production'])]` |
| Ecotone Lite | the name the tests pass as `environment` | the name passed otherwise, `dev` by default |

Add a test to the unit that prints the configuration and compares it with the committed file, so a forgotten
re-print fails the build. The [reference](references/continuing-the-flow.md#keep-the-committed-file-current) has it.

## Rules

### 1. The unit and the application carry the same service name
The name says they belong together. The default name is refused on both sides, and the application refuses a unit of
another service.
- **Expected:** `withServiceName()` receives the same value in the unit and in the application, and the unit has its own `unitName`.
- **Verified by:** `eval:offload-thumbnails`

### 2. Every handler of a unit is asynchronous on one queue and has a name
A unit is reached through queues only, and by names, because a class name does not exist in the other application. A
command handler has a routing key; an event handler has the event's name and an `endpointId`. The queue channel is
registered in the unit.
- **Expected:** each command or event handler of the unit has `#[Asynchronous('<queue>')]` with exactly one queue, that queue is registered in the unit's `extensionObjects` on a shared transport, and commands are named by routing key, not by class.
- **Verified by:** `eval:offload-thumbnails`

### 3. The configuration is printed by the unit and registered in the application
`ecotone:composable:config` prints it, `ComposableUnit::fromJson()` reads it, and the application registers the unit's queue to send to it. A unit never receives a
`ComposableUnit`.
- **Expected:** the answer prints the configuration with `ecotone:composable:config` into a file, and the application returns `ComposableUnit::fromJson(...)` and the channel of the unit's queue from `#[ServiceContext]` methods; nothing writes the JSON by hand.
- **Verified by:** `eval:offload-thumbnails`

### 4. The application changes only where it has to
It keeps its framework, its buses and its other handlers. The moved handler is deleted there, since a command has one
handler in the whole service.
- **Expected:** the application still sends with its ordinary `CommandBus` or `EventBus`, using the routing key, and the handler that moved no longer exists in it.
- **Verified by:** `eval:offload-thumbnails`

### 5. A unit returns its result, and the application decides what follows
Nobody waits for a reply from a unit. The handler returns a value, and an `#[Orchestrator]` in the application names
the step after it. That step is asynchronous on a queue that both register.
- **Expected:** to use a unit's result, the application has an `#[Orchestrator]` returning the unit's handler followed by its own handler; the application's handler is `#[Asynchronous]` on one queue, the unit registers that same queue as a channel, and neither side expects a synchronous reply.
- **Verified by:** `eval:return-result-and-send-command`

### 6. A unit sends the application only commands the application exposed
The application chooses them with `ExposedCommandHandler`, prints them, and the unit receives the file as
`ApplicationCommands`.
- **Expected:** the application returns `ExposedCommandHandler::create('<endpointId>', '<channel>')` from a `#[ServiceContext]` method, its printed configuration is passed to `ApplicationCommands::fromJson()` in the unit's `extensionObjects`, and the unit sends with its `CommandBus` by routing key.
- **Verified by:** `eval:return-result-and-send-command`

## When something refuses to boot

The exception names the handler and every way to fix it, so read it to the end first. The usual causes:

| Message says | Do |
|---|---|
| is not asynchronous, and a unit is reached through queues only | Add `#[Asynchronous('<queue>')]`; code only the unit calls belongs in a plain method |
| no queue channel of that name is registered | Register the channel in the unit's `extensionObjects` |
| is not a queue channel separate applications can share | Use a broker or DBAL channel instead of Symfony Messenger or Laravel Queue |
| `transport-mismatch` | Register the unit's queue in the application with the builder the unit uses |
| has no routing key | Name the command: `#[CommandHandler('image.render_thumbnail')]` |
| `command-duplicate` | Remove the handler from the application, or from the unit and print its configuration again |
| the service name cannot name a service | Set the same `withServiceName()` on both sides |

## Additional resources

- [Continuing the flow](references/continuing-the-flow.md): returning a result, commands from a unit, scheduled work,
  projections, and the test that keeps the committed file current. Load it when the unit does more than handle a
  message to the end.
