<?php
/**
 * Delivery channels: email, Slack, Microsoft Teams and a JSON webhook. Each
 * message is built once as a title, lines and a link, then shaped for the
 * channel that receives it.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_CHANNEL_STATUS', 'skeelp_channel_status' );

/**
 * @return array<string, string> Channel key => label.
 */
function skeelp_channel_labels() {
	return array(
		'email'   => __( 'Email', 'sitekeel-pro' ),
		'slack'   => __( 'Slack', 'sitekeel-pro' ),
		'teams'   => __( 'Microsoft Teams', 'sitekeel-pro' ),
		'webhook' => __( 'Webhook', 'sitekeel-pro' ),
	);
}

/**
 * One line of a message, for a journal row.
 *
 * @param array $row         Journal row.
 * @param bool  $with_date   Whether to show the date as well as the time.
 * @return string Plain text.
 */
function skeelp_row_line( array $row, $with_date = false ) {
	$row['data'] = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
	$format      = $with_date ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : get_option( 'time_format' );
	return get_date_from_gmt( $row['occurred_at'], $format ) . ': ' . skeel_describe_event( $row );
}

/**
 * Sends a message to the given channels and remembers how each one went.
 *
 * @param string[] $channels Channel keys.
 * @param array    $message  {
 *     @type string   $type    'alert', 'digest' or 'test'.
 *     @type string   $title   Title, plain text.
 *     @type string[] $lines   Lines, plain text.
 *     @type string   $footer  Last line, plain text. Optional.
 *     @type string   $link    Link to the timeline.
 *     @type array[]  $rows    Journal rows behind the lines, for the webhook.
 * }
 * @return array<string, true|string> Channel => true, or the error.
 */
function skeelp_deliver( array $channels, array $message ) {
	$message  = wp_parse_args(
		$message,
		array(
			'type'   => 'alert',
			'title'  => '',
			'lines'  => array(),
			'footer' => '',
			'link'   => admin_url( 'admin.php?page=sitekeel' ),
			'rows'   => array(),
		)
	);
	$settings = skeelp_get_settings()['channels'];
	$results  = array();

	foreach ( $channels as $key ) {
		if ( ! isset( $settings[ $key ] ) || '' === $settings[ $key ]['target'] ) {
			continue;
		}
		$sender          = 'skeelp_send_' . $key;
		$results[ $key ] = $sender( $settings[ $key ], $message );
	}

	if ( $results ) {
		$status = get_option( SKEELP_CHANNEL_STATUS, array() );
		$status = is_array( $status ) ? $status : array();
		foreach ( $results as $key => $result ) {
			$status[ $key ] = array(
				'time'  => time(),
				'ok'    => true === $result,
				'error' => true === $result ? '' : (string) $result,
			);
		}
		update_option( SKEELP_CHANNEL_STATUS, $status, false );
	}

	return $results;
}

/**
 * @param array $channel Channel settings.
 * @param array $message Message.
 * @return true|string
 */
function skeelp_send_email( array $channel, array $message ) {
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$body = implode( "\n", array_map( 'skeelp_email_bullet', $message['lines'] ) ) . "\n\n";
	if ( '' !== $message['footer'] ) {
		$body .= $message['footer'] . "\n\n";
	}
	/* translators: %s: link to the timeline. */
	$body .= sprintf( __( 'Full timeline: %s', 'sitekeel-pro' ), $message['link'] ) . "\n"
		/* translators: %s: link to the alert settings. */
		. sprintf( __( 'Change what you get and where: %s', 'sitekeel-pro' ), admin_url( 'admin.php?page=sitekeel&tab=pro' ) ) . "\n";

	$sent = wp_mail( array_map( 'trim', explode( ',', $channel['target'] ) ), '[' . $site . '] ' . $message['title'], $body );
	return $sent ? true : __( 'WordPress could not send the email. Check your site\'s email setup.', 'sitekeel-pro' );
}

/**
 * @param string $line Line.
 * @return string
 */
function skeelp_email_bullet( $line ) {
	return '- ' . $line;
}

/**
 * Slack's incoming webhooks read their own markup, where &, < and > must be escaped.
 *
 * @param string $text Plain text.
 * @return string
 */
function skeelp_slack_escape( $text ) {
	return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $text );
}

/**
 * @param array $channel Channel settings.
 * @param array $message Message.
 * @return true|string
 */
function skeelp_send_slack( array $channel, array $message ) {
	$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$text = '*' . skeelp_slack_escape( $site . ': ' . $message['title'] ) . '*';
	foreach ( $message['lines'] as $line ) {
		$text .= "\n• " . skeelp_slack_escape( $line );
	}
	if ( '' !== $message['footer'] ) {
		$text .= "\n" . skeelp_slack_escape( $message['footer'] );
	}
	$text .= "\n<" . esc_url_raw( $message['link'] ) . '|' . skeelp_slack_escape( __( 'Open the timeline', 'sitekeel-pro' ) ) . '>';

	return skeelp_post_json( $channel['target'], array( 'text' => $text ) );
}

