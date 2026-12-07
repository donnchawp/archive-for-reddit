<?php
/**
 * Site-wide settings, for administrators. Variables as in settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside a function: these are locals.
?>
<div class="afr-card">
	<h2><?php esc_html_e( 'Site settings', 'archive-for-reddit' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="afr_site">
		<?php wp_nonce_field( 'afr_site' ); ?>
		<fieldset>
			<legend><strong><?php esc_html_e( 'Roles that may keep a Reddit archive', 'archive-for-reddit' ); ?></strong></legend>
			<?php foreach ( $granted_roles as $slug => $role ) : ?>
				<p>
					<label>
						<input type="checkbox" name="roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $role['granted'] ); ?> <?php disabled( 'administrator' === $slug ); ?>>
						<?php echo esc_html( $role['name'] ); ?>
					</label>
				</p>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Administrators always may. Each person sees only their own archive, administrators included.', 'archive-for-reddit' ); ?></p>
		</fieldset>
		<p>
			<label>
				<input type="checkbox" name="remove_on_uninstall" value="1" <?php checked( $remove_on_uninstall ); ?>>
				<?php esc_html_e( 'Delete every archive, image and Reddit login when the plugin is uninstalled', 'archive-for-reddit' ); ?>
			</label>
		</p>
		<?php submit_button( __( 'Save site settings', 'archive-for-reddit' ), 'secondary', 'submit', false ); ?>
	</form>
</div>
