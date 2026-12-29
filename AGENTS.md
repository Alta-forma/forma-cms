# Forma — notes for coding agents

You are talking to a **Forma** install: a portable PHP + SQLite CMS. Prefer the **Agent API** / MCP tools over SSH/FTP when a token is available.

## First call

```
GET /api/v1/help
Authorization: Bearer fx_…
```

(or MCP tool `formax_help`)

That returns scopes, every endpoint, SEO field names, and how the product is structured.

## Mental model

| Piece | Where | Notes |
|-------|--------|--------|
| Pages | `pages` table | HTML/Twig or Markdown. Optional `<!--META … -->` for slug + SEO. Full HTML templates should contain `[[seo]]` on its own line in `<head>`. |
| Posts | `blog_posts` | Markdown. Public only if `published_at <= now`. A future date **schedules** the post: it goes live (HTML cache, archive, search, feeds) on the next `/up` heartbeat or `/blog` hit after that time — no cron needed, but an uptime ping on `/up` makes it punctual. Head tags come from `blog-single`’s `[[seo]]` slot plus this post’s `seo_json`. |
| Snippets | `snippets` | Insert with `[[shortcode]]` in page/post HTML. `[[seo]]` is reserved (not a snippet). Nesting max 4; cycles become an HTML comment. |
| Uploads | `/uploads` | Media files; use media API |
| Settings | `settings` JSON sections | `site`, `seo`, `blog`, `podcast`, `cache`, … |
| SEO | Settings → SEO + per doc + `[[seo]]` | Auto meta/favicon/schema. Pages that never had `[[seo]]` still auto-inject. After the slot is pinned, deleting it turns head tags off (`warnings: ["seo_slot_removed"]` on PUT). |
| Templates | `pages` rows named in `Seo::TEMPLATE_FILENAMES` | `_404 _403 _500 blog-archive blog-single podcast-archive podcast-single search-page search-results`. Editable like any page via `/pages/{filename}`, but never routable by filename, never indexed, never published as standalone HTML. Don't delete them. |
| Uptime | `GET /up` + `fallback/` | Heartbeat JSON incl. `fallback` and `identity` status. If `/up` dies but `/fallback/php-ok.json` is 200, PHP/FastCGI is down. `/up` also runs the scheduled-publish check, HTML-cache self-heal, and once-a-day housekeeping (prunes old audit rows, stale login attempts, expired OAuth tokens). |
| Site identity | `SiteIdentity`, Settings → Server | Detects when PHP's `doc_root` or a symlinked entry point causes requests to run a different site's Forma. Returns 503/409 on mismatch; warnings for host, moved, PHP-changed. `X-Forma-Site` header on every response. `formax_site_health` / `GET /api/v1/site-health`. |
| HTML cache | Settings → Cache (`cache.static_fallback`) | Every save writes real `.html` under `fallback/`; Apache serves those files first (see `fallback/.enabled`). Paths without a built file fall through to PHP — SQLite is always the source of truth, `fallback/` is a derived cache you can delete and rebuild with "Rebuild HTML cache". |
| Search | `GET /search?q=…` + `[[search]]` snippet | SQLite FTS5 (LIKE fallback) over pages/posts/episodes. Always PHP, never published as a file. htmx fragment via `HX-Request: true`. To write the shortcode as text, use a code fence / `<code>` or `[[!search]]`. Descriptions, titles, and meta never expand shortcodes. |
| FAQ | Visible HTML — no separate data | `FAQPage` JSON-LD is generated automatically from `<div data-fx-faq>` blocks of `<details class="fx-faq-item"><summary>Q</summary><div class="fx-faq-a"><p>A</p></div></details>`. Include `[[faq-ui]]` once for the accordion styling (native `<details>`, no JS). One copy of the text — the visible markup is the schema source. Toolbar → Snippets → "FAQ block" inserts a starter. |
| Custom JSON-LD | `<script type="application/ld+json" data-fx-schema>` in content | Escape hatch for schema.org types Forma has no UI for (Event, Recipe, Course…). Validated on save (bad JSON / missing `@type` → warning, dropped, not published) and merged into the one generated `<script>` in `<head>`; the raw tag is stripped from the body. Accepts one object, an array, or `{"@graph":[…]}`. |
| Redirects | `redirects` table | 301/302/307/308. `GET/PUT /api/v1/redirects` (`from_path`, `to_url`, `status`, optional `enabled` — defaults on, `utm_source`, `utm_medium`, `utm_campaign`), `DELETE /api/v1/redirects/{id}`. Can't target `/admin` or `/api`; a destination equal to its own source (relative or absolute) is rejected as a loop. UTM fields are appended to the destination URL as query params — use for trackable short links like `/mailer` → `/give?utm_source=mailer&utm_medium=print&utm_campaign=spring2027`. |
| Analytics API | `GET /api/v1/analytics` + `formax_get_analytics` | Returns totals, top pages, top sources, UTM campaigns over a date range. Query params: `start`, `end` (dates or timestamps), `path` (optional filter), `limit`. Returns `{enabled:false}` when built-in analytics is off. Requires `content:read` scope (included in Site editor grant). |
| SEO health | `GET /api/v1/seo` → `health` | Sitewide report (dupes, missing favicon/description, schema fields, `[[seo]]` slot status per template). `GET /api/v1/pages` and `/api/v1/posts` also attach `seo_ok` + `seo_issues[]` per row for a cheap "what needs work" scan without fetching every doc. |
| Hosting / security nags | `HostingCheck::adminAlerts()`, admin-only | A red bar on every admin screen for a still-default `admin`/`admin` password or a failing hosting check (world-writable `database`/`uploads`/`feeds`/`fallback`, `display_errors` on, leftover `install.php`, missing `.htaccess`). No API surface for the full report — that's Settings → Server only. `GET /api/v1/health` is the lighter, agent-facing filesystem check (bad upload paths, nested `lib/lib`/`admin/admin` from a bad manual deploy). Fix perms with `chmod 755` dirs / `640` the db file — never `chmod -R 777`. |
| Agent rollback | `AgentCheckpoint` + Settings → Access | Agent writes are live. Before the first write, Forma snapshots one last-known-good SQLite DB; later writes keep that point. `GET /checkpoint` reports it, `/checkpoint/restore` puts it back, `/checkpoint/accept` moves it. Restore also rebuilds search, feeds, redirects, cache, and fallback HTML; agent-deleted media is restored. New orphan uploads may remain. |
| Subscription chatbot contracts | `/api/v1/openapi.json` / `.yaml`, `/api/v1/mcp` | Public OpenAPI 3.0.3 for ChatGPT Actions; authenticated stateless MCP Streamable HTTP for custom connectors. Remote MCP uses automatic OAuth 2.1 discovery + DCR + PKCE + owner consent. Both expose a safe Site editor surface without delete/security/import tools; public identity + SEO are curated through `site:write`. |
| Analytics | Settings → SEO → Analytics | Privacy-friendly, first-party visitor tracking plus optional third-party providers. Built-in tracking: no cookies, no personal data, no IPs stored, no external requests — everything stays in SQLite. Third-party: GA4, Plausible, Fathom, Umami, Cloudflare Web Analytics, or custom snippet. Each toggleable independently. Scripts inject via `[[seo]]`. Admin report shows pageviews, top pages, sources, UTM campaigns, device breakdown. Data rolls up after 7 days, prunes after 1 year. |

