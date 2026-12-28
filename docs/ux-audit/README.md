# UX and accessibility baseline

Baseline audit of the main screens. It records what was measured; it fixes nothing.

- Date: 27 December 2026. Code: `main` at `fa71ab99`, default theme settings.
- Data: fictitious only, from the repository seeders (nine `[TEST]` properties, one administrator).
- Browser: Chromium, real rendering against a local server with SQLite. Assets built with `npm run build`.
- Target: WCAG 2.2 AA and the rules in [`DESIGN.md`](../../DESIGN.md).

## Verdict

**Not ready.** The public property journey does not work: a visitor sees an empty, unstyled list, and every property page answers 403. The home page advertises a developer boilerplate and never links to properties. The admin panel is usable and reads well at 100 % text, but it has untranslated labels, a very wide table and weak focus indicators.

| Area | Verdict | Main reason |
|---|---|---|
| Home | Not ready | Wrong content for the product; overflows at 320 px |
| Listing and search | Not ready | Always loads empty; no stylesheet |
| Property page | Not ready | 403 for everyone |
| Contact | Not ready | Bare browser controls, errors not linked to fields |
| Admin sign-in | Acceptable | Minor findings only |
| Admin property list | Needs work | 3,869 px table, raw translation keys, 308 tab stops |
| Admin property form | Needs work | Raw key in a required label; unusable on phones at 200 % text |

## Coverage

Each screen was measured at 320, 390, 768 and 1440 px, in light and dark, at 100 % and 200 % text (root font size). Keyboard focus was recorded at 390 and 1440 px. Error, empty and loading states were captured at the points listed under "States".

| Screen | Route |
|---|---|
| Home | `/` |
| Listing | `/properties`, as a visitor and signed in |
| Property page | `/properties/1`, as a visitor and signed in |
| Contact | `/contact` |
| Admin sign-in | `/admin/login` |
| Admin list | `/admin/{team}/properties` |
| Admin form | `/admin/{team}/properties/create` |

Because the listing and property page do not work as shipped, they were measured a second time with a temporary local bootstrap that adds the `web` middleware to those routes in memory. These results are marked **diagnostic**. No repository file was changed for it.

## Findings

Priorities: **P0** blocks the product, **P1** blocks some users or breaks AA on a main task, **P2** should be fixed, **P3** polish.

### P0

**UX-01. Property pages run without a session.** `modules/real-estate-properties-livewire/routes/web.php` registers its five routes without the `web` middleware, and `route:list` shows an empty middleware list for them. **Fixed** in the public pages change: the host adds the group in `AppServiceProvider`, also with cached routes. Visitors still see no data (UX-02).
- Signed in as an administrator with nine seeded properties, `/properties` first loads "0 properties found." and `/properties/1` returns 403.
- Typing in the search box then shows results, because the Livewire update request does carry the session.
- The same responses lack the headers that `/contact` sends, including `X-Frame-Options` and `X-Content-Type-Options`.
- With the middleware added (diagnostic), the list shows nine properties and the property page returns 200.
- `RealEstatePropertyWebRoutesTest` does not catch it: `actingAs` sets the user without going through the session.

**UX-02. Visitors cannot see any property.** Independently of UX-01, `PropertyList` and `PropertyDetail` read the team from the signed-in user. A visitor gets an empty list, also after searching, and a 403. A missing property (`/properties/999999`) also answers 403. **Decided:** the application is an internal tool, so these pages stay closed to visitors. With `APP_STAFF_ONLY=true` every page asks for a session and guests go to the login page.

**UX-03. Listing and property pages have no stylesheet.** `resources/views/layouts/app.blade.php` loads only `resources/js/app.js`, whose CSS is Leaflet's. The Tailwind classes in the views have no effect: Times New Roman, default blue links, everything against the left edge. `/news`, `/properties/search`, `/properties/{id}/book` and `/properties/{id}/valuation` load the same way. `/calculators` loads no stylesheet at all. **Fixed** in the public pages change: the layout loads the application stylesheet, and `/calculators` uses that layout.

![Public listing as shipped, 1440 px](images/public-listing-1440.png)

### P1

**UX-04. The home page is not about property.** Title and heading read "A foundation you keep, not scaffold you rip out". It has no link to `/properties` or `/contact`. It also claims "Tested, WCAG AA", which these measurements do not support.

