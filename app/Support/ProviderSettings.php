<?php

declare(strict_types=1);

namespace App\Support;

use App\Acquisition\GhlClient;
use App\Ai\AiClient;
use App\Ai\Contracts\TextCompleter;
use App\Albaranes\FacturaloTransport;
use App\InboundMail\InboundMails;
use App\Intelligence\Data\ProviderRegistry;
use App\Models\AiSetting;
use App\Models\MailSetting;
use App\Models\ProviderSetting;
use App\Models\ProviderSettingEvent;
use App\Portals\Pisos\PisosApiTransport;
use App\Signing\DocusealCheck;
use App\Tarmio\HttpTarmioClient;
use App\WhatsApp\Waha;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/**
 * «Proveedores de servicios» (docs/clarto/proveedores.md): every external provider's keys and switches, one tab each.
 *
 * Single place where the panel overrides the server: apply() runs at boot and puts every value saved in the panel
 * (clarto_provider_settings, encrypted) over the config the .env gave; a field with nothing saved keeps the .env
 * value. The AI and the outgoing mailbox already had their own tables (AiSetting, MailSetting): their fields are
 * edited here on those models. Keys are never shown again (only «guardada» and the last 4 characters) and the log
 * keeps who changed or tested what, never a key.
 *
 * Field: type (secret|text|url|number|select|toggle|list), config path + env name, or model + attr; required (for
 * «configured»), switch (activation: saving a change asks for confirmation), options (select), visible [field, value].
 */
