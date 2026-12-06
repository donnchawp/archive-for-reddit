# Archive for Reddit (WordPress plugin) — design

## Intent

Keep a private, permanent copy of everything a person saves or upvotes on
Reddit: full text, links and images, browsable and searchable. Replaces a
working Python prototype (`~/dev/personal/reddit_export`) whose single-file
HTML viewer can't scale to a full history (~47,000 items for the first
user), and whose CLI-plus-launchd setup few people would run.

WordPress gives a real database, admin screens, logins and an always-on
host (the owner's self-hosted box). The repo will be public, so other
WordPress users can install it.

Two facts shape everything:

- Reddit's API listings return only the newest ~1,000 saved and ~1,000
  upvoted items. Reddit's account data export lists all of them, but only
  as IDs and permalinks.
- New Reddit API apps can't be created any more (self-service keys closed
  November 2025), and logged-out `.json` access has reportedly returned 403
  since May 2026. Users with an existing app (often one made for a
  third-party client like Reddit is Fun) get full content; everyone else
  gets **links-only mode**.

## Goals

- **One archive per WordPress user who holds the `use_reddit_archive`
  capability** (administrators by default; a site setting grants it to
  other roles). Without it, the settings screen, viewer, cron runs and
  CLI refuse the user.
- **One archive per user.** Each user connects their own Reddit
  account, and only they can see their items, in the viewer and in wp-admin.
  Administrators and editors can't see other users' items either.
- **Sync:** every 6 hours per connected user, fetch new saved and upvoted
  posts and comments, store full text, links and images.
- **Import:** upload Reddit's export zip; every saved and upvoted item
  (not downvotes) enters the archive, as a bare link until content is
  filled in.
- **Fill-in:** with a Reddit login, bare links get full content, 100 IDs
  per request, in the background.
- **Viewer** at `/reddit-archive/`: the prototype's List/Gallery viewer,
  server-paged: search, filters (source, kind, subreddit with counts),
  lightbox, URL state.
- **CSV download** of the user's archive (the original ask was a CSV kept
  up to date).
- **Migration:** one-off WP-CLI import of the Python prototype's
  `archive.db` and media for the owner, so nothing archived is lost.

## Non-goals

- Editing, tagging, annotating or publishing items. Sync may overwrite item
  content freely.
- Automating Reddit's export request.
- Fetching content without a Reddit API login (a browser-extension helper
  may be a later project).
- Downvotes, hidden posts, the user's own posts/comments, messages.
- Removing items because Reddit or a later export no longer lists them.
- Sharing items with other users.

## Anti-goals

- **Any leak of one user's items to another person:** via the viewer,
  wp-admin, site search, feeds, sitemaps, the REST API, the CSV download,
  or **image URLs**.
- Imported old items burying recent ones.
- A bare-link item breaking the viewer or CSV because fields are missing.
- PHP timeouts: a 47,000-item import or a 10 GB image backlog must run in
  bounded background batches, resumable after failure.
- Hammering Reddit: respect the rate limit; don't retry gone items forever.
- Flooding the WordPress media library or generating thumbnail sizes for
  archived images.

## Constraints

- WordPress plugin on **WpApp** (`akirk/wp-app`), structured like the
  owner's `travel-steps` plugin: Composer, PSR-4 `src/`, `templates/`,
  standalone `php tests/*Test.php` unit tests for pure logic, WordPress
  Playground smoke tests (`make smoke`), `make deploy` via rsync to a
  `DEPLOY_DEST` in an uncommitted `Makefile.local`.
