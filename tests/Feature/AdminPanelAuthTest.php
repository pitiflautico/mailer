<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminPanelAuthTest extends TestCase
{
    public function test_admin_guests_still_go_to_the_filament_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
    }
}
