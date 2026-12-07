<?php
/**
 * One item in the gallery view: its first image, a count of the rest and a caption.
 *
 * @var object $item See Query::page(); the gallery only holds items with images.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! $item->images ) {
	return;
}
?>
<div class="afr-tile" tabindex="0" role="button" aria-label="<?php echo esc_attr( $item->title ); ?>" data-images="<?php echo esc_attr( wp_json_encode( $item->images ) ); ?>">
	<img src="<?php echo esc_url( $item->images[0] ); ?>" loading="lazy" referrerpolicy="no-referrer" alt="">
	<?php if ( count( $item->images ) > 1 ) : ?>
		<span class="afr-n"><?php echo esc_html( (string) count( $item->images ) ); ?></span>
	<?php endif; ?>
	<div class="afr-cap">
		<div class="afr-t"><?php echo esc_html( $item->title ); ?></div>
		<div class="afr-m">
			<?php echo '' === $item->subreddit ? '' : esc_html( 'r/' . $item->subreddit ); ?>
			<?php if ( null !== $item->created ) : ?>
				<?php echo '' === $item->subreddit ? '' : '·'; ?> <?php echo esc_html( wp_date( 'j M Y', $item->created ) ); ?>
			<?php endif; ?>
		</div>
	</div>
	<?php include __DIR__ . '/detail.php'; ?>
</div>