**UX-05. Pages using the shared layout have no title.** Line 6 of `layouts/app.blade.php` reads `<title="{{ ... }}</title>`, which is not valid markup, so `document.title` is empty (WCAG 2.4.2). **Fixed** in the public pages change: the title is the application name; there are no page-specific titles yet.

**UX-06. The listing does not let people choose or open a property (diagnostic).** Each result is an address and a status, with no photo, price or link to its page. The administrator sees "Mark under offer", "Mark sold" and "Withdraw" beside "Favorite"; the "Withdraw" button has no confirmation in the template. The 24 filter controls, including the internal "Needs syncing", come before the first result. There are no headings. **Partly fixed** in the public pages change: "Mark sold" and "Withdraw" ask for confirmation, and status buttons follow the property policy. The rest is unchanged.

**UX-07. Controls are too small on public pages.** Text fields measure 177 × 21 px, selects 19 px high and checkboxes 13 × 13 px: 24 controls below 24 px in the listing and five in contact, "Send message" included (105 × 21 px). WCAG 2.5.8 allows some exceptions for spacing and unmodified browser controls; the project aims for 44 px on frequent controls. **Fixed** in the public pages change: fields and buttons are at least 44 px high and checkboxes 24 × 24 px.

**UX-08. Contact errors are not connected to their fields.** After an empty submission the three messages appear as plain text in the body colour. No field gets `aria-invalid` or `aria-describedby`, and focus is lost (WCAG 1.3.1, 3.3.1). The page also nests two `main` elements. Correction: the first version of this report said nothing was announced, but the messages already had `role="alert"`. **Fixed** in the public pages change: errors are linked to their fields, focus moves to the first invalid field, and there is one `main`.

**UX-09. Raw translation keys in the panel.** `filament.media_document.fields.photo`, `filament.property.fields.property_type` and `filament.property.actions.withdraw` appear in the list. The second is also a required label in the form, and its error reads "The filament.property.fields.property_type field is required." One navigation group stays in Russian ("Недвижимость") with the interface in English. **Fixed** in the admin panel change, together with one more unresolved key, `filament.news_article.fields.created_at`. The four languages that have panel texts (English, Russian, Tajik and Uzbek) resolve every key the modules ask for; German, Spanish, French, Italian and Portuguese still show the panel texts in English.

**UX-10. The admin table is far wider than any screen.** It has 23 columns and is 3,869 px wide in a 1,056 px container at 1440 px (358 px at 390 px). On a phone only the selection box and an empty photo column fit. No column stays fixed when scrolling. Seven columns were empty for all nine seeded rows. The scroll stays inside the table, so the page itself does not overflow. **Fixed** in the admin panel change: 8 of the 22 data columns show by default, the title comes first and the other 14 are in the column manager. The table is 1,056 px wide at 1440 px. Below 640 px each property is a card with labelled values, 294 px wide at 320 px. At 1440 px with 200 % text it still scrolls inside its container (2,065 px, before 7,748 px).

![Admin property list, 1440 px](images/admin-properties-1440.png)

**UX-11. Keyboard users cross 308 stops in the admin list.** Cells are separate links: 32 stops per row, 65 of them empty links with no accessible name (WCAG 2.4.4, 4.1.2). **Fixed** in the admin panel change: four stops per row (selection, title, "Edit" and a menu with the other actions) and no empty links. Measured again with one method, the page goes from 378 to 116 stops, and the table rows from 288 to 36.

**UX-12. Focus is hard to see in the panel.** Contrast of the focus change against its surroundings; the target is 3:1 (WCAG 1.4.11):

| Element | Light | Dark |
|---|---|---|
| Sidebar links, team switcher | 1.05 (background only) | 1.09 |
| Form tabs | 1.04 (background only) | 1.14 |
| Primary button ring | 1.45 | 3.50 |

Text fields do have a clear 2 px ring. **Fixed** in the admin panel change: these elements get a 2 px neutral outline, at least 18:1 in light and 15:1 in dark.

