---
description: "Sending a distributed command for a tenant to a service that names its tenant header differently"
tags: [ecotone-distribution]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
My **billing** application is built with Ecotone 2.0 and has one database per customer:

```php
#[ServiceContext]
public function tenants(): MultiTenantConfiguration
{
    return MultiTenantConfiguration::create(
        tenantHeaderName: 'tenant',
        tenantToConnectionMapping: ['acme' => 'acme_connection', 'globex' => 'globex_connection'],
    );
}

#[ServiceContext]
public function distribution(): array
{
    return [
        DbalBackedMessageChannelBuilder::create('tickets'),
        DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets'),
    ];
}
```

The other application, `ticket_service`, also has one database per customer, but its tenant header is called `organisation`. It uses the same customer names. It has a distributed command handler with the routing key `ticket.register`.

I need to send `RegisterTicket` (`description`) to `ticket_service` from two places in billing:

1. from a Symfony controller, `POST /customers/{customer}/tickets`, directly with the Distributed Bus,
2. from an existing command handler `invoice.dispute`, which already runs for the current customer (its message has the `tenant` header).

Write both. The ticket must end up with the right customer in `ticket_service`. Don't ask questions.
