<?php
/**
 * Database layer: endpoints + delivery ledger.
 *
 * Custom tables are required for the queue/ledger; there is no core API
 * for them, so direct $wpdb calls below carry targeted phpcs:ignore
 * annotations. Table names are built only from $wpdb->prefix plus a
 * hard-coded suffix; every value goes through $wpdb->prepare() or the
 * $wpdb insert/update/delete helpers.
 *
 * @package InfiniHook Relay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Database layer for endpoints and the delivery ledger.
 */
class InfiniHookRelay_DB {

	/**
	 * Sanitize an event key, keeping dots (order.created) which
	 * sanitize_key() would strip.
	 *
	 * @param mixed $event Raw event key.
	 * @return string
	 */
	public static function sanitize_event( $event ) {
		return preg_replace( '/[^a-z0-9._-]/', '', strtolower( is_scalar( $event ) ? (string) $event : '' ) );
	}

	/**
	 * Endpoints table name for this site.
	 *
	 * @return string
	 */
	public static function endpoints_table() {
		global $wpdb;
		return $wpdb->prefix . 'infinihook_relay_endpoints';
	}

	/**
	 * Deliveries table name for this site.
	 *
	 * @return string
	 */
	public static function deliveries_table() {
		global $wpdb;
		return $wpdb->prefix . 'infinihook_relay_deliveries';
	}

	/**
	 * Create/upgrade the InfiniHook Relay tables (dbDelta).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$sql_endpoints = 'CREATE TABLE ' . self::endpoints_table() . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL DEFAULT '',
			url TEXT NOT NULL,
			secret VARCHAR(190) NOT NULL DEFAULT '',
			events LONGTEXT NULL,
			mapping LONGTEXT NULL,
			redact_pii TINYINT(1) NOT NULL DEFAULT 0,
			enabled TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY enabled (enabled)
		) $charset;";

		$sql_deliveries = 'CREATE TABLE ' . self::deliveries_table() . " (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			endpoint_id BIGINT UNSIGNED NOT NULL,
			event VARCHAR(100) NOT NULL,
			object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			idempotency_key VARCHAR(64) NOT NULL,
			payload LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME NULL,
			last_status_code INT NULL,
			last_error TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY endpoint_status (endpoint_id, status),
			KEY due (status, next_attempt_at),
			UNIQUE KEY idempotency (endpoint_id, idempotency_key)
		) $charset;";

		dbDelta( $sql_endpoints );
		dbDelta( $sql_deliveries );
		self::flush_endpoint_cache();
	}

	// ---------------- Endpoints ----------------

	/**
	 * Invalidate cached endpoint lists.
	 */
	private static function flush_endpoint_cache() {
		wp_cache_delete( 'endpoints_all', 'infinihook-relay' );
		wp_cache_delete( 'endpoints_enabled', 'infinihook-relay' );
	}

	/**
	 * All endpoints, optionally only enabled ones (cached).
	 *
	 * @param bool $only_enabled Return enabled endpoints only.
	 * @return array
	 */
	public static function get_endpoints( $only_enabled = false ) {
		$cache_key = $only_enabled ? 'endpoints_enabled' : 'endpoints_all';
		$cached    = wp_cache_get( $cache_key, 'infinihook-relay' );
		if ( false !== $cached ) {
			return $cached;
		}
		global $wpdb;
		$table = self::endpoints_table();
		if ( $only_enabled ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, value prepared; result cached below.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE enabled = %d ORDER BY id ASC", 1 ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, no user input; result cached below.
			$rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY id ASC" );
		}
		$rows = is_array( $rows ) ? $rows : array();
		wp_cache_set( $cache_key, $rows, 'infinihook-relay' );
		return $rows;
	}

