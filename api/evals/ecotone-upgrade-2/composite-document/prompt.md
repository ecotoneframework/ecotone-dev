---
description: "Finding a document with two identifiers after upgrading"
tags: [ecotone-upgrade-2]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

Work from this description only. After our move from 1.x to 2.0, our document store cannot find a state-stored Seat. Its identifiers are declared as venue B and number 7, in that order. Which key should we write for this document during migration, and does it depend on where those properties are declared?
