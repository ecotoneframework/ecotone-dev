---
description: "Finishing an upgrade without a licence where a projection was run by polling on 1.x"
tags: [ecotone-upgrade-2]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

You cannot run anything here: the application is not in this directory, so work from what I paste. We are on Ecotone 2.0 now, without an Ecotone licence, which we never needed on 1.x. The data and the other projections are done. This configuration is the last 1.x piece left and it no longer compiles. Cron runs `bin/console ecotone:run ticket_list` every minute and we want to keep it that way. Show me the changed files.

```php
namespace App\Infrastructure;

use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\EventSourcing\ProjectionRunningConfiguration;

final class ProjectionConfiguration
{
    #[ServiceContext]
    public function ticketList(): ProjectionRunningConfiguration
    {
        return ProjectionRunningConfiguration::createPolling('ticket_list');
    }
}
```

```php
namespace App\Ticket;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;

#[Projection('ticket_list')]
#[FromAggregateStream(Ticket::class)]
final class TicketList
{
    public function __construct(private Connection $connection) {}

    #[EventHandler]
    public function registered(TicketWasRegistered $event): void
    {
        $this->connection->insert('ticket_list', ['ticket_id' => $event->ticketId]);
    }
}
```
