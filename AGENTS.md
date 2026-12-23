# Working in this repository

Dam monitoring dashboard (Laravel 13 + Blade/Alpine/Tailwind v4). Read `README.md`
first for the feature map, data model and telemetry integration; this file only
records conventions that are easy to break.

## Language

- UI strings, seeded data, and `README.md` are Indonesian.
- Code, comments, commit messages, and this file are English.
- Status vocabulary is fixed: `normal`, `waspada`, `siaga`, `bahaya`, `offline`
  (see `config/dam.php`). Buckets shown in the health donut are `aman`,
  `waspada`, `siaga`, `bahaya`.

## Data flow

- Every value the UI renders comes from `App\Services\MonitoringService`, which
  reads through the `TelemetryProvider` contract. Do not query `sensor_readings`
  from a controller or a Blade view.
- Timestamps are stored in UTC and formatted with the dam's timezone
  (`Asia/Makassar`). When converting, keep the converted instance in a variable —
  the models return immutable Carbon instances, so `->setTimezone()` does not
  mutate in place.
- Thresholds live in `sensor_metrics`; `SensorMetric::statusFor()` is the single
  place that maps a value to a status.

## Frontend

- Alpine state lives in two stores: `site` (environment, markers, dashboard,
  clock) and `viewer` (open panorama + selected station). Pages read from the
  stores rather than receiving their own props.
- Never store a Photo Sphere Viewer instance on Alpine component state; keep it
  in a closure object (`psv`). Alpine's Proxy throws on three's read-only matrix
  properties, which the viewer uses internally.
- `<template x-for>` does not work inside `<svg>`. Build SVG fragments as a
  string in the store and inject with `x-html` (see `site.healthDonut`).
- Heavy libraries (photo-sphere-viewer with its three.js, echarts) must stay
  behind dynamic imports so the entry bundle stays small.
- The digital twin page (`/digital-twin`, route name `twin`) is the interactive
  stage: dam render + markers, swapped for the 360 panorama when a marker is
  picked. There is no separate map page; `/peta` only redirects.
- Never hard-code layout offsets in a view. The chrome metrics live as CSS
  variables on `.app-frame` (`--gap`, `--rail-w`, `--panel-w`, `--header-h`,
  `--stage-*`, `--ui-zoom`); `map-stage.js` measures the real rail/header/panel
  through `data-chrome="…"` attributes and a ResizeObserver. Elements that should
  grow on large monitors carry `chrome-scale`.
- The stage keeps all four time-of-day stills mounted and animates their
  opacity (`site.phaseWeights`). Never swap `background-image` on a live layer:
  the decode shows up as a blink. Interpolate in weight space, not by picking
  the nearest curve sample.
- The stage clock has two modes in the `site` store: `realtime` follows the
  server clock, `custom` drives lighting from `/api/environment/curve` (a day of
  samples) so it can be scrubbed or played back faster. Never re-implement the
  solar maths in JS — extend `SolarClock` and the curve instead.
- Marker positions are editable on the stage (`editMarkers` in `map-stage.js`);
  a drop posts to `/api/stations/{code}/position`, which writes `map_x`/`map_y`.
- Breakpoints: the rail loses its labels below 1440, the summary panel becomes a
  slide-over below 1280, and below 640 the rail moves to the bottom of the screen
  (`measure()` detects that and turns it into a bottom inset). On portrait or
  narrow viewports the stage fits the photo region instead of covering
  (`coverStage`), so the whole dam stays visible.
- New CSS features need a fallback: `zoom`, container queries, `backdrop-filter`
  and the SVG glass filter are all behind `@supports` so Firefox/Safari degrade
  instead of breaking. Keep that pattern.
- The dam render is full-bleed (cover fit). Only its middle holds real photo
  pixels; the margins are mirrored terrain sized to the chrome
  (`extend_canvas()` in `tools/build_map_assets.py`), so marker percentages
  (`map_x`, `map_y`) refer to that inner region and go through `dam.map.content`
  — see `contentFraction()` in `resources/js/components/map-stage.js`. Changing
  the chrome proportions means updating `CHROME`, rebuilding, and copying the
  printed `width`/`height`/`content` into `config/dam.php`.

