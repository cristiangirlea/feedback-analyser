<?php

namespace Tests;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Hash;

/** Counts the password checks the application runs, while the real hasher does the work. */
final class HashSpy implements Hasher
{
    public int $checks = 0;

    private function __construct(private readonly Hasher $real) {}

    public static function install(): self
    {
        $spy = new self(Hash::driver());
        Hash::swap($spy);

        return $spy;
    }

    public function info($hashedValue)
    {
        return $this->real->info($hashedValue);
    }

    public function make($value, array $options = [])
    {
        return $this->real->make($value, $options);
    }

    public function check($value, $hashedValue, array $options = [])
    {
        $this->checks++;

        return $this->real->check($value, $hashedValue, $options);
    }

    public function needsRehash($hashedValue, array $options = [])
    {
        return $this->real->needsRehash($hashedValue, $options);
    }
}
