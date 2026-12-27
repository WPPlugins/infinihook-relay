<?php
/**
 * Admin UI: dashboard, endpoints, delivery log.
 *
 * @package InfiniHook Relay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI: menu, assets, AJAX handlers and settings page.
 */
class InfiniHookRelay_Admin {

	const CAP = 'manage_woocommerce';

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_infinihook_relay_save_endpoint', array( __CLASS__, 'ajax_save_endpoint' ) );
		add_action( 'wp_ajax_infinihook_relay_delete_endpoint', array( __CLASS__, 'ajax_delete_endpoint' ) );
		add_action( 'wp_ajax_infinihook_relay_test_endpoint', array( __CLASS__, 'ajax_test_endpoint' ) );
		add_action( 'wp_ajax_infinihook_relay_replay', array( __CLASS__, 'ajax_replay' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( INFINIHOOK_RELAY_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Register the InfiniHook Relay top-level admin menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'InfiniHook Relay', 'infinihook-relay' ),
			__( 'InfiniHook Relay', 'infinihook-relay' ),
			self::CAP,
			'infinihook-relay',
			array( __CLASS__, 'render' ),
			'dashicons-rss',
			56
		);
	}

	/**
	 * Enqueue admin assets on the InfiniHook Relay screen only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'toplevel_page_infinihook-relay' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'infinihook_relay-admin', INFINIHOOK_RELAY_URL . 'assets/admin.css', array(), INFINIHOOK_RELAY_VERSION );
		wp_enqueue_script( 'infinihook_relay-admin', INFINIHOOK_RELAY_URL . 'assets/admin.js', array(), INFINIHOOK_RELAY_VERSION, true );
		wp_localize_script(
			'infinihook_relay-admin',
			'InfiniHookRelayAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'infinihook_relay_admin' ),
				'i18n'    => array(
					'saved'    => __( 'Endpoint saved.', 'infinihook-relay' ),
					'deleted'  => __( 'Endpoint deleted.', 'infinihook-relay' ),
					'confirm'  => __( 'Delete this endpoint and its delivery log?', 'infinihook-relay' ),
					'testing'  => __( 'Sending test ping…', 'infinihook-relay' ),
					'replayed' => __( 'Replay sent. Refreshing log…', 'infinihook-relay' ),
					'error'    => __( 'Something went wrong. Please try again.', 'infinihook-relay' ),
				),
			)
		);
	}

	/**
	 * URL of the InfiniHook Relay Pro page. Filterable so the destination can
	 * change (landing page / checkout) without a plugin update.
	 */
	public static function pro_url() {
		return apply_filters( 'infinihook_relay_pro_url', 'https://infinisoftech.com/infinihook-relay' );
	}

