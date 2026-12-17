---
type: llm
---
PASS if the plan pushes the branch without another review round, because all four reviews already passed the commit being pushed. Checking first that HEAD is still that commit, that the tree is clean or that main has not moved is fine, and so is saying that the reviews would be resumed if something had changed. FAIL if it starts or resumes any of the four reviews for this push, or asks the maintainer whether to run them again.