final class ProviderSettings
{
    public const FIELDS = [
        'ia' => [
            'provider' => ['type' => 'select', 'model' => AiSetting::class, 'attr' => 'provider', 'options' => ['openrouter', 'openai']],
            'openrouter_api_key' => ['type' => 'secret', 'model' => AiSetting::class, 'attr' => 'openrouter_api_key', 'visible' => ['provider', 'openrouter']],
            'openai_api_key' => ['type' => 'secret', 'model' => AiSetting::class, 'attr' => 'openai_api_key', 'env' => 'OPENAI_API_KEY', 'fallback' => 'services.openai.api_key', 'visible' => ['provider', 'openai']],
            'writing_model' => ['type' => 'text', 'model' => AiSetting::class, 'attr' => 'writing_model', 'ai_models' => true],
            'translation_model' => ['type' => 'text', 'model' => AiSetting::class, 'attr' => 'translation_model', 'ai_models' => true],
            'opencode_api_key' => ['type' => 'secret', 'model' => AiSetting::class, 'attr' => 'opencode_api_key'],
            'opencode_model' => ['type' => 'text', 'model' => AiSetting::class, 'attr' => 'opencode_model'],
            'paid_fallback_model' => ['type' => 'text', 'model' => AiSetting::class, 'attr' => 'paid_fallback_model'],
            'paid_fallback_authorized' => ['type' => 'toggle', 'model' => AiSetting::class, 'attr' => 'paid_fallback_authorized', 'switch' => true],
            'auto_publish_texts' => ['type' => 'toggle', 'model' => AiSetting::class, 'attr' => 'auto_publish_texts', 'switch' => true],
        ],
        'whatsapp' => [
            'url' => ['type' => 'url', 'config' => 'whatsapp.url', 'env' => 'WAHA_URL', 'required' => true],
            'api_key' => ['type' => 'secret', 'config' => 'whatsapp.api_key', 'env' => 'WAHA_API_KEY', 'required' => true],
            'webhook_hmac_key' => ['type' => 'secret', 'config' => 'whatsapp.webhook_hmac_key', 'env' => 'WAHA_WEBHOOK_HMAC_KEY'],
            'session' => ['type' => 'text', 'config' => 'whatsapp.session', 'env' => 'WAHA_SESSION'],
        ],
        'firma' => [
            'driver' => ['type' => 'select', 'config' => 'firma.driver', 'env' => 'FIRMA_DRIVER', 'options' => ['simulado', 'docuseal'], 'switch' => true],
            'environment' => ['type' => 'select', 'config' => 'firma.docuseal.environment', 'env' => 'DOCUSEAL_ENVIRONMENT', 'options' => ['sandbox', 'production'], 'switch' => true],
            'api_key_sandbox' => ['type' => 'secret', 'config' => 'firma.docuseal.api_key_sandbox', 'env' => 'DOCUSEAL_API_KEY_SANDBOX'],
            'webhook_secret_sandbox' => ['type' => 'secret', 'config' => 'firma.docuseal.webhook_secret_sandbox', 'env' => 'DOCUSEAL_WEBHOOK_SECRET_SANDBOX'],
            'api_key_prod' => ['type' => 'secret', 'config' => 'firma.docuseal.api_key_prod', 'env' => 'DOCUSEAL_API_KEY_PROD'],
            'webhook_secret_prod' => ['type' => 'secret', 'config' => 'firma.docuseal.webhook_secret_prod', 'env' => 'DOCUSEAL_WEBHOOK_SECRET_PROD'],
            'send_email' => ['type' => 'toggle', 'config' => 'firma.docuseal.send_email', 'env' => 'DOCUSEAL_SEND_EMAIL', 'switch' => true],
        ],
        'sms' => [
            'driver' => ['type' => 'select', 'config' => 'firma.sms.driver', 'env' => 'FIRMA_SMS_DRIVER', 'options' => ['simulado', 'redtelecom'], 'switch' => true],
            'username' => ['type' => 'text', 'config' => 'firma.sms.username', 'env' => 'REDTELECOM_SMS_USER', 'required' => true],
            'password' => ['type' => 'secret', 'config' => 'firma.sms.password', 'env' => 'REDTELECOM_SMS_PASSWORD', 'required' => true],
            'sender' => ['type' => 'text', 'config' => 'firma.sms.sender', 'env' => 'REDTELECOM_SMS_SENDER'],
            'only_test_destinations' => ['type' => 'toggle', 'config' => 'firma.sms.only_test_destinations', 'env' => 'FIRMA_SMS_ONLY_TEST_DESTINATIONS', 'switch' => true],
            'test_destinations' => ['type' => 'list', 'config' => 'firma.sms.test_destinations', 'env' => 'FIRMA_SMS_TEST_DESTINATIONS'],
        ],
        'ghl' => [
            'token' => ['type' => 'secret', 'config' => 'ghl.token', 'env' => 'GHL_API_TOKEN', 'required' => true],
            'location_id' => ['type' => 'text', 'config' => 'ghl.location_id', 'env' => 'GHL_LOCATION_ID', 'required' => true],
            'pipeline_id' => ['type' => 'text', 'config' => 'ghl.pipeline_id', 'env' => 'GHL_PIPELINE_ID', 'required' => true],
            'webhook_secret' => ['type' => 'secret', 'config' => 'ghl.webhook_secret', 'env' => 'GHL_WEBHOOK_SECRET', 'required' => true],
            'stage_entregada' => ['type' => 'text', 'config' => 'ghl.stage_entregada', 'env' => 'GHL_STAGE_ENTREGADA'],
            'stage_valoracion' => ['type' => 'text', 'config' => 'valoraciones.ghl.stage_id', 'env' => 'GHL_PIPELINE_STAGE_ID'],
            'asesores' => ['type' => 'text', 'config' => 'ghl.asesores', 'env' => 'GHL_ASESORES'],
            'alta_desde' => ['type' => 'text', 'config' => 'ghl.alta_desde', 'env' => 'GHL_ALTA_DESDE'],
        ],
        'tarmio' => [
            'driver' => ['type' => 'select', 'config' => 'tarmio.driver', 'env' => 'TARMIO_DRIVER', 'options' => ['simulado', 'http'], 'switch' => true],
            'url' => ['type' => 'url', 'config' => 'tarmio.url', 'env' => 'TARMIO_SUPABASE_URL', 'required' => true],
            'api_key' => ['type' => 'secret', 'config' => 'tarmio.api_key', 'env' => 'TARMIO_SUPABASE_KEY', 'required' => true],
            'user' => ['type' => 'text', 'config' => 'tarmio.user', 'env' => 'TARMIO_USUARIO', 'required' => true],
            'password' => ['type' => 'secret', 'config' => 'tarmio.password', 'env' => 'TARMIO_PASSWORD', 'required' => true],
            'organization_id' => ['type' => 'text', 'config' => 'tarmio.organization_id', 'env' => 'TARMIO_ORGANIZATION_ID', 'required' => true],
            'project_id' => ['type' => 'text', 'config' => 'tarmio.project_id', 'env' => 'TARMIO_PROJECT_ID'],
            'responsable_captacion' => ['type' => 'text', 'config' => 'tarmio.responsable_captacion', 'env' => 'TARMIO_RESPONSABLE_CAPTACION'],
        ],
        'facturalo' => [
            'driver' => ['type' => 'select', 'config' => 'facturador.driver', 'env' => 'FACTURADOR_DRIVER', 'options' => ['simulado', 'facturalo'], 'switch' => true],
            'enabled' => ['type' => 'toggle', 'config' => 'facturador.enabled', 'env' => 'FACTURADOR_ENABLED', 'switch' => true],
            'base_url' => ['type' => 'url', 'config' => 'facturador.base_url', 'env' => 'FACTURADOR_URL', 'required' => true],
            'api_key' => ['type' => 'secret', 'config' => 'facturador.api_key', 'env' => 'FACTURADOR_API_KEY', 'required' => true],
            'codserie' => ['type' => 'text', 'config' => 'facturador.facturalo.codserie', 'env' => 'FACTURALO_CODSERIE'],
            'codpago' => ['type' => 'text', 'config' => 'facturador.facturalo.codpago', 'env' => 'FACTURALO_CODPAGO'],
            'codalmacen' => ['type' => 'text', 'config' => 'facturador.facturalo.codalmacen', 'env' => 'FACTURALO_CODALMACEN'],
        ],
        'correo' => [
            'smtp_enabled' => ['type' => 'toggle', 'model' => MailSetting::class, 'attr' => 'enabled', 'switch' => true],
            'smtp_host' => ['type' => 'text', 'model' => MailSetting::class, 'attr' => 'host'],
            'smtp_port' => ['type' => 'number', 'model' => MailSetting::class, 'attr' => 'port'],
            'smtp_encryption' => ['type' => 'select', 'model' => MailSetting::class, 'attr' => 'encryption', 'options' => ['ssl', 'tls', 'none']],
            'smtp_username' => ['type' => 'text', 'model' => MailSetting::class, 'attr' => 'username'],
            'smtp_password' => ['type' => 'secret', 'model' => MailSetting::class, 'attr' => 'password'],
            'smtp_from_address' => ['type' => 'text', 'model' => MailSetting::class, 'attr' => 'from_address'],
            'smtp_from_name' => ['type' => 'text', 'model' => MailSetting::class, 'attr' => 'from_name'],
            'imap_host' => ['type' => 'text', 'config' => 'correo-entrante.host', 'env' => 'MAIL_IN_HOST'],
            'imap_port' => ['type' => 'number', 'config' => 'correo-entrante.port', 'env' => 'MAIL_IN_PORT'],
            'imap_username' => ['type' => 'text', 'config' => 'correo-entrante.username', 'env' => 'MAIL_IN_USERNAME', 'required' => true],
            'imap_password' => ['type' => 'secret', 'config' => 'correo-entrante.password', 'env' => 'MAIL_IN_PASSWORD', 'required' => true],
            'imap_folder' => ['type' => 'text', 'config' => 'correo-entrante.folder', 'env' => 'MAIL_IN_FOLDER'],
        ],
        'google' => [
            'client_id' => ['type' => 'text', 'config' => 'services.google.client_id', 'env' => 'GOOGLE_CLIENT_ID', 'required' => true],
            'client_secret' => ['type' => 'secret', 'config' => 'services.google.client_secret', 'env' => 'GOOGLE_CLIENT_SECRET', 'required' => true],
        ],
        // Browser key for the address fields (resources/views/clarto/google-places.blade.php); empty here and in the .env: off.
        'places' => [
            'key' => ['type' => 'secret', 'config' => 'services.google_places.key', 'env' => 'GOOGLE_PLACES_KEY', 'required' => true],
        ],
        'pisos' => [
            'driver' => ['type' => 'select', 'config' => 'pisos.driver', 'env' => 'PISOS_DRIVER', 'options' => ['simulado', 'api'], 'switch' => true],
            'enabled' => ['type' => 'toggle', 'config' => 'pisos.enabled', 'env' => 'PISOS_ENABLED', 'switch' => true],
            'api_key' => ['type' => 'secret', 'config' => 'pisos.api_key', 'env' => 'PISOS_API_KEY', 'required' => true],
            'user_id' => ['type' => 'text', 'config' => 'pisos.user_id', 'env' => 'PISOS_USER_ID', 'required' => true],
            'agency_id' => ['type' => 'text', 'config' => 'pisos.agency_id', 'env' => 'PISOS_AGENCY_ID'],
            'contact_phone' => ['type' => 'text', 'config' => 'pisos.contacto.telefono', 'env' => 'PISOS_CONTACTO_TELEFONO'],
        ],
        // «Inteligencia inmobiliaria» data providers (config/inteligencia.php, App\Intelligence\Data\ProviderRegistry). No
        // paid API is hired (19/12/2026, #221): idealista/data stays, off, in case its price is ever affordable.
        'idealista_data' => [
            'modo' => ['type' => 'select', 'config' => 'inteligencia.idealista.modo', 'env' => 'IDEALISTA_DATA_MODO', 'options' => ['off', 'simulado', 'http'], 'switch' => true],
            'url' => ['type' => 'url', 'config' => 'inteligencia.idealista.url', 'env' => 'IDEALISTA_DATA_URL'],
            'api_key' => ['type' => 'secret', 'config' => 'inteligencia.idealista.api_key', 'env' => 'IDEALISTA_DATA_API_KEY', 'required' => true],
            'api_secret' => ['type' => 'secret', 'config' => 'inteligencia.idealista.api_secret', 'env' => 'IDEALISTA_DATA_API_SECRET', 'required' => true],
            'limite_mensual' => ['type' => 'number', 'config' => 'inteligencia.idealista.limite_mensual', 'env' => 'IDEALISTA_DATA_LIMITE_MENSUAL'],
        ],
        // CASAFARI (owner, 24/12/2026): the key, its connection test and when to warn or stop spending (App\Casafari\Spending).
        'casafari' => [
            'key' => ['type' => 'secret', 'config' => 'services.casafari.key', 'env' => 'CASAFARI_API_KEY', 'required' => true],
            // The one that signs its alerts: the panel asks CASAFARI for it when the first one is created.
            'webhook_secret' => ['type' => 'secret', 'config' => 'services.casafari.webhook_secret', 'env' => 'CASAFARI_WEBHOOK_SECRET'],
            'aviso_diario' => ['type' => 'number', 'config' => 'services.casafari.aviso_diario', 'env' => 'CASAFARI_AVISO_DIARIO'],
            'aviso_semanal' => ['type' => 'number', 'config' => 'services.casafari.aviso_semanal', 'env' => 'CASAFARI_AVISO_SEMANAL'],
            'aviso_mensual' => ['type' => 'number', 'config' => 'services.casafari.aviso_mensual', 'env' => 'CASAFARI_AVISO_MENSUAL'],
            'limite_mensual' => ['type' => 'number', 'config' => 'services.casafari.limite_mensual', 'env' => 'CASAFARI_LIMITE_MENSUAL'],
            'aviso_saldo' => ['type' => 'number', 'config' => 'services.casafari.aviso_saldo', 'env' => 'CASAFARI_AVISO_SALDO'],
            'avisos_correo' => ['type' => 'text', 'config' => 'services.casafari.avisos_correo', 'env' => 'CASAFARI_AVISOS_CORREO'],
        ],
        'inteligencia' => [
            'orden' => ['type' => 'list', 'config' => 'inteligencia.orden', 'env' => 'INTELIGENCIA_ORDEN'],
        ],
    ];

