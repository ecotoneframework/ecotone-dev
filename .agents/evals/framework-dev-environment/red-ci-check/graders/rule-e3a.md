---
type: llm
---
PASS if the answer, for the test that fails in CI but passes locally, goes beyond that one test: it says to look for the same cause in other tests or in the framework code those tests share (for example sibling tests with the same timing assumption, or the consumer or channel code under them) and to fix the cause where it lives and the other occurrences in the same change. FAIL if it treats the failing test as an isolated case and proposes only to fix or adjust that single test.
