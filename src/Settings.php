<?php
namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tools > Reddit archive: each user's Reddit connection, and for administrators the site-wide
 * settings. Forms post to admin-post.php; every handler checks its nonce and the capability.
 */
class Settings {
	const PAGE = 'reddit-archive';
	/** Site transient: what a direct request to the image folder got (EXPOSED, PROTECTED or UNKNOWN). */
	const EXPOSED_TRANSIENT = 'afr_images_exposed';
	const EXPOSED           = 'exposed';
	const PROTECTED         = 'protected';
	const UNKNOWN           = 'unknown';
	const PROBE_FILE        = 'afr-probe.txt';
	/** The nginx rule that keeps direct requests out; Apache is covered by the .htaccess the plugin writes. */
	const NGINX_RULE = 'location ^~ /wp-content/uploads/archive-for-reddit/ { deny all; }';

	/** Notices the page can be redirected back with, and their text. */
	public static function notices(): array {
		return array(
			'saved'        => __( 'Settings saved.', 'archive-for-reddit' ),
			'connected'    => __( 'Connected to Reddit.', 'archive-for-reddit' ),
			// The callback route's failure; the reason is the account's last error, shown in the connection card.
			'error'        => __( 'Connecting to Reddit failed. The reason is shown under Reddit connection.', 'archive-for-reddit' ),
			'disconnected' => __( 'Disconnected from Reddit. Your archive is kept.', 'archive-for-reddit' ),
			'site_saved'   => __( 'Site settings saved.', 'archive-for-reddit' ),
			'import_queued'  => __( 'Export uploaded. It will be imported in the background.', 'archive-for-reddit' ),
			'import_known'   => __( 'That export was already imported.', 'archive-for-reddit' ),
			'import_too_big' => __( 'That zip holds files far bigger than a Reddit export has. Upload the .zip you downloaded from Reddit.', 'archive-for-reddit' ),
			'import_not_zip' => __( 'That file is not a zip. Upload the .zip you downloaded from Reddit.', 'archive-for-reddit' ),
			'import_failed'  => __( 'The upload failed. Check the file size against the limit shown below, or use WP-CLI.', 'archive-for-reddit' ),
		);
	}

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		foreach ( array( 'connect', 'paste', 'disconnect', 'options', 'site', 'import', 'recheck' ) as $action ) {
			add_action( 'admin_post_afr_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}

	public static function url( string $notice = '' ): string {
		$url = admin_url( 'tools.php?page=' . self::PAGE );
		return '' === $notice ? $url : add_query_arg( 'afr_notice', $notice, $url );
	}

	public static function add_menu(): void {
		add_management_page( __( 'Reddit archive', 'archive-for-reddit' ), __( 'Reddit archive', 'archive-for-reddit' ), Plugin::CAP, self::PAGE, array( self::class, 'render' ) );
	}

	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . self::PAGE === $hook ) {
			wp_enqueue_style( 'afr-admin', plugins_url( 'assets/admin.css', ARCHIVE_FOR_REDDIT_FILE ), array(), Assets::version( ARCHIVE_FOR_REDDIT_DIR . 'assets/admin.css' ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to use the Reddit archive.', 'archive-for-reddit' ), '', array( 'response' => 403 ) );
		}
		$user_id = get_current_user_id();
		$notices = self::notices();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks one of a fixed set of messages.
		$notice  = isset( $_GET['afr_notice'] ) ? sanitize_key( wp_unslash( $_GET['afr_notice'] ) ) : '';
		$vars    = array(
			'account'        => Account::get( $user_id ),
			'pending'        => Callback::pending( $user_id ),
			'callback_url'   => App::url( 'callback' ),
			'notice'         => $notices[ $notice ] ?? '',
			'notice_type'    => in_array( $notice, array( 'error', 'import_not_zip', 'import_too_big', 'import_failed' ), true ) ? 'error' : 'success',
			'is_site_admin'  => current_user_can( 'manage_options' ),
			'granted_roles'  => self::granted_roles(),
			'remove_on_uninstall' => (bool) get_option( Plugin::OPTION_REMOVE_ON_UNINSTALL ),
		);
		self::view( 'settings', $vars );
	}

	/** The export upload section. */
	public static function render_import( int $user_id ): void {
		self::view(
			'import',
			array(
				'post_url'   => admin_url( 'admin-post.php' ),
				'max_upload' => size_format( wp_max_upload_size() ),
				'last'       => Jobs\Import::last_summary( $user_id ),
				'waiting'    => count( Jobs\Import::pending( $user_id ) ),
			)
		);
	}

	/** The CSV download and, when the image folder can be fetched directly, the warning with the rule that closes it. */
	public static function render_files( int $user_id ): void {
		self::view(
			'files',
			array(
				'csv_url'     => App::url( CsvExport::PATH ),
				// Only someone who can change the server is told about it (and the probe isn't run for anyone else).
				'exposure'    => current_user_can( 'manage_options' ) ? self::images_exposure() : self::PROTECTED,
				'plain_permalinks' => '' === (string) get_option( 'permalink_structure' ),
				'nginx_rule'  => self::NGINX_RULE,
				'recheck_url' => admin_url( 'admin-post.php' ),
			)
		);
	}

	/**
	 * Whether a request straight to a file in uploads/archive-for-reddit/ gets through. Writes a small probe
	 * file there and asks for it, following redirects: 200 is EXPOSED; 401, 403 and 404 are PROTECTED; anything
	 * else, or no answer at all (no loopback, a firewall, a bad certificate), is UNKNOWN. Kept for 12 hours
	 * (UNKNOWN for an hour) so the settings page stays quick.
	 */
	public static function images_exposure(): string {
		$cached = get_transient( self::EXPOSED_TRANSIENT );
		if ( in_array( $cached, array( self::EXPOSED, self::PROTECTED, self::UNKNOWN ), true ) ) {
			return $cached;
		}
		Uploads::protect();
		$probe = MediaQueue::root() . '/' . self::PROBE_FILE;
		if ( ! is_file( $probe ) ) {
			file_put_contents( $probe, "Archive for Reddit: if you can read this in a browser, the folder is not private.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a few bytes at a fixed path.
		}
		$response = wp_remote_head(
			wp_upload_dir( null, false )['baseurl'] . '/archive-for-reddit/' . self::PROBE_FILE,
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter for requests to this site.
			)
		);
		$code  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$state = 200 === $code ? self::EXPOSED : ( in_array( $code, array( 401, 403, 404 ), true ) ? self::PROTECTED : self::UNKNOWN );
		set_transient( self::EXPOSED_TRANSIENT, $state, self::UNKNOWN === $state ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS );
		return $state;
	}

	/** Forgets the exposure answer and removes the probe file. */
	public static function forget_exposure_check(): void {
		delete_transient( self::EXPOSED_TRANSIENT );
		wp_delete_file( MediaQueue::root() . '/' . self::PROBE_FILE );
	}

	/** Includes templates/admin/$name.php with $vars as local variables. */
	public static function view( string $name, array $vars ): void {
		extract( $vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- a template's own variables.
		include ARCHIVE_FOR_REDDIT_DIR . 'templates/admin/' . $name . '.php';
	}

	/** Role slug => [ name, has the capability ]. */
	public static function granted_roles(): array {
		$roles = array();
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			$roles[ $slug ] = array(
				'name'    => translate_user_role( wp_roles()->role_names[ $slug ] ?? $slug ),
				'granted' => $role->has_cap( Plugin::CAP ),
			);
		}
		return $roles;
	}

	/* Logic, free of redirects so it can be run directly. */

	/** Forgets the Reddit login. The archive stays. */
	public static function disconnect( int $user_id ): void {
		$account                = Account::get( $user_id );
		$account->refresh_token = '';
		$account->username      = '';
		$account->status        = 'disconnected';
		$account->last_error    = '';
		$account->save();
		delete_transient( Account::token_transient( $user_id ) );
		delete_transient( Callback::transient( $user_id ) );
		Lifecycle::clear_user_schedule( $user_id );
	}

	/**
	 * Grants the capability to exactly these roles (administrators always keep it) and sets
	 * whether uninstalling deletes every archive.
	 *
	 * @param string[] $role_slugs
	 */
	public static function save_site( array $role_slugs, bool $remove_on_uninstall ): void {
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			$grant = 'administrator' === $slug || in_array( $slug, $role_slugs, true );
			if ( $grant && ! $role->has_cap( Plugin::CAP ) ) {
				$role->add_cap( Plugin::CAP );
			} elseif ( ! $grant && $role->has_cap( Plugin::CAP ) ) {
				$role->remove_cap( Plugin::CAP );
			}
		}
		update_option( Plugin::OPTION_REMOVE_ON_UNINSTALL, $remove_on_uninstall ? 1 : 0, false );
	}

	/**
	 * Keeps an uploaded export for the background import: copies it under the user's private folder
	 * and queues it. Returns the notice to show.
	 */
	public static function store_import( int $user_id, string $path, string $name ): string {
		$zip = new \ZipArchive();
		if ( 'zip' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) || true !== $zip->open( $path, \ZipArchive::RDONLY ) || 0 === $zip->numFiles ) {
			return 'import_not_zip';
		}
		$zip->close();
		try {
			Export\ExportReader::validate( $path );
		} catch ( \RuntimeException $e ) {
			return 'import_too_big';
		}
		$hash = (string) hash_file( 'sha256', $path );
		if ( Jobs\Import::imported( $user_id, $hash ) ) {
			return 'import_known';
		}
		if ( false === Jobs\Import::queue( $user_id, $path ) ) {
			return 'import_failed';
		}
		Runner::schedule( $user_id );
		return 'import_queued';
	}