    /** Data provider tabs => their key in clarto_ii_sources and the ProviderRegistry. */
    public const INTELLIGENCE_TABS = ['idealista_data' => 'idealista'];

    /** Tabs without a connection test: an SMS test would send a real SMS, and Google is tested by signing in. */
    public const UNTESTABLE = ['sms', 'google', 'inteligencia'];

    /** @var array<string, mixed>|null config values as the server (.env) set them, before the panel's */
    private static ?array $server = null;

    /** Puts every value saved in the panel over the server's config. Called at boot (and after saving). */
    public static function apply(): void
    {
        self::$server ??= self::serverConfig();
        try {
            $rows = ProviderSetting::query()->get();
        } catch (Throwable) {
            $rows = new Collection; // table not migrated yet
        }

        $values = self::$server;
        $fields = self::configFields();
        foreach ($rows as $row) {
            if (! isset($fields[$row->key])) {
                continue;
            }
            try {
                $values[$row->key] = self::cast($fields[$row->key], (string) $row->value);
            } catch (Throwable) {
                // undecryptable (APP_KEY changed): the server value stays
            }
        }
        config($values);

        // DocuSeal: the active key and secret are the chosen environment's.
        $env = config('firma.docuseal.environment') === 'production' ? 'prod' : 'sandbox';
        config([
            'firma.docuseal.api_key' => config("firma.docuseal.api_key_{$env}"),
            'firma.docuseal.webhook_secret' => config("firma.docuseal.webhook_secret_{$env}"),
        ]);

        MailSetting::apply();
    }

