![openswoole-connection-pool](https://github.com/user-attachments/assets/ae70a302-5ee0-4a1c-a981-23e3ee42b2f2)

# Release Notes

## v2.0.1

### Fixed & Improved

- **Pool slot leak prevention** — Calls `getActiveConnection()` and properly discards broken connections so pool slots are never leaked on connection errors.
- **Idle pool flushing** — Flushes idle pools cleanly via `flushPools()` on `resetInstance()` and `__destruct()`.
- **PostgreSQL & environment defaults** — Fixed driver-aware defaults in `SwooleEnvDetect` for `pgsql` (`DB_PORT=5432`, `DB_USER=postgres`, `DB_CHARSET=utf8`, `DB_COLLATION=''`) and prioritized `DB_WAIT_TIMEOUT` → `DB_CONNECTION_EXPIRE_TIME` → legacy `DB_CONNECTION_EXPIER_TIME`.
- **Live pool statistics** — Exposed live Hyperf pool metrics via `SwooleConnection::getLivePoolMetrics()` and `SwooleConnectionPoolStats` (`currentConnections`, `idleConnections`).

---

## v2.0.0

### Breaking Changes

- **Migrated to `gemvc/connection-contracts: ^2.0`**
- **`SwooleConnection::releaseConnection(ConnectionInterface $connection, bool $discard = false): void`** — Returns healthy connections back to the Hyperf pool (`$discard = false`) or closes and evicts broken connections (`$discard = true`).
- **`SwooleConnectionAdapter::release(): void` & `discard(): void`** — Explicit contract release and broken-connection discard support.

### Improved

- **O(1) connection tracking** — Replaced linear array lookup with `spl_object_id()`-keyed active connection tracking.
- **Coroutine-safe error state** — Isolated manager error state per coroutine via `Hyperf\Context\Context`.

### Requirements & Installation

```bash
composer require gemvc/connection-openswoole:^2.0
```

- PHP >= 8.2
- `gemvc/connection-contracts: ^2.0`
- Hyperf packages (`db-connection`, `database-pgsql`, `di`, `config`, `event`, `utils`, `serializer`, `codec` `^3.0`)
- PSR standards (`psr/container: ^2.0`, `psr/event-dispatcher: ^1.0`, `psr/log: ^3.0`)
- **Quality:** PHPStan Level 9 (zero errors), 274 tests across unit, integration, performance, and security suites.

---

## v1.2.0 — PostgreSQL Support Release (2026-07-15)

- Added official PostgreSQL (`DB_DRIVER=pgsql`) support via `hyperf/database-pgsql`.
- Dedicated `SwooleConnectionSecurity` for pool name validation, credential masking, and DSN injection prevention.
- Maintained backward compatibility with `gemvc/connection-contracts: ^1.0`.

---

## Made with ❤️ by Ali Khorsandfard

This package is part of the [GEMVC Repository](https://github.com/gemvc) framework ecosystem.

[GEMVC is PHP framework built for Microservice.](https://www.gemvc.de)
