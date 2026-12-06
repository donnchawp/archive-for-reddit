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