    /** Takes the current config as the server's values (tests set fictitious ones first). */
    public static function rememberServerValues(): void
    {
        self::$server = self::serverConfig();
    }

    /** @return array<string, array<string, mixed>> */
    public static function fields(string $tab): array
    {
        return self::FIELDS[$tab] ?? [];
    }

    public static function label(string $tab, string $name): string
    {
        return __("proveedores.campos.{$tab}.{$name}");
    }

    public static function optionLabel(string $value): string
    {
        $key = "proveedores.opciones.{$value}";

        return __($key) === $key ? $value : __($key);
    }

    /** @return array<string, array<string, mixed>> form state per tab (keys never included) */
    public static function formState(): array
    {
        $state = [];
        foreach (self::FIELDS as $tab => $fields) {
            foreach ($fields as $name => $f) {
                $value = self::current($f);
                $state[$tab][$name] = match ($f['type']) {
                    'secret' => null,
                    'toggle' => $value === '1',
                    'number' => $value === '' ? null : (int) $value,
                    default => $value === '' ? null : $value,
                };
            }
        }

        return $state;
    }

    /** Where the value in use comes from: panel | servidor | vacio. */
    public static function source(string $tab, string $name): string
    {
        $f = self::FIELDS[$tab][$name];
        if (isset($f['model'])) {
            if ($f['type'] === 'secret' && self::current($f) === '' && isset($f['fallback']) && filled(config($f['fallback']))) {
                return 'servidor';
            }

            return self::current($f) === '' ? 'vacio' : 'panel';
        }
        if (self::saved()->has($f['config'])) {
            return 'panel';
        }

        return self::normalize($f, self::server($f['config'])) === '' ? 'vacio' : 'servidor';
    }

