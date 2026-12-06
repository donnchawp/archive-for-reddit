=== Archive for Reddit ===
Contributors: donncha
Tags: reddit, archive, backup, saved, bookmarks
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A private archive of the Reddit posts and comments you save or upvote, kept on your own site.

== Description ==

Archive for Reddit keeps a permanent copy of what you save and upvote on Reddit, with its text, links and images, and lets you browse and search it on your own WordPress site. Not affiliated with or endorsed by Reddit.

* Syncs your saved and upvoted posts and comments every six hours.
* Imports Reddit's account data export. Reddit's API only lists your newest 1,000 saved and 1,000 upvoted items; the export lists them all, as links.
* Fills in imported links with full content once a Reddit login is connected.
* Shows the archive at `/reddit-archive/` as a list or a gallery, with search, filters by source, kind and subreddit, and a lightbox.
* Downloads the whole archive as a CSV.

Each user who may use the plugin has their own archive. Nobody else sees it, administrators included.

**Reddit app or links only.** Reddit no longer lets most people register new API apps, so this usually relies on an app that already exists. If you have an app of type "installed app" (for example one made for a third-party Reddit client), connect it for full content. Without one, the plugin still imports your export as links and shows each item's subreddit, title and source.

**Pace.** Imports and fills run in batches of about 50 seconds, so how long they take depends on the export's size, your server's speed and how often the jobs run. A run imports roughly 1,000 rows: an export of about 47,000 rows takes some 47 runs (around eight hours with a cron line every ten minutes), then about 470 requests to Reddit to fill in its content. Reddit's API rate limit is shared by everything using the same app.

**Privacy.** Items are a private post type, checked against their owner on every read, and kept out of search, feeds and the REST API. Images are saved under `wp-content/uploads/archive-for-reddit/` and served only to their owner. Block direct access to that folder: Apache uses the `.htaccess` the plugin writes; on nginx add `location ^~ /wp-content/uploads/archive-for-reddit/ { deny all; }`. The settings page tells administrators whether the folder looks exposed, protected, or could not be checked. An uploads offload or CDN plugin makes that check read "protected" even when the origin folder is exposed.

The Reddit refresh token is stored unencrypted in user meta.

Deleting a user deletes their archive. On multisite the archive and the import queue are per site, and removing a user from a site deletes them on that site. The Reddit login is per user across the network; uninstalling with "delete every archive" on any site removes everyone's.

== Installation ==

1. Upload the plugin with its `vendor/` folder (or run `composer install --no-dev` in it) and activate it. It needs PHP 8.1. The archive page needs pretty permalinks (Settings > Permalinks, not Plain) to open; images and the CSV work wherever the server sends the request to WordPress.
2. Open Tools > Reddit archive. To sync, enter your Reddit app's client ID and redirect URI and press Connect.
3. To import your older items, request your data at reddit.com/settings/data-request, then upload the .zip on the same page. For a zip bigger than your server's upload limit, run `wp archive-for-reddit import <zip> --user=<id|login>` and then `wp archive-for-reddit run --user=<id|login>`.
4. For steady progress, run the jobs from real cron, as the web-server user rather than root: `*/10 * * * * wp archive-for-reddit run --path=/path/to/wordpress`

== Frequently Asked Questions ==

= Do I need a Reddit app? =

Only for full content and syncing. Without one you can import your export and keep the links.

= Where are my images? =

In `wp-content/uploads/archive-for-reddit/<user>/`, not in the media library. The plugin serves them to their owner only.

= Can I move my archive from the Python prototype? =

Yes: `wp archive-for-reddit migrate-python <data_dir> --user=<id|login>`. It reads the prototype's `archive.db` read-only (a WAL database creates `-wal` and `-shm` files beside it, so copy the folder somewhere writable if needed), moves dates only earlier, and is safe to run again. Stop the old tool's scheduled sync afterwards.

= What happens when I deactivate or uninstall? =

Deactivating keeps everything. Uninstalling keeps archives too, unless "Delete every archive, image and Reddit login when the plugin is uninstalled" is ticked under Site settings.

== Changelog ==

= 0.1.1 =
* Search updates the results without reloading the page, so typed letters are no longer lost.
* Markdown links in posts and comments are clickable.
* Connecting with an app redirect address (for example redditisfun://auth) stays on the settings page, with a link to approve on Reddit in a new tab.

= 0.1.0 =
* First release.
