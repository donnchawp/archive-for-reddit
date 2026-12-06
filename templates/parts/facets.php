<?php
/**
 * The source, type and subreddit filters with their counts.
 *
 * @var ArchiveForReddit\ViewState $state
 * @var int                        $user_id
 * @var callable                   $link
 */
use ArchiveForReddit\Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$afr_groups = array(
	'source' => __( 'Source', 'archive-for-reddit' ),
	'kind'   => __( 'Type', 'archive-for-reddit' ),
	'sub'    => __( 'Subreddit', 'archive-for-reddit' ),
);
foreach ( $afr_groups as $afr_key => $afr_label ) :
	$afr_rows = array_merge( array( array( 'all', Query::count( $user_id, $state, $afr_key ) ) ), Query::facets( $user_id, $state, $afr_key ) );
	?>
	<div class="afr-group afr-group-<?php echo esc_attr( $afr_key ); ?>">
		<h2 id="afr-h-<?php echo esc_attr( $afr_key ); ?>"><?php echo esc_html( $afr_label ); ?></h2>
		<div class="afr-opts" role="group" aria-labelledby="afr-h-<?php echo esc_attr( $afr_key ); ?>">
			<?php foreach ( $afr_rows as $afr_row ) : ?>
				<?php $afr_on = $state->$afr_key === $afr_row[0]; ?>
				<a class="afr-opt<?php echo $afr_on ? ' on' : ''; ?>" href="<?php echo $link( array( $afr_key => $afr_row[0] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link() escapes. ?>"<?php echo $afr_on ? ' aria-current="true"' : ''; ?> title="<?php echo esc_attr( $afr_row[0] ); ?>">
					<span><?php echo 'all' === $afr_row[0] ? esc_html__( 'All', 'archive-for-reddit' ) : esc_html( $afr_row[0] ); ?></span>
					<span><?php echo esc_html( number_format_i18n( $afr_row[1] ) ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>
	</div>
<?php endforeach; ?>