	/**
	 * Fetch one endpoint by ID.
	 *
	 * @param int $id Endpoint ID.
	 * @return object|null
	 */
	public static function get_endpoint( $id ) {
		global $wpdb;
		$table = self::endpoints_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, value prepared.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );
	}

	/**
	 * Insert or update an endpoint; returns its ID or 0 on failure.
	 *
	 * @param array $data Endpoint fields (name, url, secret, events, mapping, redact_pii, enabled, id).
	 * @return int
	 */
	public static function save_endpoint( $data ) {
		global $wpdb;
		$now     = current_time( 'mysql', true );
		$mapping = array();
		foreach ( (array) ( isset( $data['mapping'] ) ? $data['mapping'] : array() ) as $from => $to ) {
			if ( is_scalar( $from ) && is_scalar( $to ) ) {
				$mapping[ sanitize_key( $from ) ] = sanitize_key( $to );
			}
		}
		$events = array();
		foreach ( (array) ( isset( $data['events'] ) ? $data['events'] : array() ) as $event ) {
			if ( is_scalar( $event ) ) {
				$events[] = self::sanitize_event( $event );
			}
		}
		$row = array(
			'name'       => sanitize_text_field( isset( $data['name'] ) && is_scalar( $data['name'] ) ? (string) $data['name'] : '' ),
			'url'        => esc_url_raw( isset( $data['url'] ) && is_scalar( $data['url'] ) ? (string) $data['url'] : '', array( 'http', 'https' ) ),
			// Preserve symbols/spaces inside a signing secret (only trim and
			// strip tags) so the HMAC matches the receiver's copy exactly.
			'secret'     => trim( wp_strip_all_tags( isset( $data['secret'] ) && is_scalar( $data['secret'] ) ? (string) $data['secret'] : '' ) ),
			'events'     => wp_json_encode( array_values( $events ) ),
			'mapping'    => wp_json_encode( $mapping ),
			'redact_pii' => empty( $data['redact_pii'] ) ? 0 : 1,
			'enabled'    => empty( $data['enabled'] ) ? 0 : 1,
			'updated_at' => $now,
		);
		$table = self::endpoints_table();
		if ( ! empty( $data['id'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; $wpdb->update() prepares values.
			$updated = $wpdb->update( $table, $row, array( 'id' => (int) $data['id'] ) );
			self::flush_endpoint_cache();
			return false === $updated ? 0 : (int) $data['id'];
		}
		$row['created_at'] = $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; $wpdb->insert() prepares values.
		$wpdb->insert( $table, $row );
		self::flush_endpoint_cache();
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete an endpoint and its deliveries.
	 *
	 * @param int $id Endpoint ID.
	 * @return int|false
	 */
	public static function delete_endpoint( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; $wpdb->delete() prepares values.
		$wpdb->delete( self::deliveries_table(), array( 'endpoint_id' => (int) $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; $wpdb->delete() prepares values.
		$result = $wpdb->delete( self::endpoints_table(), array( 'id' => (int) $id ) );
		self::flush_endpoint_cache();
		return $result;
	}

	// ---------------- Deliveries ----------------

	/**
	 * Queue a delivery. Idempotent per endpoint + key.
	 *
	 * @param int    $endpoint_id     Endpoint ID.
	 * @param string $event           Event key.
	 * @param int    $object_id       Source object ID.
	 * @param array  $payload         Full payload envelope.
	 * @param string $idempotency_key Idempotency key (unique per endpoint).
	 * @return int Delivery ID (existing one if duplicate).
	 */
	public static function queue_delivery( $endpoint_id, $event, $object_id, $payload, $idempotency_key ) {
		global $wpdb;
		$table = self::deliveries_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, values prepared.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE endpoint_id = %d AND idempotency_key = %s", $endpoint_id, $idempotency_key ) );
		if ( $existing ) {
			return (int) $existing;
		}
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; $wpdb->insert() prepares values.
		$inserted = $wpdb->insert(
			$table,
			array(
				'endpoint_id'     => (int) $endpoint_id,
				'event'           => self::sanitize_event( $event ),
				'object_id'       => (int) $object_id,
				'idempotency_key' => $idempotency_key,
				'payload'         => wp_json_encode( $payload ),
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => $now,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		if ( ! $inserted ) {
			// Lost a race against the unique idempotency key: the other
			// request's row is the delivery; return it instead of 0.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, values prepared.
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE endpoint_id = %d AND idempotency_key = %s", $endpoint_id, $idempotency_key ) );
			return $existing ? (int) $existing : 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch one delivery by ID.
	 *
	 * @param int $id Delivery ID.
	 * @return object|null
	 */
	public static function get_delivery( $id ) {
		global $wpdb;
		$table = self::deliveries_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, value prepared.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) );
	}

	/**
	 * Deliveries due for an attempt now, oldest first.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return array
	 */
	public static function due_deliveries( $limit = 20 ) {
		global $wpdb;
		$table = self::deliveries_table();
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, values prepared.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status IN ('pending','retrying') AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id ASC LIMIT %d", $now, $limit ) );
	}

	/**
	 * Update whitelisted delivery columns.
	 *
	 * @param int   $id Delivery ID.
	 * @param array $fields Column => value pairs.
	 * @return int|false
	 */
	public static function update_delivery( $id, $fields ) {
		global $wpdb;
		// Whitelist columns so no caller can write arbitrary fields.
		$allowed = array( 'status', 'attempts', 'next_attempt_at', 'last_status_code', 'last_error' );
		$fields  = array_intersect_key( (array) $fields, array_flip( $allowed ) );
		if ( isset( $fields['status'] ) ) {
			$fields['status'] = sanitize_key( $fields['status'] );
		}
		if ( isset( $fields['attempts'] ) ) {
			$fields['attempts'] = (int) $fields['attempts'];
		}
		$fields['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; $wpdb->update() prepares values, columns whitelisted above.
		return $wpdb->update( self::deliveries_table(), $fields, array( 'id' => (int) $id ) );
	}

	/**
	 * Recent deliveries with endpoint names, newest first.
	 *
	 * @param int    $limit Maximum rows to return.
	 * @param string $status Optional status filter.
	 * @return array
	 */
	public static function list_deliveries( $limit = 50, $status = '' ) {
		global $wpdb;
		$table     = self::deliveries_table();
		$endpoints = self::endpoints_table();
		if ( $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables; names are prefix + hard-coded suffix, values prepared.
			return $wpdb->get_results( $wpdb->prepare( "SELECT d.*, e.name AS endpoint_name FROM $table d LEFT JOIN $endpoints e ON e.id = d.endpoint_id WHERE d.status = %s ORDER BY d.id DESC LIMIT %d", $status, $limit ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables; names are prefix + hard-coded suffix, value prepared.
		return $wpdb->get_results( $wpdb->prepare( "SELECT d.*, e.name AS endpoint_name FROM $table d LEFT JOIN $endpoints e ON e.id = d.endpoint_id ORDER BY d.id DESC LIMIT %d", $limit ) );
	}

	/**
	 * Delivery counts by status plus endpoint count.
	 *
	 * @return array
	 */
	public static function stats() {
		global $wpdb;
		$table = self::deliveries_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, no user input.
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM $table GROUP BY status" );
		$stats = array(
			'pending'   => 0,
			'retrying'  => 0,
			'delivered' => 0,
			'dead'      => 0,
			'filtered'  => 0,
		);
		foreach ( (array) $rows as $row ) {
			if ( isset( $stats[ $row->status ] ) ) {
				$stats[ $row->status ] = (int) $row->c;
			}
		}
		$stats['endpoints'] = count( self::get_endpoints() );
		return $stats;
	}

	/**
	 * Delete finished deliveries (delivered, dead-letter and filtered)
	 * older than the retention window, so stored payloads — which may
	 * contain personal data — are not kept forever.
	 *
	 * @param int $days Retention window in days.
	 * @return int|false Rows deleted, or false on error.
	 */
	public static function prune( $days = 30 ) {
		global $wpdb;
		$table = self::deliveries_table();
		$cut   = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table; name is prefix + hard-coded suffix, value prepared.
		return $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE status IN ('delivered','dead','filtered') AND updated_at < %s", $cut ) );
	}
}
