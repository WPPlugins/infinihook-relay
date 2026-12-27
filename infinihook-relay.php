<?php
/**
 * Plugin Name:       InfiniHook Relay – Reliable Webhooks for n8n, Make & Zapier
 * Plugin URI:        https://infinisoftech.com/infinihook-relay
 * Description:       Never lose a WooCommerce order event again. Queued webhook delivery with automatic retries, dead-letter replay, HMAC signing, idempotency keys and a full delivery log for n8n, Make, Zapier and any HTTPS endpoint.
 * Version:           1.0.4
 * Author:            Md. Shohrab Hossain, INFINISOFT TECHNOLOGY
 * Author URI:        https://infinisoftech.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       infinihook-relay
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.9
 *
 * @package InfiniHook Relay
 */

defined( 'ABSPATH' ) || exit;

define( 'INFINIHOOK_RELAY_VERSION', '1.0.4' );
define( 'INFINIHOOK_RELAY_FILE', __FILE__ );
define( 'INFINIHOOK_RELAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'INFINIHOOK_RELAY_URL', plugin_dir_url( __FILE__ ) );

require_once INFINIHOOK_RELAY_DIR . 'includes/class-infinihook-relay-db.php';
require_once INFINIHOOK_RELAY_DIR . 'includes/class-infinihook-relay-events.php';
require_once INFINIHOOK_RELAY_DIR . 'includes/class-infinihook-relay-delivery.php';
require_once INFINIHOOK_RELAY_DIR . 'includes/class-infinihook-relay-admin.php';

/**
 * Declare HPOS / block-checkout compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', INFINIHOOK_RELAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', INFINIHOOK_RELAY_FILE, true );
		}
	}
);

register_activation_hook(
	INFINIHOOK_RELAY_FILE,
	static function () {
		InfiniHookRelay_DB::install();
		if ( ! wp_next_scheduled( 'infinihook_relay_process_queue' ) ) {
			wp_schedule_event( time() + 60, 'infinihook_relay_minute', 'infinihook_relay_process_queue' );
		}
		update_option( 'infinihook_relay_version', INFINIHOOK_RELAY_VERSION );
	}
);

register_deactivation_hook(
	INFINIHOOK_RELAY_FILE,
	static function () {
		wp_unschedule_hook( 'infinihook_relay_process_queue' );
		wp_unschedule_hook( 'infinihook_relay_deliver_now' );
	}
);

// phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval -- Webhook queue must drain promptly; each run is capped at 20 deliveries.
add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		$schedules['infinihook_relay_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every minute (InfiniHook Relay queue)', 'infinihook-relay' ),
		);
		return $schedules;
	}
);
// phpcs:enable WordPress.WP.CronInterval.CronSchedulesInterval

add_action(
	'plugins_loaded',
	static function () {
		// Self-heal after updates / a cleared cron: (re)create tables when
		// the stored version differs and keep the queue cron scheduled.
		if ( INFINIHOOK_RELAY_VERSION !== get_option( 'infinihook_relay_version' ) ) {
			InfiniHookRelay_DB::install();
			update_option( 'infinihook_relay_version', INFINIHOOK_RELAY_VERSION );
		}
		if ( ! wp_next_scheduled( 'infinihook_relay_process_queue' ) ) {
			wp_schedule_event( time() + 60, 'infinihook_relay_minute', 'infinihook_relay_process_queue' );
		}
		InfiniHookRelay_Events::init();
		InfiniHookRelay_Delivery::init();
		if ( is_admin() ) {
			InfiniHookRelay_Admin::init();
		}
	}
);
