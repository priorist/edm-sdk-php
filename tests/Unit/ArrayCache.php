<?php

declare(strict_types=1);

namespace Priorist\EDM\Test\Unit;

use DateInterval;
use Psr\SimpleCache\CacheInterface;

class ArrayCache implements CacheInterface
{
    public array $values = [];
    public array $ttls = [];


    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }


    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->values[$key] = $value;
        $this->ttls[$key] = $ttl;

        return true;
    }


    public function delete(string $key): bool
    {
        unset($this->values[$key], $this->ttls[$key]);

        return true;
    }


    public function clear(): bool
    {
        $this->values = [];
        $this->ttls = [];

        return true;
    }


    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }


    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }


    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }


    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }
}
