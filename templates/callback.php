<?php
/**
 * Where Reddit sends the browser after the user approves (or refuses) the login.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside a function: these are locals.

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-use state in the query is the check.
$afr_error = ArchiveForReddit\Callback::handle( get_current_user_id(), wp_unslash( $_GET ) );
wp_safe_redirect( ArchiveForReddit\Settings::url( '' === $afr_error ? 'connected' : 'error' ) );
exit;
