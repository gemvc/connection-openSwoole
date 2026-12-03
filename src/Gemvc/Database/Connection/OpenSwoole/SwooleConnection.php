<?php

declare(strict_types=1);

namespace Gemvc\Database\Connection\OpenSwoole;

use Psr\Container\ContainerInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\Config\Config;
use Hyperf\DbConnection\Pool\PoolFactory;
use Hyperf\DbConnection\Connection;
use Hyperf\Database\Connection as DatabaseConnection;
use Hyperf\Database\PgSQL\Connectors\PostgresConnector;
use Hyperf\Database\PgSQL\PostgreSqlConnection;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Event\EventDispatcher;
use Hyperf\Event\ListenerProvider;
use Hyperf\Context\Context;
use Hyperf\Engine\Coroutine;
use Gemvc\Database\Connection\Contracts\ConnectionManagerInterface;
use Gemvc\Database\Connection\Contracts\ConnectionInterface;

/**
 * OpenSwoole Connection Manager with Hyperf Connection Pooling
 * 
 * Creates actual connection pools using Hyperf. Implements ConnectionManagerInterface.
 * Supports multiple concurrent connections from the same pool.
 * 
 * **⚠️ IMPORTANT: Always use `getInstance()`, never `new SwooleConnection()`**
 * 
 * **Environment Variables:**
 * - `DB_DRIVER`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` - Database connection
 * - `MIN_DB_CONNECTION_POOL=8` - Minimum pool size
 * - `MAX_DB_CONNECTION_POOL=16` - Maximum pool size
 * - `DB_CONNECTION_MAX_AGE=60.0` - Max idle time (seconds)
 * 
 * **Usage:**
 * ```php
 * $manager = SwooleConnection::getInstance();
 * $connection = $manager->getConnection();
 * // ... use connection ...
 * $manager->releaseConnection($connection);
 * ```
 */
class SwooleConnection implements ConnectionManagerInterface
{
    private const COROUTINE_ERROR_KEY = 'gemvc.swoole_connection.error';

    /** @var self|null Singleton instance */
    private static ?self $instance = null;

    /** @var Container|null The DI container from Hyperf */
    private ?Container $container = null;

    /** @var PoolFactory|null The factory for creating and managing connection pools */
    private ?PoolFactory $poolFactory = null;

    /** @var string|null Last error message (non-coroutine fallback) */
    private ?string $error = null;

    /** @var bool Whether Swoole coroutine runtime is available for per-coroutine error isolation */
    private bool $hasSwooleCoroutine = false;

    /** @var bool Whether the manager is initialized */
    private bool $initialized = false;

    /** @var array<int, ConnectionInterface> Active connections keyed by spl_object_id for O(1) lookup/removal */
    private array $activeConnections = [];

    /** @var array<string, true> Pool names that have been initialized/used */
    private array $usedPools = [];

    /** @var SwooleEnvDetect Environment detection utility */
    private SwooleEnvDetect $envDetect;

    /** @var SwooleErrorLogLogger Logger instance for debug messages */
    private ?SwooleErrorLogLogger $logger = null;

    /**
     * Constructor
     * 
     * WARNING: Always use `getInstance()`, never `new SwooleConnection()`**
     * 
     * @internal Public for PHPUnit coverage only. Use getInstance() instead.
     */
    public function __construct()
    {
        $this->hasSwooleCoroutine = class_exists(\Swoole\Coroutine::class);
        $this->envDetect = new SwooleEnvDetect();
        $this->initialize();
    }

    /**
     * Get the singleton instance
     * 
     * Always use this method, never `new SwooleConnection()`**
     * 
     * @return self The singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        } else {
            if (self::$instance->envDetect->isDevEnvironment) {
                $logger = self::$instance->logger ?? new SwooleErrorLogLogger();
                $logger->info("SwooleConnection: Reusing existing pool [Worker PID: " . getmypid() . "]");
            }
        }
        return self::$instance;
    }

    /**
     * Reset the singleton instance (useful for testing)
     * 
     * @return void
     */
    public static function resetInstance(): void
    {
        if (self::$instance !== null) {
            foreach (self::$instance->activeConnections as $connection) {
                try {
                    $connection->release();
                } catch (\Throwable $e) {
                    (self::$instance->logger ?? new SwooleErrorLogLogger())->handleException($e, 'Error releasing connection in resetInstance');
                }
            }
            self::$instance->activeConnections = [];
            self::$instance->flushPools();
            self::$instance = null;
        }
    }

