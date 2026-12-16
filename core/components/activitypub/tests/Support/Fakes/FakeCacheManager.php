<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * The in-memory MODX cache manager of the suite: keys and remote actor
 * documents are cached across verifications and fetches, a test can count
 * the writes, and $explode replays a cache backend outage (the consumers
 * must catch it and keep working).
 */
class FakeCacheManager
{
    public array $store = [];
    public int $gets = 0;
    public int $sets = 0;
    public int $permissionFlushes = 0;
    public bool $explode = false;

    public function get($key, $options = [])
    {
        $this->gets++;
        return $this->store[$key] ?? null;
    }

    public function set($key, $value, $lifetime = 0, $options = [])
    {
        $this->sets++;
        if ($this->explode) {
            throw new \RuntimeException('cache backend down');
        }
        $this->store[$key] = $value;
        return true;
    }

    public function flushPermissions()
    {
        $this->permissionFlushes++;
        return true;
    }

    public function delete($key, $options = [])
    {
        unset($this->store[$key]);
        return true;
    }
}
