<?php

namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {
	const CAP = 'use_reddit_archive';
	/** Site option: uninstalling deletes every archive. Off by default. */
	const OPTION_REMOVE_ON_UNINSTALL = 'afr_remove_on_uninstall';

	/** Hooks that guard the archives: added when the plugin loads, before anything can ask about an item. */
	public static function register_hooks(): void {
		Privacy::register();
		Lifecycle::register();
		Settings::register();
	}

	public static function activate(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP );
		}
		Storage::install();
		Uploads::protect();
	}
}
