<?php
/**
 * Subreddit, author, date and badges of one item.
 *
 * @var object $item See Query::page().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="afr-meta">
	<?php if ( '' !== $item->subreddit ) : ?>
		<b>r/<?php echo esc_html( $item->subreddit ); ?></b>
	<?php endif; ?>
	<?php if ( ! $item->bare ) : ?>
		<span>u/<?php echo esc_html( $item->author ); ?></span>
		<?php if ( null !== $item->created ) : ?>
			<time datetime="<?php echo esc_attr( gmdate( 'c', $item->created ) ); ?>"><?php echo esc_html( wp_date( 'j M Y', $item->created ) ); ?></time>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( in_array( 'saved', $item->sources, true ) ) : ?>
		<span class="afr-badge afr-saved"><?php esc_html_e( 'saved', 'archive-for-reddit' ); ?></span>
	<?php endif; ?>
	<?php if ( in_array( 'upvoted', $item->sources, true ) ) : ?>
		<span class="afr-badge"><?php esc_html_e( 'upvoted', 'archive-for-reddit' ); ?></span>
	<?php endif; ?>
	<?php if ( 'comment' === $item->kind ) : ?>
		<span class="afr-badge"><?php esc_html_e( 'comment', 'archive-for-reddit' ); ?></span>
	<?php endif; ?>
</div>
