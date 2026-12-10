<?php
/**
 * "Alerts" tab on the Sitekeel page.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @param array $tabs Tabs.
 * @return array
 */
function skeelp_add_tab( $tabs ) {
	$tabs['pro'] = __( 'Alerts', 'sitekeel-pro' );
	return $tabs;
}
add_filter( 'skeel_admin_tabs', 'skeelp_add_tab' );

/**
 * Saves the form, and sends test messages when asked.
 */
function skeelp_handle_save() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'sitekeel-pro' ) );
	}
	check_admin_referer( 'skeelp_save' );

	$channels = array();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized in skeelp_update_settings().
	$posted = isset( $_POST['channels'] ) && is_array( $_POST['channels'] ) ? wp_unslash( $_POST['channels'] ) : array();
	foreach ( skeelp_channel_keys() as $key ) {
		$raw              = isset( $posted[ $key ] ) && is_array( $posted[ $key ] ) ? $posted[ $key ] : array();
		$channels[ $key ] = array(
			'target' => isset( $raw['target'] ) ? sanitize_text_field( (string) $raw['target'] ) : '',
			'secret' => isset( $raw['secret'] ) ? sanitize_text_field( (string) $raw['secret'] ) : '',
			'alerts' => ! empty( $raw['alerts'] ),
			'digest' => ! empty( $raw['digest'] ),
		);
	}

	$rejected = skeelp_update_settings(
		array(
			'channels'     => $channels,
			'alert_events' => isset( $_POST['alert_events'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['alert_events'] ) ) : array(),
		)
	);

	$args = array(
		'page'   => 'sitekeel',
		'tab'    => 'pro',
		'skeelp' => 'saved',
	);
	if ( $rejected ) {
		$args['skeelp_bad'] = implode( ',', $rejected );
	}
	if ( ! empty( $_POST['send_test'] ) ) {
		$ready = array();
		foreach ( skeelp_channel_keys() as $key ) {
			if ( skeelp_channel_ready( $key ) ) {
				$ready[] = $key;
			}
		}
		$args['skeelp'] = $ready ? 'tested' : 'no_channels';
		skeelp_send_test( $ready );
	}
	if ( ! empty( $_POST['send_digest'] ) ) {
		$day     = ( new DateTime( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' );
		$message = skeelp_build_digest( $day );
		$targets = skeelp_channels_for( 'digest' );
		if ( ! $targets ) {
			$args['skeelp'] = 'no_digest_channels';
		} elseif ( ! $message ) {
			$args['skeelp'] = 'digest_empty';
		} else {
			skeelp_deliver( $targets, $message );
			$args['skeelp'] = 'tested';
		}
	}

	wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_post_skeelp_save', 'skeelp_handle_save' );

/**
 * @param string $key Channel key.
 * @return string Last delivery result, for the status column.
 */
function skeelp_channel_status_text( $key ) {
	$status = get_option( SKEELP_CHANNEL_STATUS, array() );
	if ( ! is_array( $status ) || empty( $status[ $key ]['time'] ) ) {
		return '';
	}
	$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status[ $key ]['time'] );
	if ( ! empty( $status[ $key ]['ok'] ) ) {
		/* translators: %s: date and time. */
		return sprintf( __( 'Last message delivered %s.', 'sitekeel-pro' ), $when );
	}
	/* translators: 1: date and time, 2: error message. */
	return sprintf( __( 'Last message failed %1$s: %2$s', 'sitekeel-pro' ), $when, (string) $status[ $key ]['error'] );
}

/**
 * Renders the tab.
 */
function skeelp_render_tab() {
	$settings = skeelp_get_settings();
	$labels   = skeelp_channel_labels();
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only notices after a nonce-checked redirect.
	$notice = isset( $_GET['skeelp'] ) ? sanitize_key( wp_unslash( $_GET['skeelp'] ) ) : '';
	$bad    = isset( $_GET['skeelp_bad'] ) ? array_intersect( explode( ',', sanitize_text_field( wp_unslash( $_GET['skeelp_bad'] ) ) ), skeelp_channel_keys() ) : array();
	// phpcs:enable
	$messages = array(
		'saved'              => array( 'success', __( 'Settings saved.', 'sitekeel-pro' ) ),
		'tested'             => array( 'success', __( 'Settings saved and the messages were sent. The status of each channel is shown below.', 'sitekeel-pro' ) ),
		'no_channels'        => array( 'warning', __( 'Settings saved. Add an email address or a webhook URL first, then send a test.', 'sitekeel-pro' ) ),
		'no_digest_channels' => array( 'warning', __( 'Settings saved. Tick "Daily digest" for at least one channel, then send the digest.', 'sitekeel-pro' ) ),
		'digest_empty'       => array( 'warning', __( 'Settings saved. Nothing changed yesterday, so there is no digest to send.', 'sitekeel-pro' ) ),
	);
	if ( isset( $messages[ $notice ] ) ) {
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $notice ][0] ), esc_html( $messages[ $notice ][1] ) );
	}
	if ( $bad ) {
		$names = array();
		foreach ( $bad as $key ) {
			$names[] = $labels[ $key ];
		}
		/* translators: %s: list of channel names. */
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( sprintf( __( 'This address was not saved because it is not valid: %s. Slack needs an incoming webhook URL (https://hooks.slack.com/…); Teams and webhooks need an https:// URL.', 'sitekeel-pro' ), implode( ', ', $names ) ) ) );
	}

	$placeholders = array(
		'email'   => get_option( 'admin_email' ),
		'slack'   => 'https://hooks.slack.com/services/…',
		'teams'   => 'https://…',
		'webhook' => 'https://…',
	);
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="skeelp_save" />
		<?php wp_nonce_field( 'skeelp_save' ); ?>
		<h2><?php esc_html_e( 'Where to send', 'sitekeel-pro' ); ?></h2>
		<p><?php esc_html_e( 'Important changes are sent together at most once every 10 minutes. The daily digest arrives around 08:00 site time with the previous day\'s changes, and is skipped on days when nothing changed.', 'sitekeel-pro' ); ?></p>
		<table class="widefat striped skeelp-channels" style="max-width:1100px">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Channel', 'sitekeel-pro' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Address', 'sitekeel-pro' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Important changes', 'sitekeel-pro' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Daily digest', 'sitekeel-pro' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $settings['channels'] as $key => $channel ) :
					$name   = 'channels[' . $key . ']';
					$status = skeelp_channel_status_text( $key );
					?>
					<tr>
						<th scope="row"><label for="skeelp-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $labels[ $key ] ); ?></label></th>
						<td>
							<input id="skeelp-<?php echo esc_attr( $key ); ?>" type="<?php echo 'email' === $key ? 'text' : 'url'; ?>" name="<?php echo esc_attr( $name ); ?>[target]" value="<?php echo esc_attr( $channel['target'] ); ?>" placeholder="<?php echo esc_attr( $placeholders[ $key ] ); ?>" class="large-text" autocomplete="off" />
							<?php if ( 'email' === $key ) : ?>
								<p class="description"><?php esc_html_e( 'Separate several addresses with commas.', 'sitekeel-pro' ); ?></p>
							<?php elseif ( 'slack' === $key ) : ?>
								<p class="description"><?php esc_html_e( 'An incoming webhook URL from a Slack app. Messages go to the channel chosen when the webhook was made.', 'sitekeel-pro' ); ?></p>
							<?php elseif ( 'teams' === $key ) : ?>
								<p class="description"><?php esc_html_e( 'The URL of a Teams workflow made from the template "Send webhook alerts to a channel", or of an older incoming webhook.', 'sitekeel-pro' ); ?></p>
							<?php else : ?>
								<p><label><?php esc_html_e( 'Secret (optional)', 'sitekeel-pro' ); ?> <input type="text" name="<?php echo esc_attr( $name ); ?>[secret]" value="<?php echo esc_attr( $channel['secret'] ); ?>" class="regular-text" autocomplete="off" /></label></p>
								<p class="description"><?php esc_html_e( 'Sitekeel posts JSON with every change, its text and its details. With a secret, each request carries an X-Sitekeel-Signature header: sha256= and the HMAC-SHA256 of the body.', 'sitekeel-pro' ); ?></p>
							<?php endif; ?>
							<?php if ( '' !== $status ) : ?>
								<p class="description"><em><?php echo esc_html( $status ); ?></em></p>
							<?php endif; ?>
						</td>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[alerts]" value="1" <?php checked( $channel['alerts'] ); ?> /> <span class="screen-reader-text"><?php echo esc_html( $labels[ $key ] . ': ' . __( 'Important changes', 'sitekeel-pro' ) ); ?></span></label></td>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[digest]" value="1" <?php checked( $channel['digest'] ); ?> /> <span class="screen-reader-text"><?php echo esc_html( $labels[ $key ] . ': ' . __( 'Daily digest', 'sitekeel-pro' ) ); ?></span></label></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Which changes are important', 'sitekeel-pro' ); ?></h2>
		<p><?php esc_html_e( 'These are sent right away. The daily digest lists every change, with these first.', 'sitekeel-pro' ); ?></p>
		<fieldset>
			<?php foreach ( skeel_important_events() as $key => $label ) : ?>
				<label><input type="checkbox" name="alert_events[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $settings['alert_events'], true ) ); ?> /> <?php echo esc_html( $label ); ?></label><br />
			<?php endforeach; ?>
		</fieldset>

		<p class="submit">
			<?php submit_button( __( 'Save', 'sitekeel-pro' ), 'primary', 'submit', false ); ?>
			<?php submit_button( __( 'Save and send a test to every channel', 'sitekeel-pro' ), 'secondary', 'send_test', false ); ?>
			<?php submit_button( __( 'Save and send yesterday\'s digest now', 'sitekeel-pro' ), 'secondary', 'send_digest', false ); ?>
		</p>
	</form>
	<?php
}
add_action( 'skeel_render_tab_pro', 'skeelp_render_tab' );