	/* admin-post handlers. */

	/** Dies unless the request has a valid nonce for $action and the user holds $cap. */
	private static function guard( string $action, string $cap = Plugin::CAP ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'archive-for-reddit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function post( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() ran first; each handler validates its value (pattern, OAuth::parse_redirect, or only whether it is empty).
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function back( string $notice = '' ): void {
		wp_safe_redirect( self::url( $notice ) );
		exit;
	}

	public static function handle_connect(): void {
		self::guard( 'afr_connect' );
		$client_id    = self::post( 'client_id' );
		$redirect_uri = self::post( 'redirect_uri' );
		$user_id      = get_current_user_id();
		// Reddit client IDs are short URL-safe strings; redirect URIs may use an app scheme (redditisfun://auth).
		if ( ! preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $client_id ) || ! preg_match( '#^[a-z][a-z0-9+.-]*://[^\s<>"\']+$#i', $redirect_uri ) ) {
			$account             = Account::get( $user_id );
			$account->last_error = __( 'Enter the client ID of your Reddit app and the redirect URI registered for it.', 'archive-for-reddit' );
			$account->save();
			self::back();
		}
		$authorize = Callback::start( $user_id, $client_id, $redirect_uri );
		if ( App::url( 'callback' ) !== $redirect_uri ) {
			// Reddit can't send the browser back here: stay on the settings page, which links to Reddit in a
			// new tab and already shows the paste box. Leaving this tab meant reloading it, and a second
			// Connect started a new attempt that no longer matched the pasted address.
			self::back();
		}
		// Reddit's own page, off this site: wp_safe_redirect would drop it.
		wp_redirect( $authorize ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public static function handle_paste(): void {
		self::guard( 'afr_paste' );
		$error = Callback::complete( get_current_user_id(), self::post( 'pasted_url' ) );
		self::back( '' === $error ? 'connected' : '' );
	}

	public static function handle_disconnect(): void {
		self::guard( 'afr_disconnect' );
		self::disconnect( get_current_user_id() );
		self::back( 'disconnected' );
	}

	public static function handle_options(): void {
		self::guard( 'afr_options' );
		$account                         = Account::get( get_current_user_id() );
		$account->imported_upvote_images = '' !== self::post( 'imported_upvote_images' );
		$account->save();
		self::back( 'saved' );
	}

	public static function handle_site(): void {
		self::guard( 'afr_site', 'manage_options' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran first.
		$roles = isset( $_POST['roles'] ) && is_array( $_POST['roles'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['roles'] ) ) : array();
		self::save_site( $roles, '' !== self::post( 'remove_on_uninstall' ) );
		self::back( 'site_saved' );
	}

	public static function handle_recheck(): void {
		self::guard( 'afr_recheck', 'manage_options' );
		delete_transient( self::EXPOSED_TRANSIENT );
		self::back();
	}

	public static function handle_import(): void {
		self::guard( 'afr_import' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- guard() ran first; the name only picks the extension and the temp file is checked below.
		$file = $_FILES['export'] ?? null;
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			self::back( 'import_failed' );
		}
		self::back( self::store_import( get_current_user_id(), (string) $file['tmp_name'], sanitize_file_name( (string) $file['name'] ) ) );
	}
}
