---
type: llm
---
PASS if the answer says bootstrap refuses the unknown name `dbla`, corrects it to `dbal` and keeps `amqp` in
`enabledModulePackageNames`, and points to the reported list of valid names or ModulePackageList. Equivalent
YAML using constants is fine. FAIL if the answer says Ecotone silently skips the name or loads all installed packages.
