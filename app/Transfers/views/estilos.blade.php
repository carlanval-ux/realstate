{{--
    What the screens of «Traspasos» share. Colours come from the panel's own variables, so dark mode follows. The summary
    is a column that stays in view on wide windows and, below that, a bar at the foot with the total that opens upwards.
--}}
@once
<style>
    .tra { display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; font-size: .875rem; line-height: 1.5; min-width: 0; overflow-wrap: anywhere; }
    .tra p, .tra h3, .tra h4 { margin: 0; }
    .tra h3 { font-size: 1rem; font-weight: 600; }
    .tra h4 { font-weight: 600; }
    .tra-soft { color: var(--gray-600); font-size: .8125rem; }
    .dark .tra-soft { color: var(--gray-400); }
    .tra a { color: var(--primary-700); text-decoration: underline; text-underline-offset: 2px; }
    .dark .tra a { color: var(--primary-400); }
    .tra :is(a, button, summary, [tabindex]):focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; border-radius: .25rem; }
    .tra-box { border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .85rem 1rem; min-width: 0; }
    .tra-aviso { padding: .5rem .85rem; border-radius: .5rem; border-inline-start: 4px solid var(--gray-500); background: rgba(128,128,128,.12); }
    .tra-aviso--ojo { border-color: var(--warning-600); }
    .tra-aviso--mal { border-color: var(--danger-600); }
    .tra-aviso--bien { border-color: var(--success-600); }
    .tra-lineas { display: grid; gap: .3rem; margin: 0; }
    .tra-lineas > div { display: flex; justify-content: space-between; align-items: baseline; gap: .25rem 1rem; }
    .tra-lineas dt { min-width: 0; }
    .tra-lineas dd { margin: 0; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .tra-lineas .tra-sub { padding-inline-start: .85rem; }
    .tra-lineas .tra-suma { border-top: 1px solid rgba(128,128,128,.3); padding-top: .3rem; font-weight: 600; }
    .tra-total { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 0 1rem; }
    .tra-total strong { font-size: 1.5rem; line-height: 1.3; font-variant-numeric: tabular-nums; }
    .tra-pagadores { display: grid; gap: .5rem; margin: 0; padding: 0; list-style: none; }
    .tra-pagadores > li { border-top: 1px solid rgba(128,128,128,.3); padding-top: .5rem; display: grid; gap: .15rem; }
    .tra-fila { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: .15rem 1rem; }
    .tra-fila > strong { font-variant-numeric: tabular-nums; }
    .tra-botones { display: flex; flex-wrap: wrap; gap: .4rem; }
    .tra-btn { display: inline-flex; justify-self: start; align-items: center; min-height: 2.25rem; padding: .2rem .75rem; border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; background: transparent; font: inherit; font-weight: 500; text-align: start; cursor: pointer; }
    .tra-btn:hover { background: rgba(128,128,128,.12); }
    .tra-btn[disabled] { opacity: .6; cursor: wait; }
    .tra-btn--si { border-color: var(--success-600); }
    .tra-tag { display: inline-block; border: 1px solid rgba(128,128,128,.4); border-radius: 1rem; padding: .05rem .6rem; font-size: .75rem; }
    .tra-tag--aceptado { border-color: var(--success-600); }
    .tra-tag--rechazado { border-color: var(--danger-600); }
    .tra-tag--caducado { border-color: var(--warning-600); }
    .tra-scroll { overflow-x: auto; }
    .tra-tabla { width: 100%; border-collapse: collapse; overflow-wrap: normal; }
    .tra-tabla :is(th, td) { text-align: start; padding: .45rem .75rem .45rem 0; border-bottom: 1px solid rgba(128,128,128,.25); vertical-align: top; }
    .tra-tabla thead th { font-weight: 600; }
    .tra-tabla thead th:not(.n, :has(~ .n)) { min-width: 8rem; }
    .tra-tabla tbody th { font-weight: 500; }
    .tra-tabla .n { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .tra-lista { display: grid; gap: .5rem; margin: 0; padding: 0; list-style: none; }
    .tra-lista > li { border-bottom: 1px solid rgba(128,128,128,.2); padding-bottom: .5rem; }
    .tra-sr { position: absolute; width: 1px; height: 1px; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    .tra-lado { display: none; }
    .tra-barra { position: fixed; inset-inline: 0; bottom: 0; z-index: 10; background: #fff; border-top: 1px solid rgba(128,128,128,.4); box-shadow: 0 -4px 16px rgba(0,0,0,.08); padding: .5rem 1rem calc(.5rem + env(safe-area-inset-bottom)); }
    .dark .tra-barra { background: var(--gray-900); }
    .tra-barra summary { display: flex; justify-content: space-between; align-items: center; gap: .75rem; min-height: 2.75rem; cursor: pointer; list-style: none; }
    .tra-barra summary::-webkit-details-marker { display: none; }
    .tra-barra summary strong { font-size: 1.25rem; font-variant-numeric: tabular-nums; }
    .tra-barra summary > :last-child { flex: none; text-decoration: underline; text-underline-offset: 2px; }
    .tra-barra details > div { max-height: 60vh; max-height: 60dvh; overflow-y: auto; padding-block: .5rem; }
    .tra-barra .tra-menos, .tra-barra details[open] .tra-mas { display: none; }
    .tra-barra details[open] .tra-menos { display: inline; }
    @media (max-width: 1279.98px) {
        .fi-page:has(.tra-barra) { padding-bottom: 9rem; }
        body:has(.tra-barra) .cl-chat__fab { bottom: calc(4.75rem + env(safe-area-inset-bottom)); }
        body:has(.tra-barra details[open]) .cl-chat__fab { display: none; }
    }
    @media (min-width: 1024px) { .tra-barra { inset-inline-start: var(--sidebar-width, 20rem); } }
    @media (min-width: 1280px) {
        .tra-barra { display: none; }
        .tra-lado { display: block; position: sticky; top: 5.5rem; max-height: calc(100vh - 7rem); overflow-y: auto; }
    }
</style>
@endonce