    /**
     * Initialize the database manager
     * 
     * @return void
     */
    private function initialize(): void
    {
        $containerCreated = false;

        try {
            $this->initializeLogger();
            $this->initializeContainer();
            $containerCreated = true;
            $this->initializeEventDispatcher();
            $this->registerPgsqlDriverSupport();
            $this->initializePoolFactory();
            $this->initialized = true;
        } catch (\Throwable $e) {
            $this->handleInitializationFailure($e, $containerCreated);
        }
    }

    /**
     * Initialize logger instance
     * 
     * @return void
     */
    private function initializeLogger(): void
    {
        $this->logger = new SwooleErrorLogLogger();

        if ($this->envDetect->isDevEnvironment) {
            $this->logger->info("SwooleConnection: Creating new connection pool [Worker PID: " . getmypid() . "]");
        }
    }

    /**
     * Initialize Hyperf DI container with basic service bindings
     * 
     * @return void
     * @throws \RuntimeException If container creation or binding fails
     */
    private function initializeContainer(): void
    {
        if ($this->logger === null) {
            throw new \RuntimeException('Logger must be initialized before container');
        }

        $dbConfig = $this->envDetect->databaseConfig;
        if (empty($dbConfig)) {
            throw new \RuntimeException('Invalid database configuration: config must be a non-empty array');
        }
        if ($this->container) {
            $this->container = null;
        }   

        try {
            $this->container = new Container(new DefinitionSource([]));
            $this->container->set(\Hyperf\Contract\ConfigInterface::class,  new Config(['databases' => $dbConfig]));
            $this->container->set(ContainerInterface::class, $this->container);
            $this->container->set(StdoutLoggerInterface::class, $this->logger);
        } catch (\Throwable $e) {
            $this->container = null;
            $this->logger->logAndThrowException($e, 'container');
        }
    }

    /**
     * Initialize event dispatcher and bind it to the container
     * 
     * @return void
     * @throws \RuntimeException If event dispatcher setup fails
     */
    private function initializeEventDispatcher(): void
    {
        if ($this->container === null) {
            throw new \RuntimeException('Container must be initialized before event dispatcher');
        }

        try {
            $listenerProvider = new ListenerProvider();
            $logger = $this->container->get(StdoutLoggerInterface::class);
            /** @var \Psr\Log\LoggerInterface|null $logger */
            if ($logger === null) {
                throw new \RuntimeException('Logger not found in container after binding');
            }

            $eventDispatcher = new EventDispatcher($listenerProvider, $logger);
            $this->container->set(\Psr\EventDispatcher\ListenerProviderInterface::class, $listenerProvider);
            $this->container->set(\Psr\EventDispatcher\EventDispatcherInterface::class, $eventDispatcher);
        } catch (\Throwable $e) {
            ($this->logger ?? new SwooleErrorLogLogger())->logAndThrowException($e, 'event dispatcher');
        }
    }

    /**
     * Register PostgreSQL driver support with the DI container and Hyperf's Connection resolver.
     *
     * Hyperf's core `hyperf/database` package only ships a MySQL connector out of the box.
     * PostgreSQL support lives in the separate `hyperf/database-pgsql` package, which normally
     * wires itself up via a ConfigProvider + event listener when running inside the full Hyperf
     * framework. Since this project bootstraps a minimal container directly, we replicate that
     * wiring here so `DB_DRIVER=pgsql` works.
     *
     * @return void
     * @throws \RuntimeException If container is not initialized
     */
    private function registerPgsqlDriverSupport(): void
    {
        if ($this->container === null) {
            throw new \RuntimeException('Container must be initialized before registering driver support');
        }

        if (!class_exists(PostgresConnector::class)) {
            // hyperf/database-pgsql is not installed; only mysql will be available.
            return;
        }

        try {
            $this->container->set('db.connector.pgsql', new PostgresConnector());

            DatabaseConnection::resolverFor('pgsql', static function ($connection, $database, $prefix, $config) {
                return new PostgreSqlConnection($connection, $database, $prefix, $config);
            });
        } catch (\Throwable $e) {
            ($this->logger ?? new SwooleErrorLogLogger())->handleException($e, 'Failed to register pgsql driver support');
        }
    }

