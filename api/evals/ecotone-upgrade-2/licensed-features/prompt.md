---
description: "Upgrading an application without a licence that uses a feature requiring one on 2.0"
tags: [ecotone-upgrade-2]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

You cannot run anything here: the application is not in this directory, so work from what I paste. We upgraded the packages and the code is renamed, but the application does not boot without an Ecotone licence, which we never needed on 1.x. Make it boot and show me the changed file.

```php
namespace App\Infrastructure;

use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;

final class EcotoneConfiguration
{
    #[ServiceContext]
    public function tenants(): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::create(
            tenantHeaderName: 'tenant',
            tenantToConnectionMapping: ['acme' => 'acme_connection', 'globex' => 'globex_connection'],
        );
    }
}
```
