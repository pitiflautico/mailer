<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_application_boots_and_health_endpoint_responds(): void
    {
        $this->get('/up')->assertOk();
    }
}