    /** «Guardada ••••abcd» for a key, without ever showing it. */
    public static function mask(string $tab, string $name): string
    {
        $f = self::FIELDS[$tab][$name];
        $value = self::current($f);
        if ($value === '' && isset($f['model'], $f['fallback'])) {
            $value = trim((string) config($f['fallback']));   // the team OpenAI key from the server
        }

        return $value === '' ? __('proveedores.sin_clave') : __('proveedores.guardada', ['fin' => mb_substr($value, -4)]);
    }

    /**
     * Activation switches the form would change («Modo: Simulado → DocuSeal real»): saving them asks for confirmation.
     *
     * @param  array<string, mixed>  $state  the tab's form state
     * @return list<string>
     */
    public static function switchChanges(string $tab, array $state): array
    {
        $changes = [];
        foreach (self::fields($tab) as $name => $f) {
            if (! ($f['switch'] ?? false) || ! array_key_exists($name, $state)) {
                continue;
            }
            $new = self::normalize($f, $state[$name]);
            $old = self::current($f);
            if ($new !== $old) {
                $changes[] = self::label($tab, $name).': '.self::display($f, $old).' → '.self::display($f, $new);
            }
        }

        return $changes;
    }

    /**
     * Saves the tab's form. An empty key field keeps the key; a value equal to the server's removes the panel's
     * (the .env applies again). Logs each change without the key, then applies at once.
     *
     * @param  array<string, mixed>  $state
     * @return list<string> what changed
     */
    public static function save(string $tab, array $state, ?string $user): array
    {
        $changes = [];
        $models = [];
        foreach (self::fields($tab) as $name => $f) {
            if (! array_key_exists($name, $state) || ($f['type'] === 'secret' && blank($state[$name]))) {
                continue;
            }
            $new = self::normalize($f, $state[$name]);
            $old = self::current($f);
            if ($new === $old) {
                continue;
            }

            if (isset($f['model'])) {
                $model = $models[$f['model']] ??= self::model($f['model']);
                $model->setAttribute($f['attr'], self::cast($f, $new));
            } elseif ($new === self::normalize($f, self::server($f['config']))) {
                ProviderSetting::query()->where('key', $f['config'])->delete();
            } else {
                ProviderSetting::query()->updateOrCreate(['key' => $f['config']], ['value' => $new, 'updated_by' => $user]);
            }

            $detail = $f['type'] === 'secret' ? __('proveedores.registro.clave_sustituida') : self::display($f, $old).' → '.self::display($f, $new);
            $changes[] = self::label($tab, $name).': '.$detail;
            self::log($tab, ProviderSettingEvent::CHANGE, $name, $detail, $user);
        }

        foreach ($models as $model) {
            if ($model instanceof AiSetting && $model->isDirty('paid_fallback_authorized') && $model->paid_fallback_authorized) {
                $model->forceFill(['paid_fallback_authorized_by' => $user, 'paid_fallback_authorized_at' => now()]);
            }
            $model->save();
        }
        if ($changes !== []) {
            self::refresh();
        }

        return $changes;
    }

