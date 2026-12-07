<?php
/**
 * Prev / Next with the page count. Hidden when there is one page.
 *
 * @var ArchiveForReddit\ViewState $state
 * @var object                     $page
 * @var callable                   $link
 * @var string                     $pager_class
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( $page->pages < 2 ) {
	return;
}
?>
<nav class="<?php echo esc_attr( $pager_class ); ?>" aria-label="<?php esc_attr_e( 'Pages', 'archive-for-reddit' ); ?>">
	<?php if ( $page->page > 1 ) : ?>
		<a href="<?php echo $link( array( 'pg' => $page->page - 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>" rel="prev">‹ <?php esc_html_e( 'Prev', 'archive-for-reddit' ); ?></a>
	<?php else : ?>
		<span class="afr-off">‹ <?php esc_html_e( 'Prev', 'archive-for-reddit' ); ?></span>
	<?php endif; ?>
	<span>
		<?php
		/* translators: 1: current page, 2: number of pages */
		echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'archive-for-reddit' ), number_format_i18n( $page->page ), number_format_i18n( $page->pages ) ) );
		?>
	</span>
	<?php if ( $page->page < $page->pages ) : ?>
		<a href="<?php echo $link( array( 'pg' => $page->page + 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>" rel="next"><?php esc_html_e( 'Next', 'archive-for-reddit' ); ?> ›</a>
	<?php else : ?>
		<span class="afr-off"><?php esc_html_e( 'Next', 'archive-for-reddit' ); ?> ›</span>
	<?php endif; ?>
</nav>
