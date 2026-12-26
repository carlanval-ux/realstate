<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Models\Settings;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;

/**
 * A screen whose form is a part of the settings: KEYS says which. Saving makes a new version of the settings.
 *
 * @property-read Schema $form
 */
trait SavesSettings
{
    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill($this->fromSettings(collect(self::KEYS)->mapWithKeys(fn (string $key): array => [$key => self::settings()->get($key)])->all()));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function fromSettings(array $values): array
    {
        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function toSettings(array $data): array
    {
        return $data;
    }

    protected static function locked(): bool
    {
        return ! self::may(CaptureAccess::CONFIGURE);
    }

    protected static function formBox(): Form
    {
        return Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
            ->footer([Actions::make([Action::make('save')->label(__('captacion.guardar'))->submit('save')->visible(fn (): bool => ! self::locked())])]);
    }

    public function save(): void
    {
        abort_if(self::locked(), 403);
        $data = $this->toSettings($this->form->getState());
        self::attempt(fn (): Settings => self::settings()->put(array_intersect_key($data, array_flip(self::KEYS))), null) && Notification::make()->success()->title(__('captacion.guardado'))->send();
    }
}