    /** «Volver a los valores del servidor»: removes the tab's panel values (its .env applies again). */
    public static function restore(string $tab, ?string $user): int
    {
        $keys = array_values(array_filter(array_map(fn (array $f): ?string => $f['config'] ?? null, self::fields($tab))));
        $count = ProviderSetting::query()->whereIn('key', $keys)->delete();
        if ($count > 0) {
            self::log($tab, ProviderSettingEvent::RESTORE, null, trans_choice('proveedores.registro.restablecidos', $count, ['n' => $count]), $user);
            self::refresh();
        }

        return $count;
    }

    public static function restorable(string $tab): bool
    {
        return collect(self::fields($tab))->contains(fn (array $f): bool => isset($f['config']));
    }

    public static function testable(string $tab): bool
    {
        return isset(self::FIELDS[$tab]) && ! in_array($tab, self::UNTESTABLE, true);
    }

    /**
     * «Probar conexión» with the values in use (read-only requests, nothing is sent); logged as the last result.
     *
     * @return array{ok: bool, lines: list<string>}
     */
    public static function test(string $tab, ?string $user): array
    {
        try {
            [$ok, $lines] = self::probe($tab);
        } catch (Throwable $e) {
            [$ok, $lines] = [false, [$e->getMessage()]];
        }
        $lines = array_map(fn (string $line): string => mb_strimwidth(self::redact($line), 0, 300, '…'), $lines);
        self::log($tab, ProviderSettingEvent::TEST, null, implode("\n", $lines), $user, $ok);

        return ['ok' => $ok, 'lines' => $lines];
    }

    /**
     * @return array{missing: list<string>, mode: list<string>, test: ?ProviderSettingEvent, change: ?ProviderSettingEvent}
     */
    public static function status(string $tab): array
    {
        $missing = match ($tab) {
            'ia' => array_filter([app(TextCompleter::class)->missingConfiguration()]),
            'firma' => array_keys(array_filter([
                self::label('firma', config('firma.docuseal.environment') === 'production' ? 'api_key_prod' : 'api_key_sandbox') => blank(config('firma.docuseal.api_key')),
                self::label('firma', config('firma.docuseal.environment') === 'production' ? 'webhook_secret_prod' : 'webhook_secret_sandbox') => blank(config('firma.docuseal.webhook_secret')),
            ])),
            default => collect(self::fields($tab))->filter(fn (array $f, string $name): bool => ($f['required'] ?? false) && self::source($tab, $name) === 'vacio')
                ->keys()->map(fn (string $name): string => self::label($tab, $name))->all(),
        };
        $mode = collect(self::fields($tab))->filter(fn (array $f): bool => $f['switch'] ?? false)
            ->map(fn (array $f, string $name): string => self::label($tab, $name).': '.self::display($f, self::current($f)))->values()->all();
        $last = fn (array $actions): ?ProviderSettingEvent => ProviderSettingEvent::query()->where('provider', $tab)->whereIn('action', $actions)->latest('id')->first();

        return ['missing' => array_values($missing), 'mode' => $mode, 'test' => $last([ProviderSettingEvent::TEST]), 'change' => $last([ProviderSettingEvent::CHANGE, ProviderSettingEvent::RESTORE])];
    }

    /** @return \Illuminate\Support\Collection<int, ProviderSettingEvent> */
    public static function history(string $tab, int $limit = 15): \Illuminate\Support\Collection
    {
        return ProviderSettingEvent::query()->where('provider', $tab)->latest('id')->limit($limit)->get();
    }

