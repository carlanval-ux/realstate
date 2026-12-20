<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ImprovementRequest;
use App\Models\User;
use App\Valuations\ValuationAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin screens that only asked for panel access (any «staff», even without a single permission, opened them):
 * each now asks for its own permission or, when it has none, the company's administration. Persistent panel
 * middleware, so Livewire actions of those screens are checked too. Inventory and decisions: PR «permisos de
 * pantallas de /admin». A screen not listed here decides for itself (Shield policy or its own check); the dashboard,
 * the manual and «Incidencias y mejoras» stay open to everyone in the panel.
 */
final class AdminScreenFence
{
    /** First path segment under /admin/{company}/ => who may open it: 'admin' (company administration or super_admin), 'super_admin', or a permission. */
    public const SCREENS = [
        'albaranes' => 'admin', 'articulos-albaran' => 'admin', 'notas-cobro' => 'admin',
        'colaboradores' => 'admin', 'estadisticas' => 'admin', 'news-articles' => 'admin', 'property-saved-searches' => 'admin',
        'propietarios' => 'admin', 'propietarios-pendientes' => 'admin',
        'solicitudes-inmuebles' => 'admin', 'solicitudes-por-vincular' => 'admin', 'solicitudes-ajustes' => 'admin',
        'whatsapp-enviados' => 'admin', 'manage-site-settings' => 'admin', 'teams' => 'admin',
        'overview-*' => 'super_admin',   // technical overviews of the modules, already hidden from everyone else's menu
        'valoraciones' => ValuationAccess::VIEW, 'valoraciones-manuales' => ValuationAccess::VIEW,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! preg_match('#^admin/([^/]+)/([^/]+)#', $request->path(), $m) || self::allows($user, $m[1], $m[2])) {
            return $next($request);
        }

        abort(403);
    }

    /** For links the panel lists itself (global search): false when the fence would refuse that /admin URL. */
    public static function allowsUrl(string $url): bool
    {
        $user = auth()->user();

        return ! $user instanceof User || ! preg_match('#^/?admin/([^/]+)/([^/?]+)#', (string) parse_url($url, PHP_URL_PATH), $m) || self::allows($user, $m[1], $m[2]);
    }

    /** CSS that hides from the menu the screens the current user may not open (and the groups left empty). */
    public static function navigationCss(): string
    {
        $user = auth()->user();
        $team = Filament::getTenant()?->getKey();
        if (! $user instanceof User || $team === null) {
            return '';
        }
        $denied = collect(array_keys(self::SCREENS))->reject(fn (string $s): bool => str_contains($s, '*') || self::allows($user, (string) $team, $s))
            ->map(fn (string $s): string => 'a[href$="/'.$s.'"]');
        if ($denied->isEmpty()) {
            return '';
        }
        $items = $denied->map(fn (string $a): string => ".fi-sidebar-item:has(> {$a})")->implode(",\n");
        $others = $denied->map(fn (string $a): string => ":not({$a})")->implode('');

        return "<style>\n{$items},\n.fi-sidebar-group:not(:has(a{$others})) { display: none !important; }\n</style>";
    }

    public static function allows(User $user, string $teamId, string $screen): bool
    {
        $rule = collect(self::SCREENS)->first(fn (string $rule, string $pattern): bool => fnmatch($pattern, $screen));
        if ($rule === null || $user->isSuperAdmin()) {
            return true;
        }

        return match ($rule) {
            'super_admin' => false,
            'admin' => ImprovementRequest::isTeamAdmin($user, $teamId),
            default => ValuationAccess::allows($user, $teamId, $rule),
        };
    }
}
