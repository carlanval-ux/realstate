<?php

use Liberu\Foundation\ModuleManager\ModuleManagerServiceProvider;

return [
    ModuleManagerServiceProvider::class,
    App\Providers\ClartoServiceProvider::class,
    App\Providers\ClartoModulesServiceProvider::class,
    App\Providers\ClartoIntelligenceServiceProvider::class,
    App\Providers\ClartoCaptureServiceProvider::class,
    App\Providers\ClartoTransfersServiceProvider::class,
];
