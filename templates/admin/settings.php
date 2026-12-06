<?php
/**
 * Tools > Reddit archive.
 *
 * @var ArchiveForReddit\Account $account
 * @var ?array                   $pending
 * @var string                   $callback_url
 * @var string                   $notice
 * @var string                   $notice_type success|error
 * @var bool                     $is_site_admin
 * @var array                    $granted_roles
 * @var bool                     $remove_on_uninstall
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap afr-settings">
	<h1><?php esc_html_e( 'Reddit archive', 'archive-for-reddit' ); ?></h1>
	<?php if ( '' !== $notice ) : ?>
		<div class="notice notice-<?php echo esc_attr( $notice_type ); ?> is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
	<?php endif; ?>

	<?php ArchiveForReddit\Settings::view( 'account', get_defined_vars() ); ?>

	<?php
	/**
	 * Further per-user sections: the export upload form, the CSV download link and the image
	 * folder warning are added here by later features.
	 *
	 * @param int $user_id The user viewing the page.
	 */
	do_action( 'afr_settings_sections', get_current_user_id() );
	?>

	<?php
	if ( $is_site_admin ) {
		ArchiveForReddit\Settings::view( 'site', get_defined_vars() );
	}
	?>
</div>
