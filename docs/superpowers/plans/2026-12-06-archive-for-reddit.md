# Archive for Reddit Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A WordPress plugin on WpApp that keeps a private, per-user archive of a person's saved and upvoted Reddit items (API sync + Reddit data-export import + content fill-in + images), with a server-paged viewer, CSV download and a one-off migration from the Python prototype.

**Architecture:** Pure PHP classes (no WordPress) parse Reddit listings, export zips and permalinks and compute sort dates; they are unit-tested with standalone `php tests/*Test.php` scripts. WordPress-side classes own the `reddit_item` private post type, taxonomies and bookkeeping tables (`Archive`, `MediaQueue`), talk to Reddit through `wp_remote_*` (`Reddit\Client`), and run bounded, resumable jobs (`Jobs\*`) from a per-user `Runner` triggered by WP-Cron or WP-CLI. Integration is tested in WordPress Playground smoke scripts with Reddit faked through `pre_http_request`.

**Tech Stack:** PHP ≥ 8.1, WordPress ≥ 6.7, `akirk/wp-app` ^1.9 (Composer, PSR-4), WP-CLI, WordPress Playground CLI for smoke tests, vanilla JS/CSS for the viewer.

**Spec:** `docs/superpowers/specs/2026-12-06-archive-for-reddit-design.md`