- PHP ≥ 8.1. Uses `pdo_sqlite` only for the migration command.
- Name and slug: **Archive for Reddit**, `archive-for-reddit` (wordpress.org
  disallows plugin names that start with someone else's trademark). App
  URL path `reddit-archive`. *(My call.)*
- Reddit OAuth: authorization-code flow, `duration=permanent`, scopes
  `identity history read`, client secret empty (installed apps). User agent
  `wordpress:archive-for-reddit:v<version> (by /u/<connected user>)`.
- **Export format** (verified against a real export, 2026-12-06): zip with
  CSVs at the top level. `saved_posts.csv`, `saved_comments.csv`:
  `id,permalink`. `post_votes.csv`, `comment_votes.csv`:
  `id,permalink,direction` with `up|down|none`. IDs are bare base36 (no
  `t3_`/`t1_`). Permalinks are absolute `https://www.reddit.com/r/…` URLs.
  No date columns. The other ~35 files are ignored. Real volumes for the
  owner: 1,601 saved posts, 36 saved comments, 34,139 upvoted posts, 11,476
  upvoted comments.

## Approaches

1. **WordPress plugin on WpApp, items as a private custom post type plus a
   bookkeeping table** — chosen.
2. Keep the Python tool and add a small viewer server over its SQLite file
   — rejected by the owner: they want a WordPress plugin as the product.
3. Python syncs, WordPress only displays — rejected: two languages sharing
   one database file, with the costs of both.
4. Items purely in custom tables (no CPT) — rejected: loses free wp-admin
   list/edit screens and taxonomy term counts for filters.

## Design

### Data

- **Custom post type `reddit_item`**, not public: `public`,
  `publicly_queryable`, `exclude_from_search`, `show_in_rest=false`,
  `show_in_nav_menus=false`, no feeds or sitemaps, no revisions. Shown in
  wp-admin (list screen, read-only edit screen is fine).
  - `post_author`: the owning WordPress user.
  - `post_title`: post title, or the parent post's title for comments.
  - `post_content`: the Reddit text as original markdown (empty for link
    and image posts and bare links).
  - `post_date` (GMT): the **sort date**: derived from the earliest API
    first-seen across sources if any; otherwise the Reddit posting date;
    otherwise (a bare link with no date) a fixed old date so it sorts last.
    Recomputed whenever those inputs change. Items first seen in the same
    sync run keep Reddit's listing order (the real save/vote order): the
    sort date is the run time minus the item's position in the listing, in
    seconds. The true first-seen time stays in the bookkeeping table and is
    what the CSV shows. *(Builder check: the prototype tie-broke by posting
    date, which misordered same-run items.)*
  - `post_status`: `private`.
  - Post meta (small, display only): Reddit fullname, permalink, outside
    URL, author, posting date (UTC).
- **Taxonomies** (private, not public, not in REST), each term assignment
  per item: `reddit_subreddit`, `reddit_source` (`saved`, `upvoted`),
  `reddit_kind` (`post`, `comment`). Filter counts must be per user, so
  counts come from a per-user query, not global term counts.
- **Bookkeeping table** (WpApp BaseStorage, `dbDelta`), unique on
  `(user_id, fullname)`: `post_id`, per source the API first-seen date and
  the export mark (first-imported date), content state
  (filled / bare link), fill attempts, raw API JSON.
- **Media table**: `(user_id, fullname, n, url)` unique, `local_path`,
  `status` (`pending|done|failed`), attempts; same rules as the prototype
  (3 attempts; non-image or Imgur `removed.png` responses fail; slot `n`
  never reused).
- **Images on disk**: `wp-content/uploads/archive-for-reddit/<user_id>/<fullname>/<n>.<ext>`,
  not attachments, no resized copies.

### Privacy

- Every read path checks the current user is the item's `post_author`:
  viewer pages, image serving, CSV download, admin list and edit screens
  (`map_meta_cap` so `read_post`/`edit_post`/`delete_post` on a
  `reddit_item` require being the author, even for administrators; the
  admin list is limited to the current user's items).
- Images are served by the plugin under the app path after that check.
  Direct access to the uploads folder is denied: `.htaccess` written on
  activation, and the README gives the one-line nginx rule. Settings show a
  warning if a test request to a file in that folder succeeds.
- Multisite super admins: out of scope, documented.
- **Deleting a WordPress user deletes their archive** (items, bookkeeping,
  media rows and files), whatever the "attribute content to" choice;
  archive items are never reassigned to another user.
- **Deactivating** keeps everything. **Uninstalling** keeps archives unless
  a site-level "remove all data on uninstall" setting is on (default off).

### Reddit connection (per user)

- **Settings screen** (wp-admin, per user): client ID, redirect URI, a
  Connect button, connection status (`u/name`, last sync, last error),
  "also fetch images for imported upvotes" checkbox (default off), and
  Disconnect (drops the token, keeps the archive).
- Connect flow: if the redirect URI is this site's callback URL, the
  plugin handles it automatically; otherwise (e.g. `redditisfun://auth`)
  the user pastes the URL the browser fails to open, as in the prototype.
  OAuth `state` is checked in both cases.
- Refresh token stored in user meta, unencrypted; the README says so.
- A revoked/invalid token marks the connection "needs reconnecting" and
  stops that user's sync until they reconnect.

### Jobs

All work runs in bounded batches that resume where they stopped (state in
the bookkeeping tables), triggered per user:

- **Sync** (every 6 hours): upvoted and saved listings with the prototype's
  rules: stop after 25 consecutive known items (known = has an API
  first-seen date for that source); full walk if the previous walk didn't
  finish; tombstoned items never overwrite archived content (except a bare
  link, which a tombstone fills).
- **Import** (on upload, or `wp archive-for-reddit import <zip> --user=`
  for exports above PHP's upload limit, e.g. the owner's 5.8 MB zip vs the
  2 MB default; the upload screen shows the limit): parse the export, write
  bare links / export marks per the rules below, in batches.
- **Fill** (after sync and import): `GET /api/info?id=<≤100 fullnames>`;
  store content without touching first-seen dates; missing IDs get an
  attempt, 3 attempts then left as bare links.
- **Media** (after fill and sync): download pending images. Imported items
  queue images only if saved, or if the user's "imported upvotes" setting
  is on (turning it on later queues the backlog).
- Triggers: WP-Cron per user, plus `wp archive-for-reddit run [--user=]`
  for real cron on the server (recommended in the README). One job runner
  per user at a time (lock).
- Reddit API rate limit: honour `X-Ratelimit-Remaining`/`Reset`; pause
  the batch instead of failing. The limit is per Reddit app, so it is
  shared with any client using the same client ID.
- Image hosts (`i.redd.it`, `preview.redd.it`, `i.imgur.com`, …) send no
  rate headers: download at most 1 image per second per user; on 429 or
  503 stop the media batch and wait `Retry-After` (default 60 s) before the
  next one. A 429/503 doesn't count as one of the 3 attempts.

### Import rules

- Saved files → source `saved`; vote files with `direction=up` → `upvoted`;
  others skipped and counted.
- Item absent → insert a bare link: fullname from file (`t3_`/`t1_` by
  file), permalink, subreddit from `/r/<name>/` (`/user/<name>/` →
  `u_<name>`), title from the permalink slug with underscores as spaces
  (comments: the parent post's slug), export mark for the source.
- Item present → set the export mark for this source if missing; nothing
  else changes, and the sort date doesn't move.
- An item's sources (labels, filters, CSV) = API-seen or export-marked.
- Re-uploading an export already imported (same content hash) is reported
  and skipped.
- Missing expected file → skipped silently; present but lacking a needed
  column → skipped, with an import warning naming the file and its columns.

### Viewer

- WpApp route `/reddit-archive/`, login required, shows only the current
  user's items. Server-rendered pages; state (view, page, q, source, kind,
  sub) in the query string, so reload and Back work without JS.
- List (50/page) and Gallery (60/page, only items with images), with the
  prototype's look (light/dark), facets with per-user counts, search over
  title and text, pager top and bottom, empty state.
- JS only for "Show more", the lightbox (‹ › and arrow keys, focus kept
  across steps), and debounced search.
- Bare links: subreddit, slug title linking to Reddit, source badges,
  muted "Content not archived"; no date or author. Never in Gallery.
- Outside links only for absolute http(s) URLs not on reddit.com/redd.it
  (the prototype's rule).
- Admin bar link to the viewer and to Settings.

### CSV download

- From the viewer and settings: the user's whole archive, prototype
  columns (`id, kind, sources, subreddit, author, title, body, url,
  permalink, created_utc, first_seen, media_paths, media_urls`), streamed,
  UTF-8 with BOM, multi-values joined with ` | `.

### Migration from the prototype

- `wp archive-for-reddit migrate-python --user=<id|login> <path/to/data>`
  reads `archive.db` (items, media, first-seen dates) and copies
  `media/` files into the user's folder. Re-running is safe (upserts by
  fullname). Requires `pdo_sqlite`; exits with a clear message if absent.
  Not shown in the UI.

## Tests (shape)

- Standalone PHP unit tests (no WordPress) for pure logic: listing item
  parsing, image URL extraction (galleries, crossposts, previews), export
  CSV parsing (bare/prefixed IDs, slug titles, `/user/` permalinks,
  downvotes skipped, missing columns), sort-date rule, sync stop rule,
  outside-link rule, CSV row shaping.
- Playground smoke tests for WordPress behaviour, with Reddit faked through
  `pre_http_request`: another administrator can't see a user's items in the
  viewer, wp-admin, search, REST or image URLs; import → bare links → fill
  → content; tombstone doesn't overwrite; ordering of import-only items;
  re-import is a no-op; revoked token marks the connection; batches resume.
- Migration test against a small fixture `archive.db`.

## Left to the builder

Class layout; table and column names; batch sizes and cron intervals within
the rules above; exact settings-screen layout and copy; which job queue
mechanism (plain WP-Cron events vs Action Scheduler) as long as batches are
bounded and resumable; viewer styling details.
