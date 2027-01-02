---
description: "Consumer failure logs for an orders service"
tags: [ecotone-upgrade-2]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

We have finished releases 1 and 2 and are preparing release 3 of our Ecotone 1.x to 2.0 upgrade. A support alert reads the payload key in the log context when a consumer fails. What will happen to that alert after the upgrade?

In a restricted environment the alert needs the full order in the failure log. Our application already has this method. Show the exact change for that environment and explain what happens if we leave the method alone. Work from the snippet, without changing files.

```php
#[ServiceContext]
public function orders(): ServiceConfiguration
{
    return ServiceConfiguration::createWithDefaults()->withServiceName('orders');
}
```
