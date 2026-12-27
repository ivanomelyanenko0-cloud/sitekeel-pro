<?php
/**
 * Alerts for important changes. Changes are queued as they happen and sent
 * together at most once every ten minutes, so a bulk plugin update produces
 * one message, not twenty.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_ALERT_QUEUE', 'skeelp_alert_queue' );
define( 'SKEELP_ALERT_HOOK', 'skeelp_send_alerts' );
define( 'SKEELP_ALERT_DELAY', 10 * MINUTE_IN_SECONDS );

/**
 * Rows to queue in this request, by the site they happened on: on a multisite
 * one request can touch several sites.
 *
 * @param array|null $row Row to add, or null to read and clear.
 * @return array[] Site ID => rows.
 */
function skeelp_alert_buffer( $row = null ) {
	static $rows = array();
	if ( null === $row ) {
		$out  = $rows;
		$rows = array();
		return $out;
	}
	$rows[ get_current_blog_id() ][] = $row;
	return array();
}

/**
 * Picks important changes as the journal records them.
 *
 * @param array|false $row Journal row about to be written.
 * @return array|false Unchanged.
 */
function skeelp_watch_journal( $row ) {
	if ( ! is_array( $row ) ) {
		return $row;
	}
	if ( skeelp_channels_for( 'alerts' ) && in_array( $row['source'] . '/' . $row['event'], skeelp_get_settings()['alert_events'], true ) ) {
		skeelp_alert_buffer( $row );
		if ( ! has_action( 'shutdown', 'skeelp_queue_alerts' ) ) {
			add_action( 'shutdown', 'skeelp_queue_alerts', 5 );
		}
	}
	return $row;
}
add_filter( 'cljournal_record_event', 'skeelp_watch_journal', 20 );

/**
 * Stores this request's important changes and schedules the next email.
 */
function skeelp_queue_alerts() {
	foreach ( skeelp_alert_buffer() as $site => $rows ) {
		if ( get_current_blog_id() === (int) $site ) {
			skeelp_store_alerts( $rows );
		} elseif ( is_multisite() && get_site( $site ) ) {
			switch_to_blog( $site );
			skeelp_store_alerts( $rows );
			restore_current_blog();
		}
	}
}

/**
 * @param array[] $rows Important changes of the current site.
 */
function skeelp_store_alerts( array $rows ) {
	$queue = get_option( SKEELP_ALERT_QUEUE, array() );
	$queue = array_slice( array_merge( is_array( $queue ) ? $queue : array(), $rows ), -200 );
	update_option( SKEELP_ALERT_QUEUE, $queue, false );

	if ( ! wp_next_scheduled( SKEELP_ALERT_HOOK ) ) {
		wp_schedule_single_event( time() + SKEELP_ALERT_DELAY, SKEELP_ALERT_HOOK );
	}
}

/**
 * Sends everything queued, as one message per channel.
 *
 * @return bool Whether at least one channel took the message.
 */
function skeelp_send_alerts() {
	$queue = get_option( SKEELP_ALERT_QUEUE, array() );
	delete_option( SKEELP_ALERT_QUEUE );
	if ( empty( $queue ) || ! is_array( $queue ) ) {
		return false;
	}

	usort(
		$queue,
		static function ( $a, $b ) {
			return strcmp( $a['occurred_at'], $b['occurred_at'] );
		}
	);
	$lines = array();
	foreach ( $queue as $row ) {
		// Some changes are recorded after the fact, like a coupon that expired overnight.
		$lines[] = skeelp_row_line( $row, get_date_from_gmt( $row['occurred_at'], 'Y-m-d' ) !== wp_date( 'Y-m-d' ) );
	}

	$results = skeelp_deliver(
		skeelp_channels_for( 'alerts' ),
		array(
			'type'  => 'alert',
			/* translators: %d: number of changes. */
			'title' => sprintf( _n( '%d important change on the site', '%d important changes on the site', count( $lines ), 'sitekeel-pro' ), count( $lines ) ),
			'lines' => $lines,
			'rows'  => $queue,
		)
	);
	return in_array( true, $results, true );
}
add_action( SKEELP_ALERT_HOOK, 'skeelp_send_alerts' );
