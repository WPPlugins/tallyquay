<?php
/**
 * Compact inventory snapshots for the overview and CSV.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Reorder;

defined( 'ABSPATH' ) || exit;

final class Catalog {
	public const PAGE_SIZE = 25;
	public const BATCH_SIZE = 250;
	private const OVERVIEW_BATCHES = 4;
	public const SNAPSHOT = 'tallyquay_overview_snapshot'; // Legacy transient cleanup.

	public static function overview( int $page, bool $reorder_only = true, string $search = '', int $after = 0, bool $history_available = true ): array {
		$now       = time();
		$settings  = Settings::get();
		$threshold = Settings::low_threshold( $settings );
		$estimate = $job = $sales = null;
		$limited = false;
		$stock_available = true;
		try {
			self::require_inventory_storage();
			$estimate = Order_Sales::estimate( $now );
			$job = Order_Sales::status( $now );
			$sales = $estimate['sales'] ?? null;
			$limited = 'limited' === ( $estimate['status'] ?? '' );
			$snapshot = self::snapshot( $settings, $threshold, $sales, $after, $limited );
		} catch ( \DomainException $error ) {
			if ( 'unsupported_stock_store' !== $error->getMessage() ) {
				throw $error;
			}
			$stock_available = false;
			$snapshot = array( 'low' => null, 'out' => null, 'rows' => array(), 'next' => 0, 'before' => $after );
		}
		$managed = count( $snapshot['rows'] );
		$rows = $reorder_only || '' !== $search
			? array_values( array_filter( $snapshot['rows'], static fn( array $row ): bool => self::matches( $row, $reorder_only, $search ) ) )
			: $snapshot['rows'];
		$total = count( $rows );
		$total_pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		$page = min( $page, $total_pages );
		$movements = null;
		if ( $history_available ) {
			try {
				$movements = Ledger::movements( gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ) );
			} catch ( \Throwable $error ) {
				// An unavailable movement summary does not affect the forecast.
			}
		}
		return array(
			'stock_available' => $stock_available,
			'low'         => $snapshot['low'],
			'out'         => $snapshot['out'],
			'movements'   => $movements,
			'next'        => $snapshot['next'],
			'before'      => $snapshot['before'],
			'limited'     => $limited,
			'cutoff'      => $estimate['cutoff'] ?? null,
			'refreshing'  => null !== $estimate && 'pending' === $job,
			'sales_paused' => Order_Sales::PAUSED === $job,
			'order_limited' => Order_Sales::ORDER_LIMITED === $job,
			'sales_error' => 'failed' === $job,
			'pending'     => $managed && null === $sales && Order_Sales::ORDER_LIMITED !== $job,
			'managed'     => $managed,
			'items'       => array_slice( $rows, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE ),
			'total'       => $total,
			'page'        => $page,
			'total_pages' => $total_pages,
			'settings'    => $settings,
		);
	}

	private static function snapshot( array $settings, float $threshold, ?array $sales, int $after, bool $limited ): array {
		$low  = 0;
		$out  = 0;
		$rows = array();

		$next = $after;
		$before = $after;
		for ( $i = 0; $i < self::OVERVIEW_BATCHES; ++$i ) {
			$batch = self::inventory( $next, self::BATCH_SIZE );
			foreach ( $batch['rows'] as $item ) {
				$row = self::forecast( $item, $settings, $threshold, $sales, $limited );
				$stock = $row['stock'];
				if ( null !== $stock && $stock <= 0 ) {
					$out += (int) $item['count_as_out'];
				} elseif ( null !== $stock && $stock <= $threshold ) {
					++$low;
				}
				$rows[] = $row;
			}
			$next = $batch['next'];
			$before = $batch['before'];
			if ( 0 === $next ) {
				break;
			}
		}

		usort( $rows, array( self::class, 'priority' ) );
		return compact( 'low', 'out', 'rows', 'next', 'before' );
	}

	public static function priority( array $left, array $right ): int {
		$left_days  = $left['days_left'] ?? INF;
		$right_days = $right['days_left'] ?? INF;
		return ( $left_days <=> $right_days )
			?: ( $right['recommended'] <=> $left['recommended'] )
			?: ( $left['stock'] <=> $right['stock'] )
			?: ( $left['id'] <=> $right['id'] );
	}

	public static function matches( array $item, bool $reorder_only, string $search ): bool {
		if ( $reorder_only && 'out' !== $item['status'] && ( $item['recommended'] ?? 0 ) <= 0 ) {
			return false;
		}
		if ( '' === $search ) {
			return true;
		}
		$pattern = '/' . preg_quote( $search, '/' ) . '/iu';
		return 1 === preg_match( $pattern, $item['title'] ) || 1 === preg_match( $pattern, $item['sku'] );
	}

	public static function forecast( array $item, array $settings, float $threshold, ?array $sales, bool $limited = false ): array {
		$id = (int) $item['product_id'];
		$row = array( 'id' => $id, 'title' => $item['post_title'], 'sku' => (string) $item['sku'] );
		if ( isset( $item['unsupported_type'] ) ) {
			return $row + array(
				'status' => 'unsupported_type',
				'unsupported_type' => $item['unsupported_type'],
				'stock' => null, 'sold' => null, 'velocity' => null, 'days_left' => null, 'recommended' => null,
			);
		}
		$mismatch = false;
		$stock = Stock::live_quantity( $item['stock_quantity'], $mismatch );
		$units = null !== $sales && array_key_exists( $id, $sales ) ? $sales[ $id ] : ( null === $sales || $limited ? null : 0.0 );
		$sold  = null === $units ? null : max( 0.0, (float) $units );
		$forecast = null === $sold || null === $stock
			? array( 'velocity' => null, 'days_left' => null, 'recommended' => null )
			: Reorder::calculate( $stock, $sold, (int) $settings['lead_days'], (int) $settings['buffer_days'] );
		if ( null !== $stock && $stock <= 0 && null !== $sold ) {
			$forecast['days_left'] = 0.0;
		}
		$needed = ( $forecast['recommended'] ?? 0 ) > 0;
		$status = $mismatch ? 'stock_amount_mismatch' : 'unknown';
		if ( null !== $stock ) {
			$status = $stock <= 0 || ( $stock <= $threshold && $needed )
				? 'out' : ( $stock <= $threshold || $needed ? 'low' : ( null === $sold ? ( $limited ? 'unknown' : 'info' ) : 'ok' ) );
		}
		return $forecast + $row + array(
			'stock' => $stock,
			'sold' => $sold,
			'status' => $status,
		);
	}

	/** Scan raw post IDs after $after and through $before so sparse catalogs are bounded. */
	private static function require_inventory_storage(): void {
		if ( ! Stock::woocommerce_active() ) {
			throw new \DomainException( esc_html( 'stock_disabled' ) );
		}
		if ( ! Stock::standard_storage() ) {
			throw new \DomainException( esc_html( 'unsupported_stock_store' ) );
		}
	}

	public static function inventory( int $after, int $size, int $before = PHP_INT_MAX ): array {
		self::require_inventory_storage();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the WooCommerce lookup and taxonomy data in bounded catalog batches.
		$batch = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT scan.ID AS scan_id, p.ID AS product_id, p.post_title, l.sku,
				CAST(LOWER((SELECT m.meta_value FROM %i AS m WHERE m.post_id = p.ID AND m.meta_key = '_manage_stock'
					ORDER BY m.meta_id LIMIT 1)) AS BINARY) IN ('yes', 'true', '1') AS manages_stock,
				(SELECT IF(COUNT(*) = 1, MIN(stock.meta_value), NULL) FROM %i AS stock
					WHERE stock.post_id = p.ID AND stock.meta_key = '_stock') AS stock_quantity,
				CASE WHEN COALESCE(l.stock_status, '') <> 'onbackorder'
					AND NOT EXISTS (SELECT 1 FROM %i AS backorders WHERE backorders.post_id = p.ID
						AND backorders.meta_key = '_backorders' AND backorders.meta_value IN ('yes', 'notify'))
					AND 2 <> (SELECT COUNT(DISTINCT t.slug) FROM %i AS rel
						JOIN %i AS tax ON tax.term_taxonomy_id = rel.term_taxonomy_id AND tax.taxonomy = 'product_visibility'
						JOIN %i AS t ON t.term_id = tax.term_id AND t.slug IN ('exclude-from-catalog', 'exclude-from-search')
						WHERE rel.object_id = COALESCE(parent.ID, p.ID))
					THEN 1 ELSE 0 END AS count_as_out
				FROM (SELECT ID FROM %i FORCE INDEX (PRIMARY) WHERE ID > %d AND ID <= %d ORDER BY ID LIMIT %d) AS scan
				LEFT JOIN (%i AS p LEFT JOIN %i AS parent ON parent.ID = p.post_parent AND p.post_type = 'product_variation')
					ON p.ID = scan.ID AND p.post_type IN ('product', 'product_variation')
					AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit', 'importing')
					AND (p.post_type = 'product' OR parent.post_status NOT IN ('trash', 'auto-draft', 'importing'))
				LEFT JOIN %i AS l ON l.product_id = p.ID
				ORDER BY scan.ID",
				$wpdb->postmeta, $wpdb->postmeta,
				$wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms,
				$wpdb->posts, $after, $before, $size + 1, $wpdb->posts, $wpdb->posts, $wpdb->prefix . 'wc_product_meta_lookup'
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'inventory_read_failed' ) );
		}
		$more = count( $batch ) > $size;
		$batch = array_slice( $batch, 0, $size );
		$last = (int) ( end( $batch )['scan_id'] ?? $after );
		$unsupported = $batch ? Stock::unsupported_types( $after, $last ) : array();
		$rows = array();
		foreach ( $batch as $row ) {
			$type = $unsupported[ $row['product_id'] ]['unsupported_type'] ?? null;
			if ( null !== $type || $row['manages_stock'] ) {
				$row['unsupported_type'] = $type;
				$rows[] = $row;
			}
		}
		return array(
			'rows' => $rows,
			'next' => $more ? $last : 0,
			'before' => $last,
		);
	}
}