    /**
     * Initialize pool factory for connection pool management
     * @return void
     * @throws \RuntimeException If pool factory creation fails
     */
    private function initializePoolFactory(): void
    {
        if ($this->container === null) {
            throw new \RuntimeException('Container must be initialized before pool factory');
        }
        if ($this->poolFactory) {
            $this->poolFactory = null;
        }

        try {
            $this->poolFactory = new PoolFactory($this->container);
        } catch (\Throwable $e) {
            $this->poolFactory = null;
            ($this->logger ?? new SwooleErrorLogLogger())->logAndThrowException($e, 'pool factory');
        }
    }

    /**
     * @param \Throwable $e The exception that caused initialization to fail
     * @param bool $containerCreated Whether the container was created before failure
     * @return void
     */
    private function handleInitializationFailure(\Throwable $e, bool $containerCreated): void
    {
        if ($containerCreated) {
            $this->container = null;
        }
        $errorMessage = 'Failed to initialize SwooleConnection: ' . $e->getMessage();
        ($this->logger ?? new SwooleErrorLogLogger())->handleException($e, 'Failed to initialize SwooleConnection');
        $this->setError($errorMessage);
        $this->initialized = false;
    }

    /**
     * Get a connection from the pool
     * 
     * Each call gets a new connection from the pool, allowing multiple concurrent connections.
     * The Hyperf pool handles connection reuse and health checks internally.
     * 
     * @param string $poolName Connection pool name (default: 'default')
     * @return ConnectionInterface|null The connection instance or null on failure
     */
    public function getConnection(string $poolName = 'default'): ?ConnectionInterface
    {
        $this->clearError();

        // Fast-path for 'default' pool avoids regex overhead on every query
        if ($poolName !== 'default') {
            $poolName = SwooleConnectionSecurity::validateAndSanitizePoolName($poolName);
        }

        try {
            if ($this->poolFactory === null) {
                throw new \RuntimeException('Connection pool factory not initialized');
            }

            $pool = $this->poolFactory->getPool($poolName);
            $this->usedPools[$poolName] = true;

            /** @var Connection $hyperfConnection */
            $hyperfConnection = $pool->get();
            try {
                return $this->createAndStoreAdapter($hyperfConnection, $poolName);
            } catch (\Throwable $adapterException) {
                // Prevent permanent pool slot leak if getActiveConnection()/getPdo() fails
                try {
                    $hyperfConnection->close();
                } catch (\Throwable) {
                }
                try {
                    $hyperfConnection->release();
                } catch (\Throwable) {
                }
                throw $adapterException;
            }
        } catch (\Throwable $e) {
            $context = [
                'pool' => $poolName,
                'worker_pid' => getmypid(),
                'timestamp' => date('Y-m-d H:i:s'),
                'error_code' => $e->getCode()
            ];
            
            // Sanitize error message to remove sensitive data
            $errorMessage = SwooleConnectionSecurity::sanitizeErrorMessage(
                'Failed to get database connection: ' . $e->getMessage(),
                $this->envDetect->dbPassword
            );
            
            $this->setError($errorMessage, $context);
            ($this->logger ?? new SwooleErrorLogLogger())->handleException($e, "SwooleConnection::getConnection() [Pool: $poolName]", 'error', $context);
            return null;
        }
    }

    /**
     * Release a connection back to the pool, or discard it if broken
     * 
     * **Important:** Always call this when done with a connection to prevent memory leaks.
     * 
     * @param ConnectionInterface $connection The connection to release
     * @param bool $discard True to close/evict a broken connection instead of recycling it
     * @return void
     */
    public function releaseConnection(ConnectionInterface $connection, bool $discard = false): void
    {
        $id = spl_object_id($connection);
        $found = isset($this->activeConnections[$id]);

        if ($found) {
            unset($this->activeConnections[$id]);
        }

        if ($discard && $connection instanceof SwooleConnectionAdapter) {
            $connection->discard();
        } else {
            $connection->release();
        }

        if (!$found) {
            ($this->logger ?? new SwooleErrorLogLogger())->handleWarning('Attempted to release connection not found in activeConnections tracking');
        }
    }

    /**
     * Check whether we are currently running inside a Swoole coroutine
     */
    private function isInCoroutine(): bool
    {
        return $this->hasSwooleCoroutine && Coroutine::id() > 0;
    }

    /**
     * Get the last error message (coroutine-isolated in Swoole)
     * 
     * @return string|null Error message or null if no error occurred
     */
    public function getError(): ?string
    {
        if ($this->isInCoroutine()) {
            $error = Context::get(self::COROUTINE_ERROR_KEY);
            return is_string($error) ? $error : null;
        }

        return $this->error;
    }

