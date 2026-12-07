<?php
/**
 * The CSV download, and for administrators what a direct request to the image folder got.
 *
 * @var string $csv_url
 * @var string $exposure         exposed|protected|unknown
 * @var bool   $plain_permalinks
 * @var string $nginx_rule
 * @var string $recheck_url
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="afr-card">
	<h2><?php esc_html_e( 'Your files', 'archive-for-reddit' ); ?></h2>
	<?php if ( $plain_permalinks ) : ?>
		<div class="afr-status afr-status--needs_reconnect">
			<p><?php esc_html_e( 'Your site uses plain permalinks. The archive page needs pretty permalinks (Settings > Permalinks) to open; images and the CSV work wherever the server sends the request to WordPress.', 'archive-for-reddit' ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( 'exposed' === $exposure || 'unknown' === $exposure ) : ?>
		<div class="afr-status <?php echo 'exposed' === $exposure ? 'afr-status--error' : 'afr-status--needs_reconnect'; ?>">
			<p>
				<strong>
				<?php
				echo esc_html(
					'exposed' === $exposure
						? __( 'Your downloaded images can be fetched without logging in.', 'archive-for-reddit' )
						: __( 'Could not verify that your downloaded images are private: this server did not answer a test request clearly.', 'archive-for-reddit' )
				);
				?>
				</strong>
			</p>
			<p><?php esc_html_e( 'Apache honours the plugin\'s .htaccess file. On nginx, add this to the server configuration and reload it:', 'archive-for-reddit' ); ?></p>
			<p><code><?php echo esc_html( $nginx_rule ); ?></code></p>
			<form method="post" action="<?php echo esc_url( $recheck_url ); ?>">
				<input type="hidden" name="action" value="afr_recheck">
				<?php wp_nonce_field( 'afr_recheck' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Check again', 'archive-for-reddit' ); ?></button>
			</form>
		</div>
	<?php endif; ?>
	<p><a class="button" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Download CSV', 'archive-for-reddit' ); ?></a></p>
</div>
