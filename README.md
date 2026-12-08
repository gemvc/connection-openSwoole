
![openswoole-connection-pool](https://github.com/user-attachments/assets/8ea19c6c-6411-49ba-80a0-61dcf18c70ae)
# gemvc/connection-openswoole

![PHPStan](https://img.shields.io/badge/PHPStan-Level%209-8E5CF9?style=flat-square&logo=php)
![Unit Tests](https://img.shields.io/badge/Unit%20Tests-100%25-28A745?style=flat-square&logo=phpunit)
![Integration Tests](https://img.shields.io/badge/Integration%20Tests-Passing-28A745?style=flat-square&logo=phpunit)
![Class Coverage](https://img.shields.io/badge/Class%20Coverage-100%25-28A745?style=flat-square&logo=phpunit)

OpenSwoole connection library implementation package for GEMVC framework.

## Package Information

- **Package Name:** `gemvc/connection-openswoole`
- **Namespace:** `Gemvc\Database\Connection\OpenSwoole\`
- **Type:** OpenSwoole connection implementation package
- **Environment:** OpenSwoole (connection pooling)
- **Framework-Specific:** No - This package is framework-agnostic (depends on `connection-contracts`, Hyperf, and PSR packages)
- **Depends On:** `gemvc/connection-contracts: ^2.0`

## Purpose

This package provides OpenSwoole connection implementation for GEMVC framework:

1. **`SwooleConnection`** - Real implementation that creates actual connection pools
   - Creates: Hyperf connection pools - **REAL IMPLEMENTATION**
   - Implements: `ConnectionManagerInterface` (from `connection-contracts` package)
   - Used by: Framework's connection management system
   - **True connection pooling** (not simple caching)
   - **Supports multiple database drivers:**
     - **MySQL** (default, primary) - Optimized with MySQL-specific features
     - **PostgreSQL** - Officially supported through Hyperf's PostgreSQL connector (`hyperf/database-pgsql`)
     - **Other PDO drivers** - Via standard DSN format

2. **`SwooleConnectionAdapter`** - Adapter that wraps Hyperf Connection instances
   - Wraps: Hyperf Connection instances (from connection pool)
   - Implements: `ConnectionInterface` (from `connection-contracts` package)
   - Used by: `SwooleConnection` to wrap Hyperf connections
   - Provides transaction management, `release()` (return to pool), and `discard()` (close & evict broken connections)

It's designed for OpenSwoole environments where connections are shared across requests via connection pooling.

## Features

-  **Real Implementation:** Creates actual connection pools using Hyperf (`SwooleConnection`)
-  **Adapter:** Wraps Hyperf Connection instances for contracts (`SwooleConnectionAdapter`)
-  **True Connection Pooling:** Hyperf-based connection pooling (not simple caching)
-  **Multiple Connections Per Pool:** Supports concurrent connections from the same pool
-  **O(1) Connection Tracking & Discard:** `spl_object_id()` active connection tracking, `releaseConnection($conn, $discard)`, and `flushPools()` on reset/shutdown
-  **Coroutine-Isolated Errors:** Error state stored via `Hyperf\Context\Context` so concurrent coroutines never overwrite each other's errors
-  **Live Pool Metrics:** `getLivePoolMetrics()`, `getPoolStats()`, and `getPoolStatsObject()` (`SwooleConnectionPoolStats` with `currentConnections` / `idleConnections`)
-  **Pool Management:** Min/max connections, idle timeout, health checks
-  **Multi-Driver Support:** MySQL (default), PostgreSQL (`hyperf/database-pgsql`), and other PDO drivers
-  **MySQL Optimizations:** Charset/collation setup, buffered queries, strict SQL mode
-  **Null Safety:** Comprehensive null checks in cleanup methods
-  **Validation:** Connection tracking validation with logging
-  **Memory Leak Prevention:** Multi-layered protection (pool timeout, destructor, size limits)
-  **Concurrency Safe:** No race conditions, coroutine-safe operations
-  **Security:** Input validation, credential masking, error message sanitization
-  Transaction support (begin, commit, rollback)
-  Error handling & connection state tracking
-  Implements `ConnectionManagerInterface` (real implementation) and `ConnectionInterface` (adapter)

## Installation

```bash
composer require gemvc/connection-openswoole:^2.0
```

PostgreSQL support is available out of the box via the package's `hyperf/database-pgsql` dependency.

## Dependencies

### Required
- `php >= 8.2`
- `gemvc/connection-contracts: ^2.0` - For `ConnectionInterface` and `ConnectionManagerInterface`
- `hyperf/db-connection: ^3.0` - For connection pooling
- `hyperf/database-pgsql: ^3.0` - For PostgreSQL connector & connection support
- `hyperf/di: ^3.0` - For dependency injection
- `hyperf/config: ^3.0` - For configuration management
- `hyperf/event: ^3.0` - For event dispatching
- `hyperf/utils: ^3.0` - Hyperf utilities
- `hyperf/serializer: ^3.0` - Hyperf serializer
- `hyperf/codec: ^3.0` - Hyperf codec
- `psr/container: ^2.0` - PSR container interface
- `psr/event-dispatcher: ^1.0` - PSR event dispatcher interface
- `psr/log: ^3.0` - PSR logger interface

### Framework Dependencies (Runtime)
- None - This package only depends on `connection-contracts`, Hyperf, and PSR packages
- Reads environment variables directly from `$_ENV` (no framework helpers needed)

**Note:** This package is framework-agnostic and only depends on `connection-contracts` and Hyperf. The framework should ensure `$_ENV` is populated before using this package.

## Usage

### Using the Real Implementation

#### MySQL (Default)

```php
use Gemvc\Database\Connection\OpenSwoole\SwooleConnection;

// Set environment variables (or use defaults)
$_ENV['DB_DRIVER'] = 'mysql';
$_ENV['DB_HOST'] = 'db';
$_ENV['DB_NAME'] = 'my_database';
$_ENV['DB_USER'] = 'my_user';
$_ENV['DB_PASSWORD'] = 'my_password';
$_ENV['MIN_DB_CONNECTION_POOL'] = '8';
$_ENV['MAX_DB_CONNECTION_POOL'] = '16';

// Get singleton instance (creates connection pool)
$manager = SwooleConnection::getInstance();

// Get connection from pool (real implementation - connection pooling)
$connection = $manager->getConnection();

// Get underlying PDO instance
$pdo = $connection->getConnection();

// Use PDO directly
$stmt = $pdo->prepare("SELECT * FROM users");
$stmt->execute();

// Or use connection interface methods
$connection->beginTransaction();
$connection->commit();

// Release connection back to pool
$manager->releaseConnection($connection);
```

#### PostgreSQL

```php
use Gemvc\Database\Connection\OpenSwoole\SwooleConnection;

// Set environment for PostgreSQL
$_ENV['DB_DRIVER'] = 'pgsql';
$_ENV['DB_HOST'] = 'postgres';
$_ENV['DB_NAME'] = 'my_database';
$_ENV['DB_USER'] = 'my_user';
$_ENV['DB_PASSWORD'] = 'my_password';

// Get connection
$manager = SwooleConnection::getInstance();
$connection = $manager->getConnection();
$pdo = $connection->getConnection();

// Use PostgreSQL connection
$pdo->exec('SELECT * FROM users');
```

### Using the Adapter

```php
use Gemvc\Database\Connection\OpenSwoole\SwooleConnectionAdapter;
use Hyperf\DbConnection\Connection;

// Get Hyperf Connection from pool (or create manually)
$hyperfConnection = $pool->get();

// Wrap in adapter for contracts
$adapter = new SwooleConnectionAdapter($hyperfConnection);

// Now implements ConnectionInterface
$adapter->beginTransaction();
$adapter->commit();
```

## Architecture

This package provides **two components** that work together with `connection-contracts`:

### 1. `SwooleConnection` - Real Implementation

**Creates actual connection pools:**
- Creates: Hyperf connection pools - **REAL IMPLEMENTATION**
- Implements: `ConnectionManagerInterface` (from `connection-contracts` package)
- Manages connection pool lifecycle
- Handles configuration from environment variables
- Returns: `ConnectionInterface` (wrapped Hyperf Connection via `SwooleConnectionAdapter`)
- **True connection pooling** (not simple caching)
- No framework dependencies - reads `$_ENV` directly

**Database Driver Support:**
- **MySQL** (default): Primary driver with optimizations (charset, collation, strict mode)
- **PostgreSQL**: Officially supported via `hyperf/database-pgsql` (`PostgresConnector` and `PostgreSqlConnection`)
- **Other PDO drivers**: Via standard DSN format

**Configuration Methods:**
1. **Environment Variables** (default): Reads from `$_ENV`

**Environment Variables:**
- `DB_DRIVER` - Database driver (default: `mysql`, supports: `mysql`, `pgsql`, etc.)
- `DB_HOST` - Database host (default: `db` in Swoole, `localhost` in CLI)
- `DB_HOST_CLI_DEV` - Database host for CLI context (default: `localhost`)
- `DB_PORT` - Database port (default: `5432` for `pgsql`, `3306` otherwise)
- `DB_NAME` - Database name (default: `gemvc_db`)
- `DB_USER` - Database username (default: `postgres` for `pgsql`, `root` otherwise)
- `DB_PASSWORD` - Database password (default: empty)
- `DB_CHARSET` - Database charset (default: `utf8` for `pgsql`, `utf8mb4` otherwise)
- `DB_COLLATION` - Database collation (default: `''` for `pgsql`, `utf8mb4_unicode_ci` otherwise)
- `MIN_DB_CONNECTION_POOL` - Minimum pool size (default: `8`)
- `MAX_DB_CONNECTION_POOL` - Maximum pool size (default: `16`)
- `DB_CONNECTION_TIME_OUT` - Connection timeout in seconds (default: `10.0`)
- `DB_WAIT_TIMEOUT` - Pool wait timeout in seconds (default: `2.0`; falls back to `DB_CONNECTION_EXPIRE_TIME` and legacy `DB_CONNECTION_EXPIER_TIME`)
- `DB_HEARTBEAT` - Heartbeat interval (default: `-1`, disabled)
- `DB_CONNECTION_MAX_AGE` - Max idle time in seconds (default: `60.0`)
- `APP_ENV` - Application environment (optional, used for dev logging)

**Pool Release & Live Metrics (v2.0+):**
- `releaseConnection(ConnectionInterface $connection, bool $discard = false): void` — returns healthy connections back to the pool (`$discard = false`) or closes and evicts broken connections (`$discard = true`, preventing pool slot leaks)
- `getLivePoolMetrics(string $poolName = 'default'): array` — exposes live Hyperf pool metrics (`currentConnections`, `idleConnections`, etc.)
- `getPoolStatsObject(): SwooleConnectionPoolStats` — returns a typed stats object alongside `getPoolStats(): array`
- `flushPools(): void` — flushes idle pools on `resetInstance()` / `__destruct()`

### 2. `SwooleConnectionAdapter` - Adapter

**Wraps existing Hyperf Connection instances:**
- Wraps: Hyperf Connection instances (from connection pool)
- Implements: `ConnectionInterface` (from `connection-contracts` package)
- Provides transaction management (on Connection, not Manager)
- Implements `release(): void` (return healthy connection to pool) and `discard(): void` (close and evict broken connection)
- Error handling and state tracking
- Used by: `SwooleConnection` to wrap Hyperf connections

### Complete Flow

```
Application/Framework:
  SwooleConnection::getInstance()
    └─> Returns: SwooleConnection (singleton)
        └─> getConnection() gets from: Hyperf Pool → Connection  ← REAL IMPLEMENTATION (POOLING)
            └─> Wraps Hyperf Connection with: SwooleConnectionAdapter
                └─> Returns: ConnectionInterface

Package Structure:
  SwooleConnection (ConnectionManagerInterface)
    └─> Uses: Hyperf PoolFactory → Pool → Connection
    └─> Wraps with: SwooleConnectionAdapter
        └─> Returns: ConnectionInterface

Contracts Package:
  ConnectionManagerInterface (from connection-contracts)
    └─> Implemented by: SwooleConnection
    └─> Returns: ConnectionInterface (from connection-contracts)
```

### Integration with connection-contracts

- **`SwooleConnection`** implements `ConnectionManagerInterface` (from contracts)
- **`SwooleConnectionAdapter`** implements `ConnectionInterface` (from contracts)
- **Result:** Complete implementation of connection contracts, framework-agnostic

## Documentation

- **[RELEASE_NOTES.md](RELEASE_NOTES.md)** - Release history (v2.0.1, v2.0.0, v1.2.0)
- **[CODE_REVIEW.md](CODE_REVIEW.md)** - Historical v1.2.0 code review and architecture explanation
- **[ASSESSMENT.md](ASSESSMENT.md)** - Historical v1.2.0 library assessment and quality analysis
- **[PERFORMANCE_REPORT.md](PERFORMANCE_REPORT.md)** - Historical v1.2.0 performance benchmarks and metrics

## Improvements (v2.0.0 – v2.0.1)

-  **`connection-contracts: ^2.0` (Breaking in v2.0.0)** - Updated `releaseConnection(ConnectionInterface $connection, bool $discard = false): void` and `ConnectionInterface::release(): void`
-  **O(1) Connection Tracking** - `spl_object_id()` map replaces linear array scanning
-  **Broken Connection Discard & Slot Leak Prevention** - `SwooleConnectionAdapter::discard()` and `getActiveConnection()` prevent pool slot leaks
-  **Coroutine-Safe Error State** - Error state isolated per coroutine via `Hyperf\Context\Context`
-  **Live Pool Metrics & Idle Pool Flushing** - `getLivePoolMetrics()`, `getPoolStatsObject()`, and `flushPools()`
-  **Driver-Aware Defaults** - Proper PostgreSQL (`pgsql`) port/user/charset/collation defaults and `DB_WAIT_TIMEOUT` / `DB_CONNECTION_EXPIRE_TIME`
-  **Security** - Input validation, credential masking, error sanitization via `SwooleConnectionSecurity`
-  **Code Quality** - PHPStan Level 9 passes, all tests passing

## Testing

### Running Tests

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse --level 9
```

### Test Results

-  **274 tests** across unit, integration, performance, and security suites
-  **PHPStan Level 9** passes (no errors)
-  **Performance & Security tests** included and passing

### Test Suites

#### Unit Tests (219 tests)
- **SwooleConnectionTest** - Unit tests for `SwooleConnection` (isolated testing with mocks)
- **SwooleConnectionAdapterTest** - Unit tests for `SwooleConnectionAdapter`
- **SwooleErrorLogLoggerTest** - Unit tests for `SwooleErrorLogLogger`
- **SwooleEnvDetectTest** - Unit tests for `SwooleEnvDetect`
- **SwooleConnectionSecurityTest** - Unit tests for `SwooleConnectionSecurity`
- **DatabaseConfigTest** - Unit tests for `DatabaseConfig`
- **PoolConfigTest** - Unit tests for `PoolConfig`
- **SwooleConnectionPoolStatsTest** - Unit tests for `SwooleConnectionPoolStats`

#### Integration Tests (27 tests)
- **SwooleConnectionIntegrationTest** - Integration tests for component interactions (14 tests)
  - Complete initialization flow
  - Singleton behavior
  - Connection lifecycle
  - Multiple connections and pools
  - Error handling scenarios
  - Reset and cleanup
  - Pool statistics
  
- **SwooleConnectionUsageIntegrationTest** - Integration tests demonstrating real-world usage patterns (13 tests)
  - Service class integration
  - Repository pattern usage
  - Dependency injection patterns
  - Transaction handling
  - Error handling strategies
  - Resource cleanup patterns
  - Multiple pool usage

#### Performance Tests (10 tests)
- **SwooleConnectionPerformanceTest** - Performance benchmarks and metrics (10 tests)
  - Singleton initialization performance
  - Connection acquisition/release performance
  - Multiple connection handling
  - Memory usage analysis
  - Concurrent operations throughput
  - Pool statistics retrieval performance
  - Full lifecycle performance
  - See [PERFORMANCE_REPORT.md](PERFORMANCE_REPORT.md) for detailed results

#### Security Tests (12 tests)
- **SwooleConnectionSecurityTest** - Security tests for `SwooleConnection` (12 tests)
  - Credential protection (passwords not logged)
  - Input validation (pool name validation)
  - DSN injection prevention
  - Error message sanitization
  - Environment variable sanitization
  - Connection pool exhaustion protection
  - Timeout protection
  - Information disclosure prevention
  - Resource cleanup verification

### Generating Coverage Report

```bash
# Generate HTML coverage report
vendor/bin/phpunit --coverage-html coverage-report --coverage-filter src

# View text coverage summary
vendor/bin/phpunit --coverage-text --coverage-filter src
```

The HTML report will be generated in the `coverage-report/` directory.

## License

MIT

---

## Made with ❤️ by Ali Khorsandfard

This package is part of the [GEMVC Repository](https://github.com/gemvc) framework ecosystem.

[GEMVC is PHP framework built for Microservice.](https://www.gemvc.de)

