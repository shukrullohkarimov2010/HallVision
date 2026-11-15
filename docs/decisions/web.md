# Web (frontend) decisions (T38–T46)

Format: date · task · question · choice · reason. Merged into `docs/DECISIONS.md` by the lead.

- 2026-11-16 · T38 · Languages · UI locales are `ru` (default), `tg`, `en` (`kk` of `05 §9` is replaced by Tajik per `DECISIONS.md` T07). Tajik strings are machine-translated and need review by a native speaker before release.
- 2026-11-16 · T38 · Plan codes in the UI · `starter`, `pro`, `network` (as seeded by the backend; the trial period uses `pro` limits) · the web `PLAN_LIMITS` table is only a display fallback, `GET /organization` limits win.
- 2026-11-16 · T38 · Font · Inter Variable with the optical-size axis, self-hosted via `@fontsource-variable/inter` (MIT package, SIL OFL font) · `05 §1` asks for Inter; self-hosting keeps the PWA and the kiosk working offline and avoids a third-party request.
- 2026-11-16 · T38 · Lint rule `vue-i18n/no-raw-text` · enabled through `@intlify/eslint-plugin-vue-i18n` (MIT) for `src/**/*.vue` · `05 §9` requires it.
- 2026-11-16 · T38 · E2E strategy · Playwright runs against the Vite dev server with the API mocked at the network layer (`tests/e2e/mock-api.ts`), so the suite needs no backend or Docker. Real-backend scenarios of `08 §6` are the T48 job. `PW_CHANNEL=chrome` runs the suite on an installed Chrome instead of the bundled Chromium.
- 2026-11-16 · T38 · Landing route `/` · resolved by a router guard (role → page of `05 §2`), the route component is never rendered.
- 2026-11-16 · T38 · Theme · `system` by default, user choice (`light|dark|system`) kept in `localStorage` (`hv_theme`); the hall screen forces dark (`05 §1`).
