<?php
/**
 * Daily digest: every morning, yesterday's changes in one message. Days
 * without changes send nothing.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_DIGEST_HOOK', 'skeelp_daily_digest' );
define( 'SKEELP_DIGEST_SENT', 'skeelp_digest_sent' );

/**
 * Keeps the daily job scheduled while a channel wants the digest, and
 * removes it when none does.
 */
function skeelp_schedule_digest() {
	$wanted    = (bool) skeelp_channels_for( 'digest' );
	$scheduled = wp_next_scheduled( SKEELP_DIGEST_HOOK );

	if ( $wanted && ! $scheduled ) {
		$next = new DateTime( 'today 08:00', wp_timezone() );
		if ( $next->getTimestamp() <= time() ) {
			$next->modify( '+1 day' );
		}
		wp_schedule_event( $next->getTimestamp(), 'daily', SKEELP_DIGEST_HOOK );
	} elseif ( ! $wanted && $scheduled ) {
		wp_clear_scheduled_hook( SKEELP_DIGEST_HOOK );
	}
}
add_action( 'admin_init', 'skeelp_schedule_digest' );
add_action( 'update_option_' . SKEELP_SETTINGS_OPTION, 'skeelp_schedule_digest' );
add_action( 'add_option_' . SKEELP_SETTINGS_OPTION, 'skeelp_schedule_digest' );

/**
 * The daily job.
 */
function skeelp_run_daily_digest() {
	$day = new DateTime( 'yesterday', wp_timezone() );
	$key = $day->format( 'Y-m-d' );
	if ( get_option( SKEELP_DIGEST_SENT ) === $key ) {
		return;
	}
	$channels = skeelp_channels_for( 'digest' );
	if ( ! $channels ) {
		return;
	}
	$message = skeelp_build_digest( $key );
	if ( $message ) {
		skeelp_deliver( $channels, $message );
	}
	update_option( SKEELP_DIGEST_SENT, $key, false );
}
add_action( SKEELP_DIGEST_HOOK, 'skeelp_run_daily_digest' );

/**
 * @param string $day Site-local day, Y-m-d.
 * @return array|null Message for skeelp_deliver(), or null for a day without changes.
 */
function skeelp_build_digest( $day ) {
	$tz    = wp_timezone();
	$start = new DateTime( $day . ' 00:00:00', $tz );
	$end   = ( clone $start )->modify( '+1 day' );
	$rows  = cljournal_query(
		array(
			'after'  => gmdate( 'Y-m-d H:i:s', $start->getTimestamp() ),
			'before' => gmdate( 'Y-m-d H:i:s', $end->getTimestamp() ),
			'limit'  => 500,
		)
	);
	if ( ! $rows ) {
		return null;
	}
	$rows = array_reverse( $rows );

	$important = array();
	$other     = array();
	foreach ( $rows as $row ) {
		if ( skeel_is_important( $row ) ) {
			$important[] = $row;
		} else {
			$other[] = $row;
		}
	}

	$lines = array();
	foreach ( array_slice( $important, 0, 20 ) as $row ) {
		$lines[] = '⚠ ' . skeelp_row_line( $row );
	}
	foreach ( array_slice( $other, 0, max( 0, 25 - count( $lines ) ) ) as $row ) {
		$lines[] = skeelp_row_line( $row );
	}
	$shown  = count( $lines );
	$footer = '';
	if ( count( $rows ) > $shown ) {
		/* translators: %d: number of changes not listed. */
		$footer = sprintf( _n( 'And %d more change in the timeline.', 'And %d more changes in the timeline.', count( $rows ) - $shown, 'sitekeel-pro' ), count( $rows ) - $shown );
	}

	$date  = wp_date( get_option( 'date_format' ), $start->getTimestamp() );
	$title = count( $important )
		/* translators: 1: date, 2: number of changes, 3: number of important changes. */
		? sprintf( _n( '%1$s: %2$d change, %3$d important', '%1$s: %2$d changes, %3$d important', count( $rows ), 'sitekeel-pro' ), $date, count( $rows ), count( $important ) )
		/* translators: 1: date, 2: number of changes. */
		: sprintf( _n( '%1$s: %2$d change', '%1$s: %2$d changes', count( $rows ), 'sitekeel-pro' ), $date, count( $rows ) );

	return array(
		'type'   => 'digest',
		'title'  => $title,
		'lines'  => $lines,
		'footer' => $footer,
		'link'   => admin_url( 'admin.php?page=sitekeel&days=7' ),
		'rows'   => $rows,
		'period' => array(
			'from' => gmdate( 'c', $start->getTimestamp() ),
			'to'   => gmdate( 'c', $end->getTimestamp() ),
		),
	);
}
