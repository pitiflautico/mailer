<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_migrations_run_on_sqlite(): void
    {
        $this->assertTrue(Schema::hasTable('mailboxes'));
        $this->assertTrue(Schema::hasTable('users'));
    }
}