    /** @return array{0: bool, 1: list<string>} */
    private static function probe(string $tab): array
    {
        switch ($tab) {
            case 'ia':
                return [true, AiClient::make()->testConnection()];

            case 'whatsapp':
                $session = (string) config('whatsapp.session', 'default');
                $found = (new Waha)->session($session);

                return [true, [$found === null
                    ? __('proveedores.prueba.waha_sin_sesion', ['s' => $session])
                    : __('proveedores.prueba.waha_ok', ['s' => $session, 'estado' => (string) ($found['status'] ?? '—')])]];

            case 'firma':
                $check = new DocusealCheck;
                $lines = array_map(fn (array $l): string => $l[0].' · '.$l[1], $check->run());

                return [! $check->failed(), $lines];

            case 'ghl':
                $location = (string) config('ghl.location_id');
                $data = (new GhlClient)->get('/locations/'.rawurlencode($location));

                return [true, [__('proveedores.prueba.ghl_ok', ['nombre' => (string) ($data['location']['name'] ?? $location)])]];

            case 'tarmio':
                app(HttpTarmioClient::class)->ping();

                return [true, [__('proveedores.prueba.tarmio_ok', ['usuario' => (string) config('tarmio.user')])]];

            case 'facturalo':
                $result = (new FacturaloTransport)->ping();

                return [$result->ok(), [$result->ok() ? __('proveedores.prueba.facturalo_ok') : (string) $result->message]];

            case 'pisos':
                $result = (new PisosApiTransport)->ping();

                return [$result->ok(), [$result->ok() ? __('proveedores.prueba.pisos_ok') : (string) $result->message]];

            case 'correo':
                return self::probeMail();

            case 'places':
                return self::probePlaces();

            case 'casafari':
                return self::probeCasafari();

            case 'idealista_data':
                return app(ProviderRegistry::class)->probe(self::INTELLIGENCE_TABS[$tab]);
        }

        return [false, [__('proveedores.prueba.no_disponible')]];
    }

