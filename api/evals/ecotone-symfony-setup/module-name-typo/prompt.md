---
description: "Diagnosing a misspelled module in a Symfony configuration"
tags: [ecotone-symfony-setup]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I am setting up Ecotone 2.0 in Symfony 7 with Doctrine DBAL and AMQP installed. This is my config/packages/ecotone.yaml.

```yaml
ecotone:
    enabledModulePackageNames: [dbla, amqp]
```

Will the application boot with this file? I need exactly those two integrations plus core. Give the corrected YAML
and explain how to check the allowed names.
