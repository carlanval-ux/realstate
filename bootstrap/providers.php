<?php

use App\Providers\AdminPanelProvider;
use App\Providers\AdminPanelServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\PropertyAuthorizationServiceProvider;
use Liberu\Foundation\ModuleManager\ModuleManagerServiceProvider;

return [
    ModuleManagerServiceProvider::class,
    AdminPanelProvider::class,
    AppServiceProvider::class,
    AdminPanelServiceProvider::class,
    PropertyAuthorizationServiceProvider::class,
];
