<?php
/**
 * WooCommerce event capture → queued deliveries.
 *
 * @package InfiniHook Relay
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce event capture into queued deliveries.
 */
class InfiniHookRelay_Events {

	/**
	 * Event catalogue: key => human label.
	 *
	 * @return array
	 */
	public static function catalogue() {
		return array(
			'order.created'               => __( 'Order created', 'infinihook-relay' ),
			'order.paid'                  => __( 'Order paid', 'infinihook-relay' ),
			'order.status_changed'        => __( 'Order status changed', 'infinihook-relay' ),
			'order.refunded'              => __( 'Order refunded', 'infinihook-relay' ),
			'product.created'             => __( 'Product created', 'infinihook-relay' ),
			'product.updated'             => __( 'Product updated', 'infinihook-relay' ),
			'product.low_stock'           => __( 'Product low stock', 'infinihook-relay' ),
			'customer.created'            => __( 'Customer created', 'infinihook-relay' ),
			'subscription.created'        => __( 'Subscription created', 'infinihook-relay' ),
			'subscription.status_changed' => __( 'Subscription status changed', 'infinihook-relay' ),
			'subscription.renewal_failed' => __( 'Subscription renewal failed', 'infinihook-relay' ),
			'test.ping'                   => __( 'Test ping', 'infinihook-relay' ),
		);
	}

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_new_order', array( __CLASS__, 'order_created' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'order_paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 20, 3 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'order_refunded' ), 20, 2 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'product_created' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product_updated' ), 20, 1 );
		add_action( 'woocommerce_low_stock', array( __CLASS__, 'product_low_stock' ), 20, 1 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'customer_created' ), 20, 1 );
		// WooCommerce Subscriptions (only fires when that plugin is active).
		add_action( 'woocommerce_subscription_status_updated', array( __CLASS__, 'subscription_status' ), 20, 3 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( __CLASS__, 'subscription_renewal_failed' ), 20, 1 );
	}

	// ---------------- Handlers ----------------

	/**
	 * Handle woocommerce_new_order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function order_created( $order_id ) {
		self::dispatch( 'order.created', $order_id, self::order_payload( $order_id ) );
	}

	/**
	 * Handle woocommerce_payment_complete.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function order_paid( $order_id ) {
		self::dispatch( 'order.paid', $order_id, self::order_payload( $order_id ) );
	}

	/**
	 * Handle woocommerce_order_status_changed.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from Previous status.
	 * @param string $to New status.
	 */
	public static function order_status_changed( $order_id, $from, $to ) {
		$data                = self::order_payload( $order_id );
		$data['from_status'] = $from;
		$data['to_status']   = $to;
		self::dispatch( 'order.status_changed', $order_id, $data, $from . '>' . $to . '|' . time() );
	}

	/**
	 * Handle woocommerce_order_refunded.
	 *
	 * @param int $order_id Order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function order_refunded( $order_id, $refund_id ) {
		$data              = self::order_payload( $order_id );
		$data['refund_id'] = (int) $refund_id;
		$refund            = function_exists( 'wc_get_order' ) ? wc_get_order( $refund_id ) : null;
		if ( $refund ) {
			$data['refund_amount'] = (float) $refund->get_amount();
			$data['refund_reason'] = $refund->get_reason();
		}
		self::dispatch( 'order.refunded', $order_id, $data, 'refund-' . $refund_id );
	}

	/**
	 * Handle woocommerce_new_product.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function product_created( $product_id ) {
		self::dispatch( 'product.created', $product_id, self::product_payload( $product_id ) );
	}

	/**
	 * Handle woocommerce_update_product.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function product_updated( $product_id ) {
		self::dispatch( 'product.updated', $product_id, self::product_payload( $product_id ), (string) time() );
	}

	/**
	 * Handle woocommerce_low_stock.
	 *
	 * @param object $product Product object.
	 */
	public static function product_low_stock( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			self::dispatch( 'product.low_stock', $product->get_id(), self::product_payload( $product->get_id() ), gmdate( 'Y-m-d' ) );
		}
	}

	/**
	 * Handle woocommerce_created_customer.
	 *
	 * @param int $customer_id Customer/user ID.
	 */
	public static function customer_created( $customer_id ) {
		$user = get_userdata( $customer_id );
		if ( ! $user ) {
			return;
		}
		self::dispatch(
			'customer.created',
			$customer_id,
			array(
				'id'         => (int) $customer_id,
				'email'      => $user->user_email,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
				'username'   => $user->user_login,
			)
		);
	}

	/**
	 * Handle WooCommerce Subscriptions status changes.
	 *
	 * @param object $subscription Subscription object.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status.
	 */
	public static function subscription_status( $subscription, $new_status, $old_status ) {
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_id' ) ) {
			return;
		}
		$event = ( 'pending' === $old_status || '' === $old_status ) ? 'subscription.created' : 'subscription.status_changed';
		self::dispatch(
			$event,
			$subscription->get_id(),
			array(
				'id'          => $subscription->get_id(),
				'status'      => $new_status,
				'from_status' => $old_status,
				'total'       => (float) $subscription->get_total(),
				'currency'    => $subscription->get_currency(),
				'customer_id' => $subscription->get_customer_id(),
			),
			$old_status . '>' . $new_status . '|' . time()
		);
	}

	/**
	 * Handle a failed subscription renewal payment.
	 *
	 * @param object $subscription Subscription object.
	 */
	public static function subscription_renewal_failed( $subscription ) {
		if ( is_object( $subscription ) && method_exists( $subscription, 'get_id' ) ) {
			self::dispatch(
				'subscription.renewal_failed',
				$subscription->get_id(),
				array(
					'id'          => $subscription->get_id(),
					'status'      => $subscription->get_status(),
					'total'       => (float) $subscription->get_total(),
					'customer_id' => $subscription->get_customer_id(),
				),
				gmdate( 'Y-m-d-H' )
			);
		}
	}

	// ---------------- Payloads ----------------

	/**
	 * Build the order payload sent to endpoints.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public static function order_payload( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array( 'id' => (int) $order_id );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'id' => (int) $order_id );
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'name'         => $item->get_name(),
				'quantity'     => $item->get_quantity(),
				'total'        => (float) $item->get_total(),
			);
		}
		return array(
			'id'             => $order->get_id(),
			'number'         => $order->get_order_number(),
			'status'         => $order->get_status(),
			'currency'       => $order->get_currency(),
			'total'          => (float) $order->get_total(),
			'subtotal'       => (float) $order->get_subtotal(),
			'shipping_total' => (float) $order->get_shipping_total(),
			'tax_total'      => (float) $order->get_total_tax(),
			'discount_total' => (float) $order->get_discount_total(),
			'payment_method' => $order->get_payment_method(),
			'customer_id'    => $order->get_customer_id(),
			'billing'        => array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
				'city'       => $order->get_billing_city(),
				'country'    => $order->get_billing_country(),
			),
			'items'          => $items,
			'date_created'   => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
		);
	}

	/**
	 * Build the product payload sent to endpoints.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	public static function product_payload( $product_id ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return array( 'id' => (int) $product_id );
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array( 'id' => (int) $product_id );
		}
		return array(
			'id'             => $product->get_id(),
			'name'           => $product->get_name(),
			'sku'            => $product->get_sku(),
			'status'         => $product->get_status(),
			'type'           => $product->get_type(),
			'price'          => (float) $product->get_price(),
			'regular_price'  => (float) $product->get_regular_price(),
			'sale_price'     => '' !== $product->get_sale_price() ? (float) $product->get_sale_price() : null,
			'stock_status'   => $product->get_stock_status(),
			'stock_quantity' => $product->get_stock_quantity(),
			'permalink'      => $product->get_permalink(),
		);
	}

	// ---------------- Dispatch ----------------

	/**
	 * Fan an event out to every enabled endpoint subscribed to it.
	 *
	 * @param string $event   Event key.
	 * @param int    $object_id Object ID.
	 * @param array  $data    Payload data.
	 * @param string $variant Distinguishes repeated events (e.g. status pair).
	 */
	public static function dispatch( $event, $object_id, $data, $variant = '' ) {
		$endpoints = InfiniHookRelay_DB::get_endpoints( true );
		foreach ( $endpoints as $endpoint ) {
			$subscribed = json_decode( (string) $endpoint->events, true );
			if ( ! is_array( $subscribed ) || ! in_array( $event, $subscribed, true ) ) {
				continue;
			}
			/**
			 * Filter whether an event is queued for an endpoint.
			 * Used by InfiniHook Relay Pro routing rules; free core always queues.
			 *
			 * @param bool   $should_dispatch Default true.
			 * @param string $event           Event key.
			 * @param object $endpoint        Endpoint row.
			 * @param array  $data            Payload data.
			 * @param int    $object_id       Source object ID.
			 */
			if ( ! apply_filters( 'infinihook_relay_should_dispatch', true, $event, $endpoint, $data, $object_id ) ) {
				continue;
			}
			$payload_data = $data;
			if ( ! empty( $endpoint->redact_pii ) ) {
				$payload_data = self::redact( $payload_data );
			}
			$mapping = json_decode( (string) $endpoint->mapping, true );
			if ( is_array( $mapping ) && $mapping ) {
				$payload_data = self::apply_mapping( $payload_data, $mapping );
			}
			$idempotency = hash( 'sha256', $event . '|' . $object_id . '|' . $variant . '|' . $endpoint->id );
			$payload     = array(
				'_infinihook_relay'      => array(
					'redact_pii' => ! empty( $endpoint->redact_pii ),
					'mapping'    => is_array( $mapping ) ? $mapping : array(),
					'variant'    => $variant,
				),
				'event'           => $event,
				'idempotency_key' => $idempotency,
				'site_url'        => home_url(),
				'timestamp'       => gmdate( 'c' ),
				'data'            => $payload_data,
			);
			$delivery_id = InfiniHookRelay_DB::queue_delivery( $endpoint->id, $event, $object_id, $payload, $idempotency );
			if ( $delivery_id ) {
				InfiniHookRelay_Delivery::schedule_now( $delivery_id );
			}
		}
	}

	/**
	 * Mask personal data fields recursively.
	 *
	 * @param array $data Payload data.
	 * @return array
	 */
	public static function redact( $data ) {
		$pii_keys = array( 'email', 'phone', 'first_name', 'last_name', 'username', 'address_1', 'address_2', 'postcode' );
		foreach ( (array) $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::redact( $value );
			} elseif ( in_array( $key, $pii_keys, true ) && '' !== (string) $value ) {
				$data[ $key ] = 'email' === $key ? self::mask_email( (string) $value ) : '***';
			}
		}
		return $data;
	}

	/**
	 * Mask an email address, keeping the domain.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function mask_email( $email ) {
		$parts = explode( '@', $email );
		if ( 2 !== count( $parts ) ) {
			return '***';
		}
		return substr( $parts[0], 0, 1 ) . '***@' . $parts[1];
	}

	/**
	 * Rename top-level data keys per endpoint mapping (from => to).
	 *
	 * @param array $data    Payload data.
	 * @param array $mapping Map of from => to key names.
	 * @return array
	 */
	public static function apply_mapping( $data, $mapping ) {
		foreach ( $mapping as $from => $to ) {
			$from = sanitize_key( $from );
			$to   = sanitize_key( $to );
			if ( $from && $to && $from !== $to && array_key_exists( $from, $data ) ) {
				$data[ $to ] = $data[ $from ];
				unset( $data[ $from ] );
			}
		}
		return $data;
	}
}
