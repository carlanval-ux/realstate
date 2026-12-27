# Real Estate Properties Filament

Filament 5 presentation adapter for the Properties module. The plugin is
explicitly attached by the host panel and intentionally contains no domain
models, persistence, or authorization decisions. The resource surfaces
listing metadata, energy/accessibility scores, virtual tours, and legacy
featured/AR/holographic flags while lifecycle writes remain delegated to the
core actions.

<!-- module-presentation-guide:begin -->
## Presentation architecture and project hosts

- Capability/source key: `liberusoftware/real-estate-properties`.
- Actual Composer identity: `liberusoftware/real-estate-properties-filament`.
- [Filament capability plan](https://github.com/liberusoftware/documentation/blob/main/projects/real-estate/filament/properties.md) · [Filament standard](https://github.com/liberusoftware/documentation/blob/main/standards/FILAMENT.md) · [Module architecture](https://github.com/liberusoftware/documentation/blob/main/architecture/MODULES.md).

The application owns panel composition, routing, session integration and deployment. This module owns its focused presentation and delegates domain behavior to reviewed public owner contracts. Keep host App aliases, duplicate records and client-only authorization outside reusable package boundaries.

Documented consumer project families:

- [Real Estate](https://github.com/liberusoftware/project-real-estate-laravel-filament): Listings, sales, lettings and agency operations.

Other web, mobile and desktop presentations are listed in the [project catalog](https://github.com/liberusoftware/documentation/blob/main/projects/REPOSITORIES.md). Those skeletons provide starting structures; links do not establish feature parity, compatible releases or completed device/API integrations. Independent presentation packages keep their own Composer, npm or pub metadata.
<!-- module-presentation-guide:end -->
