<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Log of «Proveedores de servicios»: who changed, restored or tested what, and when. Never holds a key. */
final class ProviderSettingEvent extends Model
{
    public const UPDATED_AT = null;

    public const CHANGE = 'cambio';

    public const RESTORE = 'restablecer';

    public const TEST = 'prueba';

    protected $table = 'clarto_provider_setting_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ok' => 'boolean'];
    }
}
