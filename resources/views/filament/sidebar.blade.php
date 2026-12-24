{{-- Side menu of every panel, in the sizes of the Corporate SaaS Navigation System (docs/clarto/sistema-navegacion-saas.md).
     Plain CSS over Filament's own classes: no copied view, no build. Zones come from App\Filament\SidebarNavigation. --}}
<style>
    .fi-sidebar { --cl-row: 2.25rem; --cl-subrow: 2rem; --cl-text: .8125rem; --cl-icon: 1.125rem; --cl-bar: var(--gray-50); --sidebar-footer-margin-x: .75rem; }
    .dark .fi-sidebar { --cl-bar: var(--gray-950); }

    /* Header: company selector */
    .fi-sidebar .fi-tenant-menu { margin: .5rem .75rem 0; }
    .fi-sidebar .fi-tenant-menu-trigger { padding: .25rem .5rem; gap: .5rem; }
    .fi-sidebar .fi-tenant-menu-trigger-text { min-width: 0; }
    .fi-sidebar .fi-tenant-menu-trigger-tenant-name { max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .fi-sidebar .fi-tenant-menu-trigger .fi-avatar { width: 1.75rem; height: 1.75rem; }
    .fi-sidebar-header-controls::after { margin: .5rem .75rem 0; }

    /* Middle: the only part that scrolls, and only when it has to */
    .fi-sidebar .fi-sidebar-nav { padding: 0 .75rem .75rem; gap: 0; scrollbar-gutter: auto; scrollbar-width: thin; }
    .fi-sidebar .fi-sidebar-nav-groups { margin: 0; gap: .125rem; flex: 1 0 auto; }
    .fi-sidebar .fi-sidebar-group, .fi-sidebar .fi-sidebar-group-items { gap: .0625rem; }

    .fi-sidebar .fi-sidebar-group-btn { min-height: var(--cl-row); padding: 0 .125rem 0 .5rem; gap: .5rem; border-radius: .5rem; }
    .fi-sidebar .fi-sidebar-group-btn:hover { background: var(--gray-100); }
    .dark .fi-sidebar .fi-sidebar-group-btn:hover { background: rgb(255 255 255 / .05); }
    .fi-sidebar .fi-sidebar-group-label { min-width: 0; font-size: var(--cl-text); line-height: 1.25rem; font-weight: 500; color: var(--gray-700); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dark .fi-sidebar .fi-sidebar-group-label { color: var(--gray-200); }
    .fi-sidebar .fi-sidebar-group.fi-active .fi-sidebar-group-label { color: var(--primary-700); }
    .dark .fi-sidebar .fi-sidebar-group.fi-active .fi-sidebar-group-label { color: var(--primary-400); }
    .fi-sidebar .fi-sidebar-group-btn > .fi-icon, .fi-sidebar .fi-sidebar-group-dropdown-trigger-btn > .fi-icon,
    .fi-sidebar .fi-sidebar-item-btn > .fi-icon { width: var(--cl-icon); height: var(--cl-icon); flex: none; color: var(--gray-500); }
    .dark .fi-sidebar .fi-sidebar-group-btn > .fi-icon, .dark .fi-sidebar .fi-sidebar-group-dropdown-trigger-btn > .fi-icon,
    .dark .fi-sidebar .fi-sidebar-item-btn > .fi-icon { color: var(--gray-400); }
    .fi-sidebar .fi-sidebar-group.fi-active .fi-sidebar-group-btn > .fi-icon { color: var(--primary-700); }
    .dark .fi-sidebar .fi-sidebar-group.fi-active .fi-sidebar-group-btn > .fi-icon { color: var(--primary-400); }
    .fi-sidebar .fi-sidebar-group-collapse-btn { width: 1.5rem; height: 1.5rem; margin: 0; }
    .fi-sidebar .fi-sidebar-group-collapse-btn .fi-icon { width: 1rem; height: 1rem; }

    .fi-sidebar .fi-sidebar-item-btn { min-height: var(--cl-subrow); padding: 0 .5rem; gap: .5rem; }
    .fi-sidebar .fi-sidebar-item-label { font-size: var(--cl-text); line-height: 1.25rem; }
    .fi-sidebar .fi-sidebar-item-grouped-border { width: var(--cl-icon); height: var(--cl-subrow); flex: none; }
    .fi-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn { background: color-mix(in oklab, var(--primary-500) 12%, transparent); }

    /* Keyboard: the same visible ring on everything the menu can focus */
    .fi-sidebar a:focus-visible, .fi-sidebar button:focus-visible { outline: 2px solid var(--primary-600); outline-offset: -2px; }

    /* Zones: work on top, administration resting on the bottom while there is room for it */
    .fi-sidebar.fi-sidebar-open .cl-zone::before { content: attr(data-zone); padding: .375rem .5rem .125rem; font-size: .6875rem; line-height: 1rem; font-weight: 600; color: var(--gray-500); }
    .dark .fi-sidebar.fi-sidebar-open .cl-zone::before { color: var(--gray-400); }
    .fi-sidebar .cl-zone--administracion { margin-top: auto; }
    .fi-sidebar.fi-sidebar-open .cl-zone--administracion::before { margin-top: .5rem; border-top: 1px solid var(--gray-200); padding-top: .5rem; }
    .dark .fi-sidebar.fi-sidebar-open .cl-zone--administracion::before { border-color: rgb(255 255 255 / .1); }
    .fi-sidebar:not(.fi-sidebar-open) .cl-zone--administracion::before { content: ''; margin: .375rem .5rem; border-top: 1px solid var(--gray-300); }
    .dark .fi-sidebar:not(.fi-sidebar-open) .cl-zone--administracion::before { border-color: rgb(255 255 255 / .15); }

    @media (min-width: 64rem) {
        .fi-sidebar:not(.fi-sidebar-open) .fi-sidebar-nav { padding: 0 0 .75rem; scrollbar-gutter: auto; }
        .fi-sidebar:not(.fi-sidebar-open) .fi-sidebar-nav-groups { margin-inline: auto; }
        .fi-sidebar:not(.fi-sidebar-open) .fi-tenant-menu { margin-inline: .5rem; }
        .fi-sidebar .fi-sidebar-group-dropdown-trigger-btn { min-height: var(--cl-row); padding: 0; }
    }
    /* On a phone the menu lies over the page (white) and is used with a finger */
    @media (max-width: 63.99rem) {
        .fi-sidebar { --sidebar-width: 18.5rem; --cl-bar: #fff; --cl-row: 2.75rem; --cl-subrow: 2.5rem; --cl-text: .875rem; }
        .dark .fi-sidebar { --cl-bar: var(--gray-900); }
        .fi-sidebar .fi-sidebar-group-collapse-btn { width: 2.5rem; height: 2.5rem; }
    }
</style>