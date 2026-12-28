<?php

declare(strict_types=1);

namespace App\Filament;

use App\Http\Middleware\AdminScreenFence;
use App\Http\Middleware\IntelligenceOnlyFence;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;

/**
 * The /admin menu as people use it (docs/clarto/sistema-navegacion-saas.md): daily work first, administration at the
 * bottom. Bound in place of Filament's manager (ClartoServiceProvider), it only regroups the entries Filament already
 * decided to show, by the address of their screen, so the sidebar, «Buscar en el menú», «Preguntar a CLARTO» and the
 * links of the manual all follow it.
 *
 * It grants nothing: who may open a screen is still decided by its policy and the panel's fences, whose own rules are
 * asked here so that a refused screen is not listed either. An entry missing from GROUPS is never lost: it keeps the
 * group its module gave it, after the workspace (SidebarNavigationTest fails until it is given a place).
 */
final class SidebarNavigation extends NavigationManager
{
    /** Group key (lang navegacion.grupos) => its icon and its screens in order, by address under /admin/{company}/. */
    public const GROUPS = [
        'inicio' => ['heroicon-o-home', ['', 'informe-semanal/mis-novedades', 'informe-semanal', 'estadisticas']],
        'inmuebles' => ['heroicon-o-building-office-2', ['properties', 'listings', 'propietarios', 'propietarios-pendientes', 'alquileres-unidades', 'inspections', 'maintenance-requests', 'management-records', 'vendor-quotes', 'work-orders']],
        'contactos' => ['heroicon-o-user-group', ['parties', 'leads', 'solicitudes-inmuebles', 'solicitudes-por-vincular', 'match-profiles', 'property-saved-searches', 'colaboradores']],
        'operaciones' => ['heroicon-o-key', ['viewings', 'offers', 'traspasos', 'sales-progressions', 'alquileres', 'lettings', 'rental-applications', 'lease-agreements', 'alquileres-habilitaciones', 'notas-cobro', 'albaranes', 'articulos-albaran']],
        'comunicaciones' => ['heroicon-o-envelope', ['correo-entrante', 'whatsapp-enviados']],
        'marketing' => ['heroicon-o-megaphone', ['marketing-campaigns', 'news-articles', 'portal-reports', 'rightmove-syncs', 'zoopla-syncs', 'on-the-market-syncs', 'onthemarket-syncs']],
        'valoraciones' => ['heroicon-o-chart-bar', ['valoraciones', 'valoraciones-manuales', 'inteligencia/estudios', 'inteligencia/comparables', 'inteligencia/casafari/particulares', 'inteligencia/casafari/consultas', 'inteligencia/casafari/informes', 'inteligencia/casafari/zonas', 'inteligencia/casafari/consumo', 'inteligencia/captacion']],
        'documentacion' => ['heroicon-o-document-text', ['instructions', 'formularios', 'firmas']],
        'herramientas' => ['heroicon-o-lifebuoy', ['preguntar-a-clarto', 'procesos', 'manual', 'solicitud-mejoras']],
        'organizacion' => ['heroicon-o-building-library', ['users', 'teams', 'shield/roles', 'agencies', 'branches', 'documentacion-empresa', 'gestion-procesos', 'procesos-areas', 'procesos-puestos', 'procesos-asignaciones']],
        'configuracion' => ['heroicon-o-cog-6-tooth', ['manage-site-settings', 'proveedores', 'whatsapp', 'modulos', 'ajustes-valoraciones', 'alquileres-ajustes', 'inteligencia/instrucciones-ia', 'property-categories', 'property-templates', 'status-definitions', 'territories', 'regions', 'cities', 'districts']],
        'tecnica' => ['heroicon-o-wrench-screwdriver', ['activity-logs', 'installation-setup', 'media-documents', 'overview-*']],
    ];

    /** Groups of the lower zone, «Administración». */
    public const ADMINISTRATION = ['organizacion', 'configuracion', 'tecnica'];

    /** @return array<NavigationGroup> */
    public function get(): array
    {
        $groups = parent::get();
        if ($this->panel->getId() !== 'admin') {
            return $groups;
        }

        $placed = $unplaced = [];
        foreach ($groups as $group) {
            foreach ($group->getItems() as $item) {
                $url = (string) $item->getUrl();
                if ($url !== '' && self::refused($url)) {
                    continue;
                }
                $screen = PanelScreens::path($url);
                [$key, $order] = self::placeOf($screen) ?? [null, 0];
                if ($key === null) {
                    $unplaced[(string) $group->getLabel()][] = $item;

                    continue;
                }
                $placed[$key][$order][] = self::named($item, $screen);
            }
        }

        $menu = [];
        foreach (self::GROUPS as $key => [$icon]) {
            if ($key === self::ADMINISTRATION[0]) {
                foreach ($unplaced as $label => $items) {
                    $menu[] = NavigationGroup::make($label === '' ? __('navegacion.otros') : (string) $label)->icon('heroicon-o-ellipsis-horizontal-circle')->items($items);
                }
            }
            if (isset($placed[$key])) {
                ksort($placed[$key]);
                $menu[$key] = NavigationGroup::make(__("navegacion.grupos.{$key}"))->icon($icon)->items(array_merge(...$placed[$key]));
            }
        }

        return self::zones($menu);
    }

    /** @return array{0: string, 1: int}|null group key and position of a screen */
    public static function placeOf(string $screen): ?array
    {
        foreach (self::GROUPS as $key => [, $screens]) {
            foreach ($screens as $order => $pattern) {
                if ($pattern === $screen || (str_contains($pattern, '*') && fnmatch($pattern, $screen))) {
                    return [$key, $order];
                }
            }
        }

        return null;
    }

    /** The rules that hide or refuse a screen already, asked one by one: none is added here. */
    private static function refused(string $url): bool
    {
        return ClartoNavigation::hiddenFromMenu($url) || ! AdminScreenFence::allowsUrl($url) || ! IntelligenceOnlyFence::allowsUrl($url);
    }

    /** A label that only made sense next to its old group («Manuales» in «Valoraciones») gets its full name. */
    private static function named(NavigationItem $item, string $screen): NavigationItem
    {
        return trans()->has("navegacion.pantallas.{$screen}") ? $item->label(__("navegacion.pantallas.{$screen}")) : $item;
    }

    /**
     * Marks where each zone begins (the caption and the space above it are CSS: resources/views/filament/sidebar.blade.php).
     *
     * @param  array<int|string, NavigationGroup>  $menu
     * @return list<NavigationGroup>
     */
    private static function zones(array $menu): array
    {
        $started = [];
        foreach ($menu as $key => $group) {
            $zone = in_array($key, self::ADMINISTRATION, true) ? 'administracion' : 'trabajo';
            if (! isset($started[$zone])) {
                $started[$zone] = true;
                $group->extraSidebarAttributes(['class' => "cl-zone cl-zone--{$zone}", 'data-zone' => __("navegacion.zonas.{$zone}")]);
            }
        }

        return array_values($menu);
    }
}