/**
 * Teams workflows ("When a Teams webhook request is received") and the
 * older incoming webhooks both accept an Adaptive Card.
 *
 * @param array $channel Channel settings.
 * @param array $message Message.
 * @return true|string
 */
function skeelp_send_teams( array $channel, array $message ) {
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$body = array(
		array(
			'type'   => 'TextBlock',
			'text'   => $site . ': ' . $message['title'],
			'weight' => 'Bolder',
			'size'   => 'Medium',
			'wrap'   => true,
		),
	);
	foreach ( $message['lines'] as $line ) {
		$body[] = array(
			'type'    => 'TextBlock',
			'text'    => '- ' . $line,
			'wrap'    => true,
			'spacing' => 'Small',
		);
	}
	if ( '' !== $message['footer'] ) {
		$body[] = array(
			'type'     => 'TextBlock',
			'text'     => $message['footer'],
			'wrap'     => true,
			'isSubtle' => true,
		);
	}

	$card = array(
		'type'        => 'message',
		'attachments' => array(
			array(
				'contentType' => 'application/vnd.microsoft.card.adaptive',
				'content'     => array(
					'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
					'type'    => 'AdaptiveCard',
					'version' => '1.4',
					'body'    => $body,
					'actions' => array(
						array(
							'type'  => 'Action.OpenUrl',
							'title' => __( 'Open the timeline', 'sitekeel-pro' ),
							'url'   => $message['link'],
						),
					),
				),
			),
		),
	);

	return skeelp_post_json( $channel['target'], $card );
}

/**
 * A JSON payload for your own automations. With a secret, the body is
 * signed: X-Sitekeel-Signature: sha256=<HMAC-SHA256 of the raw body>.
 *
 * @param array $channel Channel settings.
 * @param array $message Message.
 * @return true|string
 */
function skeelp_send_webhook( array $channel, array $message ) {
	$events = array();
	foreach ( $message['rows'] as $row ) {
		$row['data'] = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
		$events[]    = array(
			'occurred_at' => gmdate( 'c', strtotime( $row['occurred_at'] . ' UTC' ) ),
			'source'      => (string) $row['source'],
			'event'       => (string) $row['event'],
			'object_type' => (string) $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'important'   => skeel_is_important( $row ),
			'text'        => skeel_describe_event( $row ),
			'data'        => $row['data'],
		);
	}

	$payload = array(
		'type'    => $message['type'],
		'site'    => array(
			'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'url'  => home_url( '/' ),
		),
		'title'   => $message['title'],
		'lines'   => array_values( $message['lines'] ),
		'events'  => $events,
		'link'    => $message['link'],
		'sent_at' => gmdate( 'c' ),
	);
	if ( isset( $message['period'] ) ) {
		$payload['period'] = $message['period'];
	}

	$headers = array();
	$body    = wp_json_encode( $payload );
	if ( '' !== $channel['secret'] ) {
		$headers['X-Sitekeel-Signature'] = 'sha256=' . hash_hmac( 'sha256', (string) $body, $channel['secret'] );
	}

	return skeelp_post_json( $channel['target'], null, $headers, $body );
}

/**
 * @param string     $url     HTTPS URL.
 * @param array|null $data    Data to encode, or null when $body is given.
 * @param array      $headers Extra headers.
 * @param string     $body    Encoded body.
 * @return true|string
 */
function skeelp_post_json( $url, $data, array $headers = array(), $body = '' ) {
	$response = wp_safe_remote_post(
		$url,
		array(
			'timeout' => 10,
			'headers' => array_merge(
				array(
					'Content-Type' => 'application/json; charset=utf-8',
					'User-Agent'   => 'Sitekeel/' . SKEELP_VERSION . '; ' . home_url( '/' ),
				),
				$headers
			),
			'body'    => null === $data ? $body : wp_json_encode( $data ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response->get_error_message();
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code < 200 || $code >= 300 ) {
		/* translators: 1: HTTP status code, 2: start of the reply. */
		return sprintf( __( 'The address answered %1$d: %2$s', 'sitekeel-pro' ), $code, wp_html_excerpt( wp_strip_all_tags( (string) wp_remote_retrieve_body( $response ) ), 120, '…' ) );
	}
	return true;
}

/**
 * @param string[] $channels Channel keys.
 * @return array<string, true|string>
 */
function skeelp_send_test( array $channels ) {
	return skeelp_deliver(
		$channels,
		array(
			'type'  => 'test',
			'title' => __( 'Sitekeel test message', 'sitekeel-pro' ),
			'lines' => array( __( 'Alerts and digests from Sitekeel reach this channel.', 'sitekeel-pro' ) ),
		)
	);
}
