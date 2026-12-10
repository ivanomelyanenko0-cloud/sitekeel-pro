<?php
/**
 * Pro settings: where alerts and the daily digest go. How long changes are
 * kept is a setting of the free plugin.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_SETTINGS_OPTION', 'skeelp_settings' );

/**
 * @return string[] Channel keys in display order.
 */
function skeelp_channel_keys() {
	return array( 'email', 'slack', 'teams', 'webhook' );
}

/**
 * @return array{alert_events: string[], alert_events_known: string[], channels: array}
 */
function skeelp_get_settings() {
	$stored = get_option( SKEELP_SETTINGS_OPTION, array() );
	$stored = is_array( $stored ) ? $stored : array();

	$channels = array(
		'email'   => array(
			'target' => (string) get_option( 'admin_email' ),
			'alerts' => false,
			'digest' => false,
		),
		'slack'   => array(
			'target' => '',
			'alerts' => false,
			'digest' => false,
		),
		'teams'   => array(
			'target' => '',
			'alerts' => false,
			'digest' => false,
		),
		'webhook' => array(
			'target' => '',
			'secret' => '',
			'alerts' => false,
			'digest' => false,
		),
	);

	// Settings saved by 1.0 had one email channel.
	if ( ! isset( $stored['channels'] ) ) {
		if ( ! empty( $stored['alert_email'] ) ) {
			$channels['email']['target'] = (string) $stored['alert_email'];
		}
		$channels['email']['alerts'] = ! empty( $stored['alerts'] );
	} elseif ( is_array( $stored['channels'] ) ) {
		foreach ( $channels as $key => $defaults ) {
			if ( isset( $stored['channels'][ $key ] ) && is_array( $stored['channels'][ $key ] ) ) {
				$channels[ $key ] = array_merge( $defaults, array_intersect_key( $stored['channels'][ $key ], $defaults ) );
			}
		}
	}

	$all    = array_keys( skeel_important_events() );
	$events = isset( $stored['alert_events'] ) && is_array( $stored['alert_events'] ) ? $stored['alert_events'] : $all;
	$known  = isset( $stored['alert_events_known'] ) && is_array( $stored['alert_events_known'] ) ? $stored['alert_events_known'] : array();
	if ( isset( $stored['alert_events'] ) && ! $known ) {
		// Saved by 1.0: everything 1.0 offered was on the list to choose from.
		$known = skeelp_events_known_in_1_0();
	}
	// Changes added in a later version are on until someone switches them off.
	$events = array_values( array_unique( array_merge( array_intersect( $events, $all ), array_diff( $all, $known, $events ) ) ) );

	return array(
		'alert_events'       => $events,
		'alert_events_known' => $known,
		'channels'           => $channels,
	);
}

/**
 * @return string[] The important changes Sitekeel 1.0 offered.
 */
function skeelp_events_known_in_1_0() {
	return array(
		'wordpress/plugin_deactivated',
		'wordpress/theme_switched',
		'wordpress/core_updated',
		'wordpress/page_unpublished',
		'woocommerce/product_unpublished',
		'woocommerce/stock_status_changed',
		'woocommerce/price_changed',
		'heralda/bar_unpublished',
		'proofblocks/block_removed',
		'tillkeeper/agent_write',
	);
}

/**
 * @param string $key Channel key.
 * @return bool Whether the channel has somewhere to send to.
 */
function skeelp_channel_ready( $key ) {
	$channel = skeelp_get_settings()['channels'][ $key ];
	return '' !== $channel['target'];
}

/**
 * @param string $kind 'alerts' or 'digest'.
 * @return string[] Channels that get this kind of message.
 */
function skeelp_channels_for( $kind ) {
	$out = array();
	foreach ( skeelp_get_settings()['channels'] as $key => $channel ) {
		if ( ! empty( $channel[ $kind ] ) && '' !== $channel['target'] ) {
			$out[] = $key;
		}
	}
	return $out;
}

/**
 * The address is checked again when a message is sent: requests to the
 * site's own network are refused then.
 *
 * @param string $url URL as typed.
 * @return string HTTPS URL, or '' when it is not one.
 */
function skeelp_clean_https_url( $url ) {
	$url  = esc_url_raw( trim( (string) $url ), array( 'https' ) );
	$host = '' !== $url ? wp_parse_url( $url, PHP_URL_HOST ) : '';
	return is_string( $host ) && false !== strpos( $host, '.' ) ? $url : '';
}

/**
 * @param array $input Raw form data, already unslashed.
 * @return string[] Channel keys whose address was rejected.
 */
function skeelp_update_settings( array $input ) {
	$known    = array_keys( skeel_important_events() );
	$events   = isset( $input['alert_events'] ) && is_array( $input['alert_events'] ) ? array_values( array_intersect( array_map( 'sanitize_text_field', $input['alert_events'] ), $known ) ) : array();
	$rejected = array();
	$channels = array();

	foreach ( skeelp_channel_keys() as $key ) {
		$raw    = isset( $input['channels'][ $key ] ) && is_array( $input['channels'][ $key ] ) ? $input['channels'][ $key ] : array();
		$typed  = isset( $raw['target'] ) ? trim( (string) $raw['target'] ) : '';
		$target = 'email' === $key ? skeelp_clean_emails( $typed ) : skeelp_clean_https_url( $typed );
		if ( '' !== $typed && '' === $target ) {
			$rejected[] = $key;
		}
		if ( 'slack' === $key && '' !== $target && 0 !== strpos( $target, 'https://hooks.slack.com/' ) ) {
			$rejected[] = $key;
			$target     = '';
		}
		$channels[ $key ] = array(
			'target' => $target,
			'alerts' => ! empty( $raw['alerts'] ),
			'digest' => ! empty( $raw['digest'] ),
		);
		if ( 'webhook' === $key ) {
			$channels[ $key ]['secret'] = isset( $raw['secret'] ) ? sanitize_text_field( (string) $raw['secret'] ) : '';
		}
	}

	update_option(
		SKEELP_SETTINGS_OPTION,
		array(
			'alert_events'       => $events,
			'alert_events_known' => $known,
			'channels'           => $channels,
		),
		false
	);

	return $rejected;
}

/**
 * @param string $value Comma-separated addresses.
 * @return string Valid addresses, comma-separated.
 */
function skeelp_clean_emails( $value ) {
	$out = array();
	foreach ( explode( ',', (string) $value ) as $email ) {
		$email = sanitize_email( trim( $email ) );
		if ( is_email( $email ) ) {
			$out[] = $email;
		}
	}
	return implode( ', ', array_unique( $out ) );
}
