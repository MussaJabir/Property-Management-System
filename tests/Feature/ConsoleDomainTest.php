<?php

declare(strict_types=1);

use App\Models\SuperAdminUser;

/*
| The super-admin panel on its own host. The panel reads ADMIN_DOMAIN while
| the app boots, so each test boots the app with it set.
*/
beforeEach(function () {
    putenv('ADMIN_DOMAIN=console.test');
    $_ENV['ADMIN_DOMAIN'] = $_SERVER['ADMIN_DOMAIN'] = 'console.test';
    $this->refreshApplication();
    $this->artisan('migrate:fresh', ['--seed' => false]);
});

afterEach(function () {
    putenv('ADMIN_DOMAIN');
    unset($_ENV['ADMIN_DOMAIN'], $_SERVER['ADMIN_DOMAIN']);
});

it('serves the super-admin panel at the root of its own host', function () {
    $this->get('http://console.test/')->assertRedirect('http://console.test/login');
    $this->get('http://console.test/login')->assertOk()->assertSee('Sign in');

    $admin = SuperAdminUser::create(['name' => 'BJP', 'email' => 'console@bjp.test', 'password' => 'password']);
    $this->actingAs($admin, 'super_admin')->get('http://console.test/')->assertOk();
    $this->actingAs($admin, 'super_admin')->get('http://console.test/clients')->assertOk();
});

it('closes /admin on the main site', function () {
    $this->get('http://localhost/admin')->assertNotFound();
    $this->get('http://localhost/admin/login')->assertNotFound();
    $this->get('http://localhost/admin/clients')->assertNotFound();
});

it('keeps the main site and client login where they were', function () {
    $this->get('http://localhost/')->assertOk();
    $this->get('http://localhost/manage/login')->assertOk();
});