## Assistant

- Two brains, one toolbox. `LanguageModel` (a tool loop against any
  chat-completions endpoint) and `LocalAnalyst` (rules and statistics, no
  network) both work through `App\Services\Assistant\Toolbox`, so a new
  capability is a new tool there, not a branch in one of them.
- Tools only read. What leads to a write — a maintenance request, a report —
  returns a card, a person presses its button, and the ordinary endpoint behind
  it checks the ability again. Never add a tool that moves a gate, edits a
  threshold or closes an alert: its arguments come from a language model.
- `definitions()` is what the account may do and `run()` refuses anything that
  was not offered. Arguments are untrusted: stations and parameters resolve
  against the catalogue, dates have to parse, numbers are clamped.
- Always stream from the model, even where a whole reply would do: the gateway
  answers 502 otherwise. The first characters of a reply are held back because
  DeepSeek now and then writes a tool call into the text ("<｜DSML｜").
- It is honest on purpose. Asked whether the readings are real it says they are
  simulated (`assistant.simulated`), and the panel says when no language model
  is behind an answer. Do not soften either to make a demo look better.
- The model is told the reader's role, never their name.
- `POST /api/assistant/chat` is a stream of small events, listed on
  `AssistantController`. Which tool ran and with what arguments stays on the
  server (`send()` drops them).
- The conversation lives in `assistant_messages`; the browser keeps only its id.
  The store reads that back through `whenPageIsActive`, because a prerendered
  page was built before the last question was asked.
- Model text reaches the page through `renderMarkdown()` alone, which escapes
  first and lets through links to this site only. Nothing else may be put in
  `x-html`: Alpine runs what it finds there. A tag with an attribute is set
  aside (`hold`) as soon as it is made; a pattern that can still see one can
  break out of it.
- It must never sound safer than the dam is. The worst thing known decides the
  verdict wherever it was measured, a level that falls has limits too, and a
  logger that went quiet is offline (`Instruments::online()`; nothing else in
  the app takes a silent station off `is_online`).
- An answer has `assistant.model.timeout` seconds in all. Keep that below the
  web server's own limit, which ends the request and loses what was said.
- `assistant.css` is not in a layer, so a Tailwind utility loses to it. Put the
  exception in that file.
- Every question the panel offers must be answerable without the model. A test
  asks them all, and all the ones those answers offer.
- `phpunit.xml` pins the driver to `local`. Fake the endpoint with `Http::fake`
  when a test needs a model; none may reach the one in somebody's `.env`.
- The simulator has to survive somebody who knows dams. A parameter that is
  another view of an existing one goes into `ReadingSimulator::KIN`; one that
  follows rain or the reservoir gets a pace in `RESPONSE`. Seeded warnings are
  read off the seeded readings, never typed in.

## Assets

- Dam backgrounds and panoramas are generated by the Python scripts in `tools/`
  from `D:\BE Software\Panoramic 360 fix`. Re-run them instead of editing files
  under `public/assets/` by hand.
- Four time-of-day stills are required: `map-night`, `map-dawn`, `map-day`,
  `map-dusk`. `SolarClock::scene()` cross-fades between two of them. Their pixel
  size must match `dam.map.width` / `dam.map.height` in `config/dam.php`.
- Sources are low-resolution, so they are upscaled with Real-ESRGAN
  (`tools/upscale.py`, weights in `tools/models/`, not committed). Panoramas are
  wrap-padded before super-resolution so the 360 seam stays continuous.
- `tools/build_hd_masters.py` bakes that step into HD masters under
  `D:\BE Software\Panoramic 360 HD` (originals untouched). When those exist both
  build scripts read them and skip the GPU work — prefer regenerating masters
  with `--force` over editing the delivery webp files.
- Panoramas ship in three tiers (`<code>.webp`, `preview/`, `thumb/`); the viewer
  shows the preview first and swaps in the HD texture with
  `transition: false, showLoader: false`.

## Commands

```bash
php artisan test                  # feature tests (API, ingest, auth)
npm run build                     # or npm run dev for HMR
php artisan telemetry:simulate    # extend demo readings to now
```