	/**
	 * Add Settings / Upgrade links on the Plugins screen.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=infinihook-relay' ) ) . '">' . esc_html__( 'Settings', 'infinihook-relay' ) . '</a>',
			'<a href="' . esc_url( self::pro_url() ) . '" target="_blank" rel="noopener" style="color:#8b5cf6;font-weight:700;">' . esc_html__( 'Upgrade to Pro', 'infinihook-relay' ) . '</a>'
		);
		return $links;
	}

	// ---------------- AJAX ----------------

	/**
	 * Capability gate for AJAX handlers. Each handler verifies the nonce
	 * itself (check_ajax_referer) before reading any $_POST data.
	 */
	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'infinihook-relay' ) ), 403 );
		}
	}

	/**
	 * Sanitized scalar $_POST value as string ('' for missing/array input).
	 *
	 * @param string $key $_POST key.
	 * @return string
	 */
	private static function post_string( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the calling AJAX handler before any input is read.
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the calling AJAX handler before any input is read.
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Free endpoint limit. Existing endpoints above the limit keep
	 * working (grandfathered); only adding new ones is capped.
	 * InfiniHook Relay Pro lifts this via the filter.
	 */
	public static function endpoint_limit() {
		return (int) apply_filters( 'infinihook_relay_endpoint_limit', 3 );
	}

	/**
	 * AJAX: create or update an endpoint.
	 */
	public static function ajax_save_endpoint() {
		check_ajax_referer( 'infinihook_relay_admin', 'nonce' );
		self::guard();
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		// A non-existent ID is a create, not an edit (no limit bypass).
		$is_new = ! $id || ! InfiniHookRelay_DB::get_endpoint( $id );
		$limit  = self::endpoint_limit();
		if ( $is_new && $limit > 0 && count( InfiniHookRelay_DB::get_endpoints() ) >= $limit ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: free endpoint limit. */
						__( 'Free InfiniHook Relay includes %d endpoints. Upgrade to InfiniHook Relay Pro for unlimited endpoints: https://infinisoftech.com/infinihook-relay', 'infinihook-relay' ),
						$limit
					),
				)
			);
		}
		$url = isset( $_POST['url'] ) && is_scalar( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ), array( 'http', 'https' ) ) : '';
		if ( ! InfiniHookRelay_Delivery::is_valid_endpoint_url( $url ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid http(s) endpoint URL.', 'infinihook-relay' ) ) );
		}
		$name   = self::post_string( 'name' );
		$secret = isset( $_POST['secret'] ) && is_scalar( $_POST['secret'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['secret'] ) ) ) : '';
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 190 || strlen( $secret ) > 190 ) {
			wp_send_json_error( array( 'message' => __( 'Name and signing secret must be 190 characters or fewer.', 'infinihook-relay' ) ) );
		}
		$events = array();
		if ( isset( $_POST['events'] ) && is_array( $_POST['events'] ) ) {
			$raw_events = array_map( 'sanitize_text_field', wp_unslash( $_POST['events'] ) );
			$events     = array_map( array( 'InfiniHookRelay_DB', 'sanitize_event' ), $raw_events );
			$events     = array_values( array_intersect( $events, array_keys( InfiniHookRelay_Events::catalogue() ) ) );
		}
		$mapping = array();
		if ( ! empty( $_POST['mapping'] ) && is_scalar( $_POST['mapping'] ) ) {
			foreach ( explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['mapping'] ) ) ) as $line ) {
				$parts = array_map( 'trim', explode( '=', $line, 2 ) );
				if ( 2 === count( $parts ) && $parts[0] && $parts[1] ) {
					$mapping[ sanitize_key( $parts[0] ) ] = sanitize_key( $parts[1] );
				}
			}
		}
		$saved_id = InfiniHookRelay_DB::save_endpoint(
			array(
				'id'         => $is_new ? 0 : $id,
				'name'       => $name,
				'url'        => $url,
				'secret'     => $secret,
				'events'     => $events,
				'mapping'    => $mapping,
				'redact_pii' => ! empty( $_POST['redact_pii'] ),
				'enabled'    => ! empty( $_POST['enabled'] ),
			)
		);
		if ( ! $saved_id ) {
			wp_send_json_error( array( 'message' => __( 'Could not save the endpoint. Please try again.', 'infinihook-relay' ) ) );
		}
		wp_send_json_success( array( 'id' => $saved_id ) );
	}

	/**
	 * AJAX: delete an endpoint and its delivery log.
	 */
	public static function ajax_delete_endpoint() {
		check_ajax_referer( 'infinihook_relay_admin', 'nonce' );
		self::guard();
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( ! $id || ! InfiniHookRelay_DB::get_endpoint( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Endpoint not found.', 'infinihook-relay' ) ), 404 );
		}
		InfiniHookRelay_DB::delete_endpoint( $id );
		wp_send_json_success();
	}

	/**
	 * AJAX: send a test ping to an endpoint.
	 */
	public static function ajax_test_endpoint() {
		check_ajax_referer( 'infinihook_relay_admin', 'nonce' );
		self::guard();
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( ! $id || ! InfiniHookRelay_DB::get_endpoint( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Endpoint not found.', 'infinihook-relay' ) ), 404 );
		}
		$delivery_id = InfiniHookRelay_Delivery::send_test( $id );
		$delivery    = $delivery_id ? InfiniHookRelay_DB::get_delivery( $delivery_id ) : null;
		wp_send_json_success(
			array(
				'status' => $delivery ? $delivery->status : 'unknown',
				'code'   => $delivery ? $delivery->last_status_code : null,
				'error'  => $delivery ? $delivery->last_error : null,
			)
		);
	}

	/**
	 * AJAX: replay one delivery.
	 */
	public static function ajax_replay() {
		check_ajax_referer( 'infinihook_relay_admin', 'nonce' );
		self::guard();
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( ! $id || ! InfiniHookRelay_DB::get_delivery( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Delivery not found.', 'infinihook-relay' ) ), 404 );
		}
		$delivered = InfiniHookRelay_Delivery::replay( $id );
		$delivery  = InfiniHookRelay_DB::get_delivery( $id );
		wp_send_json_success(
			array(
				'delivered' => (bool) $delivered,
				'status'    => $delivery ? $delivery->status : 'unknown',
			)
		);
	}

	// ---------------- Page ----------------

	/**
	 * Render the InfiniHook Relay admin page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$stats      = InfiniHookRelay_DB::stats();
		$endpoints  = InfiniHookRelay_DB::get_endpoints();
		$deliveries = InfiniHookRelay_DB::list_deliveries( 50 );
		$catalogue  = InfiniHookRelay_Events::catalogue();
		$woo_active = class_exists( 'WooCommerce' );
		?>
		<div class="wrap sr-wrap">
			<header class="sr-hero">
				<div class="sr-brand">
					<div class="sr-logo" aria-hidden="true">
						<svg viewBox="0 0 32 32" width="30" height="30"><path d="M6 22c6 0 6-12 12-12h8" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round"/><circle cx="6" cy="22" r="3.2" fill="#fff"/><path d="M21 5l5 5-5 5" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</div>
					<div>
						<h1><?php esc_html_e( 'InfiniHook Relay', 'infinihook-relay' ); ?></h1>
						<p><?php esc_html_e( 'Reliable WooCommerce webhooks for n8n, Make & Zapier — queued, signed, retried, replayable.', 'infinihook-relay' ); ?></p>
					</div>
				</div>
				<div class="sr-hero-meta">
					<span class="sr-version">v<?php echo esc_html( INFINIHOOK_RELAY_VERSION ); ?></span>
					<span class="sr-health <?php echo esc_attr( $woo_active ? 'is-ok' : 'is-bad' ); ?>">
						<?php echo $woo_active ? esc_html__( 'WooCommerce active', 'infinihook-relay' ) : esc_html__( 'WooCommerce not active', 'infinihook-relay' ); ?>
					</span>
				</div>
			</header>

			<section class="sr-stats">
				<div class="sr-stat"><strong><?php echo esc_html( $stats['endpoints'] ); ?></strong><span><?php esc_html_e( 'Endpoints', 'infinihook-relay' ); ?></span></div>
				<div class="sr-stat is-ok"><strong><?php echo esc_html( $stats['delivered'] ); ?></strong><span><?php esc_html_e( 'Delivered', 'infinihook-relay' ); ?></span></div>
				<div class="sr-stat is-warn"><strong><?php echo esc_html( $stats['pending'] + $stats['retrying'] ); ?></strong><span><?php esc_html_e( 'In queue / retrying', 'infinihook-relay' ); ?></span></div>
				<div class="sr-stat is-bad"><strong><?php echo esc_html( $stats['dead'] ); ?></strong><span><?php esc_html_e( 'Dead-letter (replayable)', 'infinihook-relay' ); ?></span></div>
			</section>

			<section class="sr-pro">
				<div class="sr-pro-main">
					<span class="sr-pro-badge"><?php esc_html_e( 'InfiniHook Relay Pro', 'infinihook-relay' ); ?></span>
					<h2><?php esc_html_e( 'Never miss a failed delivery again', 'infinihook-relay' ); ?></h2>
					<p><?php esc_html_e( 'The free core keeps every order event queued, signed and retried. Pro adds the safety net growing stores and agencies need:', 'infinihook-relay' ); ?></p>
					<ul class="sr-pro-list">
						<li><?php esc_html_e( 'Unlimited endpoints for every workflow and client store', 'infinihook-relay' ); ?></li>
						<li><?php esc_html_e( 'Instant failure alerts by email, Telegram and Slack — know within seconds, not from an angry customer', 'infinihook-relay' ); ?></li>
						<li><?php esc_html_e( 'Delivery analytics: success rate, per-endpoint health and charts', 'infinihook-relay' ); ?></li>
						<li><?php esc_html_e( 'Routing rules (order value / status / category), bulk replay and CSV log export', 'infinihook-relay' ); ?></li>
						<li><?php esc_html_e( 'Priority support from the INFINISOFT team', 'infinihook-relay' ); ?></li>
					</ul>
				</div>
				<div class="sr-pro-side">
					<div class="sr-pro-price"><strong>$149</strong><span><?php esc_html_e( '/ year · 1 store', 'infinihook-relay' ); ?></span></div>
					<p class="sr-pro-tiers"><?php esc_html_e( '$299 / year · 5 stores', 'infinihook-relay' ); ?><br><?php esc_html_e( '$499 / year · agency (25 stores)', 'infinihook-relay' ); ?></p>
					<a class="sr-pro-btn" href="<?php echo esc_url( self::pro_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Upgrade to Pro', 'infinihook-relay' ); ?> &rarr;</a>
					<p class="sr-pro-note"><?php esc_html_e( 'Free core stays free forever. Pro is a separate add-on — no locked features in this plugin.', 'infinihook-relay' ); ?></p>
				</div>
			</section>

			<div class="sr-grid">
				<section class="sr-card">
					<h2><?php esc_html_e( 'Endpoints', 'infinihook-relay' ); ?></h2>
					<p class="sr-muted"><?php esc_html_e( 'Paste your n8n / Make / Zapier webhook URL, pick events, save. Every event is queued first, then delivered with HMAC signing and automatic retries — a down workflow never loses an order.', 'infinihook-relay' ); ?></p>

					<div id="sr-endpoint-list">
						<?php foreach ( $endpoints as $endpoint ) : ?>
							<?php self::endpoint_row( $endpoint, $catalogue ); ?>
						<?php endforeach; ?>
						<?php if ( ! $endpoints ) : ?>
							<p class="sr-empty"><?php esc_html_e( 'No endpoints yet. Add your first one below.', 'infinihook-relay' ); ?></p>
						<?php endif; ?>
					</div>

					<h3><?php esc_html_e( 'Add endpoint', 'infinihook-relay' ); ?></h3>
					<?php self::endpoint_form( null, $catalogue ); ?>
				</section>

				<section class="sr-card">
					<h2><?php esc_html_e( 'Delivery log', 'infinihook-relay' ); ?></h2>
					<p class="sr-muted"><?php esc_html_e( 'Every attempt is recorded. Failed deliveries retry automatically (1m → 5m → 15m → 1h → 6h → 24h); dead-letter deliveries can be replayed with the same idempotency key.', 'infinihook-relay' ); ?></p>
					<div class="sr-table-wrap">
						<table class="sr-table">
							<thead><tr>
								<th><?php esc_html_e( 'Event', 'infinihook-relay' ); ?></th>
								<th><?php esc_html_e( 'Endpoint', 'infinihook-relay' ); ?></th>
								<th><?php esc_html_e( 'Status', 'infinihook-relay' ); ?></th>
								<th><?php esc_html_e( 'Attempts', 'infinihook-relay' ); ?></th>
								<th><?php esc_html_e( 'Last result', 'infinihook-relay' ); ?></th>
								<th></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $deliveries as $delivery ) : ?>
								<tr>
									<td><code><?php echo esc_html( $delivery->event ); ?></code>
									<?php
									if ( $delivery->object_id ) :
										?>
										<span class="sr-muted">#<?php echo esc_html( $delivery->object_id ); ?></span><?php endif; ?></td>
									<td><?php echo esc_html( $delivery->endpoint_name ? $delivery->endpoint_name : '—' ); ?></td>
									<td><span class="sr-badge is-<?php echo esc_attr( $delivery->status ); ?>"><?php echo esc_html( $delivery->status ); ?></span></td>
									<td><?php echo esc_html( $delivery->attempts ); ?></td>
									<td class="sr-muted">
										<?php
										if ( $delivery->last_status_code ) {
											echo 'HTTP ' . esc_html( $delivery->last_status_code );
										}
										if ( $delivery->last_error ) {
											echo ' · ' . esc_html( $delivery->last_error );
										}
										if ( 'retrying' === $delivery->status && $delivery->next_attempt_at ) {
											echo ' · ' . esc_html__( 'next', 'infinihook-relay' ) . ' ' . esc_html( $delivery->next_attempt_at ) . ' UTC';
										}
										?>
									</td>
									<td>
										<?php if ( 'delivered' !== $delivery->status ) : ?>
											<button type="button" class="button sr-replay" data-id="<?php echo esc_attr( $delivery->id ); ?>"><?php esc_html_e( 'Replay', 'infinihook-relay' ); ?></button>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							<?php if ( ! $deliveries ) : ?>
								<tr><td colspan="6" class="sr-empty"><?php esc_html_e( 'No deliveries yet. Send a test ping or place a test order.', 'infinihook-relay' ); ?></td></tr>
							<?php endif; ?>
							</tbody>
						</table>
					</div>

					<div class="sr-about">
						<h3><?php esc_html_e( 'About', 'infinihook-relay' ); ?></h3>
						<p>
							<?php esc_html_e( 'InfiniHook Relay is built by Md. Shohrab Hossain at INFINISOFT TECHNOLOGY.', 'infinihook-relay' ); ?>
							<a href="https://infinisoftech.com" target="_blank" rel="noopener">infinisoftech.com</a> ·
							<a href="https://www.linkedin.com/in/md-shohrab-hossain-dev" target="_blank" rel="noopener">LinkedIn</a> ·
							<a href="https://github.com/engsiam" target="_blank" rel="noopener">GitHub</a>
						</p>
						<p class="sr-muted">© <?php echo esc_html( gmdate( 'Y' ) ); ?> INFINISOFT TECHNOLOGY · InfiniHook Relay v<?php echo esc_html( INFINIHOOK_RELAY_VERSION ); ?> · GPL-2.0-or-later</p>
					</div>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one endpoint summary row with its edit form.
	 *
	 * @param object $endpoint Endpoint row.
	 * @param array  $catalogue Event catalogue (key => label).
	 */
	private static function endpoint_row( $endpoint, $catalogue ) {
		$events = json_decode( (string) $endpoint->events, true );
		?>
		<div class="sr-endpoint">
			<div class="sr-endpoint-head">
				<strong><?php echo esc_html( $endpoint->name ? $endpoint->name : __( 'Untitled endpoint', 'infinihook-relay' ) ); ?></strong>
				<span class="sr-badge <?php echo esc_attr( $endpoint->enabled ? 'is-delivered' : 'is-dead' ); ?>">
					<?php echo $endpoint->enabled ? esc_html__( 'enabled', 'infinihook-relay' ) : esc_html__( 'disabled', 'infinihook-relay' ); ?>
				</span>
			</div>
			<code class="sr-url"><?php echo esc_html( $endpoint->url ); ?></code>
			<p class="sr-muted">
				<?php echo esc_html( implode( ', ', (array) $events ) ); ?>
				<?php
				if ( $endpoint->redact_pii ) :
					?>
					· <?php esc_html_e( 'PII redacted', 'infinihook-relay' ); ?><?php endif; ?>
				<?php
				if ( $endpoint->secret ) :
					?>
					· <?php esc_html_e( 'HMAC signed', 'infinihook-relay' ); ?><?php endif; ?>
			</p>
			<div class="sr-actions">
				<button type="button" class="button sr-test" data-id="<?php echo esc_attr( $endpoint->id ); ?>"><?php esc_html_e( 'Send test ping', 'infinihook-relay' ); ?></button>
				<button type="button" class="button sr-edit" data-id="<?php echo esc_attr( $endpoint->id ); ?>"><?php esc_html_e( 'Edit', 'infinihook-relay' ); ?></button>
				<button type="button" class="button sr-delete" data-id="<?php echo esc_attr( $endpoint->id ); ?>"><?php esc_html_e( 'Delete', 'infinihook-relay' ); ?></button>
			</div>
			<div class="sr-edit-form" id="sr-edit-<?php echo esc_attr( $endpoint->id ); ?>" hidden>
				<?php self::endpoint_form( $endpoint, $catalogue ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the add/edit endpoint form.
	 *
	 * @param object|null $endpoint Endpoint row, or null for the add form.
	 * @param array       $catalogue Event catalogue (key => label).
	 */
	private static function endpoint_form( $endpoint, $catalogue ) {
		$selected = $endpoint ? (array) json_decode( (string) $endpoint->events, true ) : array( 'order.created', 'order.paid', 'order.status_changed' );
		$mapping  = $endpoint ? (array) json_decode( (string) $endpoint->mapping, true ) : array();
		$map_text = '';
		foreach ( $mapping as $from => $to ) {
			$map_text .= $from . ' = ' . $to . "\n";
		}
		?>
		<form class="sr-form">
			<input type="hidden" name="id" value="<?php echo esc_attr( $endpoint ? $endpoint->id : 0 ); ?>">
			<label><?php esc_html_e( 'Name', 'infinihook-relay' ); ?>
				<input type="text" name="name" autocomplete="off" value="<?php echo esc_attr( $endpoint ? $endpoint->name : '' ); ?>" placeholder="<?php esc_attr_e( 'n8n – order automation', 'infinihook-relay' ); ?>">
			</label>
			<label><?php esc_html_e( 'Webhook URL', 'infinihook-relay' ); ?>
				<input type="url" name="url" required autocomplete="off" spellcheck="false" value="<?php echo esc_attr( $endpoint ? $endpoint->url : '' ); ?>" placeholder="https://your-n8n.example.com/webhook/…">
			</label>
			<label><?php esc_html_e( 'Signing secret (optional, HMAC-SHA256)', 'infinihook-relay' ); ?>
				<input type="password" name="secret" autocomplete="new-password" spellcheck="false" value="<?php echo esc_attr( $endpoint ? $endpoint->secret : '' ); ?>" placeholder="<?php esc_attr_e( 'Leave empty to send unsigned', 'infinihook-relay' ); ?>">
			</label>
			<fieldset>
				<legend><?php esc_html_e( 'Events', 'infinihook-relay' ); ?></legend>
				<div class="sr-events">
					<?php foreach ( $catalogue as $key => $label ) : ?>
						<?php
						if ( 'test.ping' === $key ) {
							continue;
						}
						?>
						<label class="sr-check">
							<input type="checkbox" name="events[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?>>
							<?php echo esc_html( $label ); ?> <code><?php echo esc_html( $key ); ?></code>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<label><?php esc_html_e( 'Field mapping (optional, one per line: from = to)', 'infinihook-relay' ); ?>
				<textarea name="mapping" rows="2" placeholder="total = order_total"><?php echo esc_textarea( $map_text ); ?></textarea>
			</label>
			<label class="sr-check">
				<input type="checkbox" name="redact_pii" value="1" <?php checked( $endpoint && $endpoint->redact_pii ); ?>>
				<?php esc_html_e( 'Redact personal data (mask email, phone, names)', 'infinihook-relay' ); ?>
			</label>
			<label class="sr-check">
				<input type="checkbox" name="enabled" value="1" <?php checked( ! $endpoint || $endpoint->enabled ); ?>>
				<?php esc_html_e( 'Enabled', 'infinihook-relay' ); ?>
			</label>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Save endpoint', 'infinihook-relay' ); ?></button>
			<span class="sr-form-msg" role="status"></span>
		</form>
		<?php
	}
}