## Auth

- Header: `Authorization: Bearer fx_…`
- DreamHost-safe alt: `X-Forma-Token: fx_…`
- Remote MCP chatbots normally obtain a short-lived audience-bound token through OAuth; manual Bearer tokens are for Cursor, scripts, and Actions that require API-key auth.
- Scopes: `content:read|write|delete`, `media:write|delete`, `site:write` (curated public identity + SEO), `rollback:write`, `settings:write`, `backup:read`, `podcast:write`. The Site editor preset intentionally omits both delete scopes.
- `GET/PUT /api/v1/settings/{section}` never serves `security` (403) — not even with `settings:write`. That section is Settings → Access only.
- Errors: `400` carries a plain-English `error` you can act on (bad input, loop, missing field). `500` is generic on purpose — the detail is in the server log, not the response.
- An **HTTP 418** with an HTML body (not JSON) didn't come from Forma — a host firewall rejected the raw body because it contained HTML or JavaScript. Send the document as `content_b64` / `body_b64` (standard base64) and omit the raw field. Don't retry the same raw body. See `docs/DEPLOY.md`.
- REST `PUT /pages/{file}` with only `{"seo":{…}}` keeps the existing content. The MCP tool `formax_update_page` requires `content` — read with `formax_get_page` first and send it back.

