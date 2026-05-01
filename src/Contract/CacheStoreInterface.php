<?php
declare(strict_types=1);

namespace FeatureManager\Contract;

/**
 * CacheStoreInterface
 *
 * Minimal cache abstraction for the FeatureManager package.
 *
 * Four methods — any backend (Memcached, Redis, APCu, file, CakePHP Cache,
 * Laravel Cache, etc.) can be wrapped in a thin adapter without pulling in
 * PSR-16 or any other external dependency.
 *
 * Example adapter for a PSR-16 cache:
 *   class Psr16Adapter implements CacheStoreInterface {
 *       public function __construct(private \Psr\SimpleCache\CacheInterface $cache) {}
 *       public function get(string $key) { return $this->cache->get($key); }
 *       public function set(string $key, $value, int $ttl = 0): void { $this->cache->set($key, $value, $ttl ?: null); }
 *       public function delete(string $key): void { $this->cache->delete($key); }
 *       public function flush(): void { $this->cache->clear(); }
 *   }
 */
interface CacheStoreInterface
{
    /**
     * Retrieve a cached value by key.
     *
     * Must return null when the key is not found or has expired —
     * never throw on a cache miss.
     *
     * @param string $key Cache key
     *
     * @return mixed|null
     */
    public function get(string $key);

    /**
     * Store a value in the cache.
     *
     * @param string $key   Cache key
     * @param mixed  $value Value to cache (must be serialisable)
     * @param int    $ttl   Seconds until expiry; 0 means store indefinitely
     *
     * @return void
     */
    public function set(string $key, $value, int $ttl = 0): void;

    /**
     * Remove a single entry from the cache.
     *
     * Must not throw if the key does not exist.
     *
     * @param string $key Cache key
     *
     * @return void
     */
    public function delete(string $key): void;

    /**
     * Remove all entries managed by this cache store.
     *
     * @return void
     */
    public function flush(): void;
}
