<?php
/**
 * What the lightbox shows beside the image. Inert until viewer.js copies it into the dialog.
 *
 * @var object $item See Query::page().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<template class="afr-detail">
	<h2><?php echo esc_html( $item->title ); ?></h2>
	<?php include __DIR__ . '/meta.php'; ?>
	<?php if ( '' !== $item->body ) : ?>
		<div class="afr-body"><?php echo \ArchiveForReddit\Body::html( $item->body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Body::html() escapes; only http(s) and reddit.com links are added. ?></div>
	<?php endif; ?>
	<p class="afr-link">
		<a href="<?php echo esc_url( $item->permalink ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open on Reddit ↗', 'archive-for-reddit' ); ?></a>
		<?php if ( $item->outside ) : ?>
			· <a href="<?php echo esc_url( $item->outside ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Link ↗', 'archive-for-reddit' ); ?></a>
		<?php endif; ?>
		· <a class="afr-full" href="<?php echo esc_url( $item->images[0] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Full image ↗', 'archive-for-reddit' ); ?></a>
	</p>
</template>
