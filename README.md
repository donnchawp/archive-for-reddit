# Archive for Reddit

A private, permanent copy of the posts and comments you save or upvote on Reddit, kept on your own WordPress site. Browse it, search it, filter it by subreddit, and download it as a CSV.

Not affiliated with or endorsed by Reddit.

## What it does

- **Syncs** your saved and upvoted posts and comments every six hours, with their text, links and images.
- **Imports** Reddit's account data export, which reaches back further than the API does. The API only lists your newest ~1,000 saved and ~1,000 upvoted items; the export lists all of them, but only as IDs and links.
- **Fills in** the imported links with full content when you have connected a Reddit login.
- **Shows** the archive at `/reddit-archive/` on your site, as a list or a gallery, with search, filters (source, kind, subreddit) and a lightbox for images.
- **Downloads** the whole archive as a CSV from the viewer or the settings page.

Each WordPress user who may use the plugin has their own archive, and nobody else sees it, administrators included.

## Requirements

- PHP 8.1 or later and WordPress 6.7 or later.
- **Pretty permalinks** (Settings > Permalinks, anything but "Plain") for the archive page at `/reddit-archive/` to open. Images and the CSV work wherever the server sends the request to WordPress. The settings page shows a notice if your site uses plain permalinks.
- Composer, to install the dependencies from a checkout (`composer install --no-dev`). A release zip already contains them.
- `pdo_sqlite`, only for the one-off migration command below.

## Install

Put the plugin in `wp-content/plugins/archive-for-reddit/`, run `composer install --no-dev` in it if it has no `vendor/` folder, and activate it. Administrators get the `use_reddit_archive` capability on activation. An administrator can grant it to other roles under Tools > Reddit archive > Site settings.

## Two ways to use it

### With a Reddit app: full content

Reddit no longer lets most people register new API apps, so connecting usually relies on an app that already exists. If you have one (for example one you made for a third-party Reddit client), you can connect it and get full content.

