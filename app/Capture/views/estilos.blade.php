{{--
    What the screens of «Captación automatizada» and the figures of CASAFARI share. Colours come from the panel's own
    variables, so dark mode follows; what changes with the room looks at the room there is, not at the window: with the
    menu open they are very different.
--}}
@once
<style>
    .cap { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; font-size: .875rem; line-height: 1.5; min-width: 0; container-type: inline-size; }
    .cap h3 { font-size: 1rem; font-weight: 600; margin: 0 0 .5rem; }
    .cap p { margin: 0 0 .5rem; }
    .cap small, .cap .cap-soft { color: var(--gray-600); font-size: .8125rem; }
    .dark .cap small, .dark .cap .cap-soft { color: var(--gray-400); }
    .cap a { color: var(--primary-700); text-decoration: underline; text-underline-offset: 2px; }
    .dark .cap a { color: var(--primary-400); }
    .cap a:focus-visible, .cap button:focus-visible, .cap input:focus-visible, .cap [tabindex]:focus-visible, .cap summary:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; border-radius: .25rem; }
    .cap-banda { font-size: .875rem; line-height: 1.5; margin: 0; padding: .5rem .85rem; border-radius: .5rem; border-inline-start: 4px solid var(--gray-500); background: rgba(128,128,128,.12); }
    .cap-banda--parada { border-color: var(--danger-600); }
    .cap-banda--real { border-color: var(--success-600); }
    .cap-banda--simulacion { border-color: var(--warning-600); }
    .cap-cards { display: grid; gap: .6rem; grid-template-columns: repeat(auto-fit, minmax(9.25rem, 1fr)); }
    @container (min-width: 34rem) { .cap-cards { grid-template-columns: repeat(var(--mitad, 3), minmax(0, 1fr)); } }
    @container (min-width: 50rem) { .cap-cards { grid-template-columns: repeat(var(--fila, 6), minmax(0, 1fr)); } }
    .cap-box { border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .75rem 1rem; min-width: 0; overflow-wrap: anywhere; }
    .cap-card { display: grid; gap: .1rem; align-content: start; text-align: start; padding: .6rem .85rem; background: transparent; }
    .cap-card strong { font-size: 1.375rem; line-height: 1.3; font-variant-numeric: tabular-nums; }
    .cap-card--ojo { border-inline-start: 4px solid var(--warning-600); }
    button.cap-card { cursor: pointer; font: inherit; }
    button.cap-card:hover, .cap-seg button:hover { background: rgba(128,128,128,.1); }
    button.cap-card[aria-pressed='true'] { border-color: var(--primary-600); box-shadow: inset 0 0 0 1px var(--primary-600); background: color-mix(in srgb, var(--primary-600) 8%, transparent); }
    .cap-spark { width: 100%; height: 1.25rem; overflow: visible; }
    .cap-spark polyline { fill: none; stroke: var(--gray-500); stroke-width: 2; vector-effect: non-scaling-stroke; stroke-linejoin: round; }
    .cap-period { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .85rem; }
    .cap-period label { display: inline-flex; align-items: center; gap: .4rem; }
    .cap-period input { min-height: 2.25rem; padding: 0 .5rem; border: 1px solid rgba(128,128,128,.6); border-radius: .5rem; background: transparent; color: inherit; font: inherit; }
    .dark .cap-period input { color-scheme: dark; }
    .cap-seg { display: inline-flex; flex-wrap: wrap; gap: .25rem; padding: .2rem; border: 1px solid rgba(128,128,128,.35); border-radius: .65rem; }
    .cap-seg button { min-height: 2rem; padding: 0 .75rem; border-radius: .45rem; font: inherit; font-weight: 500; cursor: pointer; background: transparent; }
    .cap-seg button[aria-pressed='true'] { background: color-mix(in srgb, var(--primary-600) 16%, transparent); box-shadow: inset 0 0 0 1px var(--primary-600); }
    .cap-two { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
    @container (min-width: 40rem) { .cap-two { grid-template-columns: repeat(2, minmax(0, 1fr)); } .cap-two--wide { grid-template-columns: minmax(0, 1fr); } }
    @container (min-width: 54rem) { .cap-two--wide { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
    .cap-buscador { gap: .5rem; }
    .cap-buscador > div:empty { display: none; }
    .cap-pila { display: grid; gap: 1rem; min-width: 0; }
    .cap-cabeza { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: .25rem 1rem; margin-bottom: .5rem; }
    .cap-cabeza h3 { margin: 0; }
    .cap-list { display: grid; gap: .5rem; margin: 0; padding: 0; list-style: none; }
    .cap-list > li { border-bottom: 1px solid rgba(128,128,128,.2); padding-bottom: .5rem; }
    .cap-list > li:last-child { border-bottom: 0; padding-bottom: 0; }
    .cap-list--ancha { grid-template-columns: repeat(auto-fit, minmax(min(15rem, 100%), 1fr)); gap: .75rem 1.5rem; }
    .cap-list.cap-list--ancha > li { border-bottom: 0; padding-bottom: 0; }
    .cap-chips { display: flex; flex-wrap: wrap; gap: .4rem .5rem; margin: 0; padding: 0; list-style: none; }
    .cap-chips > li { border: 1px solid rgba(128,128,128,.3); border-radius: 1rem; padding: .15rem .7rem; }
    .cap-dot::before { content: ''; display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; margin-inline-end: .4rem; background: var(--gray-400); }
    .cap-dot--si::before { background: var(--success-600); }
    .cap-dot--mal::before { background: var(--danger-600); }
    .cap-bars { display: grid; gap: .3rem; }
    .cap-bar { display: grid; grid-template-columns: minmax(6rem, 10rem) minmax(0, 1fr) auto; gap: .75rem; align-items: center; }
    .cap-bar i { display: block; height: .75rem; border-radius: 0 .25rem .25rem 0; background: #0f8a77; }
    .cap-bar b { font-variant-numeric: tabular-nums; font-weight: 600; }
    .cap-meter { height: .4rem; border-radius: 1rem; background: rgba(128,128,128,.25); overflow: hidden; }
    .cap-meter i { display: block; height: 100%; background: #0f8a77; }
    .cap-meter--ojo i { background: var(--warning-600); }
    .cap-chart { min-width: 0; }
    .cap-more { margin-top: .4rem; }
    .cap summary { min-height: 1.5rem; }
    .cap-more > summary { cursor: pointer; min-height: 1.5rem; font-size: .8125rem; text-decoration: underline; text-underline-offset: 2px; width: fit-content; }
    .cap-scroll { overflow-x: auto; }
    .cap-scroll--alto { max-height: 26rem; overflow-y: auto; }
    .cap-table { width: 100%; border-collapse: collapse; overflow-wrap: normal; }
    .cap-table th, .cap-table td { text-align: start; padding: .45rem .5rem .45rem 0; border-bottom: 1px solid rgba(128,128,128,.25); vertical-align: top; }
    .cap-table tbody th { font-weight: 500; }
    .cap-table .n { text-align: end; font-variant-numeric: tabular-nums; }
    @container (max-width: 34rem) { .cap-table .ancho { display: none; } }
    .cap-tag { display: inline-block; border: 1px solid rgba(128,128,128,.4); border-radius: 1rem; padding: .05rem .55rem; font-size: .75rem; }
    .cap-tag--ojo { border-color: var(--warning-600); color: var(--warning-700); }
    .dark .cap-tag--ojo { color: var(--warning-400); }
    .cap-btn { display: inline-flex; align-items: center; min-height: 2.25rem; padding: 0 .75rem; border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; background: transparent; font-weight: 500; cursor: pointer; }
    .cap-btn:hover { background: rgba(128,128,128,.12); }
    .cap-dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: .5rem 1rem; margin: 0; }
    .cap-dl dt { color: var(--gray-600); font-size: .8125rem; }
    .dark .cap-dl dt { color: var(--gray-400); }
    .cap-dl dd { margin: 0; }
    .cap-msg { white-space: pre-wrap; border-radius: .75rem; padding: .6rem .8rem; background: rgba(128,128,128,.12); max-width: 40rem; }
    .cap-msg--out { background: color-mix(in srgb, var(--primary-600) 14%, transparent); margin-inline-start: auto; }
    .cap-cols { display: grid; gap: .6rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
    .cap-col { border: 1px solid rgba(128,128,128,.25); border-radius: .75rem; padding: .6rem; min-width: 0; display: none; }
    .cap-col--abierta { display: block; }
    .cap-col h3 { font-size: .875rem; }
    .cap-col > div { display: grid; gap: .5rem; max-height: 32rem; overflow-y: auto; align-content: start; }
    .cap-col .cap-box { display: grid; gap: .15rem; padding: .5rem .65rem; border-radius: .5rem; }
    .cap-col .cap-box > div { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: .15rem .5rem; }
    .cap-mini { min-height: 1.5rem; padding: 0; background: transparent; font: inherit; font-size: .8125rem; text-decoration: underline; text-underline-offset: 2px; cursor: pointer; }
    @container (min-width: 36rem) { .cap-pasos { grid-template-columns: repeat(var(--fases, 5), minmax(0, 1fr)); } }
    @container (min-width: 54rem) { .cap-cols--todas { grid-template-columns: repeat(var(--fases, 5), minmax(0, 1fr)); } .cap-cols--todas .cap-col { display: block; } }
    .cap-cols--una .cap-col > div { grid-template-columns: repeat(auto-fill, minmax(min(16rem, 100%), 1fr)); max-height: none; }
    .cap-contrato { max-height: 60vh; overflow: auto; overflow-wrap: anywhere; padding: 1rem 1.25rem; border: 1px solid rgba(128,128,128,.35); border-radius: .75rem; font-size: .875rem; line-height: 1.6; }
    .cap-contrato:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; }
    .cap-contrato h4 { font-weight: 600; margin: 1rem 0 .35rem; }
    .cap-contrato p { margin: 0 0 .6rem; }
    .cap-contrato table { width: 100%; border-collapse: collapse; margin: 0 0 .75rem; }
    .cap-contrato td { border: 1px solid rgba(128,128,128,.35); padding: .35rem .5rem; vertical-align: top; }
    .cap-contrato td p { margin: 0; }
    @media (max-width: 639.98px) {
        .fi-ta-table-stacked-on-mobile tbody > tr.fi-ta-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .fi-ta-table-stacked-on-mobile tr.fi-ta-row > .fi-ta-cell:is(.fi-ta-selection-cell + *, .fi-ta-cell-titulo, .fi-ta-cell-nombre) { grid-column: 1 / -1; }
    }
</style>
@endonce
