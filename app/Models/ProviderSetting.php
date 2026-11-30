<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One value saved in «Proveedores de servicios» (key = config path). Encrypted at rest with APP_KEY and never filled
 * back into a form; it overrides the server's .env value (App\Support\ProviderSettings::apply()).
 */
final class ProviderSetting extends Model
{
    protected $table = 'clarto_provider_settings';

    protected $guarded = ['id'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
