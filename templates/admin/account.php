<?php
/**
 * The user's Reddit connection: status, connect, paste-back, disconnect and options.
 * Variables as in settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside a function: these are locals.
$afr_post_url = admin_url( 'admin-post.php' );
$afr_redirect = '' !== $account->redirect_uri ? $account->redirect_uri : $callback_url;
$afr_client   = $account->client_id;
if ( $pending ) {
	$afr_redirect = $pending['redirect_uri'];
	$afr_client   = $pending['client_id'];
}
$afr_sync = '' !== $account->last_sync ? strtotime( $account->last_sync . ' UTC' ) : false;
?>
<div class="afr-card">
	<h2><?php esc_html_e( 'Reddit connection', 'archive-for-reddit' ); ?></h2>

	<?php if ( 'connected' === $account->status ) : ?>
		<div class="afr-status afr-status--connected">
			<?php
			/* translators: %s: Reddit username */
			printf( esc_html__( 'Connected as u/%s.', 'archive-for-reddit' ), '<strong>' . esc_html( $account->username ) . '</strong>' );
			?>
			<br>
			<?php
			echo $afr_sync
				/* translators: %s: date and time */
				? esc_html( sprintf( __( 'Last sync: %s', 'archive-for-reddit' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $afr_sync ) ) )
				: esc_html__( 'Not synced yet.', 'archive-for-reddit' );
			?>
		</div>
	<?php elseif ( 'needs_reconnect' === $account->status ) : ?>
		<div class="afr-status afr-status--needs_reconnect">
			<strong><?php esc_html_e( 'Reddit no longer accepts the saved login. Connect again to keep syncing; your archive is untouched.', 'archive-for-reddit' ); ?></strong>
		</div>
	<?php else : ?>
		<div class="afr-status"><?php esc_html_e( 'Not connected.', 'archive-for-reddit' ); ?></div>
	<?php endif; ?>

	<?php if ( '' !== $account->last_error ) : ?>
		<div class="afr-status afr-status--error">
			<?php
			/* translators: %s: error message */
			echo esc_html( sprintf( __( 'Last error: %s', 'archive-for-reddit' ), $account->last_error ) );
			?>
		</div>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Connect', 'archive-for-reddit' ); ?></h3>
	<p>
		<?php
		printf(
			/* translators: 1: link to Reddit's app list, 2: app type */
			esc_html__( 'Enter the client ID of a Reddit app of type %2$s and the redirect URI registered for it. There is no secret to enter. Reddit no longer lets most people register new apps at %1$s, so this usually relies on an app that already exists.', 'archive-for-reddit' ),
			'<a href="https://www.reddit.com/prefs/apps" target="_blank" rel="noopener noreferrer">reddit.com/prefs/apps</a>',
			'<strong>installed app</strong>'
		);
		?>
	</p>
	<form method="post" action="<?php echo esc_url( $afr_post_url ); ?>">
		<input type="hidden" name="action" value="afr_connect">
		<?php wp_nonce_field( 'afr_connect' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="afr-client-id"><?php esc_html_e( 'Client ID', 'archive-for-reddit' ); ?></label></th>
				<td><input type="text" id="afr-client-id" name="client_id" class="regular-text" value="<?php echo esc_attr( $afr_client ); ?>" autocomplete="off" required></td>
			</tr>
			<tr>
				<th scope="row"><label for="afr-redirect-uri"><?php esc_html_e( 'Redirect URI', 'archive-for-reddit' ); ?></label></th>
				<td>
					<input type="text" id="afr-redirect-uri" name="redirect_uri" class="afr-field-wide" value="<?php echo esc_attr( $afr_redirect ); ?>" required>
					<p class="description">
						<?php
						/* translators: %s: this site's callback URL */
						echo wp_kses( sprintf( __( 'Use %s to finish on this site. Reddit only takes your own site if you register this exact URL; otherwise register another one (for example redditisfun://auth) and paste the address Reddit sends you to below.', 'archive-for-reddit' ), '<code>' . esc_html( $callback_url ) . '</code>' ), array( 'code' => array() ) );
						?>
					</p>
				</td>
			</tr>
		</table>
		<?php submit_button( 'connected' === $account->status ? __( 'Connect again', 'archive-for-reddit' ) : __( 'Connect to Reddit', 'archive-for-reddit' ), 'primary', 'submit', false ); ?>
	</form>

	<?php if ( $pending && $pending['redirect_uri'] !== $callback_url ) : ?>
		<h3><?php esc_html_e( 'Finish connecting', 'archive-for-reddit' ); ?></h3>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( \ArchiveForReddit\Reddit\OAuth::authorize_url( $pending['client_id'], $pending['redirect_uri'], $pending['state'] ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Approve on Reddit (opens a new tab)', 'archive-for-reddit' ); ?></a>
		</p>
		<p><?php esc_html_e( 'After you approve, Reddit sends your browser to the redirect address, which it cannot open. Copy that address and paste it here within ten minutes. Keep this tab open: clicking Connect again starts a new attempt, and an address from an earlier one will not work.', 'archive-for-reddit' ); ?></p>
		<p class="description"><?php esc_html_e( 'If the address bar does not show it, open the browser\'s developer tools before clicking Allow, select the Network tab, and copy the Location header of the last request to reddit.com.', 'archive-for-reddit' ); ?></p>
		<form method="post" action="<?php echo esc_url( $afr_post_url ); ?>">
			<input type="hidden" name="action" value="afr_paste">
			<?php wp_nonce_field( 'afr_paste' ); ?>
			<p><label for="afr-pasted-url" class="screen-reader-text"><?php esc_html_e( 'Redirect address', 'archive-for-reddit' ); ?></label>
			<input type="text" id="afr-pasted-url" name="pasted_url" class="afr-field-wide" placeholder="<?php echo esc_attr( $pending['redirect_uri'] ); ?>?state=…&amp;code=…" autocomplete="off" required></p>
			<?php submit_button( __( 'Finish connecting', 'archive-for-reddit' ), 'secondary', 'submit', false ); ?>
		</form>
	<?php endif; ?>

	<?php if ( 'disconnected' !== $account->status ) : ?>
		<h3><?php esc_html_e( 'Disconnect', 'archive-for-reddit' ); ?></h3>
		<form method="post" action="<?php echo esc_url( $afr_post_url ); ?>">
			<input type="hidden" name="action" value="afr_disconnect">
			<?php wp_nonce_field( 'afr_disconnect' ); ?>
			<p class="description"><?php esc_html_e( 'Forgets the Reddit login on this site. The items already archived stay.', 'archive-for-reddit' ); ?></p>
			<?php submit_button( __( 'Disconnect', 'archive-for-reddit' ), 'secondary', 'submit', false ); ?>
		</form>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Options', 'archive-for-reddit' ); ?></h3>
	<form method="post" action="<?php echo esc_url( $afr_post_url ); ?>">
		<input type="hidden" name="action" value="afr_options">
		<?php wp_nonce_field( 'afr_options' ); ?>
		<p>
			<label>
				<input type="checkbox" name="imported_upvote_images" value="1" <?php checked( $account->imported_upvote_images ); ?>>
				<?php esc_html_e( 'Also fetch images for imported upvotes', 'archive-for-reddit' ); ?>
			</label>
		</p>
		<?php submit_button( __( 'Save options', 'archive-for-reddit' ), 'secondary', 'submit', false ); ?>
	</form>
</div>
