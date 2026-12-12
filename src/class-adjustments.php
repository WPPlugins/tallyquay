<?php
/**
 * Preview and confirm a single relative WooCommerce stock adjustment.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;
use Tallyquay\Logic\Reason;
use WC_Product;

defined( 'ABSPATH' ) || exit;

final class Adjustments {
	public const DETAILS = array( 'delivery', 'stocktake', 'damaged', 'return', 'other' );
	public const DRAFT_PREFIX = 'tallyquay_draft_'; // Legacy cleanup.
	public const CLAIM_PREFIX = 'tallyquay_confirmed_'; // Legacy cleanup.
	public const TOKEN_PREFIX = 'tallyquay_token_';
	// Earlier confirmation formats can't be dispatched under S.
	public const CONFIRMATION_PREFIX = self::TOKEN_PREFIX . 's6_';
	private Capture $capture;

	public function __construct( Capture $capture ) {
		$this->capture = $capture;
	}

	public static function can_edit( int $id ): bool {
		return Access::gate( 'product', array( 'products' => array( $id ) ) );
	}

	public static function can_read_entry( array $entry ): bool {
		$ids = array_filter( array_map( 'intval', array( $entry['product_id'], $entry['parent_id'] ?? 0, $entry['selected_id'] ?? 0 ) ) );
		foreach ( $ids as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : false;
			if ( $product ) {
				$ids[] = $product->get_stock_managed_by_id();
				$ids[] = $product->get_parent_id();
			}
		}
		return Access::gate( 'product', array( 'products' => array_unique( array_filter( $ids ) ) ) );
	}

	public static function owner( int $id ): WC_Product {
		return self::products( $id )[1];
	}

	public static function products( int $id ): array {
		if ( ! Access::gate( 'product', array( 'products' => array( $id ) ) ) ) {
			throw new \DomainException( esc_html( 'forbidden' ) );
		}
		Stock::require_live( 'invalid_product' );
		$type = Stock::unsupported_type( $id );
		if ( null !== $type ) {
			throw new \DomainException( esc_html( '' === $type ? 'product_type_unknown' : 'invalid_product' ) );
		}
		$product = wc_get_product( $id );
		if ( ! $product || $id !== $product->get_id() || ! Stock::adjustment_class( $product ) || in_array( get_post_status( $id ), array( false, 'auto-draft', 'trash' ), true ) ) {
			throw new \DomainException( esc_html( 'invalid_product' ) );
		}
		$parent = $product->get_parent_id();
		$owner_id = $product->get_stock_managed_by_id();
		if ( ! Stock::adjustment_owner( $product, $owner_id ) ) {
			throw new \DomainException( esc_html( 'invalid_product' ) );
		}
		$ids = $parent ? array( $id, $owner_id, $parent ) : array( $id, $owner_id );
		if ( ! Access::gate( 'product', array( 'products' => array_unique( $ids ) ) ) ) {
			throw new \DomainException( esc_html( 'forbidden' ) );
		}
		$owner = $owner_id === $id ? $product : wc_get_product( $owner_id );
		if ( ! $owner || $owner_id !== $owner->get_id() || ! Stock::adjustment_class( $owner ) || ( $parent && 'trash' === get_post_status( $parent ) ) ) {
			throw new \DomainException( esc_html( 'invalid_product' ) );
		}
		if ( ! $product->managing_stock() || ! $owner->managing_stock() ) {
			throw new \DomainException( esc_html( 'invalid_product' ) );
		}
		return array( $product, $owner );
	}

	private static function verified_current( WC_Product $owner ): float {
		Stock::require_live( 'invalid_product' );
		// A concurrent sale may land between the SQL read and an earlier object load, so compare
		// against a freshly loaded owner and retry once before calling it a read mismatch.
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$current = Stock::require_current( $owner->get_id() );
			clean_post_cache( $owner->get_id() ); // Also drops WooCommerce's product instance cache.
			$fresh = wc_get_product( $owner->get_id() );
			$reported = $fresh ? $fresh->get_stock_quantity() : null;
			$quantity = null === $reported ? null : Quantity::exact( wc_stock_amount( $reported ) );
			if ( null !== $quantity && Quantity::format( $current ) === Quantity::format( $quantity ) ) {
				return $current;
			}
		}
		throw new \DomainException( esc_html( 'stock_read_mismatch' ) );
	}

	public static function preview( int $id, string $kind, array $input ): array {
		if ( ! in_array( $kind, array( 'manual', 'reverse' ), true ) ) {
			throw new \DomainException( esc_html( 'invalid_fields' ) );
		}
		list( $product, $owner ) = self::products( $id );
		$reverses = 0;
		$prior_reversal = 0;
		if ( 'reverse' === $kind ) {
			$reverses = History::id( $input, 'entry' );
			$entry = Ledger::entry( $reverses );
			if ( ! $entry || $id !== (int) $entry['product_id'] || ! self::can_reverse( $entry ) ) {
				throw new \DomainException( esc_html( 'invalid_fields' ) );
			}
			if ( $owner->get_id() !== (int) $entry['product_id'] ) {
				throw new \DomainException( esc_html( 'reverse_stock_changed' ) );
			}
		}
		$current = self::verified_current( $owner );
		if ( 'reverse' === $kind ) {
			$delta = -(float) $entry['delta'];
			$next = Quantity::normalize( $current + $delta );
			$detail = 'correction';
			/* translators: %d is the ID of the original stock adjustment. */
			$note = sprintf( __( 'Reverses entry #%d', 'tallyquay' ), $reverses );
			$prior_reversal = Ledger::reversal_id( $reverses );
		} else {
			$operation = History::field( $input, 'operation' );
			$detail = History::field( $input, 'reason' );
			$quantity = Quantity::parse( History::field( $input, 'quantity' ) );
			if ( ! in_array( $detail, self::DETAILS, true ) || ! in_array( $operation, array( 'increase', 'decrease', 'set' ), true ) ) {
				throw new \DomainException( esc_html( 'invalid_fields' ) );
			}
			if ( null === $quantity || ( 'set' !== $operation && $quantity < 0 ) ) {
				throw new \DomainException( esc_html( 'quantity_range' ) );
			}
			$next = 'set' === $operation ? $quantity : Quantity::normalize( $current + ( 'decrease' === $operation ? -$quantity : $quantity ) );
			$delta = null === $next ? null : Quantity::normalize( $next - $current );
			$note = wp_html_excerpt( History::field( $input, 'note' ), 255 );
		}
		if ( null === $next || null === $delta ) {
			throw new \DomainException( esc_html( 'quantity_range' ) );
		}
		self::require_representable_delta( $delta );
		return array(
			'site' => get_current_blog_id(), 'user' => get_current_user_id(), 'requested' => $id,
			'route' => self::route( $product, $owner ),
			'product_name' => $product->get_name(), 'owner_name' => $owner->get_name(),
			'expires' => current_time( 'timestamp', true ) + 10 * MINUTE_IN_SECONDS,
			'before' => $current, 'after' => $next, 'delta' => $delta, 'detail' => $detail,
			'note' => $note, 'reverses_id' => $reverses, 'prior_reversal' => $prior_reversal,
		);
	}

	private static function route( WC_Product $product, WC_Product $owner ): array {
		return array(
			'owner' => $owner->get_id(), 'parent' => $product->get_parent_id(),
			'product_class' => get_class( $product ), 'owner_class' => get_class( $owner ),
		);
	}

	public static function require_representable_delta( float $delta ): void {
		$magnitude = Quantity::exact( abs( $delta ) );
		$normalized = null === $magnitude ? null : Quantity::exact( wc_stock_amount( $magnitude ) );
		if ( null === $normalized || 0.0 === $magnitude || Quantity::format( $magnitude ) !== Quantity::format( $normalized ) ) {
			$code = 0.0 === (float) wc_stock_amount( 0.5 ) ? 'stock_precision_whole' : 'stock_precision';
			throw new \DomainException( esc_html( $code ) );
		}
	}

	public static function can_reverse( array $entry ): bool {
		$delta = Quantity::exact( $entry['delta'] ?? null );
		return Reason::MANUAL === $entry['reason'] && null !== $delta && 0.0 !== $delta && self::can_read_entry( $entry );
	}

	public static function issue( array $preview ): string {
		$token = str_replace( '-', '', wp_generate_uuid4() );
		if ( ! add_option( self::CONFIRMATION_PREFIX . $token, $preview, '', false ) ) {
			throw new \RuntimeException( esc_html( 'token_issue_failed' ) );
		}
		return $token;
	}

	public function confirm( int $id, string $token ): bool {
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			throw new \DomainException( esc_html( 'expired' ) );
		}
		$key = self::CONFIRMATION_PREFIX . $token;
		global $wpdb;
		// Read from the database even when this worker has cached a miss.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read an immutable one-time confirmation.
		$value = $wpdb->get_var( $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $key
		) );
		$saved = null === $value ? null : maybe_unserialize( $value );
		if ( ! is_array( $saved ) || $saved['site'] !== get_current_blog_id() || $saved['user'] !== get_current_user_id()
			|| $saved['requested'] !== $id || $saved['expires'] <= current_time( 'timestamp', true ) ) {
			throw new \DomainException( esc_html( 'expired' ) );
		}
		clean_post_cache( $id );
		foreach ( array_unique( array( wp_get_post_parent_id( $id ), $saved['route']['owner'] ) ) as $related ) {
			if ( $related && $id !== $related ) {
				clean_post_cache( $related );
			}
		}
		try {
			list( $product, $owner ) = self::products( $id );
		} catch ( \DomainException $error ) {
			if ( in_array( $error->getMessage(), array( 'invalid_product', 'product_type_unknown' ), true ) ) {
				throw new \DomainException( esc_html( 'stock_route_changed' ) );
			}
			throw $error;
		}
		if ( $saved['route'] !== self::route( $product, $owner ) ) {
			throw new \DomainException( esc_html( 'stock_route_changed' ) );
		}
		self::verified_current( $owner );
		self::require_representable_delta( $saved['delta'] );
		if ( $saved['site'] !== get_current_blog_id() || $saved['user'] !== get_current_user_id()
			|| $saved['expires'] <= current_time( 'timestamp', true ) || 1 !== self::delete_token( $key ) ) {
			throw new \DomainException( esc_html( 'expired' ) );
		}
		return $this->capture->adjust( $product, $saved );
	}

	/** @return int|false */
	private static function delete_token( string $key ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the request that deletes the row can dispatch it.
			$deleted = $wpdb->query( $wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $key
			) );
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			return $deleted;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public static function prune_tokens( ?int $until = null ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find current and earlier confirmation options during maintenance.
		$keys = $wpdb->get_col( $wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s',
			$wpdb->options, $wpdb->esc_like( self::TOKEN_PREFIX ) . '%'
		) );
		if ( $wpdb->last_error ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( null !== $until && 0 === strpos( $key, self::CONFIRMATION_PREFIX ) && ( get_option( $key )['expires'] ?? 0 ) > $until ) {
				continue;
			}
			if ( false === self::delete_token( $key ) ) {
				return false;
			}
		}
		return true;
	}
}
