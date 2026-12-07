<?php
namespace ArchiveForReddit;

use WpApp\BaseStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, and queries core has no function for; per-user results aren't worth caching.

/** Bookkeeping tables. Items themselves are reddit_item posts. */
class Storage extends BaseStorage {
	/** 3: per-site user options and the per-site capability grant. */
	const SCHEMA_VERSION = '3';
	const VERSION_OPTION = 'afr_schema_version';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'afr_' . $name;
	}

	/**
	 * Sets the site up when its stored version differs: on the first init of each site (network activation only
	 * activates on the main site) and after an upgrade. Creates or updates the tables, gives administrators the
	 * capability, and moves per-site state an earlier version kept as plain user meta to this site's keys.
	 */
	public static function install(): void {
		if ( self::SCHEMA_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		( new self() )->create_tables();
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( Plugin::CAP );
		}
		// Earlier versions kept these network-wide; their archive (and so their meaning) was the main site's.
		if ( is_main_site() ) {
			self::move_user_meta_to_site();
		}
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION );
	}

	private static function move_user_meta_to_site(): void {
		global $wpdb;
		foreach ( Lifecycle::SITE_USER_OPTIONS as $key ) {
			$user_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM $wpdb->usermeta WHERE meta_key = %s", $key ) );
			foreach ( array_map( 'intval', $user_ids ) as $user_id ) {
				if ( ! metadata_exists( 'user', $user_id, $wpdb->get_blog_prefix() . $key ) ) {
					update_user_option( $user_id, $key, get_user_meta( $user_id, $key, true ) );
				}
				delete_user_meta( $user_id, $key );
			}
		}
	}

	protected function get_schema() {
		return array(
			'afr_items'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				fullname varchar(32) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				upvoted_first_seen datetime DEFAULT NULL,
				saved_first_seen datetime DEFAULT NULL,
				upvoted_sort datetime DEFAULT NULL,
				saved_sort datetime DEFAULT NULL,
				upvoted_exported datetime DEFAULT NULL,
				saved_exported datetime DEFAULT NULL,
				filled tinyint(1) NOT NULL DEFAULT 0,
				fill_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				raw_json longtext,
				PRIMARY KEY  (id),
				UNIQUE KEY user_fullname (user_id,fullname),
				KEY user_filled (user_id,filled,fill_attempts)",
			'afr_media'         => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL,
				fullname varchar(32) NOT NULL,
				n int(10) unsigned NOT NULL,
				url text NOT NULL,
				local_path varchar(255) DEFAULT NULL,
				status varchar(10) NOT NULL DEFAULT 'pending',
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY user_fullname_url (user_id,fullname,url(191)),
				KEY user_status (user_id,status)",
			'afr_listing_state' => "user_id bigint(20) unsigned NOT NULL,
				source varchar(10) NOT NULL,
				complete tinyint(1) NOT NULL DEFAULT 0,
				after varchar(64) DEFAULT NULL,
				position int(10) unsigned NOT NULL DEFAULT 0,
				started_gmt datetime DEFAULT NULL,
				PRIMARY KEY  (user_id,source)",
			'afr_imports'       => "user_id bigint(20) unsigned NOT NULL,
				hash varchar(64) NOT NULL,
				imported_at datetime NOT NULL,
				summary text,
				PRIMARY KEY  (user_id,hash)",
		);
	}
}
