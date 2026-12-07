<?php

namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WpApp\WpApp;
use WpApp\BaseApp;

class App extends BaseApp {
	const URL_PATH = 'reddit-archive';

	public function __construct() {
		$this->app = new WpApp(
			$this->get_template_dir(),
			self::URL_PATH,
			[
				// Every archive is private to its owner.
				'require_login'       => true,
				'app_name'            => 'Reddit archive',
				'app_name_textdomain' => 'archive-for-reddit',
				'app_icon'            => 'dashicons-archive',
			]
		);
	}

	protected function get_template_dir(): string {
		return dirname( __DIR__ ) . '/templates';
	}

	public static function url( string $path = '' ): string {
		return home_url( '/' . self::URL_PATH . '/' . ltrim( $path, '/' ) );
	}

	/**
	 * The request path below the site's home, without slashes at the ends: from WordPress's own parse when
	 * permalinks are pretty, else from the URL (plain permalinks leave $wp->request empty).
	 */
	public static function request_path(): string {
		global $wp;
		$path = trim( (string) ( $wp->request ?? '' ), '/' );
		if ( '' !== $path ) {
			return $path;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only its path is compared.
		$uri  = trim( (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		return '' !== $home && str_starts_with( $uri . '/', $home . '/' ) ? trim( substr( $uri, strlen( $home ) ), '/' ) : $uri;
	}

	public function init() {
		PostTypes::register();
		parent::init();

		// BaseApp defers setup_menu() to an init callback at the priority we're
		// currently inside, so it would never run.
		$this->setup_menu();
	}

	protected function setup_database(): void {
		Storage::install();
	}

	protected function setup_routes(): void {
		$this->app->route( '', 'index.php', [], Plugin::CAP );
		// Reddit sends the browser here after a login; see Callback.
		$this->app->route( 'callback', 'callback.php', [], Plugin::CAP );
	}

	protected function setup_menu(): void {
		$this->app->add_menu_item( 'archive', __( 'Archive', 'archive-for-reddit' ), self::url() );
		$this->app->add_menu_item( 'settings', __( 'Settings', 'archive-for-reddit' ), Settings::url() );
	}
}
