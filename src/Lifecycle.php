<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/**
 * Archives end with their owner: deleting a user deletes their archive whatever the "attribute
 * content to" choice, so it's never handed to someone else. Deleting one item drops its bookkeeping
 * and images. Uninstalling keeps everything unless the site asked for its data to go too.
 */
class Lifecycle {
	const TABLES = array( 'items', 'media', 'listing_state', 'imports' );
	/**
	 * Per-site user options (stored under the site's table prefix) that go with the user's archive on that site.
	 * A new per-site key goes here: removal, uninstall and the upgrade from plain user meta work from this list.
	 */
	const SITE_USER_OPTIONS = array( Archive::BACKLOG_CURSOR_META, Jobs\Import::PENDING_META, Jobs\Import::PROGRESS_META );

	public static function register(): void {
		// Both fire before core reassigns the user's posts (wp_delete_user, remove_user_from_blog),
		// and wpmu_delete_user removes the user from each of their sites first (switched to each site).
		add_action( 'delete_user', array( self::class, 'delete_user_archive' ) );
		add_action( 'remove_user_from_blog', array( self::class, 'delete_user_archive' ) );
		// The Reddit login is network-wide: only deleting the user ends it, not leaving one site.
		// On multisite, wpmu_delete_user is what deletes a user; delete_user does not fire.
		add_action( 'delete_user', array( self::class, 'delete_user_login' ) );
		add_action( 'wpmu_delete_user', array( self::class, 'delete_user_login' ) );
		add_action( 'before_delete_post', array( self::class, 'forget_item' ), 10, 2 );
	}

