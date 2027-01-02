---
description: "Diagnosing a misspelled module in a Laravel configuration"
tags: [ecotone-laravel-setup]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
In my Laravel 11 application I installed Ecotone 2.0 with DBAL and Redis. I only want those two integrations plus core.
The config/ecotone.php file contains this line.

```php
'enabledModulePackageNames' => ['Dbal', 'redis'],
```

Will this boot? Give the corrected PHP setting and explain where to find the accepted names.
