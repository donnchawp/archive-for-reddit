<?php
/**
 * Deleting the plugin keeps every archive unless a site turned on "remove all data on uninstall";
 * then that site's items, terms, tables, images, import queues and the capability go, and so does
 * every user's Reddit login, which is per user across the network rather than per site.
 *
 * WordPress runs this without loading the plugin, so the post types are registered here for
 * the classes that delete them.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

( function () {
	// Without it, the plugin never ran, so it left nothing to delete.
	if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
		return;
	}
	require_once __DIR__ . '/vendor/autoload.php';
	$sites = is_multisite() ? get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) : [ 0 ];
	foreach ( $sites as $site ) {
		if ( $site ) {
			switch_to_blog( $site );
		}
		ArchiveForReddit\Lifecycle::uninstall();
		if ( $site ) {
			restore_current_blog();
		}
	}
} )();