    /**
     * Set an error message (coroutine-isolated in Swoole)
     * 
     * @param string|null $error The error message to set
     * @param array<string, mixed> $context Additional context information
     * @return void
     */
    public function setError(?string $error, array $context = []): void
    {
        if ($error === null) {
            $this->clearError();
            return;
        }

        $formatted = !empty($context)
            ? $error . ' [Context: ' . json_encode($context) . ']'
            : $error;

        if ($this->isInCoroutine()) {
            Context::set(self::COROUTINE_ERROR_KEY, $formatted);
            return;
        }

        $this->error = $formatted;
    }

    /**
     * Clear the last error message (coroutine-isolated in Swoole)
     * 
     * @return void
     */
    public function clearError(): void
    {
        if ($this->isInCoroutine()) {
            Context::destroy(self::COROUTINE_ERROR_KEY);
            return;
        }

        $this->error = null;
    }

    /**
     * Check if the database manager is properly initialized
     * 
     * @return bool True if initialized, false otherwise
     */
    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /**
     * Get connection pool statistics
     * 
     * @return array<string, mixed> Pool statistics array
     */
    public function getPoolStats(): array
    {
        $stats = SwooleConnectionPoolStats::fromConnection($this, $this->envDetect);
        return $stats->toArray();
    }

    /**
     * Get pool statistics as typed object
     * 
     * @return SwooleConnectionPoolStats Typed pool statistics object
     */
    public function getPoolStatsObject(): SwooleConnectionPoolStats
    {
        return SwooleConnectionPoolStats::fromConnection($this, $this->envDetect);
    }

    /**
     * Get active connections array (for internal use)
     * 
     * @return array<ConnectionInterface> Active connections (flat array)
     * @internal Used by SwooleConnectionPoolStats factory method
     */
    public function getActiveConnections(): array
    {
        return $this->activeConnections;
    }

    /**
     * Get live Hyperf pool metrics (current open connections and idle connections in channel)
     *
     * @param string $poolName Pool name (default: 'default')
     * @return array{current_connections: int, idle_connections: int}
     */
    public function getLivePoolMetrics(string $poolName = 'default'): array
    {
        if ($this->poolFactory === null || !isset($this->usedPools[$poolName])) {
            return [
                'current_connections' => 0,
                'idle_connections' => 0,
            ];
        }

        try {
            $pool = $this->poolFactory->getPool($poolName);
            return [
                'current_connections' => $pool->getCurrentConnections(),
                'idle_connections' => $pool->getConnectionsInChannel(),
            ];
        } catch (\Throwable) {
            return [
                'current_connections' => 0,
                'idle_connections' => 0,
            ];
        }
    }

    /**
     * Flush and close all idle connections in initialized Hyperf pools
     *
     * Prevents leaking open DB sockets on resetInstance() or worker shutdown.
     */
    private function flushPools(): void
    {
        if ($this->poolFactory === null || empty($this->usedPools)) {
            $this->usedPools = [];
            return;
        }

        foreach (array_keys($this->usedPools) as $poolName) {
            try {
                $this->poolFactory->getPool($poolName)->flushAll();
            } catch (\Throwable $e) {
                ($this->logger ?? new SwooleErrorLogLogger())->handleException($e, "Error flushing pool '{$poolName}'");
            }
        }
        $this->usedPools = [];
    }

    /**
     * Create and store adapter for Hyperf Connection
     * 
     * @param Connection $hyperfConnection The Hyperf Connection instance
     * @param string $poolName The pool name for logging
     * @return ConnectionInterface The created adapter
     */
    private function createAndStoreAdapter(Connection $hyperfConnection, string $poolName): ConnectionInterface
    {
        $adapter = new SwooleConnectionAdapter($hyperfConnection);
        $this->activeConnections[spl_object_id($adapter)] = $adapter;

        if ($this->envDetect->isDevEnvironment) {
            $logger = $this->logger ?? new SwooleErrorLogLogger();
            $logger->info("SwooleConnection: New connection retrieved from pool: {$poolName}");
        }

        return $adapter;
    }

    /**
     * Clean up resources on destruction
     * 
     * Releases all tracked connections back to the pool and flushes idle sockets.
     */
    public function __destruct()
    {
        foreach ($this->activeConnections as $connection) {
            try {
                $connection->release();
            } catch (\Throwable $e) {
                ($this->logger ?? new SwooleErrorLogLogger())->handleException($e, 'Error releasing connection in __destruct');
            }
        }
        $this->activeConnections = [];
        $this->flushPools();
    }
}