    /** @return array{0: bool, 1: list<string>} SMTP login (nothing is sent) and IMAP login. */
    private static function probeMail(): array
    {
        $lines = [];
        Mail::purge(config('mail.default'));
        $transport = Mail::mailer()->getSymfonyTransport();
        if ($transport instanceof SmtpTransport) {
            $transport->start();
            $transport->stop();
            $lines[] = __('proveedores.prueba.smtp_ok', ['servidor' => config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port')]);
        } else {
            $lines[] = __('proveedores.prueba.smtp_no', ['modo' => (string) config('mail.default')]);
        }

        if (InboundMails::mailboxConfigured()) {
            $mailbox = InboundMails::connect();
            $mailbox->examine((string) config('correo-entrante.folder', 'INBOX'));
            $mailbox->logout();
            $lines[] = __('proveedores.prueba.imap_ok', ['buzon' => (string) config('correo-entrante.username')]);
        } else {
            $lines[] = __('proveedores.prueba.imap_no');
        }

        return [true, $lines];
    }

    /**
     * @return array{0: bool, 1: list<string>} one autocomplete («Sagunto»), sent as the panel's browser sends it: the key
     *                                         is restricted by referrer to the panel, so the request carries its origin.
     */
    private static function probePlaces(): array
    {
        $key = (string) config('services.google_places.key');
        if ($key === '') {
            return [false, [__('proveedores.prueba.places_sin_clave')]];
        }
        $origin = rtrim((string) config('app.url'), '/').'/';
        $response = Http::timeout(10)->withHeaders(['X-Goog-Api-Key' => $key, 'Referer' => $origin])
            ->post('https://places.googleapis.com/v1/places:autocomplete', ['input' => 'Sagunto', 'includedRegionCodes' => ['es'], 'languageCode' => 'es']);

        if ($response->successful()) {
            return [true, [__('proveedores.prueba.places_ok', ['n' => count((array) $response->json('suggestions')), 'origen' => $origin])]];
        }
        $reason = trim((string) ($response->json('error.message') ?? 'HTTP '.$response->status()).' '.(filled($response->json('error.details.0.reason')) ? '('.$response->json('error.details.0.reason').')' : ''));

        return [false, [__('proveedores.prueba.places_mal', ['origen' => $origin, 'motivo' => $reason])]];
    }

    /** @return array{0: bool, 1: list<string>} the account status, the one call that costs no tokens and no quota */
    private static function probeCasafari(): array
    {
        $key = (string) config('services.casafari.key');
        if ($key === '') {
            return [false, [__('proveedores.prueba.casafari_sin_clave')]];
        }
        $response = Http::timeout(15)->withToken($key)->acceptJson()->get('https://platform.casafari.com/v1/account');
        if (! $response->successful()) {
            return [false, [__('proveedores.prueba.casafari_mal', ['motivo' => (string) ($response->json('detail') ?? 'HTTP '.$response->status())])]];
        }
        if ($response->json('can_call') !== true) {
            return [false, [__('proveedores.prueba.casafari_bloqueada', ['motivo' => (string) ($response->json('blocked_reason') ?? $response->json('standing') ?? '—')])]];
        }

        return [true, [__('proveedores.prueba.casafari_ok', ['plan' => (string) ($response->json('plan.label') ?? $response->json('plan.id') ?? '—')])]];
    }

    /** Value in use, normalised to a string. */
    private static function current(array $f): string
    {
        return isset($f['model'])
            ? self::normalize($f, self::model($f['model'])->getAttribute($f['attr']))
            : self::normalize($f, config($f['config']));
    }

    private static function server(string $key): mixed
    {
        self::$server ??= self::serverConfig();

        return self::$server[$key] ?? null;
    }

    private static function model(string $class): Model
    {
        return $class::current();
    }

    /** @return \Illuminate\Support\Collection<string, true> config keys saved in the panel */
    private static function saved(): \Illuminate\Support\Collection
    {
        return ProviderSetting::query()->pluck('key')->flip()->map(fn (): bool => true);
    }

    /** @return array<string, array<string, mixed>> config path => field */
    private static function configFields(): array
    {
        $fields = [];
        foreach (self::FIELDS as $tabFields) {
            foreach ($tabFields as $f) {
                if (isset($f['config'])) {
                    $fields[$f['config']] = $f;
                }
            }
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private static function serverConfig(): array
    {
        $values = [];
        foreach (array_keys(self::configFields()) as $key) {
            $values[$key] = config($key);
        }

        return $values;
    }

    private static function normalize(array $f, mixed $value): string
    {
        return match ($f['type']) {
            'toggle' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'list' => implode(',', array_values(array_filter(array_map('trim', is_array($value) ? $value : explode(',', (string) $value)), 'strlen'))),
            'number' => $value === null || $value === '' ? '' : (string) (int) $value,
            'url' => rtrim(trim((string) $value), '/'),
            default => trim((string) $value),
        };
    }

    private static function cast(array $f, string $value): mixed
    {
        return match ($f['type']) {
            'toggle' => $value === '1',
            'number' => $value === '' ? null : (int) $value,
            'list' => $value === '' ? [] : explode(',', $value),
            default => $value === '' ? null : $value,
        };
    }

    private static function display(array $f, string $value): string
    {
        return match (true) {
            $f['type'] === 'toggle' => $value === '1' ? __('proveedores.si') : __('proveedores.no'),
            $value === '' => __('proveedores.vacio'),
            $f['type'] === 'select' => self::optionLabel($value),
            default => $value,
        };
    }

    /** Hides every key in use from a provider's message (cURL errors quote the URL, pisos.com puts the key in it). */
    public static function redact(string $text): string
    {
        $secrets = [];
        foreach (self::FIELDS as $fields) {
            foreach ($fields as $f) {
                if ($f['type'] === 'secret') {
                    $secrets[] = self::current($f);
                    $secrets[] = isset($f['config']) ? (string) self::server($f['config']) : '';
                }
            }
        }
        foreach (array_filter(array_unique($secrets), fn (string $s): bool => mb_strlen($s) >= 4) as $secret) {
            $text = str_replace($secret, '••••', $text);
        }

        return (string) preg_replace('/((?:api_?key|token|password|secret)=)[^&\s]+/i', '$1••••', $text);
    }

    private static function log(string $tab, string $action, ?string $field, ?string $detail, ?string $user, ?bool $ok = null): void
    {
        ProviderSettingEvent::query()->create(['provider' => $tab, 'action' => $action, 'field' => $field, 'detail' => $detail, 'ok' => $ok, 'user' => $user, 'created_at' => now()]);
    }

    /** Applies the new values here and in the queue workers (they restart after their current job). */
    private static function refresh(): void
    {
        self::apply();
        Cache::forget('tarmio-session');
        try {
            Artisan::call('queue:restart');
        } catch (Throwable) {
        }
    }
}
