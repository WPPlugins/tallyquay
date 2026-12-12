<?php
/**
 * Observe WooCommerce stock reports.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;
use Tallyquay\Logic\Reason;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

final class Capture {
	public const ZERO_STOCK_CALL = 'zero_stock_call'; // Legacy rows.
	private const ORDER_CALLS = array(
		'wc_reduce_stock_levels' => Reason::ORDER_PLACED,
		'wc_increase_stock_levels' => Reason::ORDER_CANCELLED,
		'wc_restock_refunded_items' => Reason::ORDER_REFUNDED,
	);

	private array $saves = array();
	private array $calls = array();
	private array $items = array();
	private array $reports = array();
	private ?array $adjustment = null;

	public function register(): void {
		foreach ( array( 'product', 'variation' ) as $type ) {
			add_action( "woocommerce_before_{$type}_object_save", array( $this, 'begin_save' ), PHP_INT_MIN );
			add_action( "woocommerce_after_{$type}_object_save", array( $this, 'end_save' ), PHP_INT_MAX );
			add_action( "woocommerce_{$type}_before_set_stock", array( $this, 'before' ), PHP_INT_MIN );
			add_action( "woocommerce_{$type}_set_stock", array( $this, 'after' ), PHP_INT_MIN );
		}
		add_action( 'woocommerce_updated_product_stock', array( $this, 'updated_stock' ), PHP_INT_MIN );
		add_filter( 'woocommerce_order_item_product', array( $this, 'item_product' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_order_item_quantity', array( $this, 'item_quantity' ), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_reduce_order_item_stock', array( $this, 'reduced' ), PHP_INT_MIN, 3 );
		add_action( 'woocommerce_restore_order_item_stock', array( $this, 'restored' ), PHP_INT_MIN, 4 );
		add_action( 'woocommerce_restock_refunded_item', array( $this, 'refunded' ), PHP_INT_MIN, 5 );
		add_action( 'switch_blog', array( $this, 'switch_site' ), 0 );
	}

	public function switch_site(): void {
		try {
			Access::load_site();
		} catch ( \Throwable $error ) {
			// Unknown site readiness disables capture.
		}
	}

	/** The depth of a caller, measured from the bottom, is stable across its hooks. */
	private static function trace(): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Scope hook context to WooCommerce's active invocation.
		return array_reverse( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS ) );
	}

	private static function caller( array $trace, string $hook = 'do_action' ): int {
		for ( $i = count( $trace ) - 1; $i > 0; --$i ) {
			if ( $hook === $trace[ $i ]['function'] && ! isset( $trace[ $i ]['class'] ) ) {
				return $i - 1;
			}
		}
		return 0;
	}

	private static function call( array $trace, int $depth ): string {
		return isset( $trace[ $depth ]['class'] ) ? '' : ( $trace[ $depth ]['function'] ?? '' );
	}

	private static function save_depth( array $trace, WC_Product $product ): ?int {
		for ( $i = count( $trace ) - 1; $i >= 0; --$i ) {
			if ( 'save' === $trace[ $i ]['function'] && $product === ( $trace[ $i ]['object'] ?? null ) ) {
				return $i;
			}
		}
		return null;
	}

	public function begin_save( WC_Product $product ): void {
		$trace = self::trace();
		$depth = self::save_depth( $trace, $product );
		if ( null === $depth || ! Access::gate( 'capture' ) ) {
			return;
		}
		$caller = $depth - 1;
		while ( 'save' === ( $trace[ $caller ]['function'] ?? '' ) && $product === ( $trace[ $caller ]['object'] ?? null ) ) {
			--$caller;
		}
		$this->saves[ $depth ] = array(
			'product' => $product,
			'site' => get_current_blog_id(),
			'initial' => ! $product->get_id(),
		);
		if ( 'wc_update_product_stock' === self::call( $trace, $caller ) ) {
			try {
				// The API has loaded its stock result into pending props before saving.
				$this->saves[ $depth ]['api_stock'] = Quantity::exact( $product->get_stock_quantity( 'edit' ) );
			} catch ( \Throwable $error ) {
				unset( $this->saves[ $depth ] );
			}
		}
	}

	public function end_save( WC_Product $product ): void {
		$depth = self::save_depth( self::trace(), $product );
		if ( null !== $depth ) {
			unset( $this->saves[ $depth ] );
		}
	}

	public function before( WC_Product $product ): void {
		try {
			$trace = self::trace();
			$caller = self::caller( $trace );
			if ( 'wc_update_product_stock' === self::call( $trace, $caller ) ) {
				unset( $this->calls[ $caller ] );
				if ( Access::gate( 'capture' ) ) {
					$this->before_api( $product, $trace, $caller );
				}
				return;
			}
			$depth = self::save_depth( $trace, $product );
			$save = $this->saves[ $depth ] ?? null;
			$store = $trace[ $caller ]['object'] ?? null;
			if ( ! Access::gate( 'capture' ) || ! $save || $save['site'] !== get_current_blog_id()
				|| $save['product'] !== $product
				|| ! $store ) {
				return;
			}
			$owned = (bool) self::loaded_prop( $product, 'manage_stock' );
			if ( ! $owned && ! self::owns_stock( $product ) ) {
				return;
			}
			$this->saves[ $depth ]['stock_report'] = array(
				'store' => $store,
				'before' => array_key_exists( 'api_stock', $save ) ? $save['api_stock'] : self::original_stock( $product ),
			);
		} catch ( \Throwable $error ) {
			// Capture must leave WooCommerce's execution alone.
		}
	}

	private function before_api( WC_Product $owner, array $trace, int $depth ): void {
		$index = count( $trace ) - 1 - $depth;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Get the selected product and operand missing from the before hook.
		$frames = debug_backtrace( 0, $index + 2 );
		$args = $frames[ $index ]['args'];
		$selected = $args[0] ?? 0;
		$operation = $args[2] ?? 'set';
		$units = Quantity::normalize( $args[1] ?? null );
		$before = 'set' === $operation ? self::original_stock( $owner ) : null;
		$delta = 'set' === $operation ? self::difference( $before, $units ) : ( null === $units ? null : ( 'decrease' === $operation ? -$units : $units ) );

		$order_depth = $depth - 1;
		$order_call = self::call( $trace, $order_depth );
		$reason = self::ORDER_CALLS[ $order_call ] ?? Reason::OTHER;
		$order = isset( self::ORDER_CALLS[ $order_call ] ) ? ( $frames[ $index + 1 ]['args'][0] ?? null ) : null;
		$order_id = $order instanceof WC_Order ? $order->get_id() : ( is_numeric( $order ) ? (int) $order : 0 );
		$item = $this->items[ $order_depth ] ?? array();
		$selected_id = $selected instanceof WC_Product ? $selected->get_id() : (int) $selected;
		$site = get_current_blog_id();
		$linked = $order_id && ( $item['site'] ?? 0 ) === $site && ( $item['product'] ?? null ) === $selected
			&& ( $item['order'] ?? 0 ) === $order_id && ( $item['selected'] ?? 0 ) === $selected_id
			&& ( Reason::ORDER_PLACED !== $reason || ! empty( $item['quantity'] ) );
		if ( $order_id ) {
			unset( $this->reports[ $order_depth ] );
		}

		$adjustment = $site === ( $this->adjustment['site'] ?? 0 ) && self::class === ( $trace[ $order_depth ]['class'] ?? '' )
			&& 'adjust' === $trace[ $order_depth ]['function'] ? $this->adjustment : null;
		$this->calls[ $depth ] = array(
			'owner' => $owner, 'selected' => $selected_id, 'order_depth' => $order_depth, 'site' => $site,
			'order_id' => $order_id, 'item' => $linked ? $item['id'] : 0,
			'delta' => $delta, 'reason' => $adjustment ? Reason::MANUAL : $reason,
			'detail' => $adjustment['detail'] ?? ( 'set' === $operation ? 'set_estimate' : '' ),
			'note' => $adjustment['note'] ?? '',
			'confirmed_user' => $adjustment['user'] ?? null,
			'reverses_id' => $adjustment['reverses_id'] ?? 0,
		);
	}

	public function updated_stock( int $id ): void {
		try {
			$trace = self::trace();
			$caller = self::caller( $trace );
			$store = $trace[ $caller ]['object'] ?? null;
			$depth = $caller - 2;
			if ( ! $store || 'WC_Product_Data_Store_CPT' !== get_class( $store )
				|| 'update_product_stock' !== $trace[ $caller ]['function']
				|| 'WC_Data_Store' !== ( $trace[ $caller - 1 ]['class'] ?? '' )
				|| '__call' !== ( $trace[ $caller - 1 ]['function'] ?? '' )
				|| 'wc_update_product_stock' !== self::call( $trace, $depth ) ) {
				return;
			}
			$report = $this->calls[ $depth ] ?? null;
			unset( $this->calls[ $depth ] );
			if ( ! Access::gate( 'capture' ) || ! $report || get_current_blog_id() !== $report['site'] || $id !== $report['owner']->get_id() ) {
				return;
			}
			$this->finish_api( $report, $trace );
		} catch ( \Throwable $error ) {
			// A failed observation does not change the WooCommerce result.
		}
	}

	private function finish_api( array $report, array $trace ): void {
		if ( isset( self::ORDER_CALLS[ self::call( $trace, $report['order_depth'] ) ] ) ) {
			$this->reports[ $report['order_depth'] ] = $report;
		} else {
			if ( Reason::MANUAL === $report['reason'] ) {
				$this->adjustment['reported'] = true;
			}
			$this->record( $report );
		}
	}

	public function after( WC_Product $product ): void {
		try {
			$trace = self::trace();
			$caller = self::caller( $trace );
			if ( 'wc_update_product_stock' === self::call( $trace, $caller ) ) {
				// Stores without the CPT report can still report a balance via the completed API call.
				$report = $this->calls[ $caller ] ?? null;
				unset( $this->calls[ $caller ] );
				if ( Access::gate( 'capture' ) && $report && $product === $report['owner']
					&& get_current_blog_id() === $report['site'] ) {
					$report['reported_after'] = Quantity::exact( $product->get_stock_quantity( 'edit' ) );
					$report['stock_unavailable'] = true;
					$this->finish_api( $report, $trace );
				}
				return;
			}
			$depth = self::save_depth( $trace, $product );
			$save = $this->saves[ $depth ] ?? array();
			$report = $save['stock_report'] ?? null;
			if ( ! $report || $save['product'] !== $product || $report['store'] !== ( $trace[ $caller ]['object'] ?? null ) ) {
				return;
			}
			unset( $this->saves[ $depth ]['stock_report'] );
			if ( ! Access::gate( 'capture' ) || get_current_blog_id() !== $save['site'] ) {
				return;
			}
			$after = self::owns_stock( $product ) ? Quantity::exact( $product->get_stock_quantity( 'edit' ) ) : null;
			$delta = $save['initial'] ? 0.0 : self::difference( $report['before'], $after );
			if ( ( $save['initial'] && null === $after ) || ( ! $save['initial'] && 0.0 === $delta )
				|| ( array_key_exists( 'api_stock', $save ) && $report['before'] === $after ) ) {
				return;
			}
			$custom = ! in_array( get_class( $report['store'] ), Stock::DEFAULT_STORES, true );
			$observation = $custom ? array( 'reported_after' => $after, 'stock_unavailable' => true ) : array();
			$this->record( $observation + array(
				'owner' => $product, 'selected' => $product->get_id(), 'order_id' => 0, 'item' => 0,
				'delta' => $delta, 'stock_unavailable' => null === $after,
				'reason' => $save['initial'] ? 'baseline' : Reason::PRODUCT_EDIT,
				'detail' => $save['initial'] ? '' : 'set_estimate', 'note' => '',
			) );
		} catch ( \Throwable $error ) {
			// A failed observation does not change the WooCommerce result.
		}
	}

	private static function difference( ?float $before, ?float $after ): ?float {
		return null === $before || null === $after ? null : Quantity::normalize( $after - $before );
	}

	private static function original_stock( WC_Product $product ): ?float {
		return Quantity::exact( self::loaded_prop( $product, 'stock_quantity' ) );
	}

	private static function owns_stock( WC_Product $product ): bool {
		return $product->get_stock_managed_by_id() === $product->get_id() && $product->managing_stock();
	}

	private static function loaded_prop( WC_Product $product, string $key ) {
		// WC_Data::get_data() includes custom metadata and can query the database.
		// Read just the loaded value, before WooCommerce merges its pending changes.
		static $loaded = null;
		$loaded = $loaded ?? \Closure::bind( static fn( WC_Product $object, string $name ) => $object->data[ $name ] ?? null, null, WC_Product::class );
		return $loaded( $product, $key );
	}

	public function item_product( $product, WC_Order_Item_Product $item ) {
		try {
			$trace = self::trace();
			$caller = self::caller( $trace, 'apply_filters' );
			$depth = $caller - 1;
			if ( Access::gate( 'capture' ) && 'get_product' === $trace[ $caller ]['function']
				&& $item === ( $trace[ $caller ]['object'] ?? null ) && isset( self::ORDER_CALLS[ self::call( $trace, $depth ) ] ) ) {
				unset( $this->reports[ $depth ] );
				$this->items[ $depth ] = array(
					'product' => $product, 'selected' => $item->get_variation_id() ?: $item->get_product_id(), 'site' => get_current_blog_id(),
					'id' => $item->get_id(), 'order' => $item->get_order_id(),
				);
			}
		} catch ( \Throwable $error ) {
			// Return the original filter value even when context is unavailable.
		}
		return $product;
	}

	public function item_quantity( $quantity, WC_Order $order, WC_Order_Item_Product $item ) {
		try {
			$trace = self::trace();
			$depth = self::caller( $trace, 'apply_filters' );
			$context = $this->items[ $depth ] ?? array();
			if ( Access::gate( 'capture' ) && 'wc_reduce_stock_levels' === self::call( $trace, $depth )
				&& ( $context['site'] ?? 0 ) === get_current_blog_id()
				&& ( $context['id'] ?? 0 ) === $item->get_id() && $context['order'] === $order->get_id() ) {
				$this->items[ $depth ]['quantity'] = true;
			}
		} catch ( \Throwable $error ) {
			// Return the original filter value even when context is unavailable.
		}
		return $quantity;
	}

	public function reduced( WC_Order_Item_Product $item, array $change, WC_Order $order ): void {
		$this->finish_item( 'wc_reduce_stock_levels', $order, $item->get_id(), $change['product'] ?? null );
	}

	public function restored( WC_Order_Item_Product $item, $new, $old, WC_Order $order ): void {
		$this->finish_item( 'wc_increase_stock_levels', $order, $item->get_id(), null );
	}

	public function refunded( int $selected, $old, $new, WC_Order $order, WC_Product $product ): void {
		$this->finish_item( 'wc_restock_refunded_items', $order, null, $product );
	}

	private function finish_item( string $call, WC_Order $order, ?int $item, ?WC_Product $product ): void {
		try {
			$trace = self::trace();
			$depth = self::caller( $trace );
			if ( $call !== self::call( $trace, $depth ) ) {
				return;
			}
			$report = $this->reports[ $depth ] ?? null;
			unset( $this->reports[ $depth ], $this->items[ $depth ] );
			if ( ! Access::gate( 'capture' ) || ! $report || get_current_blog_id() !== $report['site'] ) {
				return;
			}
			if ( $report['order_id'] !== $order->get_id() ) {
				$report['order_id'] = $report['item'] = 0;
			} elseif ( ( null !== $item && $report['item'] !== $item )
				|| ( $product && $report['selected'] !== $product->get_id() ) ) {
				$report['item'] = 0;
			}
			$this->record( $report );
		} catch ( \Throwable $error ) {
			// A failed observation does not change the WooCommerce result.
		}
	}

	private function record( array $report ): int {
		global $wpdb, $current_user;
		if ( ! Access::gate( 'capture' ) ) {
			return 0;
		}
		$owner = $report['owner'];
		$source = self::source( $report['order_id'] );
		$staff = ( ! empty( $current_user->allcaps['edit_products'] ) || ! empty( $current_user->allcaps['manage_woocommerce'] ) );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return Ledger::append( $report + array(
				'product_id' => $owner->get_id(), 'parent_id' => $owner->get_parent_id(),
				'user_id' => $report['confirmed_user'] ?? ( 'baseline' !== $report['reason'] && $staff && ! in_array( $source, array( 'frontend', 'other' ), true )
					? (int) $current_user->ID : 0 ),
				'source' => $source, 'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			) );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	private static function source( int $order_id ): string {
		if ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX ) {
			return 'frontend';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			foreach ( self::trace() as $frame ) {
				if ( 0 === strpos( $frame['class'] ?? '', 'Automattic\WooCommerce\StoreApi\\' ) ) {
					return 'frontend';
				}
			}
			return 'rest';
		}
		if ( is_admin() ) {
			return 'admin';
		}
		return $order_id ? 'frontend' : 'other';
	}


	public function adjust( WC_Product $product, array $preview ): bool {
		$previous = $this->adjustment;
		$this->adjustment = $preview;
		$api_depth = count( self::trace() ) - 1;
		try {
			$delta = $preview['delta'];
			wc_update_product_stock( $product, abs( $delta ), $delta < 0 ? 'decrease' : 'increase' );
		} catch ( \Throwable $error ) {
			// A WooCommerce failure does not establish whether stock changed.
		} finally {
			$reported = ! empty( $this->adjustment['reported'] );
			unset( $this->calls[ $api_depth ] );
			$this->adjustment = $previous;
		}
		return $reported;
	}
}