## SEO fields (pages & posts)

`seo_title`, `seo_description`, `og_title`, `og_description`, `og_image` / `featured_image`, `canonical`, `robots`, `twitter_card`, `schema_type`

- Pages: stored in META block (or pass `seo:{}` on PUT `/pages/{file}`)
- Posts: stored in `seo_json` (or pass `seo:{}` on PUT `/posts/{file}`)
- Sitewide: PUT `/api/v1/seo` or Settings → SEO

## MCP tools

Local Cursor MCP has the full API surface. Remote `/api/v1/mcp` intentionally exposes the safer Site editor subset: help/site, curated site identity + SEO, page/post/snippet read+update, media list/upload, rollback status, `formax_put_it_back`, and `formax_this_looks_good`.

(Tool names still start with `formax_` so existing Cursor configs keep working.)

## Site packages (backup / migrate)

- `GET /api/v1/export/site` → zip (`backup:read`): `manifest.json` + `data.json` + `database/forma.db` + `uploads/`
- `GET /api/v1/export` → versioned JSON only (no binaries)
- `POST /api/v1/import/site` multipart `package` = zip (`settings:write`)
- Manifest fields: `format`=`formax-site`, `format_version`, `schema_version`, `app_version`
- Future app versions migrate using `schema_version`; reject packages newer than the running app

## Updating the CMS

Installs pull **GitHub Releases** only (`Alta-forma/forma-cms`). Admin → **Settings → Forma core**. Never rsync `main` onto a live vhost. Never copy `database/`, `uploads/`, or a customized `.htaccess` when updating code.

AltaForma: bump `version.php`, merge to `main`, `./tools/release.sh`. Full checklist: [`docs/RELEASE.md`](docs/RELEASE.md).

## Working on the codebase (not a site)

If you're in the repo rather than talking to an install: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) is the map (request lifecycle, class map, data model, write path, conventions), [`docs/TESTING.md`](docs/TESTING.md) is how to prove a change (lint, disposable install, test scripts, upgrade simulation), [`CHANGELOG.md`](CHANGELOG.md) is what shipped when. Repos own side effects; actions and API handlers call repos. Everything derived (`page_cache`, search index, `feeds/`, `fallback/`) must be rebuildable from SQLite.

## Don’t

- Don’t rsync `main` or overwrite `database/` / `uploads/` / live `.htaccess` to “update Forma”. Use Settings → Forma core after a GitHub Release.
- Don’t rsync hotfixes to every vhost. **forma-cms.me only.** Other installs (Eden, Friends, alta-forma.com, …) click Settings → Forma core.
- Don’t scrape `/admin` HTML when the API works.
- Don’t delete `robots.txt` from a live web root. Hosts (DreamHost) inject a default when it’s missing; Forma still generates the live file via PHP.
- Don’t remove `[[seo]]` from a template unless you mean to stop emitting `<head>` SEO on that template.
- Don’t commit tokens.
- Don’t paste a token into chat text. Store it in the connector/Action authentication field.
- Don’t call `checkpoint/accept` / `formax_this_looks_good` just because requests succeeded. Only move the rollback point after the human explicitly checks the public site and says it looks good.
- Don’t assume unpublished posts are public — they 404 by design.
- Don’t edit files under `fallback/` directly — they’re regenerated from SQLite on every save, or all at once via "Rebuild HTML cache" / `StaticFallback::publishAll()`.
- Don’t index or publish `snippets` — they’re building blocks, not content.
- Don’t hand-write a bare `<script type="application/ld+json">` and expect it to survive — Forma strips *any* raw ld+json tag on render (it owns that slot). Add `data-fx-schema` to the tag to have it validated and merged into the generated block instead.
- Don’t write FAQ JSON-LD without the matching visible `<details class="fx-faq-item">` markup — Google requires them to match, and Forma reads the visible markup, not a JSON blob, so there’s nothing to keep in sync by hand.
- Don't ignore site identity warnings — if `/up` or `/api/v1/site-health` reports `status=mismatch`, PHP is running another site's code. Stop and fix the host configuration before editing. Check the `X-Forma-Site` response header.