1. At [reddit.com/prefs/apps](https://www.reddit.com/prefs/apps), open your existing app of type **installed app**. There is no secret to enter.
2. In WordPress open Tools > Reddit archive. Enter the app's client ID and its redirect URI.
   - If the redirect URI is your site's callback URL (shown on the page), the plugin finishes the connection itself.
   - Otherwise (for example `redditisfun://auth`), Connect keeps you on the settings page. Click "Approve on Reddit" (it opens a new tab), approve, copy the address your browser fails to open, and paste it into "Finish connecting" within ten minutes. Don't click Connect again in between: that starts a new attempt and the earlier address won't match. If the address bar doesn't show the address, open the developer tools' Network tab before clicking Allow and copy the `Location` header of the last request to reddit.com.
3. The plugin asks for the scopes `identity history read` and syncs every six hours.

If Reddit later refuses the saved login, the connection shows "needs reconnecting" and that user's sync stops until they connect again. Your archive is untouched. Disconnect forgets the login and keeps the archive.

The option "Also fetch images for imported upvotes" is off by default. Turning it on queues images for the backlog.

### Without one: links-only mode

Without a Reddit login the plugin cannot read Reddit's content. You can still import your export: every saved and upvoted item enters the archive as a link, with its subreddit, a title taken from the link, and its source. Items stay bare links (shown as "Content not archived", never in the gallery) until a Reddit login fills them in.

## Requesting and importing your export

1. Request your data at [reddit.com/settings/data-request](https://www.reddit.com/settings/data-request). Reddit emails you a link to a `.zip` when it is ready.
2. Import it either way:
   - **Upload** the zip under Tools > Reddit archive > Import a Reddit data export. The page shows the largest upload your server accepts.
   - **WP-CLI**, for a zip bigger than that limit:

     ```
     wp archive-for-reddit import /path/to/export.zip --user=<id|login>
     wp archive-for-reddit run --user=<id|login>
     ```

Only `saved_posts.csv`, `saved_comments.csv`, `post_votes.csv` and `comment_votes.csv` are read. Saved items become source `saved`; votes with direction `up` become `upvoted`. Downvotes are skipped and counted. An item already in the archive only gets its source added; nothing else about it changes. Uploading an export you already imported is reported and skipped. The last import's counts and any warnings (for example a file missing a column) show on the settings page.

### Expected pace

Imports and fills are processed in runs of about 50 seconds, so how long they take depends on the export's size, your server's speed and how often the jobs run. Tests measured about 50 ms per row of import, so a run imports roughly 1,000 rows: an export of about 47,000 rows takes some 47 runs, around eight hours with the `*/10` cron line below, and longer on WP-Cron alone. Filling in that export's content then takes about 470 requests to Reddit, spread over further runs. Fill requests 100 items at a time and pauses when Reddit asks it to wait. Reddit's API rate limit is per app, so it is shared with any other client using the same client ID. Images download at most one per second per user, and a 429 or 503 from an image host pauses the batch.

## Run it from real cron

WordPress's own cron only runs when someone visits the site. For steady progress, run the jobs from the system cron:

```
*/10 * * * * wp archive-for-reddit run --path=/path/to/wordpress
```

Run it as the web-server user (for example `www-data`), not root, so the files it writes stay readable by the site.

`run` handles every user who has the capability and a connected account, a queued import or queued images. Options: `--user=<id|login>` for one user, and `--budget=<seconds>` (default 50; `0` keeps going until nothing is left, waiting out rate limits, each wait capped at 300 seconds). Only one run per user happens at a time. `wp archive-for-reddit status [--user=<id|login>]` shows what a user's archive holds and where the connection stands.

## Privacy

- Every read path checks that the current user owns the item: the viewer, image serving and the CSV download. Items are a private post type with no wp-admin screens, kept out of site search, feeds, sitemaps and the REST API. Nobody can edit or delete an item through WordPress, its owner included; only the plugin's background jobs write them. A site administrator cannot see another user's items either.
- Images are saved in `wp-content/uploads/archive-for-reddit/<user>/<item>/` and served by the plugin only to their owner. They are not added to the media library and no resized copies are made.
- **Block direct access to that folder.** On activation the plugin writes an `.htaccess` file there, which Apache honours. On nginx, add this and reload:

  ```
  location ^~ /wp-content/uploads/archive-for-reddit/ { deny all; }
  ```

  Administrators see a check on the settings page. The plugin requests a small test file in that folder and reports one of three states:
  - **exposed**: the file could be fetched without logging in. A warning with the rule above is shown.
  - **protected**: the request was refused or not found.
  - **couldn't check**: the server did not answer clearly (no loopback requests, a firewall). A warning is shown.

  The answer is cached for 12 hours (an hour when it could not check); "Check again" re-runs it. If an offload or CDN plugin rewrites your uploads URL, the test asks the CDN and reads "protected" even when the origin folder is exposed. In that case check the origin yourself.
- **The Reddit refresh token is stored unencrypted** in WordPress user meta. Anyone with database access can read it, as with any token a plugin keeps. Revoke the app's access in your Reddit account's app settings, or Disconnect, if you stop trusting the site.
- **Deleting a WordPress user deletes their archive** (items, bookkeeping, images and their Reddit login), whatever the "attribute content to" choice. Items are never handed to someone else.
- **Multisite:** the archive and the import queue are per site. Removing a user from a site deletes their archive, import queue and import progress on that site only. The Reddit login is per user across the network and ends only when the user is deleted. Uninstalling with "delete every archive" on, on any site, removes everyone's Reddit logins across the network. Super administrators are not specially handled: treat anyone with database or filesystem access as able to read archives.

## Migrating from the Python prototype

If you used the prototype that kept `archive.db` and a `media/` folder:

```
wp archive-for-reddit migrate-python <data_dir> --user=<id|login>
```

It copies items with their first-seen dates and order, archived text and downloaded images into that user's archive. It needs `pdo_sqlite`.

- It opens `archive.db` read-only, but a database in WAL mode creates `-wal` and `-shm` files next to it. If the folder is read-only, copy the data folder somewhere writable and migrate the copy.
- Dates only ever move earlier: an item the plugin already synced takes the prototype's first-seen and sort dates when those are earlier, and is otherwise left alone.
- It is safe to run again. A second run adds nothing, except images an earlier run could not copy.
- Stop the old tool's scheduled sync afterwards so the two do not run side by side.

## Running in Docker (official wordpress image)

The commands below are examples. They assume the image's environment-variable `wp-config.php`; they break with `*_FILE` secrets or a custom `wp-config.php`.

- **Image folder protection.** The Apache variants of the `wordpress` image honour the plugin's `.htaccess`, so direct requests to the folder are refused. The exposure check may still read "couldn't check": it is a request from inside the container to your site URL, and with a published port (for example `-p 8080:80` and a site URL of `http://localhost:8080`) nothing listens on that port inside the container, so the connection is refused. The `.htaccess` protection applies even then. If a reverse proxy (nginx, Caddy, Traefik...) serves `/wp-content/uploads/` itself, put the deny rule in the proxy. The `-fpm` variants sit behind nginx and need the nginx rule above.
- **WP-CLI.** The `wordpress` image has no WP-CLI. Run commands with the `wordpress:cli` image against the same volumes, database and network. It must run as the same user as the web server: the Debian/Apache images use uid 33, while `wordpress:cli` defaults to uid 82, so pass `--user 33:33` or it cannot write to the uploads volume. The Alpine `wordpress` variants use uid 82 and need no `--user`. Example (adjust names and copy the database settings your WordPress container uses):

  ```
  docker run --rm --user 33:33 --volumes-from <wp-container> --network container:<wp-container> \
    -e WORDPRESS_DB_HOST=... -e WORDPRESS_DB_USER=... -e WORDPRESS_DB_PASSWORD=... -e WORDPRESS_DB_NAME=... \
    wordpress:cli wp archive-for-reddit status --user=<id|login>
  ```

- **Real cron.** A line in the host's crontab that runs that same command (including `--user 33:33`) with `run` in place of `status` takes the place of the cron line above. Without it, WP-Cron only fires when someone visits the site: slower, but it still finishes.
- **Migration.** Copy the old tool's `data/` folder into a volume the container can see, readable by uid 33 (and writable, if the database is in WAL mode), and give that path to `migrate-python`.
- **pdo_sqlite.** The PHP images include it. If it is missing, `migrate-python` says so.
- **PHP version.** Check it under Tools > Site Health > Info > Server.

## Deactivating and uninstalling

Deactivating stops the scheduled runs and keeps everything. Deleting the plugin keeps every archive too, unless a site administrator ticked "Delete every archive, image and Reddit login when the plugin is uninstalled" under Tools > Reddit archive > Site settings (off by default). Then that site's items, tables, images, import queues and the capability are removed, and so is every user's Reddit login: the login is per user across the network, not per site.

## Development

```
make help       # list targets
make test       # standalone unit tests, no WordPress
make smoke      # end-to-end checks in WordPress Playground (needs Node and npx)
make smoke-min  # the same on PHP 8.1
make check      # test, then smoke
make demo       # a throwaway site with ~60 demo items, logged in
make dist       # dist/archive-for-reddit.zip from HEAD
```

## License

GPL-2.0-or-later. See `LICENSE`.
