# Changelog

Installs update from [GitHub Releases](https://github.com/Alta-forma/forma-cms/releases) via **Settings → Forma core**. Every entry here is safe to apply to an existing site unless it says otherwise. Add a section at the top with each `version.php` bump (see `docs/RELEASE.md`).

## 0.6.9 — 2026-12-29

### Added
- **Campaign short links.** Redirects now support `utm_source`, `utm_medium`, `utm_campaign` fields. When set, params are appended to the destination URL. Use for trackable QR codes on print mailers — the short link `/mailer` redirects to `/give?utm_source=mailer&utm_medium=print&utm_campaign=spring2027` and analytics attributes the visit correctly.
- **Analytics API.** `GET /api/v1/analytics` and MCP tool `formax_get_analytics` return visitor totals, top pages, top sources, and UTM campaigns over a date range. Optionally filter to a specific page to see which sources drove traffic there. Requires `content:read` scope. Returns `{enabled:false}` when built-in analytics is disabled.

### Changed
- Redirects admin UI shows UTM fields in a collapsible "Campaign tracking" section.
- Agent docs (`AGENTS.md`, `/api/v1/help`) updated with new features.

## 0.6.8 — 2026-12-29

### Added
- **Privacy-friendly visitor analytics.** Opt-in first-party tracking in Settings → SEO. No cookies, no IPs, no personal data stored. Records path, referrer domain, UTM parameters, and device type. Inline report shows pageviews, top pages, top sources, UTM campaigns, and sources for a specific page.
- **Third-party analytics providers.** GA4, Plausible, Fathom, Umami, Cloudflare Web Analytics — each independently toggleable with just an ID. Plus a custom snippet field for GTM, Matomo, Clarity, etc. All scripts inject via the `[[seo]]` chip.

### Changed
- Analytics tables are created lazily on first use; no migration required for existing sites.

## 0.6.7 — 2026-12-17

### Added
- **Per-site protected files.** Create `database/update-protect.txt` with one file path per line (relative to web root) to skip those files during updates. Useful for custom `index.php`, site-specific Htaccess fixes, etc. Protected files are shown in Settings → Forma core and logged when skipped.
- **Updater::protectedFiles()** returns the list of protected files; shown in `update/status` API and admin UI.

### Changed
- **robots.txt preserved.** Updates no longer overwrite existing `robots.txt` files. Sites with custom robots rules keep them. A placeholder is created only if no robots.txt exists.
- **Redirect fragments preserved.** `.htaccess` redirect rules now include the `NE` (noescape) flag, so URL fragments (`#anchors`) in redirect destinations are preserved instead of being stripped.

### Fixed
- **Site URL in identity panel.** `SiteIdentity` now reads the site URL from `['url']` (the actual settings key), not `['site_url']`. Fixes "Site URL not set" showing for sites that have a URL configured.

### Docs
- Updated `docs/RELEASE.md`: every version must have a **published** GitHub release, not just a tag. `Updater::latest()` only sees published releases.

### Upgrade Note
When updating from 0.6.6 to 0.6.7, the **old** updater code (from 0.6.6) runs, which does not honor `database/update-protect.txt`. Custom `robots.txt` and `index.php` files **will be overwritten** during this one update. To preserve them:
1. Back up your custom files before clicking Update
2. After updating to 0.6.7, restore them manually
3. Create `database/update-protect.txt` to protect them in future updates

## 0.6.6 — 2026-12-17

### Added
- **One-click updater safety enhancements.** Forma now backs up forma.db before applying an update (not just app files). Post-update health check verifies critical files and database access; automatic rollback on failure.
- **Site identity verification in updater.** Updates are blocked when `SiteIdentity::check()` reports a mismatch, preventing accidental update of the wrong install.
- **Database backup management.** `Updater::listDbBackups()` and automatic pruning (keeps last 3).
- **Update API endpoints** (requires `settings:write` scope):
  - `GET /api/v1/update/status` — full update status including identity, preflight, can_update
  - `GET /api/v1/update/check` — lighter version check
  - `POST /api/v1/update/apply` — apply latest release with safety checks
  - `POST /api/v1/update/rollback` — restore previous release
- **Admin UI identity mismatch card.** Shows fingerprint problems and a "Reset site identity" button in Settings → Forma core when updates are blocked by identity mismatch.
- **Updated confirm dialog.** Now mentions both forma.db and app files are backed up before updating.

### Fixed
- Update button now checks both preflight and identity status before enabling.

## 0.6.5 — 2026-12-17

### Added
- **Site identity safeguards.** Protects against silently running another site's code when PHP's `doc_root` or symlinked entry points redirect requests to a different Forma install. This addresses a real incident on DreamHost shared hosting (Dec 2026) where `doc_root` in `~/.php/<version>/phprc` caused one site to serve another site's Forma.
- **Settings → Server → Site identity** panel: status (ok/warn/mismatch), running install path, requested path, `DOCUMENT_ROOT`, `doc_root` ini setting, `open_basedir`, PHP version history, site id, pinned path, cache identity, and alias management. Re-pin and acknowledge-PHP-change actions.
- **X-Forma-Site response header** on every PHP response: site host, truncated site id, and status (ok/warn/mismatch). Never exposes filesystem paths.
- **Mismatch protections:**
  - `/up` returns 503 with `ok:false` and an `identity` block; side effects (stamp, home refresh, scheduled publish, self-heal, housekeeping) are skipped.
  - Public PHP pages (pages, preview, search, SEO files, feeds) return 503 instead of the other site's content. Cached static pages are unaffected.
  - Admin login shows a red "Wrong site" box and refuses sign-in. Logged-in admin requests return 503.
  - API and MCP write operations return 409. Read-only MCP tools remain available for diagnosis.
- **Cache identity marker** (`<!-- forma-site <id12> <host> -->`) injected before `</body>` in rendered HTML. Lands in the static cache so PHP/cache splits are detected.
- **formax_site_health** MCP tool (remote and local) and `GET /api/v1/site-health` endpoint: returns full identity report.
- **MCP warnings:** initialize instructions start with WARNING on mismatch; every tool result gains `_site_warning` on mismatch or warn.
- **tools/watch-php.php** detects WRONG status for identity mismatches and cache/PHP splits.

### Fixed
- Existing installs auto-pin on first healthy `/up` request. Warnings for moved installs, PHP version changes, and latent `doc_root` settings require acknowledgment.

## 0.6.4 — 2026-10-20

### Added
- **Firewall-safe writes.** Host WAFs (mod_security, DreamHost "Extra Web Security") drop a request before PHP when the body contains HTML or JavaScript, and answer HTTP 418. Forma cannot whitelist that from PHP. Writers now keep the markup off the raw body: the admin, Cursor MCP, and `tools/formax.php` send `{"fxb":"<base64 of the JSON>"}`; remote chatbot tools take `content_b64` / `body_b64`. Raw JSON still works on hosts that don't filter. Gzip bodies are accepted too.

## 0.6.3 — 2026-10-20

### Fixed
- **Rebuild HTML cache** also removes stale `fallback/404.html` / `403.html` / `500.html` written by early releases at the error pages' slugs. Apache served those as 200 for `/404` etc. The real ErrorDocuments (`_404.html` …) are untouched.

## 0.6.2 — 2026-10-20

### Fixed
- Template pages that an older save had given a slug (`/blog-single`, `/search-page`, …) still rendered as 200 through the slug lookup; 0.6.0 only closed the filename path. Now any `Seo::TEMPLATE_FILENAMES` row is a 404 outside its owning route, however it was matched. Found on forma-cms.me after the 0.6.1 rebuild.

## 0.6.1 — 2026-10-20

### Fixed
- **Rebuild HTML cache** now removes template pages that releases before 0.6.0 published as ordinary files (`fallback/blog-single.html`, `blog-archive.html`, `search-page.html`, …). Apache served those 200 copies ahead of PHP, so on upgraded sites `/blog-single` still answered until this. Run Settings → Cache → Rebuild HTML cache once after updating; error pages (`_404` …) are unaffected.

### Docs
- `docs/ARCHITECTURE.md`, `docs/TESTING.md`, `CHANGELOG.md` added; `README.md`, `AGENTS.md`, `DEPLOY.md`, `RELEASE.md`, `mcp/README.md` refreshed for 0.6 behaviour (scheduled publishing, housekeeping, redirect defaults, template pages, MCP `content` requirement, DreamHost mod_security 418 on HTML bodies).

## 0.6.0 — 2026-10-20

Codebase audit release. No schema change; first request after update re-runs `initSchema()` once and stamps `PRAGMA user_version`.

### Fixed
- `/podcast/` and nested podcast paths route correctly.
- Internal template pages (`blog-single`, `search-page`, `_404`, …) are no longer reachable as pages; error pages send their real HTTP status.
- Search excerpts read the right FTS column; template pages are never indexed.
- SEO-only `PUT /api/v1/pages/{file}` no longer blanks content or resets `content_type` (REST and local MCP).
- Redirects: alt-path bind in `match()`, self-loop destinations rejected (relative or absolute to own host), API/MCP-created redirects default to `enabled`.
- `Seo::applyToHtml()` strips existing head tags regardless of attribute order and only inside `<head>`; sitemap lists `/blog` only when posts exist.
- `<!--META-->` values sanitized (no `-->` / newline injection); quick-add uses `PageRepo::withMeta()`.
- Admin: username collision on account save and failed deletes return 400 fragments instead of white screens.
- Feeds: `xmlns:dc` + `<dc:creator>`, UTF-8-safe excerpts.
- Removed duplicate `StaticFallback::refreshSavedPage()` call in `pages-save`.

### Security
- `settings/security` unreachable through the Agent API and the admin `settings-save` allowlist.
- API/MCP exception chain: `PDOException` → logged generic 500; app exceptions → 400 with message; everything else → generic 500.
- Logout requires a CSRF token. `Agent::isLocalRequest()` is loopback-only.
- License secret path via `FORMA_LICENSE_SECRET_FILE` env var instead of a hardcoded home directory.
- Updater aborts oversized downloads mid-stream; `rollback()` resets OPcache like `apply()`.
- Site import takes a `VACUUM INTO` backup, keeps 3 `.bak` files, and swaps tables in one transaction (same strategy as `AgentCheckpoint`).

### Added
- **Scheduled publishing** — posts/episodes with a future `published_at` go live on the next `/up` heartbeat or `/blog` hit (`StaticFallback::publishScheduledIfDue()`).
- `Database::housekeeping()` — daily from `/up`: prunes `api_audit` > 90 d, stale `login_attempts`, expired/revoked OAuth access tokens.
- Schema-stamp guard: `initSchema()` runs only when `PRAGMA user_version` differs.
- Admin nag bar cached per session for 5 min (bypassed by account save / hosting fix).
- `Seo::TEMPLATE_FILENAMES` and `SnippetRepo::STOCK` are single sources of truth; stock snippets (now incl. `faq-ui`) cannot be deleted.
- `search-ui` default snippet loads htmx 2.0.4 (existing installs keep their stored copy).
- Docs: `docs/ARCHITECTURE.md`, `docs/TESTING.md`, this changelog; `DEPLOY.md` permissions aligned (755 / 640).

## 0.5.2 — 2026-09-16
- Keep a `robots.txt` placeholder on disk so hosts (DreamHost) cannot inject a default; Apache still rewrites to PHP.

## 0.5.1 — 2026-09-06
- Forma is its own OAuth 2.1 authorization server for `/api/v1/mcp`: dynamic client registration, PKCE S256, one-time codes, rotating refresh tokens with reuse detection, 1 h audience-bound access tokens (schema v3: `expires_at`/`audience`/`oauth_client_id` on `api_tokens`).
- Grants are capped to the non-destructive Site editor scope set; consent refused while the password is still `admin`.
- Settings → Access rebuilt around Admin login / AI chatbots / API keys, with connected-tool revoke.
- `tools/test-oauth.php`.

## 0.5.0 — 2026-09-06 (merged with 0.5.1)
- `AgentCheckpoint`: one automatic last-known-good SQLite point before the first agent write; **Put it back** / **This looks good**; `rollback:write` + `/checkpoint` endpoints.
- `content:delete` / `media:delete` split from write (one-time migration adds them to legacy write tokens).
- `AgentOpenApi` (`/api/v1/openapi.json|.yaml`) and `AgentMcp` (stateless Streamable HTTP MCP, Site-editor subset).

## 0.4.3 — 2026-09-04
- Admin `core.css` / JS / DOM audit: dead selectors removed, 20 labelled CSS sections, `--ok/--warn/--fail` vars, `fx_list_editor_shell()` helper. No visual change.

## 0.4.2 — 2026-09-04
- `/search` honours the `search-page` page's own META (title, description, OG image, robots).

## 0.4.1 — 2026-09-04
- Agent API base64 media upload left files `0600` (public 403 on hosts where PHP and static serving differ). Now `chmod 0644`. Files uploaded that way before 0.4.1 need a re-upload or manual chmod.

## 0.4.0 — 2026-09-04
- Sticky admin nag bar (default password, world-writable paths, hosting fails).
- Reserved `[[seo]]` slot with editor chips, OS-style quick-add modals, per-page SEO health panel.
- Auto `FAQPage` JSON-LD from visible `<details class="fx-faq-item">`; `data-fx-schema` custom JSON-LD; `PodcastEpisode`/`PodcastSeries` schema.
- `/api/v1/redirects`, `/api/v1/health`, MCP parity.

## 0.2.0 – 0.2.5 — 2026-08-22 → 24
- In-admin updater from GitHub Releases (Settings → Forma core), release script, `docs/` excluded from installs, uploads preview + editor scroll fixes, `HANDOFF.md` kept local.

## 0.1.x — August 2026
- Initial PHP + SQLite baseline: pages, Markdown blog, snippets, podcast unlock, Agent API, static fallback for PHP-death resilience.
