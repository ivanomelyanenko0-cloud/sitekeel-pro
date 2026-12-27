<?php
/**
 * Plugin Name:       Sitekeel Pro
 * Plugin URI:        https://cognitolab.net/products/sitekeel
 * Description:       CSV export, alerts for important changes by email, Slack, Microsoft Teams or webhook, and a daily digest, for Sitekeel.
 * Version:           1.2.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            CognitoLab
 * Author URI:        https://cognitolab.net
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sitekeel-pro
 * Domain Path:       /languages
 * Requires Plugins:  sitekeel
 *
 * Internal identifiers use the SKEELP_/skeelp_ prefix.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_VERSION', '1.2.0' );
define( 'SKEELP_PLUGIN_FILE', __FILE__ );
define( 'SKEELP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Freemius product credentials (public, safe to ship). Blanking either one
 * skips the SDK and runs the plugin unlicensed, for local development builds.
 */
define( 'SKEELP_FS_ID', '46049' );
define( 'SKEELP_FS_PUBLIC_KEY', 'pk_694feb3c6f1d53ec6cc15e5e127de' );

// --- START FREEMIUS INTEGRATION ---
if ( ! function_exists( 'skeelp_fs' ) ) {
	/**
	 * @return Freemius|null Null while the product credentials are not configured.
	 */
	function skeelp_fs() {
		global $skeelp_fs;

		if ( '' === SKEELP_FS_ID || '' === SKEELP_FS_PUBLIC_KEY ) {
			return null;
		}

		if ( ! isset( $skeelp_fs ) ) {
			require_once __DIR__ . '/vendor/freemius/start.php';

			$skeelp_fs = fs_dynamic_init(
				array(
					'id'                  => SKEELP_FS_ID,
					'slug'                => 'sitekeel-pro',
					'type'                => 'plugin',
					'public_key'          => SKEELP_FS_PUBLIC_KEY,
					'is_premium'          => true,
					'premium_suffix'      => 'Pro',
					'has_premium_version' => true,
					'has_addons'          => false,
					'has_paid_plans'      => true,
					'is_org_compliant'    => true,
					'menu'                => array(
						'slug'    => 'sitekeel',
						'contact' => false,
						'support' => false,
					),
				)
			);
		}

		return $skeelp_fs;
	}

	skeelp_fs();
	do_action( 'skeelp_fs_loaded' );
}
// --- END FREEMIUS INTEGRATION ---

/**
 * Uninstall cleanup goes through Freemius' after_uninstall hook instead of
 * an uninstall.php file: when uninstall.php exists WordPress runs it in
 * place of the SDK's own uninstall handler, so Freemius never learns about
 * the uninstall. Builds without Freemius credentials have no SDK, so they
 * register the cleanup as the plain uninstall hook on activation.
 */
function skeelp_uninstall_cleanup() {
	require_once __DIR__ . '/includes/uninstall-cleanup.php';
	skeelp_uninstall_all_sites();
}

if ( skeelp_fs() ) {
	skeelp_fs()->add_action( 'after_uninstall', 'skeelp_uninstall_cleanup' );
} else {
	register_activation_hook(
		__FILE__,
		function () {
			register_uninstall_hook( __FILE__, 'skeelp_uninstall_cleanup' );
		}
	);
}

/**
 * Pro features run only with a valid license or an active trial. Without
 * one, the free Sitekeel plugin keeps working and Pro's saved data stays in
 * place for when the license is active again. Development builds with the
 * Freemius credentials blanked out run unlicensed.
 *
 * @return bool
 */
function skeelp_is_licensed() {
	$fs = skeelp_fs();
	return null === $fs || $fs->can_use_premium_code();
}

/**
 * Pro is distributed through Freemius, not WordPress.org, so core's automatic
 * translation loading for wp.org-hosted plugins does not apply and the text
 * domain has to be loaded by hand.
 */
function skeelp_load_textdomain() {
	load_plugin_textdomain( 'sitekeel-pro', false, dirname( plugin_basename( SKEELP_PLUGIN_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- not hosted on wordpress.org.
}
add_action( 'init', 'skeelp_load_textdomain' );

/**
 * Loads after the free plugin, whose functions everything here builds on.
 */
function skeelp_boot() {
	if ( ! defined( 'SKEEL_VERSION' ) || ! skeelp_is_licensed() ) {
		return;
	}
	require_once SKEELP_PLUGIN_DIR . 'includes/settings.php';
	require_once SKEELP_PLUGIN_DIR . 'includes/export.php';
	require_once SKEELP_PLUGIN_DIR . 'includes/alerts.php';
	require_once SKEELP_PLUGIN_DIR . 'includes/channels.php';
	require_once SKEELP_PLUGIN_DIR . 'includes/digest.php';
	require_once SKEELP_PLUGIN_DIR . 'includes/settings-tab.php';
	if ( is_multisite() && function_exists( 'skeel_search_words' ) ) { // Sitekeel 1.2.0+.
		require_once SKEELP_PLUGIN_DIR . 'includes/network.php';
	}
}
add_action( 'plugins_loaded', 'skeelp_boot', 20 );

/**
 * Stops the scheduled jobs; settings stay for a later reactivation.
 */
function skeelp_deactivate() {
	wp_clear_scheduled_hook( 'skeelp_send_alerts' );
	wp_clear_scheduled_hook( 'skeelp_daily_digest' );
}
register_deactivation_hook( __FILE__, 'skeelp_deactivate' );
