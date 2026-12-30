<?php

declare(strict_types=1);

namespace App\Owners;

use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Entrega de llaves» from the owner file: the active form «anexo-entrega-llaves» filled in from the file, the team
 * gives place and date (and whatever else the form needs that the file has not got), and it goes to the owner for
 * signature like any document of theirs (OwnerDocuments). It then shows in «Contratos» to print or upload signed.
 */
final class KeyHandover
{
    public const TEMPLATE_KEY = 'anexo-entrega-llaves';

    /** Always asked: where and when the keys are handed over. */
    public const ASKED = ['lugar_entrega', 'fecha_entrega_llaves'];

    public static function template(): ?FormTemplate
    {
        return OwnerDocuments::template(self::TEMPLATE_KEY);
    }

    /**
     * What the team is asked, prefilled: place and date, and every required field the file leaves empty (the date of
     * the marketing agreement: that of the owner's latest signed contract; who receives for CLARTO: the user).
     *
     * @return array<string, array{label: string, default: ?string}>
     */
    public static function questions(FormTemplate $template, Party $party, ?Property $property, ?string $userName): array
    {
        $values = OwnerDocuments::fill($template, $party, $property)['values'];
        $contract = SignatureRequest::query()->where('party_id', $party->getKey())->where('status', 'completada')
            ->where('template_key', 'like', OwnerIntakes::TEMPLATE_KEY.'%')->when($property, fn ($q) => $q->where('property_id', $property->getKey()))
            ->latest('completed_at')->first()?->completed_at;
        $defaults = ['fecha_acuerdo' => $contract?->copy()->timezone('Europe/Madrid')->format('d/m/Y'), 'clarto_receptor' => $userName];

        return collect((array) $template->fields)
            ->filter(fn (array $f): bool => in_array($f['key'], self::ASKED, true) || (($f['required'] ?? false) && blank($values[$f['key']] ?? null)))
            ->mapWithKeys(fn (array $f): array => [$f['key'] => ['label' => (string) ($f['label'] ?? $f['key']), 'default' => $values[$f['key']] ?? $defaults[$f['key']] ?? null]])
            ->all();
    }

    /**
     * @param  array<string, ?string>  $typed
     * @param  ?string  $contract  what was changed in its text, as the editor sends it
     * @return array{0: SignatureRequest, 1: bool, 2: ?string}
     */
    public static function send(Party $party, ?Property $property, array $typed, string $channel, ?int $actorId, ?string $contract = null): array
    {
        $template = self::template() ?? throw new SigningFailed(__('propietarios.llaves.sin_plantilla'));

        return OwnerDocuments::send($template, $party, $property, $typed, $channel, $actorId,
            $template->name.' · '.implode(' · ', array_filter([$property?->reference(), $party->name])), TemplateEditor::own($template, $contract, $actorId));
    }
}
