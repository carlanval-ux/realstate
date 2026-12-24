<?php

declare(strict_types=1);

namespace App\Filament;

use App\Processes\Assistant\Text;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;

/**
 * The screens of the current panel the signed-in person may open: the panel's own menu (Filament already leaves out
 * what their role or the disabled modules do not allow) minus the entries CLARTO hides from them
 * (ClartoNavigation::hiddenFromMenu). One list for the menu search (SIDEBAR_NAV_START) and «Preguntar a CLARTO».
 */
final class PanelScreens
{
    /** Panels with «Buscar en el menú»: the collaborators' menu is a handful of entries. */
    public const MENU_SEARCH_PANELS = ['admin', 'app'];

    /**
     * Words people use for a screen that its label does not say. A screen whose label (or group) contains any word of
     * a row is also found by every other word of that row. Accent-free, lower case.
     */
    public const SYNONYMS = [
        ['firma', 'firmas', 'firmar', 'electronica', 'docuseal'],
        ['colaborador', 'colaboradores', 'agencia', 'agencias', 'externo', 'externos'],
        ['propietario', 'propietarios', 'dueno', 'duenos', 'vendedor', 'vendedores'],
        ['inmueble', 'inmuebles', 'piso', 'pisos', 'casa', 'casas', 'vivienda', 'viviendas', 'propiedad', 'propiedades', 'cartera'],
        ['contacto', 'contactos', 'cliente', 'clientes', 'interesado', 'interesados', 'lead', 'leads'],
        ['valoracion', 'valoraciones', 'tasacion', 'tasaciones', 'tasar', 'valorar'],
        ['alquiler', 'alquileres', 'arrendamiento', 'renta'],
        ['contrato', 'contratos', 'reserva', 'reservas', 'inquilino', 'inquilinos', 'arrendatario', 'arrendatarios'],
        ['documento', 'documentos', 'documentacion', 'expediente', 'expedientes', 'archivo', 'papeles'],
        ['usuario', 'usuarios', 'empleado', 'empleados', 'trabajador', 'trabajadores', 'acceso', 'accesos'],
        ['informe', 'informes', 'reporte', 'reunion', 'novedades'],
        ['proveedor', 'proveedores', 'servicio', 'servicios', 'integracion', 'integraciones', 'claves'],
        ['albaran', 'albaranes', 'factura', 'facturas', 'facturacion', 'cobro', 'cobros'],
        ['visita', 'visitas', 'cita', 'citas', 'agenda'],
        ['solicitud', 'solicitudes', 'demanda', 'demandas', 'comprador', 'compradores', 'busco'],
        ['conversacion', 'conversaciones', 'whatsapp', 'mensaje', 'mensajes'],
        ['correo', 'correos', 'email', 'emails', 'mail'],
        ['incidencia', 'incidencias', 'mejora', 'mejoras', 'fallo', 'error', 'sugerencia'],
        ['proceso', 'procesos', 'procedimiento', 'procedimientos', 'conocimiento', 'protocolo'],
        ['manual', 'ayuda', 'instrucciones'],
        ['modulo', 'modulos', 'activar', 'desactivar'],
        ['rol', 'roles', 'permiso', 'permisos'],
    ];

    /**
     * Menu entries of the current panel, in menu order. `terms`: what the label and its synonyms say, `group_terms`:
     * the group's words; both accent-free, lower case, space separated.
     *
     * @return list<array{label: string, group: string, url: string, terms: string, group_terms: string, key: string, icon: string|null, active: bool}>
     */
    public static function forCurrentUser(): array
    {
        if (auth()->guest() || Filament::getCurrentPanel() === null) {
            return [];
        }
        $screens = [];
        $add = function (NavigationItem $item, string $group) use (&$screens): void {
            $url = (string) $item->getUrl();
            if ($url === '' || ! $item->isVisible() || ClartoNavigation::hiddenFromMenu($url) || isset($screens[$url])) {
                return;
            }
            $icon = $item->getIcon();
            $screens[$url] = self::entry(trim(strip_tags((string) $item->getLabel())), $group, $url)
                + ['key' => self::key($url), 'icon' => is_string($icon) ? $icon : null, 'active' => $item->isActive()];
        };
        foreach (Filament::getNavigation() as $group) {
            $groupLabel = trim(strip_tags((string) $group->getLabel()));
            foreach ($group->getItems() as $item) {
                $add($item, $groupLabel);
                foreach ($item->getChildItems() as $child) {
                    $add($child, $groupLabel);
                }
            }
        }

        return array_values($screens);
    }

