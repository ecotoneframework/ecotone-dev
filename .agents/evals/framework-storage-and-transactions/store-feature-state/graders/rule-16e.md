---
type: llm
---
PASS if the store obtains its database connection from a connection factory at the moment it uses it (for example `CachedConnectionFactory::createContext()->getDbalConnection()` inside the method, or an equivalent per-call resolution), takes the factory and not a `Connection` as its dependency, opens no connection of its own, and the module registers or names the connection it is given through `ConnectionUsedByEcotone` (`registerIn()`, `compileIn()` or `declareIn()`). FAIL if the store holds a `Doctrine\DBAL\Connection` or `DbalContext` in a property (constructor-injected or lazily cached), or builds one with `DriverManager::getConnection()`, or if the module registers the connection factory without `ConnectionUsedByEcotone`.
