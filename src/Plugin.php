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
		ImageServer::register();
		add_action( 'parse_request', array( CsvExport::class, 'maybe_serve' ), 0 );
		Runner::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'archive-for-reddit', Cli::class );
		}
	}

	public static function activate(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP );
		}
		Storage::install();
		Uploads::protect();
		// Deactivation cleared every user's runs: queue them again.
		foreach ( Runner::users_with_work() as $user_id ) {
			Runner::schedule( $user_id );
		}
	}

	/** Stops every user's scheduled runs; they are queued again when a user connects or imports. */
	public static function deactivate(): void {
		Lifecycle::clear_all_schedules();
	}
}
