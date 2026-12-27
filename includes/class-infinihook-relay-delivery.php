<?php
/**
 * Delivery engine: signed POST, exponential retry, dead-letter + replay.
 *
 * @package InfiniHook Relay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Delivery engine: signed POST, retries, dead-letter and replay.
 */
class InfiniHookRelay_Delivery {

	/** Backoff seconds per attempt (1st retry after 1 min …). */
	const BACKOFF = array( 60, 300, 900, 3600, 21600, 86400 );

	const MAX_ATTEMPTS = 7; // 1 initial + 6 retries.

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'infinihook_relay_process_queue', array( __CLASS__, 'process_queue' ) );
		add_action( 'infinihook_relay_deliver_now', array( __CLASS__, 'attempt' ) );
	}

	/**
	 * Validate an administrator-configured webhook endpoint URL.
	 *
	 * Core's wp_http_validate_url() rejects nonstandard ports and private hosts,
	 * which breaks self-hosted automation tools (e.g. n8n on :5678 or a LAN
	 * address). Endpoints are entered only by users with the
	 * manage_woocommerce capability, so http/https on any valid port —
	 * including localhost/LAN — is accepted, while every other scheme,
	 * malformed hosts, embedded credentials and cloud-metadata /
	 * unspecified addresses are blocked. Re-checked at delivery time so a
	 * row inserted outside the admin UI cannot bypass it.
	 *
	 * @param string $url Sanitized URL (esc_url_raw output).
	 * @return bool
	 */
	public static function is_valid_endpoint_url( $url ) {
		if ( ! $url || ! is_string( $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		// Host must be a real hostname, localhost, or IP (v4/v6) — this
		// rejects spaces/encoded junk that esc_url_raw() lets through.
		$host = $parts['host'];
		if ( ! preg_match( '/^(\[[0-9a-fA-F:]+\]|[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?)*)$/', $host ) ) {
			return false;
		}
		// No embedded credentials; use the signing secret instead.
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) {
			return false;
		}
		// Never deliver to cloud instance-metadata services or the
		// unspecified address, even if an admin pastes one in.
		$blocked = array(
			'169.254.169.254',
			'169.254.170.2',
			'100.100.100.200',
			'metadata.google.internal',
			'metadata.goog',
			'0.0.0.0',
			'[::]',
			'[fd00:ec2::254]',
		);
		if ( in_array( strtolower( $host ), $blocked, true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Schedule a near-immediate attempt for one delivery.
	 *
	 * @param int $delivery_id Delivery row ID.
	 */
	public static function schedule_now( $delivery_id ) {
		if ( ! wp_next_scheduled( 'infinihook_relay_deliver_now', array( $delivery_id ) ) ) {
			wp_schedule_single_event( time() + 5, 'infinihook_relay_deliver_now', array( $delivery_id ) );
		}
		// Nudge WP-Cron so delivery is near-real-time on low-traffic stores.
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * Cron: attempt due deliveries and prune old logs.
	 */
	public static function process_queue() {
		foreach ( InfiniHookRelay_DB::due_deliveries( 20 ) as $delivery ) {
			self::attempt( $delivery->id );
		}
		/** Filter: days delivered logs are kept (Pro raises this). */
		InfiniHookRelay_DB::prune( (int) apply_filters( 'infinihook_relay_log_retention_days', 30 ) );
	}

	/**
	 * Attempt one delivery. Returns true when delivered (2xx).
	 *
	 * @param int  $delivery_id Delivery row ID.
	 * @param bool $force       Send even if the endpoint is disabled
	 *                          (explicit admin test ping).
	 */
	public static function attempt( $delivery_id, $force = false ) {
		$delivery = InfiniHookRelay_DB::get_delivery( $delivery_id );
		if ( ! $delivery || 'delivered' === $delivery->status ) {
			return false;
		}
		$endpoint = InfiniHookRelay_DB::get_endpoint( $delivery->endpoint_id );
		if ( ! $endpoint || ( empty( $endpoint->enabled ) && ! $force ) ) {
			InfiniHookRelay_DB::update_delivery(
				$delivery_id,
				array(
					'status'     => 'dead',
					'last_error' => __( 'Endpoint missing or disabled.', 'infinihook-relay' ),
				)
			);
			return false;
		}
		if ( ! self::is_valid_endpoint_url( $endpoint->url ) ) {
			InfiniHookRelay_DB::update_delivery(
				$delivery_id,
				array(
					'status'     => 'dead',
					'last_error' => __( 'Endpoint URL is not a valid http(s) URL.', 'infinihook-relay' ),
				)
			);
			return false;
		}

		/**
		 * Filter whether a queued delivery is sent now. Pro routing
		 * rules re-check here with final order data (totals/items are
		 * not final when the order is first created).
		 *
		 * @param bool   $should_deliver Default true.
		 * @param object $delivery       Delivery row.
		 * @param object $endpoint       Endpoint row.
		 */
		if ( ! apply_filters( 'infinihook_relay_should_deliver', true, $delivery, $endpoint ) ) {
			InfiniHookRelay_DB::update_delivery(
				$delivery_id,
				array(
					'status'          => 'filtered',
					'last_error'      => __( 'Filtered by a routing rule.', 'infinihook-relay' ),
					'next_attempt_at' => null,
				)
			);
			return false;
		}

		$body    = self::build_body( $delivery );
		$headers = array(
			'Content-Type'                => 'application/json',
			'User-Agent'                  => 'InfiniHookRelay/' . INFINIHOOK_RELAY_VERSION . ' (+https://infinisoftech.com)',
			'X-InfiniHookRelay-Event'           => $delivery->event,
			'X-InfiniHookRelay-Delivery'        => (string) $delivery->id,
			'X-InfiniHookRelay-Idempotency-Key' => $delivery->idempotency_key,
			'X-InfiniHookRelay-Attempt'         => (string) ( (int) $delivery->attempts + 1 ),
		);
		if ( ! empty( $endpoint->secret ) ) {
			$timestamp                        = (string) time();
			$headers['X-InfiniHookRelay-Timestamp'] = $timestamp;
			$headers['X-InfiniHookRelay-Signature'] = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $endpoint->secret );
		}

		$response = wp_remote_post(
			$endpoint->url,
			array(
				'timeout'            => 15,
				'redirection'        => 0, // A redirect is NOT a successful delivery (and must not leak the signed body elsewhere).
				'sslverify'          => true,
				// The URL is admin-configured and validated above; LAN /
				// localhost receivers (self-hosted n8n) are a supported
				// use case, so unsafe-URL rejection stays off.
				'reject_unsafe_urls' => false,
				'headers'            => $headers,
				'body'               => $body,
			)
		);

		$attempts = (int) $delivery->attempts + 1;

		if ( is_wp_error( $response ) ) {
			return self::fail( $delivery, $attempts, null, $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			InfiniHookRelay_DB::update_delivery(
				$delivery_id,
				array(
					'status'           => 'delivered',
					'attempts'         => $attempts,
					'last_status_code' => $code,
					'last_error'       => null,
					'next_attempt_at'  => null,
				)
			);
			/** Fires after a delivery succeeds (2xx). */
			do_action( 'infinihook_relay_delivery_delivered', $delivery, $code );
			return true;
		}

		/* translators: %d: HTTP status code. */
		return self::fail( $delivery, $attempts, $code, sprintf( __( 'Endpoint returned HTTP %d.', 'infinihook-relay' ), $code ) );
	}

	/**
	 * Build the wire body. Order payloads are rebuilt at delivery time:
	 * woocommerce_new_order fires before totals/billing are final, so a
	 * payload captured at dispatch can carry total=0. Internal meta is
	 * stripped before sending.
	 *
	 * @param object $delivery Delivery row.
	 * @return string JSON body.
	 */
	private static function build_body( $delivery ) {
		$payload = json_decode( (string) $delivery->payload, true );
		if ( ! is_array( $payload ) ) {
			return (string) $delivery->payload;
		}
		$meta = isset( $payload['_infinihook_relay'] ) ? $payload['_infinihook_relay'] : array();
		unset( $payload['_infinihook_relay'] );
		if ( 0 === strpos( $delivery->event, 'order.' ) && $delivery->object_id && class_exists( 'InfiniHookRelay_Events' ) ) {
			$fresh = InfiniHookRelay_Events::order_payload( $delivery->object_id );
			// Preserve event-specific extras captured at dispatch.
			foreach ( array( 'from_status', 'to_status', 'refund_id', 'refund_amount', 'refund_reason' ) as $extra ) {
				if ( isset( $payload['data'][ $extra ] ) ) {
					$fresh[ $extra ] = $payload['data'][ $extra ];
				}
			}
			if ( ! empty( $meta['redact_pii'] ) ) {
				$fresh = InfiniHookRelay_Events::redact( $fresh );
			}
			if ( ! empty( $meta['mapping'] ) && is_array( $meta['mapping'] ) ) {
				$fresh = InfiniHookRelay_Events::apply_mapping( $fresh, $meta['mapping'] );
			}
			$payload['data'] = $fresh;
		}
		return wp_json_encode( $payload );
	}

	/**
	 * Record a failed attempt; schedule retry or dead-letter it.
	 *
	 * @param object   $delivery Delivery row.
	 * @param int      $attempts Attempts so far (including this one).
	 * @param int|null $code HTTP status code, if any.
	 * @param string   $error Error message.
	 * @return bool
	 */
	private static function fail( $delivery, $attempts, $code, $error ) {
		/** Filter: total attempts before dead-letter (Pro retry policy). */
		$max_attempts = max( 1, (int) apply_filters( 'infinihook_relay_max_attempts', self::MAX_ATTEMPTS, $delivery ) );
		$is_dead      = $attempts >= $max_attempts;
		/**
		 * Fires after a failed attempt. Pro alerts listen here.
		 *
		 * @param object      $delivery Delivery row.
		 * @param int         $attempts Attempts so far.
		 * @param int|null    $code     HTTP status code, if any.
		 * @param string      $error    Error message.
		 * @param bool        $is_dead  True when this failure dead-letters it.
		 */
		do_action( 'infinihook_relay_delivery_failed', $delivery, $attempts, $code, $error, $is_dead );
		if ( $is_dead ) {
			InfiniHookRelay_DB::update_delivery(
				$delivery->id,
				array(
					'status'           => 'dead',
					'attempts'         => $attempts,
					'last_status_code' => $code,
					'last_error'       => $error,
					'next_attempt_at'  => null,
				)
			);
			return false;
		}
		$delay = self::BACKOFF[ min( $attempts - 1, count( self::BACKOFF ) - 1 ) ];
		/** Filter: seconds until the next retry (Pro retry policy). */
		$delay = max( 10, (int) apply_filters( 'infinihook_relay_retry_delay', $delay, $attempts, $delivery ) );
		InfiniHookRelay_DB::update_delivery(
			$delivery->id,
			array(
				'status'           => 'retrying',
				'attempts'         => $attempts,
				'last_status_code' => $code,
				'last_error'       => $error,
				'next_attempt_at'  => gmdate( 'Y-m-d H:i:s', time() + $delay ),
			)
		);
		return false;
	}

	/**
	 * Manually replay a delivery (dead-letter or any status).
	 * Keeps the same idempotency key so receivers can dedupe.
	 *
	 * @param int $delivery_id Delivery row ID.
	 * @return bool True when delivered (2xx).
	 */
	public static function replay( $delivery_id ) {
		$delivery = InfiniHookRelay_DB::get_delivery( $delivery_id );
		if ( ! $delivery ) {
			return false;
		}
		InfiniHookRelay_DB::update_delivery(
			$delivery_id,
			array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => current_time( 'mysql', true ),
				'last_error'      => null,
			)
		);
		return self::attempt( $delivery_id );
	}

	/**
	 * Send a test ping to an endpoint immediately (through the queue,
	 * so it appears in the delivery log like a real event).
	 *
	 * @param int $endpoint_id Endpoint ID.
	 * @return int|false Delivery ID, or false when the endpoint is missing.
	 */
	public static function send_test( $endpoint_id ) {
		$endpoint = InfiniHookRelay_DB::get_endpoint( $endpoint_id );
		if ( ! $endpoint ) {
			return false;
		}
		$idempotency = hash( 'sha256', 'test.ping|' . $endpoint_id . '|' . wp_generate_uuid4() );
		$payload     = array(
			'event'           => 'test.ping',
			'idempotency_key' => $idempotency,
			'site_url'        => home_url(),
			'timestamp'       => gmdate( 'c' ),
			'data'            => array(
				'message' => __( 'InfiniHook Relay test ping — your endpoint is reachable.', 'infinihook-relay' ),
				'store'   => get_bloginfo( 'name' ),
			),
		);
		$delivery_id = InfiniHookRelay_DB::queue_delivery( $endpoint_id, 'test.ping', 0, $payload, $idempotency );
		if ( $delivery_id ) {
			self::attempt( $delivery_id, true );
		}
		return $delivery_id;
	}
}
