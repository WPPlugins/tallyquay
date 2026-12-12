<?php
/**
 * Read live WooCommerce stock.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;

defined( 'ABSPATH' ) || exit;

final class Stock {
	public const DEFAULT_STORES = array(
		'product' => 'WC_Product_Data_Store_CPT',
		'product-grouped' => 'WC_Product_Grouped_Data_Store_CPT',
		'product-variable' => 'WC_Product_Variable_Data_Store_CPT',
		'product-variation' => 'WC_Product_Variation_Data_Store_CPT',
	);
	private const CORE_STORE_FILTERS = array(
		'Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsController' => 'register_data_stores',
		'Automattic\WooCommerce\Internal\StockNotifications\StockNotifications' => 'register_data_stores',
	);

	public static function woocommerce_active(): bool {
		$plugin = defined( 'WC_PLUGIN_FILE' ) ? plugin_basename( WC_PLUGIN_FILE ) : 'woocommerce/woocommerce.php';
		return function_exists( 'wc_get_product' )
			&& ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '9.1', '>=' ) )
			&& ( in_array( $plugin, (array) get_option( 'active_plugins', array() ), true )
				|| ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )[ $plugin ] ) ) );
	}

	public static function live_enabled(): bool {
		return self::woocommerce_active() && class_exists( '\WC_Data_Store' ) && 'yes' === get_option( 'woocommerce_manage_stock' );
	}

	public static function standard_storage(): bool {
		if ( ! class_exists( '\WC_Data_Store' ) || ! self::standard_hooks() ) {
			return false;
		}
		try {
			foreach ( self::DEFAULT_STORES as $store => $class ) {
				if ( $class !== \WC_Data_Store::load( $store )->get_current_class_name() ) {
					return false;
				}
			}
			return self::standard_hooks();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Find unsupported types within a bounded post ID range. Variations use their parent's terms. */
	public static function unsupported_types( int $after, int $end ): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live type relationships for the current batch without loading products.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT STRAIGHT_JOIN p.ID AS product_id, p.post_title, p.post_status, t.slug, t.name
				FROM %i AS p FORCE INDEX (PRIMARY)
				JOIN %i AS tr ON tr.object_id = IF(p.post_type = 'product_variation', p.post_parent, p.ID)
				JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				JOIN %i AS t ON t.term_id = tt.term_id
				WHERE p.ID > %d AND p.ID <= %d AND p.post_type IN ('product', 'product_variation')",
				$wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'product_type',
				$wpdb->terms, $after, $end
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( 'product_type_read_failed' ) );
			}
			$seen = array();
			$unsupported = array();
			foreach ( $rows as $row ) {
				$id = $row['product_id'];
				$slug = $row['slug'];
				// An empty type indicates conflicting term data rather than a named custom type.
				$type = isset( $seen[ $id ] ) || sanitize_title( $row['name'] ) !== $slug ? '' : $slug;
				$seen[ $id ] = true;
				if ( ! in_array( $type, array( 'simple', 'variable', 'grouped', 'external' ), true ) ) {
					$unsupported[ $id ] = array(
						'product_id' => $id, 'post_title' => $row['post_title'],
						'post_status' => $row['post_status'], 'unsupported_type' => $type,
					);
				}
			}
			ksort( $unsupported, SORT_NUMERIC );
			return $unsupported;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public static function unsupported_type( int $id ): ?string {
		return $id > 0 ? ( self::unsupported_types( $id - 1, $id )[ $id ]['unsupported_type'] ?? null ) : null;
	}

	public static function adjustment_class( \WC_Product $product ): bool {
		return in_array( get_class( $product ), array( 'WC_Product_Simple', 'WC_Product_Variable', 'WC_Product_Variation' ), true );
	}

	public static function adjustment_owner( \WC_Product $product, int $owner_id ): bool {
		return $owner_id === $product->get_id()
			|| ( 'WC_Product_Variation' === get_class( $product ) && $owner_id > 0 && $owner_id === $product->get_parent_id() );
	}

	private static function standard_hooks(): bool {
		global $wp_filter;
		foreach ( $wp_filter ?? array() as $hook => $registered ) {
			if ( 'woocommerce_data_stores' !== $hook
				&& 'woocommerce_product_class' !== $hook
				&& 'woocommerce_product_type_query' !== $hook
				&& 'woocommerce_stock_amount' !== $hook
				&& 'woocommerce_get_stock_quantity' !== $hook
				&& ! preg_match( '/^woocommerce_product(?:[-_].+)?_data_store$/D', $hook )
				&& ! preg_match( '/^woocommerce_product(?:_variation)?_get_(?:manage_stock|stock_quantity|stock_status)$/D', $hook ) ) {
				continue;
			}
			foreach ( $registered->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $registration ) {
					$callback = $registration['function'];
					if ( ! self::core_filter( $hook, $priority, $callback ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	private static function core_filter( string $hook, int $priority, $callback ): bool {
		if ( 'woocommerce_stock_amount' === $hook ) {
			return in_array( $callback, array( 'intval', 'floatval' ), true );
		}
		if ( ! is_array( $callback ) || count( $callback ) !== 2 || ! isset( $callback[0], $callback[1] ) ) {
			return false;
		}
		if ( 'woocommerce_data_stores' === $hook && 10 === $priority ) {
			if ( array( 'Automattic\WooCommerce\Admin\API\Init', 'add_data_stores' ) === $callback ) {
				return true;
			}
			return is_object( $callback[0] ) && ( self::CORE_STORE_FILTERS[ get_class( $callback[0] ) ] ?? null ) === $callback[1];
		}
		// WooCommerce forwards this getter to the legacy filter, checked separately above.
		return 'woocommerce_product_get_stock_quantity' === $hook && -1000 === $priority
			&& is_object( $callback[0] ) && 'WC_Deprecated_Filter_Hooks' === get_class( $callback[0] )
			&& 'maybe_handle_deprecated_hook' === $callback[1];
	}

	public static function require_live( string $disabled = 'stock_disabled' ): void {
		if ( ! self::woocommerce_active() ) {
			throw new \DomainException( esc_html( $disabled ) ); // Internal error code; callers map it to a translated notice.
		}
		$managing_stock = 'yes' === get_option( 'woocommerce_manage_stock' );
		if ( ! self::standard_storage() ) {
			throw new \DomainException( esc_html( 'unsupported_stock_store' ) );
		}
		if ( ! $managing_stock ) {
			throw new \DomainException( esc_html( $disabled ) ); // Internal error code; callers map it to a translated notice.
		}
	}

	public static function storage_notice(): string {
		return __( 'Tallyquay could not verify standard product storage and stock filters. Stock values, Drift and adjustments are off on this site.', 'tallyquay' );
	}

	public static function unsupported_type_notice( string $type ): string {
		if ( '' === $type ) {
			return __( 'Not available (product type could not be determined)', 'tallyquay' );
		}
		/* translators: %s: product type slug. */
		return sprintf( __( 'Not available (product type %s is not supported)', 'tallyquay' ), $type );
	}

	public static function mismatch_notice(): string {
		return __( 'Not available (stored stock differs from what WooCommerce reads)', 'tallyquay' );
	}

	/** Read a raw SQL stock value without loading a product or rounding the stored decimal. */
	public static function live_quantity( $raw, bool &$mismatch ): ?float {
		$mismatch = false;
		if ( ! preg_match( '/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/D', (string) $raw, $parts ) || ! is_numeric( $raw ) ) {
			return null;
		}
		$stock = Quantity::exact( wc_stock_amount( $raw ) );
		if ( null === $stock ) {
			return null;
		}
		$integer = ltrim( $parts[2], '0' ) ?: '0';
		$fraction = rtrim( $parts[3] ?? '', '0' );
		$sign = '-' === $parts[1] && ( '0' !== $integer || '' !== $fraction ) ? '-' : '';
		$stored = $sign . $integer . ( '' === $fraction ? '' : '.' . $fraction );
		$mismatch = $stored !== Quantity::format( $stock );
		return $mismatch ? null : $stock;
	}

	public static function current( int $id ): ?float {
		self::require_live( 'invalid_product' );
		return self::read_current( $id, false );
	}

	private static function raw_current( int $id ): ?string {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live metadata and detect duplicate stock rows.
			$rows = $wpdb->get_col( $wpdb->prepare(
				"SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = '_stock' ORDER BY meta_id LIMIT 2",
				$wpdb->postmeta, $id
			) );
			if ( $wpdb->last_error ) {
				throw new \DomainException( esc_html( 'stock_unavailable' ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
		return 1 === count( $rows ) ? (string) $rows[0] : null;
	}

	private static function read_current( int $id, bool $reject_mismatch ): ?float {
		$raw = self::raw_current( $id );
		if ( null === $raw ) {
			return null;
		}
		$mismatch = false;
		$stock = self::live_quantity( $raw, $mismatch );
		if ( $mismatch && $reject_mismatch ) {
			throw new \DomainException( esc_html( 'stock_amount_mismatch' ) );
		}
		return $stock;
	}

	public static function require_current( int $id ): float {
		$stock = self::read_current( $id, true );
		if ( null === $stock ) {
			throw new \DomainException( esc_html( 'stock_unavailable' ) );
		}
		return $stock;
	}
}
