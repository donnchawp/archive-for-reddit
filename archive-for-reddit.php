<?php
/**
 * Plugin Name: Archive for Reddit
 * Description: A private archive of your saved and upvoted Reddit items, kept on your own site.
 * Version: 0.1.0
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Author: Donncha
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: archive-for-reddit
 */

namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARCHIVE_FOR_REDDIT_VERSION', '0.1.0' );
define( 'ARCHIVE_FOR_REDDIT_FILE', __FILE__ );
define( 'ARCHIVE_FOR_REDDIT_DIR', plugin_dir_path( __FILE__ ) );

// Without Composer's dependencies, stand down instead of taking the whole site with us.
if ( ! is_readable( ARCHIVE_FOR_REDDIT_DIR . 'vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Archive for Reddit is missing its dependencies. Run composer install --no-dev in its folder.', 'archive-for-reddit' ) . '</p></div>';
			}
		}
	);
	return;
}
require_once ARCHIVE_FOR_REDDIT_DIR . 'vendor/autoload.php';

Plugin::register_hooks();

add_action(
	'init',
	function () {
		$app = new App();
		$app->init();
	}
);

register_activation_hook( ARCHIVE_FOR_REDDIT_FILE, [ Plugin::class, 'activate' ] );
register_deactivation_hook( ARCHIVE_FOR_REDDIT_FILE, [ Plugin::class, 'deactivate' ] );
