<?php
namespace ArchiveForReddit;

use WpApp\BaseStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Bookkeeping tables. Items themselves are reddit_item posts. */
class Storage extends BaseStorage {
	const SCHEMA_VERSION = '2';
	const VERSION_OPTION = 'afr_schema_version';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'afr_' . $name;
	}

	/** Create or update the tables when the stored schema version differs. */
	public static function install(): void {
		if ( self::SCHEMA_VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		( new self() )->create_tables();
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION );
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