    /** Address of a screen inside its panel, without the company: «propietarios», «inteligencia/estudios», '' for the overview. */
    public static function path(string $url): string
    {
        return (string) preg_replace('#^/?(?:admin/[^/]+|[^/]+)/?#', '', rtrim((string) parse_url($url, PHP_URL_PATH), '/'));
    }

    /** The same screen for the same person in any of their companies: «admin:propietarios» (MenuPreferences). */
    public static function key(string $url): string
    {
        return Filament::getCurrentPanel()?->getId().':'.self::path($url);
    }

    /** @return array{label: string, group: string, url: string, terms: string, group_terms: string} */
    public static function entry(string $label, string $group, string $url): array
    {
        return ['label' => $label, 'group' => $group, 'url' => $url, 'terms' => self::withSynonyms($label), 'group_terms' => self::withSynonyms($group)];
    }

    /**
     * The screens a question is about: those whose label (or synonym) carries a word of the question, best first.
     * A screen whose whole label is in the question («colaboradores») wins over one sharing a single word, a short
     * label over a longer one; screens far behind the best are left out.
     *
     * @param  list<array{label: string, group: string, url: string, terms: string, group_terms: string}>  $screens
     * @return list<array{label: string, group: string, url: string, terms: string, group_terms: string}>
     */
    public static function search(string $question, array $screens, int $limit = 2): array
    {
        $terms = Text::terms($question);
        if ($terms === []) {
            return [];
        }
        $found = [];
        foreach ($screens as $i => $screen) {
            $hits = Text::coverage($terms, $screen['terms']);
            if ($hits === 0.0) {
                continue;
            }
            $labelTerms = Text::terms($screen['label']);
            $score = 2 * Text::coverage($labelTerms, $question) + $hits + Text::coverage($terms, $screen['group_terms']) / 2 + 0.1 / max(1, count($labelTerms));
            $found[] = ['screen' => $screen, 'score' => $score, 'order' => $i];
        }
        usort($found, fn (array $a, array $b): int => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);
        $best = $found[0]['score'] ?? 0;

        return array_column(array_slice(array_filter($found, fn (array $f): bool => $f['score'] >= 0.75 * $best), 0, $limit), 'screen');
    }

    /**
     * Section of the manual about a screen: the one titled like it, else the manual's best whose title names it
     * («Dar de alta un inmueble» for «Inmuebles») and that does not name another screen («Solicitudes de inmuebles»,
     * «Importación de inmuebles de colaboradores»); none rather than a section that only mentions it.
     *
     * @param  class-string<\App\Filament\Pages\UserManual>  $manual
     * @param  list<array{label: string}>  $screens
     */
    public static function manualAnchor(string $label, string $manual, array $screens = []): ?string
    {
        $terms = Text::terms($label);
        $others = collect($screens)->map(fn (array $s): array => Text::terms($s['label']))
            ->filter(fn (array $t): bool => $t !== [] && $t !== $terms);
        $sections = collect($manual::search($label, limit: 10));
        $section = $sections->first(fn (array $s): bool => Text::fold(trim((string) preg_replace('/^[\d.]+\s*/', '', $s['title']))) === Text::fold($label))
            ?? $sections->first(fn (array $s): bool => Text::coverage($terms, $s['title']) === 1.0
                && ! $others->contains(fn (array $t): bool => Text::coverage($t, $s['title']) === 1.0));

        return $section['anchor'] ?? null;
    }

    /** Accent-free words of a text plus the synonyms of each of them. */
    private static function withSynonyms(string $text): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', Text::fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $extra = [];
        foreach (self::SYNONYMS as $row) {
            if (array_intersect($words, $row) !== []) {
                $extra = [...$extra, ...$row];
            }
        }

        return implode(' ', array_values(array_unique([...$words, ...$extra])));
    }
}
