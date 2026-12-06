<?php
/**
 * The CSV download and the warning shown when the image folder can be fetched directly.
 *
 * @var string $csv_url
 * @var bool   $exposed
 * @var string $nginx_rule
 * @var string $recheck_url
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="afr-card">
	<h2><?php esc_html_e( 'Your files', 'archive-for-reddit' ); ?></h2>
	<?php if ( $exposed ) : ?>
		<div class="afr-status afr-status--error">
			<p><strong><?php esc_html_e( 'Your downloaded images can be fetched without logging in.', 'archive-for-reddit' ); ?></strong></p>
			<p><?php esc_html_e( 'This server ignores the plugin\'s .htaccess file, so anyone who knows an image address can open it. On nginx, add this to the server configuration and reload it:', 'archive-for-reddit' ); ?></p>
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