**Reference code (read, don't import):** the Python prototype at `~/dev/personal/reddit_export/src/reddit_archive/` (`items.py`, `media.py`, `store.py`, `sync.py`, `export.py`, `static/viewer.js`, `static/template.html`) and its fixtures `tests/fixtures/*.json`; the sibling plugin `~/dev/personal/travel-steps/` for bootstrap, Makefile, smoke harness and WpApp usage.

## Global Constraints

- Plugin name **Archive for Reddit**, slug/text domain `archive-for-reddit`, main file `archive-for-reddit.php`, namespace `ArchiveForReddit`, app URL path `reddit-archive`.
- Capability `use_reddit_archive` gates everything (settings, viewer, images, CSV, jobs, CLI `--user`); administrators get it on activation; a site setting grants it to other roles.
- Item visibility: only `post_author` — administrators included. `reddit_item` is not public, not in search, REST, feeds, sitemaps or nav menus; `post_status` `private`; no revisions.
- Taxonomies `reddit_subreddit`, `reddit_source` (`saved`,`upvoted`), `reddit_kind` (`post`,`comment`): not public, not in REST. Facet counts are per-user queries, never global term counts.
- Images: `wp-content/uploads/archive-for-reddit/<user_id>/<fullname>/<n>.<ext>`, never attachments; served only through the plugin after the author check.
- Reddit OAuth: code flow, `duration=permanent`, scopes `identity history read`, empty client secret (HTTP Basic `client_id:`). API host `https://oauth.reddit.com`; token endpoint `https://www.reddit.com/api/v1/access_token`. User agent `wordpress:archive-for-reddit:v<version> (by /u/<username>)`.
- Listings: `GET /user/{name}/{upvoted|saved}?limit=100&raw_json=1&after=…`. Stop after **25** consecutive known items unless the previous walk didn't finish. Fill: `GET /api/info?id=<≤100 comma-joined fullnames>&raw_json=1`.
- Retries: fill and media **3 attempts** then give up. Image pacing **≤1 image/second/user**; 429/503 → stop media batch, wait `Retry-After` (default **60 s**), not an attempt. API: honour `X-Ratelimit-Remaining`/`X-Ratelimit-Reset`.
- Export: top-level CSVs `saved_posts.csv`, `saved_comments.csv` (`id,permalink`), `post_votes.csv`, `comment_votes.csv` (`id,permalink,direction` = `up|down|none`); only `up` votes import. Bare base36 IDs, prefix by file (`t3_` posts, `t1_` comments).
- Sort date (`post_date_gmt`): earliest API sort time across sources (= sync run time − listing position seconds); else Reddit posting date; else `1971-01-01 00:00:00`.
- Viewer page sizes **50** (list) / **60** (gallery); query args `view, pg, q, source, kind, sub`.
- CSV columns exactly: `id, kind, sources, subreddit, author, title, body, url, permalink, created_utc, first_seen, media_paths, media_urls`; UTF-8 BOM; multi-values joined with ` | `.
- Sync schedule: every **6 hours** per user.
- No inline `<style>`/`<script>` or event attributes in templates (WpApp AGENTS.md): assets in `assets/`, loaded with `wp_app_enqueue_style/script`.
- `make test` (standalone), `make smoke` (Playground), `make check` (both), `make deploy` (rsync to `DEPLOY_DEST` from uncommitted `Makefile.local`), as in travel-steps.

## Review Focus

1. **A second administrator probing for another user's archive** — every path (viewer URL with `?author=`, direct `/reddit-archive/image/...` URLs, CSV, wp-admin `post.php?post=<id>`, `edit.php?post_type=reddit_item`, front-end `?p=<id>`, `?s=`) returns nothing or 403. Smoke test in Task 4.
2. **Image host answers 200 with HTML (login wall, Imgur `removed.png` redirect)** — counted as a failed attempt, nothing saved as an image. Test in Task 9.
3. **Cron and WP-CLI `run` for the same user at the same time** — second run exits immediately; no duplicate posts. Smoke test in Task 10.
4. **Subreddit or title text with markup or non-Latin script** (`<script>`, emoji, Cyrillic) — stored and shown literally, facets and search work. Smoke test in Task 11.
5. **WordPress user deleted mid-import** — jobs for a missing user stop cleanly and their files are gone. Smoke test in Task 4 (deletion) and Task 10 (runner skips missing user).

---

### Task 1: Scaffold, bootstrap and test harness

**Files:**
- Create: `archive-for-reddit.php`, `composer.json`, `src/App.php`, `src/Plugin.php`, `templates/index.php` (placeholder), `Makefile`, `.gitignore`, `tests/check.php` (shared `check()` for standalone tests), `tests/playground/blueprint.json`, `tests/playground/smoke.php`, `tests/playground/lib.php` (shared `check()`, `fake_reddit()` stub, result writer)

**Interfaces:**
- Produces: constants `ARCHIVE_FOR_REDDIT_VERSION`, `ARCHIVE_FOR_REDDIT_FILE`, `ARCHIVE_FOR_REDDIT_DIR`; `App extends WpApp\BaseApp` with `const URL_PATH = 'reddit-archive'`, `App::url(string $path = ''): string`; `Plugin::CAP = 'use_reddit_archive'`; `Plugin::activate(): void` (grants cap to administrator, creates tables — tables arrive in Task 3); smoke `lib.php` exposes `check(string $name, bool $ok, $detail = '')`.

- [ ] **Step 1:** Write `tests/playground/smoke.php` with checks `plugin active and App loads` (`class_exists( App::class )`) and `administrators get use_reddit_archive on activation` (`get_role('administrator')->has_cap( Plugin::CAP )`).
- [ ] **Step 2:** Run `make smoke`. Expected: FAIL (plugin file/classes missing).
- [ ] **Step 3:** Implement bootstrap like `travel-steps-storyteller.php` (dependency guard, `init` → `( new App() )->init()`, activation hook → `Plugin::activate()`); `App` constructs `WpApp` with `require_login => true`, `app_name => 'Reddit archive'`, routes `''` (index) requiring `Plugin::CAP`. Makefile targets `help test smoke check deploy deploy-dry dist` modelled on travel-steps (rsync excludes `tests docs Makefile* .*`). `.gitignore`: `vendor/ dist/ Makefile.local`.
- [ ] **Step 4:** Run `composer install && make smoke`. Expected: both checks `ok`.
- [ ] **Step 5:** Commit `chore: plugin scaffold, bootstrap and test harness`.

---

### Task 2: Pure parsing — items, images, links, export reader

**Files:**
- Create: `src/Item.php`, `src/Images.php`, `src/Links.php`, `src/Export/ExportRef.php`, `src/Export/ExportReader.php`, `src/Export/ExportResult.php`, `src/SortDate.php`
- Create tests: `tests/ItemTest.php`, `tests/ImagesTest.php`, `tests/LinksTest.php`, `tests/ExportReaderTest.php`, `tests/SortDateTest.php`; fixtures `tests/fixtures/*.json` (copy the prototype's six), `tests/fixtures/export/` (small CSVs built from the real headers) and a zip built from it at test time with `ZipArchive`.
- Modify: `Makefile` (`test` runs each `tests/*Test.php`)

**Interfaces:**
- Produces (no WordPress functions used anywhere in these files):
  - `final class Item` (readonly props): `fullname, kind ('post'|'comment'), subreddit, author, title, body, url, permalink, ?int created_utc, array raw`; `Item::from_child(array $child): Item`; `Item->is_tombstone(): bool` (author or body is `[deleted]`/`[removed]`).
  - `Images::extract(array $raw): list<string>` — order: `media_metadata` in `gallery_data` order (HTML-unescaped `s.u`/`s.gif`), direct `i.redd.it`/`i.imgur.com` image URL, `preview.images[0].source.url` when `post_hint == 'image'`, then `crosspost_parent_list[0]` recursively.
  - `Links::outside(string $kind, string $url): ?string` — absolute http(s) only, null for reddit.com/redd.it hosts (any subdomain, port, query, fragment) and for comments.
  - `Links::from_permalink(string $permalink, string $kind): array{subreddit: string, title: string}`.
  - `final class ExportRef` (readonly): `fullname, kind, source ('saved'|'upvoted'), permalink`.
  - `ExportReader::read(string $path): ExportResult` — `$path` is a `.zip` or a directory; `ExportResult` has `list<ExportRef> refs`, `array<string,int> skipped` (`down`, `none`), `list<string> warnings`, `string hash` (sha256 of the file, or of the four CSVs concatenated for a directory).
  - `SortDate::from(?string $api_sort_gmt, ?int $created_utc): string` (`Y-m-d H:i:s` GMT); `SortDate::api_sort(string $run_time_gmt, int $position): string`; `SortDate::BARE = '1971-01-01 00:00:00'`.

- [ ] **Step 1: Write failing tests** (port the prototype's `test_items.py`, `test_media.py` cases by name), plus:
  - `ItemTest`: `comment takes link_title as title and body as text`; `missing author becomes [deleted]`; `permalink becomes absolute`; `deleted post is a tombstone`.
  - `ImagesTest`: `gallery images follow gallery_data order and are unescaped`; `crossposted gallery yields the parent's images`; `link post has no images`.
  - `LinksTest`: `outside keeps https://example.com/a`; `outside rejects https://www.reddit.com:443/r/x/`, `https://redd.it?x`, `https://reddit.com#x`, `/r/x/comments/1/y/`, `javascript:alert(1)`; `from_permalink('https://www.reddit.com/r/macgaming/comments/1xd5rls/introducing_metalsharp_wine/', 'post')` → `['subreddit'=>'macgaming','title'=>'introducing metalsharp wine']`; comment permalink → parent post slug as title; `/user/bob/comments/abc/hi_there/` → subreddit `u_bob`.
  - `ExportReaderTest`: `saved posts and comments import with t3_ and t1_ prefixes`; `only up votes import; down and none are counted as skipped`; `a zip and the same files as a folder give the same refs`; `a present file missing the permalink column is skipped with a warning naming its columns`; `missing files are skipped silently`; `the same zip gives the same hash`; `headers match case-insensitively and a BOM is ignored`.
  - `SortDateTest`: `api sort wins over posting date`; `earlier listing position sorts newer` (`api_sort(t,0) > api_sort(t,1)`); `no api sort uses posting date`; `bare link sorts last at BARE`.
- [ ] **Step 2:** Run `make test`. Expected: FAIL (classes missing).
- [ ] **Step 3:** Implement the classes in `src/` (PSR-4, no WP calls). `ExportReader` uses `ZipArchive` for zips; CSV via `fgetcsv`.
- [ ] **Step 4:** Run `make test`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: pure parsing for items, images, links and Reddit exports`.

---

### Task 3: Storage — post type, taxonomies, tables, `Archive` and `MediaQueue`

**Files:**
- Create: `src/Storage.php` (extends `WpApp\BaseStorage`), `src/PostTypes.php`, `src/Archive.php`, `src/MediaQueue.php`
- Modify: `src/App.php` (`setup_database()` → `Storage::create_tables()` when the stored schema version differs), `src/Plugin.php` (`activate` creates tables)
- Test: `tests/playground/archive.php` (required from `smoke.php`)

**Interfaces:**
- Consumes: Task 2's `Item`, `ExportRef`, `Images`, `SortDate`, `Links`.
- Produces:
  - Tables (prefix `{$wpdb->prefix}afr_`): `items` (`user_id, fullname, post_id, upvoted_first_seen, saved_first_seen, upvoted_sort, saved_sort, upvoted_exported, saved_exported, filled TINYINT, fill_attempts, raw_json LONGTEXT`, UNIQUE `(user_id, fullname)`, KEY `(user_id, filled, fill_attempts)`), `media` (`id, user_id, fullname, n, url, local_path, status, attempts`, UNIQUE `(user_id, fullname, url(191))`), `listing_state` (`user_id, source, complete, after`, PK `(user_id, source)`), `imports` (`user_id, hash, imported_at, summary`, PK both).
  - `PostTypes::ITEM = 'reddit_item'`, `PostTypes::SUBREDDIT/SOURCE/KIND`, `PostTypes::register(): void`.
  - `Archive::__construct(int $user_id)`;
    `record_api(Item $item, string $source, string $seen_gmt, int $position): bool` (true if new for that source);
    `is_known(string $fullname, string $source): bool` (API first-seen only);
    `mark_exported(ExportRef $ref, string $imported_gmt): bool` (true if a new bare link was inserted);
    `fill(Item $item): void`; `fill_failed(string $fullname): void`;
    `bare_links(int $limit): list<string>` (unfilled, attempts < 3);
    `listing_complete(string $source): bool`; `set_listing_complete(string $source, bool $complete): void`;
    `post_id(string $fullname): ?int`; `sources(string $fullname): list<string>`;
    `queues_images(string $fullname, bool $imported_upvote_images): bool`.
  - `MediaQueue::__construct(int $user_id)`; `add(string $fullname, list<string> $urls): void` (next free `n`, never reused); `pending(int $limit): list<object{id,fullname,n,url}>`; `done(int $id, string $relative_path): void` (relative to `uploads/archive-for-reddit/`, i.e. `<user_id>/<fullname>/<n>.<ext>`); `failed_attempt(int $id): void` (3 → `failed`).

- [ ] **Step 1: Write failing smoke checks** in `archive.php` (each creates its own user):
  - `api item becomes a private reddit_item owned by the user with subreddit, source and kind terms`.
  - `a second user archiving the same fullname gets their own post`.
  - `tombstone from the API keeps archived title and text`.
  - `tombstone fills a bare link` (bare link then tombstone item → `filled` = 1, title from tombstone).
  - `export mark on an existing item adds the source and doesn't move post_date`.
  - `export mark creates a bare link with slug title, subreddit term and post_date 1971-01-01`.
  - `same-run items keep listing order` (positions 0..2 → `post_date` descending in that order).
  - `is_known ignores export marks`.
  - `fill stores content without changing first-seen or post_date of an api item`; `fill of a bare link sets post_date to the posting date`.
  - `fill_failed three times drops the item from bare_links`.
  - `media slot n isn't reused after a url is added later`.
- [ ] **Step 2:** `make smoke`. Expected: FAIL (classes missing).
- [ ] **Step 3:** Implement. Post writes via `wp_insert_post`/`wp_update_post` with `post_status => 'private'`, `post_author => $user_id`, meta keys `_afr_fullname, _afr_permalink, _afr_url, _afr_author, _afr_created_utc`; terms via `wp_set_object_terms`. Recompute `post_date_gmt` with `SortDate::from( min(upvoted_sort, saved_sort), created_utc )` after every write.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: archive storage with per-user items, export marks and media queue`.

---

### Task 4: Privacy and lifecycle

**Files:**
- Create: `src/Privacy.php`, `src/Lifecycle.php`, `uninstall.php`
- Modify: `src/PostTypes.php` (registration flags, `map_meta_cap`), `src/Plugin.php` (hooks), `src/App.php`
- Test: `tests/playground/privacy.php`

**Interfaces:**
- Consumes: Task 3's `PostTypes`, `Archive`, `MediaQueue`, tables.
- Produces: `Privacy::register(): void` (`map_meta_cap` for `read_post|edit_post|delete_post` on `reddit_item` → `do_not_allow` unless current user is author and has `Plugin::CAP`; `pre_get_posts` limits admin lists and any `reddit_item` query to the current author; excludes from sitemaps); `Lifecycle::delete_user_archive(int $user_id): void` (posts, table rows, files); hooked on `delete_user` **before** reassignment so items are never reassigned; `Plugin::OPTION_REMOVE_ON_UNINSTALL`.

- [ ] **Step 1: Write failing smoke checks** (owner = user A with cap; admin B):
  - `admin B can't read_post or edit_post A's item`.
  - `admin B's wp-admin list of reddit_item shows none of A's items` (run the `edit.php` main query as B).
  - `front-end ?p=<id> and ?s=<title> show nothing`, `item is not in the REST API`, `item is not in the posts sitemap provider`.
  - `deleting A with reassign to B deletes A's items instead of reassigning them` — B owns 0 `reddit_item` posts afterwards, A's rows and `uploads/archive-for-reddit/<A>/` are gone.
  - `uninstall keeps archives unless remove-on-uninstall is set` (call the uninstall routine both ways).
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: author-only access, user deletion and uninstall`.

---

### Task 5: Reddit account and OAuth

**Files:**
- Create: `src/Reddit/OAuth.php` (pure), `src/Reddit/Client.php`, `src/Reddit/Errors.php` (`AuthFailed`, `RateLimited`, `RedditError`), `src/Account.php`
- Tests: `tests/OAuthTest.php` (standalone), `tests/playground/client.php`; extend `tests/playground/lib.php` `fake_reddit(array $routes)` (registers `pre_http_request` returning canned bodies/status/headers keyed by URL path).

**Interfaces:**
- Produces:
  - `OAuth::authorize_url(string $client_id, string $redirect_uri, string $state): string`; `OAuth::parse_redirect(string $url, string $expected_state): string` (code; throws `AuthFailed` on state mismatch or `error=`).
  - `Account::get(int $user_id): Account` with props `client_id, redirect_uri, refresh_token, username, status ('disconnected'|'connected'|'needs_reconnect'), last_sync, last_error, imported_upvote_images (bool)`; `Account->save(): void`; user meta key `afr_account`.
  - `Client::__construct(Account $account)`; `Client->exchange(string $code): void` (stores refresh token + username via `/api/v1/me`); `Client->get(string $path, array $params): array`. Access token cached in a per-user transient until expiry. Throws `AuthFailed` (token endpoint 400/401, 401 from API → also sets account status `needs_reconnect`), `RateLimited(int $wait_seconds)` when `X-Ratelimit-Remaining` < 1 or 429, `RedditError` for network/5xx.
- [ ] **Step 1: Write failing tests:**
  - `OAuthTest`: `authorize url asks for permanent identity history read`; `redirect with matching state yields the code`; `mismatched state is refused`; `error=access_denied is refused`.
  - `client.php`: `exchange stores refresh token and username`; `get refreshes an access token once and reuses it`; `revoked token (400 from access_token) marks needs_reconnect and throws AuthFailed`; `remaining 0 throws RateLimited with reset seconds`; `500 throws RedditError`.
- [ ] **Step 2:** `make test && make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement with `wp_remote_post`/`wp_remote_get`, Basic auth `client_id:`.
- [ ] **Step 4:** `make test && make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: Reddit OAuth and API client`.

---

### Task 6: Settings screen and connect flow

**Files:**
- Create: `src/Settings.php`, `src/Callback.php` (route `reddit-archive/callback`), admin view partials under `templates/admin/`, `assets/admin.css`
- Modify: `src/App.php` (route, admin bar items), `src/Plugin.php`
- Test: `tests/playground/settings.php`

**Interfaces:**
- Consumes: Task 5's `Account`, `OAuth`, `Client`.
- Produces: user settings page `Tools → Reddit archive` (only with `Plugin::CAP`): client ID, redirect URI (prefilled with `App::url('callback')`), Connect, paste-URL field (shown when the redirect URI isn't this site's callback), status (`u/name`, last sync, last error, needs-reconnect notice), Disconnect (clears token, keeps archive), "also fetch images for imported upvotes" checkbox, export upload form (handled in Task 9) showing `wp_max_upload_size()`, CSV download link (Task 12), image-folder exposure warning (Task 12). Site setting (administrators): roles granted `use_reddit_archive`, remove-on-uninstall. Handlers on `admin_post_afr_*` with nonces; OAuth `state` stored in a user transient.

- [ ] **Step 1: Write failing smoke checks:** `callback route exchanges the code and connects the account`; `pasted redditisfun:// URL connects the account`; `wrong state leaves the account disconnected with an error`; `disconnect clears the token and keeps items`; `granting the editor role the capability lets an editor open the settings page`; `a subscriber without the capability is refused`.
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`. Then load the screen in `make demo`-style Playground server and check layout by eye.
- [ ] **Step 5:** Commit `feat: per-user settings and Reddit connect flow`.

---

### Task 7: Sync job

**Files:**
- Create: `src/Jobs/JobResult.php`, `src/Jobs/Sync.php`
- Test: `tests/SyncStopTest.php` (pure stop rule), `tests/playground/sync.php`

**Interfaces:**
- Consumes: `Archive`, `MediaQueue`, `Images`, `Item`, `Client`.
- Produces: `JobResult` (`int done, bool finished, ?int wait_seconds, list<string> errors`); `Sync::__construct(Archive, MediaQueue, Client, string $username)`; `Sync->run(string $now_gmt, float $deadline): JobResult` — walks `upvoted` then `saved`, `record_api` with listing position, queues images, applies the 25-known stop rule and the incomplete-walk rule (`StopRule::should_stop(int $known_run, bool $full): bool` in `src/Jobs/StopRule.php`, pure). Resumes a partial walk from the stored `after` cursor (the `after` column of `listing_state`).
- [ ] **Step 1: Write failing tests:** `SyncStopTest`: `stops after 25 consecutive known`; `a new item resets the run`; `full walk never stops`. `sync.php`: `first sync stores both listings and marks them complete`; `second sync stops after 25 known`; `an interrupted walk resumes from its cursor and forces a full walk next run`; `rate limited mid-walk returns wait_seconds and keeps the cursor`; `import-only item seen by a listing moves into api order`.
- [ ] **Step 2:** `make test && make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make test && make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: listing sync with stop and resume rules`.

---

### Task 8: Fill job

**Files:**
- Create: `src/Jobs/Fill.php`
- Test: `tests/playground/fill.php`

**Interfaces:**
- Consumes: `Archive->bare_links`, `fill`, `fill_failed`, `queues_images`; `MediaQueue->add`; `Client->get('/api/info', ['id' => …, 'raw_json' => 1])`.
- Produces: `Fill::__construct(Archive, MediaQueue, Client, bool $imported_upvote_images)`; `Fill->run(float $deadline): JobResult` — batches of 100.
- [ ] **Step 1: Write failing smoke checks:** `250 bare links fill in 3 requests`; `ids Reddit doesn't return get an attempt and stop after 3`; `a filled saved item queues its images`; `a filled upvote-only imported item doesn't queue images unless the setting is on`; `turning the setting on queues the backlog on the next run`; `RedditError stops the batch and leaves the rest bare`.
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: fill bare links from /api/info`.

---

### Task 9: Media and import jobs

**Files:**
- Create: `src/Jobs/Media.php`, `src/Jobs/Import.php`, `src/Uploads.php` (paths, `.htaccess` writer)
- Modify: `src/Settings.php` (upload handler stores the zip under the user's uploads folder and records a pending import)
- Test: `tests/playground/media.php`, `tests/playground/import.php`

**Interfaces:**
- Produces:
  - `Uploads::user_dir(int $user_id): string`; `Uploads::protect(): void` (writes `Deny from all` `.htaccess` + empty `index.php` in `uploads/archive-for-reddit/`).
  - `Media::__construct(MediaQueue, int $user_id)`; `Media->run(float $deadline): JobResult` — ≤1 download/second (`usleep` to the next slot), rejects non-`image/*` content types and final URL `https://i.imgur.com/removed.png` as failed attempts, 429/503 → `wait_seconds` from `Retry-After` (default 60) without an attempt, extension from URL path else MIME (`.jpeg` → `.jpg`), temp file then `rename`.
  - `Import::__construct(Archive, int $user_id)`; `Import->run(string $zip_path, float $deadline): JobResult` — `ExportReader`, then `mark_exported` in batches; skips a hash already in `imports`; records summary (read, new, already archived, skipped, warnings).
- [ ] **Step 1: Write failing smoke checks:** media: `downloads to <user>/<fullname>/<n>.jpg and marks done`; `html 200 is a failed attempt and saves nothing`; `imgur removed.png redirect is a failed attempt`; `429 with Retry-After 120 returns wait 120 and doesn't count an attempt`; `two downloads are at least a second apart`. import: `importing the fixture export creates bare links for saves and up votes only`; `re-importing the same zip is skipped and changes nothing`; `existing api item only gains the export source`; `uploads folder has a deny .htaccess after activation`.
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: paced image downloads and export import`.

---

### Task 10: Runner, schedule and WP-CLI

**Files:**
- Create: `src/Runner.php`, `src/Cli.php`
- Modify: `src/Plugin.php` (cron schedule `afr_six_hours`, per-user event `afr_run` with `[$user_id]`, scheduled on connect/import, cleared on disconnect/user deletion/deactivation)
- Test: `tests/playground/runner.php`

**Interfaces:**
- Consumes: all jobs, `Account`, `Client`, `Plugin::CAP`.
- Produces: `Runner::run_user(int $user_id, int $budget_seconds = 50): JobResult` — takes a per-user lock (option `afr_lock_<id>` with expiry, atomic `add_option`), runs pending import → sync (if connected and due) → fill (if connected) → media, stops at the deadline, schedules a follow-up single event in `wait_seconds` or 60 s when work remains, records `last_sync`/`last_error`; returns immediately for a user without the cap, missing user, or held lock. WP-CLI: `wp archive-for-reddit run [--user=<id|login>] [--budget=<s>]` (all eligible users if omitted; loops until done when `--budget=0`), `wp archive-for-reddit import <zip> --user=<id|login>`, `wp archive-for-reddit status [--user=]`.
- [ ] **Step 1: Write failing smoke checks:** `a second runner for the same user returns at once while the lock is held`; `runner skips a deleted user and a user without the capability`; `budget exhausted schedules a follow-up event`; `needs_reconnect skips sync and fill but still downloads queued media`; `cli import queues the zip and run processes it` (call the CLI class methods directly).
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: per-user runner, schedule and WP-CLI commands`.

---

### Task 11: Viewer

**Files:**
- Create: `src/ViewState.php` (pure), `src/Query.php`, `templates/index.php` (replace placeholder), `templates/parts/card.php`, `templates/parts/tile.php`, `templates/parts/pager.php`, `templates/parts/facets.php`, `assets/viewer.css` (port prototype `template.html` styles incl. dark mode, `color-scheme`, focus rings), `assets/viewer.js` (Show more, lightbox with focus kept across steps and arrow keys, debounced search submitting the form, Enter/Space on tiles/thumbnails)
- Test: `tests/ViewStateTest.php`, `tests/playground/viewer.php`

**Interfaces:**
- Consumes: `PostTypes`, `Archive`, `Links::outside`, image URLs from Task 12's `ImageServer::url(int $user_id, string $relative_path)` (implement that static helper first in Task 11 as a stub returning `App::url('image/' . $relative_path)`; Task 12 adds serving).
- Produces: `ViewState::from_query(array $get): ViewState` (`view`, `pg`, `q`, `source`, `kind`, `sub`; junk/invalid → defaults; `pg` ≥ 1), `ViewState->with(array $change): ViewState` (non-`pg` change resets `pg` to 1), `ViewState->to_query(): array` (omits defaults); `Query::page(int $user_id, ViewState $s): object{items, page, pages, total}` (clamps page; gallery = items with any media rows; an image not downloaded (pending or failed) shows its original URL, as in the prototype); `Query::facets(int $user_id, ViewState $s, string $taxonomy): list<array{0:string,1:int}>` (counts within the current view, ignoring the facet's own filter, sorted count desc then name).
- [ ] **Step 1: Write failing tests:** `ViewStateTest` (port the JS tests): `junk page is 1`; `filter change resets page`; `page change keeps filters`; `defaults omitted from query`; `unknown keys ignored`. `viewer.php`: `user sees only their own items and counts`; `page 999 clamps to the last page`; `search matches title and text case-insensitively`; `subreddit Cork and cork are separate facets`; `gallery lists only items with images`; `bare link renders with Content not archived and no date`; `title with <script> and emoji renders escaped and literal` (Review Focus 4); `a user without the capability gets 403`.
- [ ] **Step 2:** `make test && make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement; Query uses `WP_Query` with `post_type`, `author`, `post_status => 'private'`, `tax_query`, `s`, `orderby => 'date'`, `no_found_rows => false`.
- [ ] **Step 4:** `make test && make smoke`. Expected: all `ok`. Then check in a Playground server by eye: list and gallery paging, lightbox, keyboard, dark mode, no console errors.
- [ ] **Step 5:** Commit `feat: server-paged archive viewer`.

---

### Task 12: Image serving, CSV download, exposure check

**Files:**
- Create: `src/ImageServer.php`, `src/CsvExport.php`
- Modify: `src/App.php` (routes `image/{path}`, `export.csv`), `src/Settings.php` (exposure warning)
- Test: `tests/CsvRowTest.php` (pure row shaping), `tests/playground/serve.php`

**Interfaces:**
- Produces: `ImageServer::maybe_serve(): void` on `parse_request` for `/reddit-archive/image/<user_id>/<fullname>/<n>.<ext>` — 403 unless the current user is `<user_id>` and has the cap; rejects `..` and paths outside the user dir; sends `Content-Type` from the file and `Cache-Control: private`. `CsvExport::row(array $item): array` (pure, columns per Global Constraints; `first_seen` = earliest API first-seen, else first export mark); `CsvExport::stream(int $user_id): void`. `Settings::images_exposed(): bool` — `wp_remote_head` on a probe file's direct URL; true if 200.
- [ ] **Step 1: Write failing tests:** `CsvRowTest`: `both sources is both`; `bare link has empty created_utc`; `import-only first_seen is the export mark`. `serve.php`: `owner gets their image`; `admin B gets 403 for A's image`; `path traversal is refused`; `CSV contains only the user's items with a BOM`; `exposure check is true when the probe URL answers 200` (fake `pre_http_request`).
- [ ] **Step 2:** `make test && make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make test && make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: private image serving and CSV download`.

---

### Task 13: Migration from the Python prototype

**Files:**
- Create: `src/Migrate.php`; fixture `tests/fixtures/prototype/archive.db` (built by `tests/fixtures/prototype/build.php` with `pdo_sqlite`: 3 items — saved post with a done image, upvoted tombstone with archived text, comment — and one `media/t3_x/0.jpg`)
- Modify: `src/Cli.php` (`migrate-python`)
- Test: `tests/playground/migrate.php`

**Interfaces:**
- Produces: `Migrate::run(int $user_id, string $data_dir): array{items:int, media:int}` — reads `items`, `media` from `<data_dir>/archive.db`; for each item `record_api` with the stored first-seen per source (sort = first-seen, position 0) and raw JSON → `Item::from_child(['kind' => kind==='comment'?'t1':'t3', 'data' => raw])`, keeping archived text even for tombstones; copies `done` media files into the user's folder and marks them `done`; re-run safe. CLI: `wp archive-for-reddit migrate-python <data_dir> --user=<id|login>`; clear error when `pdo_sqlite` is missing.
- [ ] **Step 1: Write failing smoke checks:** `migrates items with their first-seen dates and sources`; `tombstoned item keeps archived text`; `downloaded image is copied and served`; `running twice changes nothing`.
- [ ] **Step 2:** `make smoke`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `make smoke`. Expected: all `ok`.
- [ ] **Step 5:** Commit `feat: migrate the Python prototype's archive`.

---

### Task 14: README and release check

**Files:**
- Create: `README.md`, `readme.txt` (wordpress.org format), `LICENSE` (GPL-2.0-or-later)

- [ ] **Step 1:** README covers: what it does; the Reddit app requirement and links-only mode; requesting the export and importing it (upload or `wp archive-for-reddit import`); real cron `*/10 * * * * wp archive-for-reddit run --path=…`; the unencrypted refresh token; the nginx rule `location ^~ /wp-content/uploads/archive-for-reddit/ { deny all; }`; privacy model; migration command; uninstall behaviour.
- [ ] **Step 2:** Run `make check` and `make dist`; install the zip in a fresh Playground and activate. Expected: all checks `ok`; plugin activates with no notices.
- [ ] **Step 3:** Commit `docs: README and readme.txt`.
