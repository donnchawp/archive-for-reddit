<?php
/**
 * The archive viewer: one page of the current user's items, filters beside it. State lives in the
 * query string, so reload, Back and links work without JavaScript.
 */
use ArchiveForReddit\{App, Assets, CsvExport, Plugin, Query, Settings, ViewState};

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside a function: these are locals.

// The router checks this too; the page shows private data, so it doesn't rely on that alone.
if ( ! current_user_can( Plugin::CAP ) ) {
	wp_die( esc_html__( 'You are not allowed to use the Reddit archive.', 'archive-for-reddit' ), '', array( 'response' => 403 ) );
}
// What this page shows depends on who is logged in, so no cache may keep it.
nocache_headers();

$user_id = get_current_user_id();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads a view of the user's own data and changes nothing.
$state   = ViewState::from_query( wp_unslash( $_GET ) );
$page    = Query::page( $user_id, $state );
// A page number past the end shows the last page, so the pager and links work from the page shown.
$state   = $state->with( array( 'pg' => $page->page ) );
// add_query_arg() leaves new values as they are, so encode them: a search for "c++ & x" must come back as typed.
$link    = fn( array $change ): string => esc_url( add_query_arg( rawurlencode_deep( $state->with( $change )->to_query() ), App::url() ) );
$gallery = 'gallery' === $state->view;
$nothing = 0 === $page->total && ! $state->is_filtered() && 0 === Query::count( $user_id, ViewState::from_query( array() ) );

wp_app_enqueue_style( 'afr-viewer', plugins_url( 'assets/viewer.css', ARCHIVE_FOR_REDDIT_FILE ), array(), Assets::version( ARCHIVE_FOR_REDDIT_DIR . 'assets/viewer.css' ), App::URL_PATH );
wp_app_enqueue_script( 'afr-viewer', plugins_url( 'assets/viewer.js', ARCHIVE_FOR_REDDIT_FILE ), array(), Assets::version( ARCHIVE_FOR_REDDIT_DIR . 'assets/viewer.js' ), true, App::URL_PATH );
?>
<!DOCTYPE html>
<html <?php wp_app_language_attributes(); ?>>
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="light dark">
	<title><?php wp_app_the_title( __( 'Reddit archive', 'archive-for-reddit' ) ); ?></title>
	<?php wp_app_head(); ?>
</head>
<body class="wp-app-body afr-page">
	<?php wp_app_body_open(); ?>
	<div class="afr">
		<div class="afr-layout">
			<aside class="afr-side">
				<h1><a class="afr-home" href="<?php echo esc_url( App::url() ); ?>"><?php esc_html_e( 'Reddit archive', 'archive-for-reddit' ); ?></a></h1>
				<form class="afr-search" method="get" action="<?php echo esc_url( App::url() ); ?>" role="search">
					<?php // Changing q goes back to page 1, so pg is never among these. ?>
					<?php foreach ( $state->with( array( 'q' => '' ) )->to_query() as $name => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
					<?php endforeach; ?>
					<label class="afr-sr" for="afr-q"><?php esc_html_e( 'Search titles and text', 'archive-for-reddit' ); ?></label>
					<input type="search" id="afr-q" name="q" value="<?php echo esc_attr( $state->q ); ?>" placeholder="<?php esc_attr_e( 'Search titles and text…', 'archive-for-reddit' ); ?>" autocomplete="off">
					<?php // A link, so it works without the script; the script shows it while there's text and clears in place. ?>
					<a class="afr-clear" href="<?php echo $link( array( 'q' => '', 'pg' => 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>" aria-label="<?php esc_attr_e( 'Clear search', 'archive-for-reddit' ); ?>"<?php echo '' === $state->q ? ' hidden' : ''; ?>>&times;</a>
				</form>
				<?php include __DIR__ . '/parts/facets.php'; ?>
				<p class="afr-settings"><a href="<?php echo esc_url( Settings::url() ); ?>"><?php esc_html_e( 'Settings', 'archive-for-reddit' ); ?></a></p>
			</aside>
			<main class="afr-main">
				<div class="afr-toolbar">
					<nav class="afr-toggle" aria-label="<?php esc_attr_e( 'View', 'archive-for-reddit' ); ?>">
						<a href="<?php echo $link( array( 'view' => 'list' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>" class="<?php echo $gallery ? '' : 'on'; ?>"<?php echo $gallery ? '' : ' aria-current="page"'; ?>><?php esc_html_e( 'List', 'archive-for-reddit' ); ?></a>
						<a href="<?php echo $link( array( 'view' => 'gallery' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>" class="<?php echo $gallery ? 'on' : ''; ?>"<?php echo $gallery ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Gallery', 'archive-for-reddit' ); ?></a>
					</nav>
					<a class="afr-csv" href="<?php echo esc_url( App::url( CsvExport::PATH ) ); ?>"><?php esc_html_e( 'Download CSV', 'archive-for-reddit' ); ?></a>
					<span class="afr-count">
						<?php
						/* translators: %s: number of items */
						echo esc_html( sprintf( $gallery ? _n( '%s item with images', '%s items with images', $page->total, 'archive-for-reddit' ) : _n( '%s item', '%s items', $page->total, 'archive-for-reddit' ), number_format_i18n( $page->total ) ) );
						?>
					</span>
					<?php
					$pager_class = 'afr-pager';
					include __DIR__ . '/parts/pager.php';
					?>
				</div>

				<?php if ( $page->items ) : ?>
					<div class="afr-results<?php echo $gallery ? ' afr-grid' : ''; ?>">
						<?php foreach ( $page->items as $item ) : ?>
							<?php include __DIR__ . ( $gallery ? '/parts/tile.php' : '/parts/card.php' ); ?>
						<?php endforeach; ?>
					</div>
				<?php elseif ( $nothing ) : ?>
					<div class="afr-empty"><?php esc_html_e( 'Nothing archived yet.', 'archive-for-reddit' ); ?> <a href="<?php echo esc_url( Settings::url() ); ?>"><?php esc_html_e( 'Connect Reddit or import an export in Settings.', 'archive-for-reddit' ); ?></a></div>
				<?php else : ?>
					<div class="afr-empty"><?php esc_html_e( 'Nothing matches.', 'archive-for-reddit' ); ?> <a href="<?php echo esc_url( add_query_arg( rawurlencode_deep( array_intersect_key( $state->to_query(), array( 'view' => 1 ) ) ), App::url() ) ); ?>"><?php esc_html_e( 'Clear filters', 'archive-for-reddit' ); ?></a></div>
				<?php endif; ?>

				<?php
				$pager_class = 'afr-pager afr-bottom';
				include __DIR__ . '/parts/pager.php';
				?>
			</main>
		</div>
		<dialog id="afr-lightbox" aria-label="<?php esc_attr_e( 'Image viewer', 'archive-for-reddit' ); ?>" data-prev="<?php esc_attr_e( 'Previous', 'archive-for-reddit' ); ?>" data-next="<?php esc_attr_e( 'Next', 'archive-for-reddit' ); ?>" data-close="<?php esc_attr_e( 'Close', 'archive-for-reddit' ); ?>"></dialog>
	</div>
	<?php wp_app_body_close(); ?>
</body>
</html>