**UX-13. The admin form breaks on phones at 200 % text.** At 320 px, fields shrink to about 65 px and the placeholder "Select an option" stacks one letter per line; the page grows from 1,254 to 5,218 px. At 390 px it reaches 3,682 px. The untranslated label is also cut off (WCAG 1.4.4). **Fixed** in the admin panel change: fields measure 243 px at 320 px and 296 px at 390 px, both with 200 % text, and the page is 2,885 and 2,744 px high. Outside this finding, at 320 px and 200 % text the account button leaves the top bar and the "select all" box of the list needs a sideways scroll.

[Admin form at 390 px and 200 % text](images/admin-create-390-text-200.png)

### P2

**UX-14. Home overflows horizontally.** By 44 px at 320 px with normal text (WCAG 1.4.10). With 200 % text: 380 px at 320 px, 310 px at 390 px and 9 px at 768 px. No overflow at 1440 px.

**UX-15. Low contrast on the home page.** Dark, final call to action: heading 2.46 (needs 3), text 2.07 and button 2.46 (need 4.5). The small chat caption measures 4.06 in light and 3.90 in dark. Up to 13 texts, all in the decorative preview and swatches, are smaller than 12 px.

**UX-16. Property page content is thin (diagnostic).** No photo, description or bedroom count, although the seeded record has a description and three bedrooms. Eight of ten facts read "Not supplied". Floor area shows no unit. At 320 px and 200 % text it overflows by 35 px.

![Property page with the diagnostic change, 1440 px](images/public-detail-diagnostic-1440.png)

**UX-17. Dark mode is partial.** Listing and property page stay light. On contact, the skip link measures 3.24 against its background (needs 4.5). **Contact fixed**; the listing and property page still stay light.

**UX-18. The last form tab is cut off at 1440 px.** "Regional Features" ends at 1,481 px, with no visual hint that the tab bar scrolls. The form spreads about 50 fields over eight tabs. **Fixed** in the admin panel change: tabs that do not fit move to a menu at the end of the bar, or to a single menu on phones.

### P3

- **UX-19.** Contact content touches the left edge of the window (0 px margin). **Fixed:** 16 px or more.
- **UX-20.** The home page jumps from `h1` to `h4`.
- **UX-21.** Panel controls are 32 to 40 px high, below the project's preferred 44 px; row checkboxes are 16 px and "Change language" is 22 px wide.
- **UX-22.** Panel field borders measure about 1.25 against white.

## States

| State | Result |
|---|---|
| Listing, loading | "Loading properties…" appears with `role="status"` |
| Listing, no results | "0 properties found." is announced; no way offered to clear filters |
| Listing, server failure (simulated 500) | A full-screen dialog shows the raw response over the page; no message or retry |
| Contact, invalid | See UX-08 |
| Admin sign-in, wrong credentials | Clear message, linked to the email field with `aria-invalid` |
| Admin list, loading and no results | Spinner in the search box; "No Properties" with the active filter and a control to clear it |
| Admin form, saving | "Create" is disabled and shows a spinner; "Create & create another" stays enabled |
| Admin form, missing required field | The browser stops the submission and focuses the field, opening its tab if it is hidden |

## What works

- No text below AA contrast was detected in the admin screens, light or dark. Placeholders are the exception to check: see "Not tested".
- No admin screen makes the page scroll sideways, at any width or text size.
- The panel, home and contact have a skip link and visible labels, and no image lacks an `alt` attribute.
- Column headers in the admin table use `th` with `scope`.

## Suggested order

1. UX-01 and UX-03, with a test that signs in through a real session.
2. Design the home, listing and property page for signed-in staff (UX-04, UX-06, UX-16); UX-02 is decided.
3. UX-05 and UX-09: small changes with a wide effect.
4. Contact form (UX-07, UX-08).
5. Panel: columns and links in the list, focus, and the form at large text (UX-10 to UX-13).

## Not tested

- Screen readers, voice control, real devices, Firefox, Safari, browser zoom and forced colours.
- Reduced motion, and right-to-left or non-English interfaces.
- Other themes, other admin sections, the `/app` panel, booking, valuation, comparison, map and editing a property. The other public pages named in UX-03 were only checked for title, headings and styles.
- Admin placeholder contrast: "Select an option" gave 2.62 in light and 3.22 in dark, but over a layered background, so it needs a manual check.
- Successful submissions of the contact and property forms, photos, more than nine properties, and performance.
- Real users.

Automated measurements find candidates and miss others. This document does not certify conformity with WCAG.
