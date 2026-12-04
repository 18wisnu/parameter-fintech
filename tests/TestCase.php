<?php

namespace Tests;

use App\Support\NetworkGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Host palsu di tes (*.test) dianggap alamat publik; tes NetworkGuard bisa menggantinya
        NetworkGuard::$resolver = fn (string $host) => $host === 'localhost' ? ['127.0.0.1'] : ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        NetworkGuard::$resolver = null;
        parent::tearDown();
    }
}
