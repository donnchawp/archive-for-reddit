<?php
/**
 * The Reddit data export upload and the last import's result.
 *
 * @var string  $post_url
 * @var string  $max_upload Largest upload this server accepts, formatted.
 * @var ?array  $last       Summary of the last import, or null.
 * @var int     $waiting    Uploaded exports not imported yet.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside a function: these are locals.
?>
<div class="afr-card">
	<h2><?php esc_html_e( 'Import a Reddit data export', 'archive-for-reddit' ); ?></h2>
	<p><?php esc_html_e( 'Reddit\'s API only lists your latest 1,000 items. Request your data from reddit.com/settings/data-request, then upload the .zip here to add your older saved items and up votes as links; they fill in over time.', 'archive-for-reddit' ); ?></p>

	<form method="post" action="<?php echo esc_url( $post_url ); ?>" enctype="multipart/form-data">
		<input type="hidden" name="action" value="afr_import">
		<?php wp_nonce_field( 'afr_import' ); ?>
		<p><input type="file" name="export" accept=".zip,application/zip" required></p>
		<p class="description">
			<?php
			/* translators: %s: size such as 8 MB */
			echo esc_html( sprintf( __( 'This server accepts uploads up to %s.', 'archive-for-reddit' ), $max_upload ) );
			?>
			<?php esc_html_e( 'For a bigger file, use WP-CLI:', 'archive-for-reddit' ); ?>
			<code>wp archive-for-reddit import &lt;zip&gt; --user=&lt;you&gt;</code>
		</p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Upload export', 'archive-for-reddit' ); ?></button></p>
	</form>

	<?php if ( $waiting > 0 ) : ?>
		<div class="afr-status">
			<?php
			/* translators: %d: number of uploaded exports */
			echo esc_html( sprintf( _n( '%d export is waiting to be imported.', '%d exports are waiting to be imported.', $waiting, 'archive-for-reddit' ), $waiting ) );
			?>
		</div>
	<?php endif; ?>

	<?php if ( $last ) : ?>
		<h3><?php esc_html_e( 'Last import', 'archive-for-reddit' ); ?></h3>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: date, 2: items read, 3: new links, 4: already archived, 5: down votes skipped, 6: votes without a direction skipped */
					__( '%1$s: %2$d items read, %3$d new, %4$d already archived. Skipped %5$d down votes and %6$d votes without a direction.', 'archive-for-reddit' ),
					$last['at'],
					$last['read'],
					$last['new'],
					$last['already'],
					$last['skipped']['down'] ?? 0,
					$last['skipped']['none'] ?? 0
				)
			);
			?>
		</p>
		<?php foreach ( $last['warnings'] as $afr_warning ) : ?>
			<div class="afr-status afr-status--needs_reconnect"><?php echo esc_html( $afr_warning ); ?></div>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