	/**
	 * The user's items, bookkeeping, media rows, image files, scheduled runs and per-site options on the
	 * current site. Their Reddit login (network-wide) and its cached token stay.
	 */
	public static function delete_user_archive( int $user_id ): void {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return;
		}
		self::clear_user_schedule( $user_id );
		Runner::forget_lock( $user_id );
		self::delete_posts(
			$wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s AND post_author = %d", PostTypes::ITEM, $user_id ) )
		);
		foreach ( self::TABLES as $table ) {
			$wpdb->delete( Storage::table( $table ), array( 'user_id' => $user_id ) );
		}
		self::delete_dir( MediaQueue::root() . '/' . $user_id );
		foreach ( self::SITE_USER_OPTIONS as $key ) {
			delete_user_option( $user_id, $key );
		}
	}

	/** Cancels the user's cron events (a run in progress finishes; nothing new starts). */
	public static function clear_user_schedule( int $user_id ): void {
		if ( $user_id > 0 ) {
			wp_clear_scheduled_hook( Runner::HOOK, array( $user_id ) );
		}
	}

	/** Cancels every user's cron events on this site: the plugin's cron callbacks are going away. */
	public static function clear_all_schedules(): void {
		wp_unschedule_hook( Runner::HOOK );
	}

	/**
	 * The user's Reddit login, and the login attempt, cached access token and rate-limit mark on the current site.
	 * Those are transients, so per site: another site's copies are left to expire (an hour at most for the token).
	 */
	public static function delete_user_login( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		delete_user_meta( $user_id, Account::META );
		delete_transient( Account::token_transient( $user_id ) );
		delete_transient( Callback::transient( $user_id ) );
		delete_transient( Account::ratelimit_transient( $user_id ) );
	}

	/** When an item's post is deleted, its bookkeeping row, media rows and images go with it. */
	public static function forget_item( int $post_id, ?\WP_Post $post = null ): void {
		global $wpdb;
		$post = $post ?? get_post( $post_id );
		if ( ! $post || PostTypes::ITEM !== $post->post_type ) {
			return;
		}
		$user_id  = (int) $post->post_author;
		$items    = Storage::table( 'items' );
		$fullname = $wpdb->get_var( $wpdb->prepare( "SELECT fullname FROM $items WHERE user_id = %d AND post_id = %d", $user_id, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from Storage::table(): the prefix and a constant.
		if ( null === $fullname ) {
			return;
		}
		$wpdb->delete( $items, array( 'user_id' => $user_id, 'fullname' => $fullname ) );
		$wpdb->delete( Storage::table( 'media' ), array( 'user_id' => $user_id, 'fullname' => $fullname ) );
		// The fullname names a folder: only a well-formed one is trusted with a delete.
		if ( Item::is_valid_fullname( $fullname ) ) {
			self::delete_dir( MediaQueue::root() . "/$user_id/$fullname" );
		}
	}

	/** Run from uninstall.php for each site. Removes everything only when the site setting says so. */
	public static function uninstall(): void {
		global $wpdb;
		// Whatever the data setting says, the plugin's cron events and run locks have no use without it.
		self::clear_all_schedules();
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( Runner::LOCK_PREFIX ) . '%' ) );
		wp_cache_delete( 'notoptions', 'options' );
		Settings::forget_exposure_check();
		if ( ! get_option( Plugin::OPTION_REMOVE_ON_UNINSTALL ) ) {
			return;
		}
		self::delete_posts( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s", PostTypes::ITEM ) ) );

		$in    = implode( ',', array_fill( 0, count( PostTypes::TAXONOMIES ), '%s' ) );
		$terms = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, term_taxonomy_id FROM $wpdb->term_taxonomy WHERE taxonomy IN ($in)", ...PostTypes::TAXONOMIES ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		foreach ( array_chunk( $terms, 500 ) as $chunk ) {
			$term_ids = implode( ',', array_map( 'intval', wp_list_pluck( $chunk, 'term_id' ) ) );
			$tt_ids   = implode( ',', array_map( 'intval', wp_list_pluck( $chunk, 'term_taxonomy_id' ) ) );
			$wpdb->query( "DELETE FROM $wpdb->term_relationships WHERE term_taxonomy_id IN ($tt_ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM $wpdb->term_taxonomy WHERE term_taxonomy_id IN ($tt_ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM $wpdb->termmeta WHERE term_id IN ($term_ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM $wpdb->terms WHERE term_id IN ($term_ids)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		foreach ( PostTypes::TAXONOMIES as $taxonomy ) {
			clean_taxonomy_cache( $taxonomy );
		}

		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Storage::table( $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops the plugin's own tables.
		}
		self::delete_dir( MediaQueue::root() );
		foreach ( get_users( array( 'meta_key' => Account::META, 'fields' => 'ID', 'number' => -1 ) ) as $user_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			self::delete_user_login( (int) $user_id );
		}
		// The login is network-wide: removing data on any site removes everyone's. Per-site options go for this
		// site, and plain user meta an earlier version kept for them goes with the logins.
		delete_metadata( 'user', 0, Account::META, '', true );
		foreach ( self::SITE_USER_OPTIONS as $key ) {
			delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $key, '', true );
			delete_metadata( 'user', 0, $key, '', true );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( Plugin::CAP );
		}
		delete_option( Storage::VERSION_OPTION );
		delete_option( Plugin::OPTION_REMOVE_ON_UNINSTALL );
	}

	/**
	 * Deletes items with their meta, item terms and revisions in bulk: an archive can hold tens of
	 * thousands. Revisions (an autosave from the edit screen) hold the author's edits and would
	 * otherwise be left behind, then reassigned with the user's other posts.
	 */
	private static function delete_posts( array $ids ): void {
		global $wpdb;
		$taxonomies = implode( ',', array_fill( 0, count( PostTypes::TAXONOMIES ), '%s' ) );
		foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
			$revisions = $wpdb->get_col( "SELECT ID FROM $wpdb->posts WHERE post_type = 'revision' AND post_parent IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- integers only.
			$chunk     = array_merge( $chunk, array_map( 'intval', $revisions ) );
			// Before the rows go: clean_post_cache() needs to find the post.
			array_map( 'clean_post_cache', $chunk );
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers and constants only.
			$wpdb->query( $wpdb->prepare( "DELETE tr FROM $wpdb->term_relationships tr JOIN $wpdb->term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy IN ($taxonomies) AND tr.object_id IN ($in)", ...PostTypes::TAXONOMIES ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "DELETE FROM $wpdb->postmeta WHERE post_id IN ($in)" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- integers only.
			$wpdb->query( "DELETE FROM $wpdb->posts WHERE ID IN ($in)" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- integers only.
			// phpcs:enable
		}
	}

	/** Removes a folder and everything in it, without following links out of it. */
	private static function delete_dir( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$inside = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $inside as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				@rmdir( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a folder left non-empty stays.
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
