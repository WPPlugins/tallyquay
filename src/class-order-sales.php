<?php
/**
 * Resumable sales estimates from WooCommerce orders in HPOS and CPT storage.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Reorder;
use Tallyquay\Logic\Quantity;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

final class Order_Sales {
	public const HOOK = 'tallyquay_refresh_order_sales';
	public const CONTINUE_HOOK = 'tallyquay_continue_order_sales';
	public const STOCK_OPTION = 'woocommerce_manage_stock';
	public const PAUSED = 'paused_stock_off';
	public const ORDER_LIMITED = 'limited_order_count';
	public const ORDER_LIMIT = 10000;
	private const STATE = 'tallyquay_order_sales_v2';
	private const FORMAT = 8;
	private const ORDER_BATCH = 50;
	private const RECHECK_BATCH = 250;
	private const WORK_BATCH = 250;
	private const TICK_SECONDS = 2.0;
	private const TOTAL_LIMIT = 10000;

	public static function get( int $now ): ?array {
		return self::estimate( $now )['sales'] ?? null;
	}

	public static function estimate( int $now ): ?array {
		if ( ! Access::gate( 'job' ) || ! Stock::woocommerce_active() ) {
			return null;
		}
		try {
			$state = self::state();
		} catch ( \Throwable $error ) {
			return null;
		}
		try {
			if ( 'yes' === get_option( self::STOCK_OPTION )
				&& ( ! self::fresh( $state, $now ) || 'pending' === $state['status'] ) && ! self::next_run() ) {
				wp_schedule_single_event( $now, self::HOOK );
			}
		} catch ( \Throwable $error ) {
			// A scheduling failure leaves the last published estimate readable.
		}
		return $state['finished'] ?? null;
	}

	private static function fresh( array $state, int $now ): bool {
		return ( $state['expires'] ?? 0 ) > $now
			&& ( in_array( $state['status'], array( 'pending', self::ORDER_LIMITED ), true ) || ! empty( $state['finished']['cutoff'] ) );
	}

	public static function next_run(): int {
		$dates = array_filter( array( wp_next_scheduled( self::HOOK ), wp_next_scheduled( self::CONTINUE_HOOK ) ) );
		return $dates ? (int) min( $dates ) : 0;
	}

	public static function stock_management_changed( $old, $value ): void {
		$enabled = 'yes' === $value;
		if ( $enabled === ( 'yes' === $old ) || ! Access::gate( 'job' ) || ! Stock::woocommerce_active() ) {
			return;
		}
		try {
			self::reset_run( $enabled );
			if ( $enabled && ! self::next_run() ) {
				wp_schedule_single_event( time(), self::HOOK );
			}
		} catch ( \Throwable $error ) {
			// A settings save must remain independent of forecast storage.
		}
	}

	private static function reset_run( bool $enabled ): string {
		$status = $enabled ? 'pending' : self::PAUSED;
		$run = $enabled ? wp_generate_uuid4() : null;
		for ( $attempt = 0; $attempt < 3 && self::stock_management_enabled() === $enabled; ++$attempt ) {
			$start = self::stored_state();
			$previous = self::decode( $start );
			if ( ! $enabled && self::PAUSED === ( $previous['status'] ?? '' ) ) {
				break;
			}
			$state = array( 'status' => $status, 'run' => $run, 'finished' => $previous['finished'] ?? null );
			if ( self::save_state( $state, $start, $enabled ) ) {
				break;
			}
		}
		return $status;
	}

	private static function stock_management_enabled(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the actual option across workers with independent options caches.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::STOCK_OPTION ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'sales_stock_setting_read_failed' ) );
		}
		return 'yes' === $value;
	}

	public static function refresh(): string {
		if ( ! Access::gate( 'job' ) || ! Stock::woocommerce_active() ) {
			return 'unavailable';
		}
		$site = get_current_blog_id();
		try {
			if ( ! self::stock_management_enabled() ) {
				return self::reset_run( false );
			}
			$start = self::stored_state();
			$before = self::decode( $start );
			return self::refresh_page( $site, $start, $before );
		} catch ( \Throwable $error ) {
			if ( $site === get_current_blog_id() && Access::gate( 'job' ) ) {
				try {
					if ( isset( $before ) ) {
						self::save_state( array( 'storage_error' => true ) + $before, $start );
					}
					self::schedule( time() + MINUTE_IN_SECONDS );
				} catch ( \Throwable $storage_error ) {
					// The estimate remains readable when its storage is available again.
				}
			}
			return 'failed';
		}
	}

	private static function refresh_page( int $site, ?string $start, array $state ): string {
		$now = time();
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ! self::fresh( $state, $now ) || ( $state['hpos'] ?? null ) !== $hpos ) {
			$state = self::start_run( array(
				'hpos' => $hpos, 'since' => $now - Reorder::WINDOW_DAYS * DAY_IN_SECONDS, 'until' => $now,
				'statuses' => array_values( array_unique( array_merge( wc_get_is_paid_statuses(), array( 'on-hold', 'refunded' ) ) ) ),
				'finished' => $state['finished'] ?? null,
			) );
		}
		unset( $state['storage_error'] );
		if ( 'pending' !== $state['status'] ) {
			return $state['status'];
		}

		if ( 0 === $state['after_id'] && ! $state['order'] && self::order_ids( $state, 0, 1, self::ORDER_LIMIT ) ) {
			$state = self::order_limit_reached( $state );
		} else {
			$state = self::process_page( $state, $now );
		}
		if ( $site !== get_current_blog_id() || ! Access::gate( 'job' ) ) {
			return 'pending';
		}
		// Check the setting inside the conditional write, including when saving a continuation.
		if ( ! self::save_state( $state, $start, true ) ) {
			if ( ! self::stock_management_enabled() ) {
				return self::reset_run( false );
			}
			self::schedule( $now + 5 );
			return 'pending';
		}
		if ( 'pending' === $state['status'] ) {
			self::schedule( $now + 5 );
		}
		return $state['status'];
	}

	private static function process_page( array $state, int $now ): array {
		$remaining = self::WORK_BATCH;
		$deadline = microtime( true ) + self::TICK_SECONDS;
		$ids = self::order_ids( $state, $state['after_id'], self::ORDER_BATCH );
		foreach ( $ids as $id ) {
			if ( $remaining <= 0 || microtime( true ) >= $deadline ) {
				break;
			}
			if ( self::ORDER_LIMIT === $state['scanned'] ) {
				return self::order_limit_reached( $state );
			}
			if ( ( $state['order']['id'] ?? 0 ) !== $id ) {
				$state['limited'] = $state['limited'] || ! empty( $state['order'] );
				$state['order'] = array( 'id' => $id, 'refund' => 0, 'refund_id' => 0, 'refund_line' => 0, 'refunds_done' => false, 'units' => array(), 'line' => 0, 'sales' => array(), 'limited' => false );
			}
			if ( ! self::process_order( $id, $state, $remaining, $deadline ) ) {
				break;
			}
			$state['after_id'] = $id;
			$state['order'] = array();
			++$state['scanned'];
		}

		$state['expires'] = $now + DAY_IN_SECONDS;
		return count( $ids ) < self::ORDER_BATCH && ( ! $ids || $state['after_id'] === end( $ids ) )
			? self::finish_run( $state ) : $state;
	}

	private static function start_run( array $state ): array {
		return array(
			'status' => 'pending', 'run' => wp_generate_uuid4(),
			'after_id' => 0, 'scanned' => 0, 'order_ranges' => array(),
			'order' => array(), 'sales' => array(), 'limited' => false,
		) + $state;
	}

	private static function finish_run( array $state ): array {
		global $wpdb;
		// This next-transaction setting fails if another caller already owns a transaction.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use one isolation level for the recheck only.
		if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ) {
			throw new \RuntimeException( esc_html( 'order_recheck_isolation_failed' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep the same eligibility snapshot across pages.
		if ( false === $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' ) ) {
			throw new \RuntimeException( esc_html( 'order_recheck_start_failed' ) );
		}
		try {
			$ranges = $state['order_ranges'];
			$after = $count = $range = 0;
			$expected = $ranges[0][0] ?? null;
			$matched = true;
			do {
				// Read at most one extra ID to detect a window over budget.
				$limit = min( self::RECHECK_BATCH, self::ORDER_LIMIT + 1 - $count );
				$ids = self::order_ids( $state, $after, $limit );
				$count += count( $ids );
				if ( $count > self::ORDER_LIMIT ) {
					return self::order_limit_reached( $state );
				}
				// Keep counting after a mismatch so the order limit still takes precedence.
				if ( $matched ) {
					foreach ( $ids as $id ) {
						if ( $expected !== $id ) {
							$matched = false;
							break;
						}
						if ( $id === $ranges[ $range ][1] ) {
							++$range;
							$expected = $ranges[ $range ][0] ?? null;
						} else {
							$expected = $id + 1;
						}
					}
				}
				$after = $ids ? end( $ids ) : $after;
			} while ( count( $ids ) === $limit );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Close the read-only transaction before writing forecast state.
			if ( false === $wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' ) ) {
				throw new \RuntimeException( esc_html( 'order_recheck_end_failed' ) );
			}
		}
		if ( ! $matched || null !== $expected ) {
			// A new run can include an order that moved into the window behind the cursor.
			return self::start_run( $state );
		}
		$status = $state['limited'] || $state['order'] ? 'limited' : 'complete';
		return array(
			'status' => $status, 'run' => $state['run'], 'hpos' => $state['hpos'],
			'expires' => $state['until'] + HOUR_IN_SECONDS,
			'finished' => array( 'status' => $status, 'cutoff' => $state['until'], 'sales' => $state['sales'] ),
		);
	}

	private static function order_limit_reached( array $state ): array {
		return array(
			'status' => self::ORDER_LIMITED, 'run' => $state['run'], 'hpos' => $state['hpos'],
			'expires' => time() + HOUR_IN_SECONDS, 'finished' => $state['finished'] ?? null,
		);
	}

	private static function record_eligible_order( array &$state, int $id ): void {
		$ranges = &$state['order_ranges'];
		$last = count( $ranges ) - 1;
		if ( $id - 1 === ( $ranges[ $last ][1] ?? null ) ) {
			$ranges[ $last ][1] = $id;
		} else {
			$ranges[] = array( $id, $id );
		}
	}

	private static function process_order( int $id, array &$state, int &$remaining, float $deadline ): bool {
		$work = &$state['order'];
		--$remaining;
		if ( ! self::still_eligible( $id, $state ) ) {
			$state['limited'] = true;
			return true;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || $id !== $order->get_id() ) {
			self::record_eligible_order( $state, $id );
			$state['limited'] = true;
			return true;
		}

		while ( ! $work['refunds_done'] && $remaining > 0 && microtime( true ) < $deadline ) {
			$refunds = self::refund_ids( $id, $work['refund'], $state['hpos'] );
			if ( ! $refunds ) {
				$state['limited'] = $state['limited'] || $work['refund_id'] > 0;
				$work['refunds_done'] = true;
				break;
			}
			foreach ( $refunds as $refund ) {
				if ( $remaining <= 0 || microtime( true ) >= $deadline ) {
					return false;
				}
				if ( $work['refund_id'] !== $refund ) {
					$state['limited'] = $state['limited'] || $work['refund_id'] > 0;
					$work['refund_id'] = $refund;
					$work['refund_line'] = 0;
				}
				// Charge empty refunds against the same batch allowance as item rows.
				--$remaining;
				$refund_order = wc_get_order( $refund );
				if ( ! $refund_order instanceof \WC_Order_Refund || 'shop_order_refund' !== $refund_order->get_type()
					|| $refund !== $refund_order->get_id() || $id !== $refund_order->get_parent_id() ) {
					$state['limited'] = true;
					$work['refund'] = $refund;
					$work['refund_id'] = $work['refund_line'] = 0;
					continue;
				}
				$lines = self::line_ids( $refund, $work['refund_line'], $remaining + 1 );
				foreach ( $lines as $line ) {
					if ( $remaining <= 0 || microtime( true ) >= $deadline ) {
						return false;
					}
					self::add_refund( $id, $refund, $line, $state );
					$work['refund_line'] = $line;
					--$remaining;
				}
				$work['refund'] = $refund;
				$work['refund_id'] = 0;
				$work['refund_line'] = 0;
			}
		}
		if ( ! $work['refunds_done'] || $remaining <= 0 ) {
			return false;
		}
		foreach ( self::line_ids( $id, $work['line'], $remaining + 1 ) as $line ) {
			if ( $remaining <= 0 || microtime( true ) >= $deadline ) {
				return false;
			}
			self::add_line( $state, $id, $line, $work['units'][ $line ] ?? 0 );
			$work['line'] = $line;
			--$remaining;
		}
		if ( ! self::still_eligible( $id, $state ) ) {
			$state['limited'] = true;
			return true;
		}
		self::record_eligible_order( $state, $id );
		$state['limited'] = $state['limited'] || $work['limited'];
		foreach ( $work['sales'] as $owner => $units ) {
			if ( null === $units || ! self::add_units( $state['sales'], $owner, $units ) ) {
				self::mark_incomplete( $state, $owner );
			}
		}
		return true;
	}

	private static function still_eligible( int $id, array $state ): bool {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', $state['since'] );
		$until = gmdate( 'Y-m-d H:i:s', $state['until'] );
		$status = $state['hpos']
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the authoritative order date and status around line processing.
			? $wpdb->get_var( $wpdb->prepare( "SELECT status FROM %i WHERE id = %d AND type = 'shop_order' AND date_created_gmt BETWEEN %s AND %s", $wpdb->prefix . 'wc_orders', $id, $since, $until ) )
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck eligibility in the authoritative CPT record.
			: $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM %i WHERE ID = %d AND post_type = 'shop_order' AND post_date_gmt BETWEEN %s AND %s", $wpdb->posts, $id, $since, $until ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'order_status_read_failed' ) );
		}
		return is_string( $status ) && 0 === strpos( $status, 'wc-' ) && in_array( substr( $status, 3 ), $state['statuses'], true );
	}

	private static function add_line( array &$state, int $order, int $line, float $refunded ): void {
		$item = self::load_line( $line );
		if ( ! $item || $order !== $item->get_order_id() ) {
			$state['limited'] = true;
			return;
		}
		$product_id = self::line_product_id( $item );
		if ( null !== Stock::unsupported_type( $product_id ) ) {
			return;
		}
		$product = $item->get_product();
		if ( ! $product instanceof \WC_Product || $product_id !== $product->get_id() ) {
			$state['limited'] = true;
			return;
		}
		// The batch guards the global switch. Count against the product's own stock configuration.
		if ( ! $product->get_manage_stock() ) {
			return;
		}
		$reduced = $item->get_meta( '_reduced_stock', true );
		$ordered = null === self::reduced_units( $reduced ) ? self::line_quantity( $item ) : null;
		$units = self::net_units( $reduced, $ordered, $refunded );
		$owner = $product->get_stock_managed_by_id();
		if ( $owner > 0 && ! Stock::adjustment_owner( $product, $owner ) ) {
			return;
		}
		if ( $owner <= 0 || null === $units
			|| ( $units > 0 && ! self::add_units( $state['order']['sales'], $owner, $units ) ) ) {
			self::mark_incomplete( $state['order'], $owner );
		}
	}

	private static function line_product_id( \WC_Order_Item_Product $item ): int {
		return (int) ( $item->get_variation_id( 'edit' ) ?: $item->get_product_id( 'edit' ) );
	}

	public static function net_units( $reduced, $ordered, $refunded ): ?float {
		$units = self::reduced_units( $reduced );
		if ( null !== $units ) {
			return $units;
		}
		$ordered = Quantity::exact( $ordered );
		$refunded = Quantity::exact( $refunded );
		if ( null === $ordered || $ordered < 0 || null === $refunded || $refunded > 0 || $ordered + $refunded < 0 ) {
			return null;
		}
		return Quantity::normalize( $ordered + $refunded );
	}

	private static function reduced_units( $value ): ?float {
		$units = Quantity::exact( $value );
		return null !== $units && $units >= 0 ? $units : null;
	}

	private static function add_refund( int $order, int $refund, int $line, array &$state ): void {
		$item = self::load_line( $line );
		if ( ! $item || $refund !== $item->get_order_id() ) {
			$state['limited'] = true;
			return;
		}
		$link = $item->get_meta( '_refunded_item_id', true );
		$original_id = is_int( $link ) || is_string( $link ) ? ltrim( (string) $link, '0' ) : '';
		$original = preg_match( '/^[0-9]+$/D', $original_id ) && (string) (int) $original_id === $original_id
			? self::load_line( (int) $original_id ) : null;
		if ( ! $original || $order !== $original->get_order_id() ) {
			$state['limited'] = true;
			return;
		}
		$product_id = self::line_product_id( $original );
		if ( null !== Stock::unsupported_type( $product_id ) ) {
			return;
		}
		$reduced = $original->get_meta( '_reduced_stock', true );
		$quantity = self::line_quantity( $item );
		$valid = null !== $quantity && $quantity <= 0;
		if ( null !== self::reduced_units( $reduced ) ) {
			$state['limited'] = $state['limited'] || ! $valid;
			return;
		}
		if ( ! $valid || ! self::add_units( $state['order']['units'], $original->get_id(), $quantity ) ) {
			$product = $original->get_product();
			$owner = $product instanceof \WC_Product && $product_id === $product->get_id() && $product->get_manage_stock()
				? $product->get_stock_managed_by_id() : 0;
			self::mark_incomplete( $state['order'], $owner && Stock::adjustment_owner( $product, $owner ) ? $owner : 0 );
		}
	}

	private static function mark_incomplete( array &$state, int $owner ): void {
		$state['limited'] = true;
		// A null total keeps this owner incomplete across lines and batches.
		if ( $owner > 0 && ( array_key_exists( $owner, $state['sales'] ) || count( $state['sales'] ) < self::TOTAL_LIMIT ) ) {
			$state['sales'][ $owner ] = null;
		}
	}

	private static function add_units( array &$units, int $id, float $amount ): bool {
		if ( array_key_exists( $id, $units ) && null === $units[ $id ] ) {
			return true;
		}
		$total = Quantity::normalize( ( $units[ $id ] ?? 0.0 ) + $amount );
		if ( null === $total || ( ! isset( $units[ $id ] ) && count( $units ) >= self::TOTAL_LIMIT ) ) {
			return false;
		}
		$units[ $id ] = $total;
		return true;
	}

	private static function load_line( int $id ): ?\WC_Order_Item_Product {
		$item = \WC_Order_Factory::get_order_item( $id );
		return $item instanceof \WC_Order_Item_Product && $id === $item->get_id() ? $item : null;
	}

	private static function line_quantity( \WC_Order_Item_Product $item ): ?float {
		$stored = Quantity::exact( get_metadata( 'order_item', $item->get_id(), '_qty', true ) );
		return $stored === Quantity::exact( $item->get_quantity( 'edit' ) ) ? $stored : null;
	}

	private static function line_ids( int $order, int $after, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek through the WC order-items table shared by HPOS and CPT.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT order_item_id FROM %i WHERE order_id = %d AND order_item_id > %d AND order_item_type = 'line_item' ORDER BY order_item_id LIMIT %d",
			$wpdb->prefix . 'woocommerce_order_items', $order, $after, $limit
		) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'order_lines_read_failed' ) );
		}
		return array_map( 'intval', $ids );
	}

	private static function refund_ids( int $order, int $after, bool $hpos ): array {
		global $wpdb;
		$ids = $hpos
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek the next refunds by HPOS parent order.
			? $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE parent_order_id = %d AND type = 'shop_order_refund' AND id > %d ORDER BY id LIMIT %d", $wpdb->prefix . 'wc_orders', $order, $after, self::ORDER_BATCH ) )
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek the next refunds by CPT parent order.
			: $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'shop_order_refund' AND ID > %d ORDER BY ID LIMIT %d", $wpdb->posts, $order, $after, self::ORDER_BATCH ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'order_refunds_read_failed' ) );
		}
		return array_map( 'intval', $ids );
	}

	private static function order_columns( bool $hpos ): array {
		global $wpdb;
		return $hpos ? array( $wpdb->prefix . 'wc_orders', 'type', 'status', 'date_created_gmt' )
			: array( $wpdb->posts, 'post_type', 'post_status', 'post_date_gmt' );
	}

	private static function counted_statuses( array $state ): array {
		$statuses = array_map( static fn( string $status ): string => 'wc-' . $status, $state['statuses'] );
		list( $first, $second, $third, $fourth ) = array_pad( $statuses, 4, '' );
		// Extra paid statuses supplied by WooCommerce's filter are registered slugs. Bind them as data.
		return array( $first, $second, $third, $fourth, implode( ',', array_slice( $statuses, 4 ) ) );
	}

	private static function order_ids( array $state, int $after, int $limit, int $offset = 0 ): array {
		global $wpdb;
		list( $table, $type, $status, $date ) = self::order_columns( $state['hpos'] );
		list( $first, $second, $third, $fourth, $extra ) = self::counted_statuses( $state );
		$since = gmdate( 'Y-m-d H:i:s', $state['since'] );
		$until = gmdate( 'Y-m-d H:i:s', $state['until'] );
		if ( $offset ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Probe the budget before loading any orders.
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT id FROM %i WHERE %i = 'shop_order' AND id > %d
				AND (%i IN (%s, %s, %s, %s) OR (%s <> '' AND FIND_IN_SET(%i, %s) > 0))
				AND %i BETWEEN %s AND %s ORDER BY id ASC LIMIT %d OFFSET %d",
				$table, $type, $after, $status, $first, $second, $third, $fourth, $extra, $status, $extra, $date, $since, $until, $limit, $offset
			) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek by immutable order ID in CPT and HPOS.
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT id FROM %i WHERE %i = 'shop_order' AND id > %d
				AND (%i IN (%s, %s, %s, %s) OR (%s <> '' AND FIND_IN_SET(%i, %s) > 0))
				AND %i BETWEEN %s AND %s ORDER BY id ASC LIMIT %d",
				$table, $type, $after, $status, $first, $second, $third, $fourth, $extra, $status, $extra, $date, $since, $until, $limit
			) );
		}
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'order_page_read_failed' ) );
		}
		return array_map( 'intval', $ids );
	}

	public static function status( int $now ): string {
		try {
			if ( 'yes' !== get_option( self::STOCK_OPTION ) ) {
				return self::PAUSED;
			}
			$state = self::state();
			if ( ! empty( $state['storage_error'] ) ) {
				return 'failed';
			}
			return self::fresh( $state, $now ) ? $state['status'] : 'pending';
		} catch ( \Throwable $error ) {
			return 'failed';
		}
	}

	private static function state(): array {
		return self::decode( self::stored_state() );
	}

	private static function stored_state(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the uncached resume position and accumulated sales.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::STATE ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'sales_state_read_failed' ) );
		}
		return $value;
	}

	private static function decode( ?string $value ): array {
		$state = json_decode( $value ?? '', true );
		$format = $state['format'] ?? null;
		if ( 5 === $format || ( in_array( $format, array( 6, 7 ), true ) && 'pending' === ( $state['status'] ?? '' ) ) ) {
			// Retain the published estimate and rebuild work saved without ID ranges.
			return array( 'status' => 'pending', 'finished' => $state['finished'] ?? null );
		}
		return in_array( $format, array( 6, 7, self::FORMAT ), true ) ? $state : array();
	}

	private static function save_state( array $state, ?string $start, ?bool $stock_enabled = null ): bool {
		global $wpdb;
		$value = wp_json_encode( array( 'format' => self::FORMAT ) + $state );
		if ( false === $value ) {
			throw new \RuntimeException( esc_html( 'sales_state_encode_failed' ) );
		}
		if ( null === $start ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Publish if another batch has not initialized the site-local option.
			$saved = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (option_name, option_value, autoload)
				SELECT %s, %s, %s FROM (SELECT %d AS unrestricted) AS guard
				LEFT JOIN %i AS stock ON stock.option_name = %s
				WHERE (guard.unrestricted OR COALESCE(BINARY stock.option_value = %s, 0) = %d)
				ON DUPLICATE KEY UPDATE option_name = %s',
				$wpdb->options, self::STATE, $value, 'no',
				(int) ( null === $stock_enabled ), $wpdb->options, self::STOCK_OPTION, 'yes', (int) $stock_enabled, self::STATE
			) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare with the batch's starting state byte for byte.
			$saved = $wpdb->query( $wpdb->prepare(
				'UPDATE %i AS sales LEFT JOIN %i AS stock ON stock.option_name = %s SET sales.option_value = %s
				WHERE sales.option_name = %s AND BINARY sales.option_value = BINARY %s
				AND (%d OR COALESCE(BINARY stock.option_value = %s, 0) = %d)',
				$wpdb->options, $wpdb->options, self::STOCK_OPTION, $value, self::STATE, $start,
				(int) ( null === $stock_enabled ), 'yes', (int) $stock_enabled
			) );
		}
		if ( false === $saved ) {
			throw new \RuntimeException( esc_html( 'sales_state_write_failed' ) );
		}
		wp_cache_delete( self::STATE, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $saved || ( null === $stock_enabled && $value === $start );
	}

	private static function schedule( int $time ): void {
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( $time, self::CONTINUE_HOOK );
		}
	}

	public static function clear( bool $delete_estimate = true ): bool {
		return false !== wp_clear_scheduled_hook( self::HOOK )
			&& false !== wp_clear_scheduled_hook( self::CONTINUE_HOOK )
			&& Lifecycle::delete_transients( array( 'tallyquay_order_sales', 'tallyquay_ledger_sales', 'tallyquay_order_sales_work' ) )
			&& Lifecycle::delete_options( array( 'tallyquay_order_sales_state', 'tallyquay_sales_lease', 'tallyquay_export_lease' ) )
			&& ( ! $delete_estimate || Lifecycle::delete_options( array( self::STATE ) ) );
	}
}
