---
description: "Testing the ecotone:mcp server that answers from a fresh process after a code change"
tags: [framework-testing]
max_turns: 20
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm in the Ecotone framework monorepo (ecotone-dev), in packages/Ecotone. The `ecotone:mcp` console command is an MCP server: it reads one JSON-RPC message per line from standard input and writes one answer per line to standard output. When the application's code changed since the server started, it answers the next `tools/call` from a fresh PHP process, so a handler added after the start shows in the answer. I need PHPUnit tests proving (1) a single `ping` is answered, and (2) after a handler file is added while the server runs, the next `ecotone_flow` answer shows the new handler. Write the test file(s) (full code). Don't ask questions.
