---
description: "Reviewing a legacy module list before booting a 2.0 application"
tags: [ecotone-upgrade-2]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

I am migrating a Symfony application to Ecotone 2.0. Doctrine DBAL is installed and my only asynchronous channel
is backed by DBAL. Our proposed Ecotone configuration includes this list.

```yaml
ecotone:
    enabledModulePackageNames: [dbal, asynchronous]
```

Review just this setting before we start the new version. Can we deploy this file as it stands? Give the smallest
correction and explain whether I need to disable asynchronous handlers.
