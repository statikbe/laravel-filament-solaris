# 65 — Configurable icons (`SolarisIcon`)

> **Status:** Implemented (2026-12-18) on release/0.5.0. Part of 0.5.0.
>
> **Context:** modelled on `VoightIcon` in `../laravel-filament-voight` (`src/Enums/VoightIcon.php`,
> `src/Support/IconDefinition.php`, `Commands/ListIconsCommand.php`, config `icons`).

---

## Why

Five Solaris icons are configurable (config `icons.*` + five plugin setters), about thirty others
(review tabs, row actions, badges, problems table, dictation modal, links) are hard-coded. Apps
should be able to restyle every icon the package draws, in one place.

## Decisions (Sten, 2026-12-18)

1. **`Enums\SolarisIcon`** (string-backed), one case per icon the package renders. Each case carries
   `#[IconDefinition(default, description)]` (Solaris's own `Support\IconDefinition`) and is the
   Filament icon alias `solaris::<value>`. Methods as on `VoightIcon`: `alias()`, `resolve()`,
   `default()`, `description()`, `isOverridden()`, static `configOverrides()`.
2. **Every icon goes through the enum** — PHP and Blade (`<x-heroicon-o-…>` / `icon="heroicon-…"`
   become `<x-filament::icon>` / `:icon="SolarisIcon::X->resolve()"`).
3. **Global only, like Voight:** overrides in `config('filament-solaris.icons')` keyed by the case
   value, registered as Filament icon aliases at boot; `FilamentIcon::register(['solaris::…' => …])`
   from the app wins over the config.
4. **Remove the per-panel setters** (unreleased, unused): `actionIcon()`, `dictationIcon()`,
   `imageGenerationIcon()`, `conversationSendIcon()`, `conversationAttachmentIcon()` and
   `reviewsNavigationIcon()` / `getReviewsNavigationIcon()` on `FilamentSolarisPlugin`, plus the
   config getters they fed (`getActionIcon()` …). No deprecation shims.
5. **Dot notation** for every case value (kebab-case segments), the five existing keys included:
   `action.ai`, `action.dictation`, `action.image-generation`, `conversation.send`,
   `conversation.attachment`, `navigation.reviews`, `review.tab.ready`, …
6. **`php artisan solaris:icons`** (`--json`) lists every icon: value, alias, default, current value,
   overridden or not, description.
7. Per-instance icons stay as they are where Solaris already offers them (e.g. an action's own
   `->icon()` set by the app, `DictationRichEditorPlugin::icon()`): the enum supplies the default.

## Docs

`configuration.md` › Icons (how to override, the full list or a pointer to `solaris:icons`),
`UPGRADING.md` (renamed config keys, removed setters), CHANGELOG entry in the 0.5.0 release notes.

## Implementation notes

- `Enums\SolarisIcon` (44 cases), `Support\IconDefinition`, `Commands\ListIconsCommand`
  (`solaris:icons`, `--json` rows: case, value, alias, default, current, overridden, description),
  `FilamentSolarisConfig::getIconOverrides()` (plain config read, not plugin-aware: the overrides
  are registered once, in `packageRegistered()`, via the provider's `getIcons()`).
- Case groups: `action.*`, `dictation.*`, `preview.field-metadata`, `conversation.*`,
  `navigation.reviews`, `unfinished-reviews.*`, `review.close.confirm`, `review.tab.*`,
  `review.column.*`, `review.badge.*`, `review.errors`, `review.row.*`, `review.bulk.*`,
  `review.run.*`, `problems.*`. One case per meaning: `review.row.open` serves the review and the
  problems tables, `review.row.exclude` / `include` the row, modal and bulk actions,
  `review.run.discard` the review and the unfinished-reviews modal, `review.badge.edited` the
  row-modal badge and the history badge; `action.dictation` both the field action and the toolbar
  button. Defaults keep the exact icons drawn before (string names where they were strings).
- `ReviewStagedRun::TABS` / `ReviewRunProblems::KINDS` keep their shape; their `icon` is now a
  `SolarisIcon` case, resolved by `tabs()` (which still returns the icon itself).
- Actions resolve their default icon in `setUp()`; an app's `->icon()` replaces it.
- The published config's `icons` block is empty (commented examples); defaults live on the enum.
- `tests/Unit/NoHardcodedIconsTest.php` fails on any `Heroicon::` / `heroicon-` outside the enum.
- The five per-panel setters had shipped in 0.4.1 (only `reviewsNavigationIcon()` was unreleased),
  so `UPGRADING.md` lists them with the renamed config keys.
