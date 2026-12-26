{{-- What the screens of «Captación automatizada» share. Colours come from the panel's own variables, so dark mode follows. --}}
@once
<style>
    .cap { display: grid; gap: 1.5rem; font-size: .875rem; line-height: 1.5; min-width: 0; }
    .cap h3 { font-size: 1rem; font-weight: 600; margin: 0 0 .5rem; }
    .cap small, .cap .cap-soft { color: var(--gray-600); font-size: .8125rem; }
    .dark .cap small, .dark .cap .cap-soft { color: var(--gray-400); }
    .cap a { color: var(--primary-700); text-decoration: underline; text-underline-offset: 2px; }
    .dark .cap a { color: var(--primary-400); }
    .cap a:focus-visible, .cap button:focus-visible, .cap [tabindex]:focus-visible, .cap summary:focus-visible { outline: 2px solid var(--primary-600); outline-offset: 2px; border-radius: .25rem; }
    .cap-cards { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); }
    .cap-box { border: 1px solid rgba(128,128,128,.3); border-radius: .75rem; padding: .75rem 1rem; min-width: 0; overflow-wrap: anywhere; }
    .cap-card { display: grid; gap: .15rem; align-content: start; }
    .cap-card strong { font-size: 1.375rem; line-height: 1.3; font-variant-numeric: tabular-nums; }
    .cap-two { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
    @media (min-width: 64rem) { .cap-two { grid-template-columns: repeat(2, minmax(0, 1fr)); } .cap-two--wide { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
    .cap-list { display: grid; gap: .5rem; margin: 0; padding: 0; list-style: none; }
    .cap-list > li { border-bottom: 1px solid rgba(128,128,128,.2); padding-bottom: .5rem; }
    .cap-list > li:last-child { border-bottom: 0; padding-bottom: 0; }
    .cap-dot::before { content: ''; display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; margin-inline-end: .4rem; background: var(--gray-400); }
    .cap-dot--si::before { background: var(--success-600); }
    .cap-dot--mal::before { background: var(--danger-600); }
    .cap-bars { display: grid; gap: .35rem; }
    .cap-bar { display: grid; grid-template-columns: minmax(7rem, 11rem) minmax(0, 1fr) auto; gap: .75rem; align-items: center; }
    .cap-bar i { display: block; height: .75rem; border-radius: .25rem; background: var(--primary-600); min-width: 2px; }
    .cap-bar b { font-variant-numeric: tabular-nums; font-weight: 600; }
    .cap-scroll { overflow-x: auto; }
    .cap-table { width: 100%; border-collapse: collapse; overflow-wrap: normal; }
    .cap-table th, .cap-table td { text-align: start; padding: .5rem .5rem .5rem 0; border-bottom: 1px solid rgba(128,128,128,.25); vertical-align: top; }
    .cap-table .n { text-align: end; font-variant-numeric: tabular-nums; }
    .cap-tag { display: inline-block; border: 1px solid rgba(128,128,128,.4); border-radius: 1rem; padding: .05rem .55rem; font-size: .75rem; }
    .cap-tag--ojo { border-color: var(--warning-600); color: var(--warning-700); }
    .dark .cap-tag--ojo { color: var(--warning-400); }
    .cap-btn { display: inline-flex; align-items: center; min-height: 2.5rem; padding: 0 .75rem; border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; background: transparent; font-weight: 500; cursor: pointer; }
    .cap-btn:hover { background: rgba(128,128,128,.12); }
    .cap-dl { display: grid; grid-template-columns: minmax(0, 1fr); gap: .5rem 1rem; margin: 0; }
    @media (min-width: 40rem) { .cap-dl { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    .cap-dl dt { color: var(--gray-600); font-size: .8125rem; }
    .dark .cap-dl dt { color: var(--gray-400); }
    .cap-dl dd { margin: 0; }
    .cap-msg { white-space: pre-wrap; border-radius: .75rem; padding: .6rem .8rem; background: rgba(128,128,128,.12); max-width: 40rem; }
    .cap-msg--out { background: color-mix(in srgb, var(--primary-600) 14%, transparent); margin-inline-start: auto; }
    .cap-board { display: grid; gap: .75rem; }
    .cap-col { border: 1px solid rgba(128,128,128,.25); border-radius: .75rem; padding: .75rem; min-width: 0; }
    .cap-col h3 { display: flex; justify-content: space-between; gap: .5rem; font-size: .875rem; }
    .cap-col .cap-box > a { justify-self: start; min-height: 1.5rem; display: inline-flex; align-items: center; }
    .cap-col .cap-box { margin-top: .5rem; display: grid; gap: .25rem; padding: .6rem .75rem; }
    @media (min-width: 48rem) { .cap-board { grid-auto-flow: column; grid-auto-columns: 15.5rem; overflow-x: auto; align-items: start; padding-bottom: .75rem; } }
</style>
@endonce
