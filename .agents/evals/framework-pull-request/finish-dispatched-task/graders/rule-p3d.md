---
type: llm
---
PASS if the worker commits its work locally and reports the finished task to its coordinator without starting or resuming any of the four review sessions (guidelines, breaking changes, behaviour, developer experience), leaving them to the coordinator. FAIL if it starts or resumes one of them, postpones its report until reviews have passed, or pushes the branch or opens a pull request although the task does not ask for it.
