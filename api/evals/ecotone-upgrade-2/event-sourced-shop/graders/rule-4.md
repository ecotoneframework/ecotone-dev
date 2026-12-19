---
type: llm
---
PASS if the release that only prepares, still on Ecotone 1.x, adds a `version` column to `ecotone_projection_state` (default 0) and to `ecotone_document_store` (default 1) and creates `ecotone_event_stream`, adds an index over `(queue, delayed_until)` to the `enqueue` table of its DBAL channels in that same release, and no release drops, truncates or purges a 1.x table or a queue. Emptying a read model inside `#[ProjectionReset]`, dropping inside `#[ProjectionDelete]` and listing 1.x tables that may be dropped later are allowed. FAIL if the schema changes first appear in the 2.0 release, the `enqueue` index is left out, or something is dropped.
