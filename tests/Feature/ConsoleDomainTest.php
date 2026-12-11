<?php

declare(strict_types=1);

use App\Providers\Filament\AdminPanelProvider;
use Filament\Panel;

/*
| The super-admin panel on its own host (app.admin_domain / ADMIN_DOMAIN).
*/

it('puts the super-admin panel at the root of its own host when set', function () {
    config(['app.admin_domain' => 'console.test']);
    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

    expect($panel->getDomains())->toBe(['console.test'])
        ->and($panel->getPath())->toBe('');
});

it('keeps the panel at /admin when no host is set', function () {
    config(['app.admin_domain' => null]);
    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

    expect($panel->getDomains())->toBe([])
        ->and($panel->getPath())->toBe('admin');
});

it('closes /admin on the main site once the console host is set', function () {
    $this->get('http://localhost/admin/login')->assertOk();

    config(['app.admin_domain' => 'console.test']);

    $this->get('http://localhost/admin')->assertNotFound();
    $this->get('http://localhost/admin/login')->assertNotFound();
    $this->get('http://localhost/admin/clients')->assertNotFound();
    $this->get('http://localhost/')->assertOk();
    $this->get('http://localhost/manage/login')->assertOk();
});
