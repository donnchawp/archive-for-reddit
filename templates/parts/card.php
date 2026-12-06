<?php
/**
 * One item in the list view.
 *
 * @var object $item See Query::page().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$afr_body    = trim( preg_replace( "/\n\s*\n(\s*\n)+/", "\n\n", $item->body ) );
$afr_long    = mb_strlen( $afr_body ) > 320 || substr_count( $afr_body, "\n" ) >= 4;
$afr_tomb    = in_array( $item->body, array( '[deleted]', '[removed]' ), true );
$afr_images  = $item->images;
?>
<article class="afr-card"<?php echo $afr_images ? ' data-images="' . esc_attr( wp_json_encode( $afr_images ) ) . '"' : ''; ?>>
	<?php include __DIR__ . '/meta.php'; ?>
	<?php if ( 'comment' === $item->kind ) : ?>
		<div class="afr-comment-on"><?php echo esc_html( sprintf( /* translators: %s: title of the post commented on */ __( 'on “%s”', 'archive-for-reddit' ), $item->title ) ); ?></div>
	<?php else : ?>
		<div class="afr-title"><a href="<?php echo esc_url( $item->permalink ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $item->title ); ?></a></div>
	<?php endif; ?>
	<?php if ( $item->bare ) : ?>
		<div class="afr-muted"><?php esc_html_e( 'Content not archived', 'archive-for-reddit' ); ?></div>
	<?php elseif ( '' !== $afr_body ) : ?>
		<div class="afr-body<?php echo $afr_long ? ' afr-clamp' : ''; ?><?php echo $afr_tomb ? ' afr-tomb' : ''; ?>"><?php echo esc_html( $afr_body ); ?></div>
		<?php if ( $afr_long ) : ?>
			<button type="button" class="afr-more" aria-expanded="false" data-less="<?php esc_attr_e( 'Show less', 'archive-for-reddit' ); ?>"><?php esc_html_e( 'Show more', 'archive-for-reddit' ); ?></button>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $item->outside ) : ?>
		<div class="afr-link">↗ <a href="<?php echo esc_url( $item->outside ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $item->outside ); ?></a></div>
	<?php endif; ?>
	<?php if ( $afr_images ) : ?>
		<div class="afr-thumbs">
			<?php foreach ( $afr_images as $afr_k => $afr_src ) : ?>
				<img src="<?php echo esc_url( $afr_src ); ?>" loading="lazy" referrerpolicy="no-referrer" alt="<?php echo esc_attr( sprintf( /* translators: %d: image number */ __( 'Image %d', 'archive-for-reddit' ), $afr_k + 1 ) ); ?>" tabindex="0" role="button" data-k="<?php echo esc_attr( (string) $afr_k ); ?>">
			<?php endforeach; ?>
		</div>
		<?php include __DIR__ . '/detail.php'; ?>
	<?php endif; ?>
	<?php if ( 'comment' === $item->kind && ! $item->bare ) : ?>
		<div class="afr-link"><a href="<?php echo esc_url( $item->permalink ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View comment on Reddit', 'archive-for-reddit' ); ?></a></div>
	<?php endif; ?>
</article>
