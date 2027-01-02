---
description: "Consumer failure logs for an orders service"
tags: [ecotone-laravel-setup]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
We are setting up an Ecotone 2.0 service in Laravel. Our support team wants to know whether a failed consumer writes the entire order into its log by default. Where would I configure this in Laravel?

In a restricted environment the alert needs the full order in the failure log. Our application already has this method. Show the exact change for that environment and explain what happens if we leave the method alone. Work from the snippet, without changing files.

```php
#[ServiceContext]
public function orders(): ServiceConfiguration
{
    return ServiceConfiguration::createWithDefaults()->withServiceName('orders');
}
```
