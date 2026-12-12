<?php
/**
 * Compare current stock metadata with the last ledger observation.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;

defined( 'ABSPATH' ) || exit;

final class Consistency {
	public const PAGE_SIZE = 30;
	private const SCAN_SIZE = 200;

	public static function rows( int $after ): array {
		return self::page( $after )['rows'];
	}

	public static function page( int $after ): array {
		Stock::require_live();
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bound the primary-key scan before looking for relevant stock owners.
			$ids = $wpdb->get_col( $wpdb->prepare(
				'SELECT ID FROM %i FORCE INDEX (PRIMARY) WHERE ID > %d ORDER BY ID LIMIT %d',
				$wpdb->posts, $after, self::SCAN_SIZE + 1
			) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( 'drift_range_read_failed' ) );
			}
			if ( ! $ids ) {
				return array( 'rows' => array(), 'next' => 0, 'end' => $after );
			}
			$more = count( $ids ) > self::SCAN_SIZE;
			$end = (int) $ids[ min( self::SCAN_SIZE, count( $ids ) ) - 1 ];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare live stock with the ledger in the bounded range without modifying it.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT p.ID AS product_id, p.post_title, last.id AS ledger_id, last.qty_after, last.observed,
					(p.post_type = 'product' OR parent.ID IS NOT NULL) AS owner_available,
					(SELECT COUNT(*) FROM %i AS stock WHERE stock.post_id = p.ID AND stock.meta_key = '_stock') AS stock_rows,
					(SELECT stock.meta_value FROM %i AS stock WHERE stock.post_id = p.ID AND stock.meta_key = '_stock'
						ORDER BY stock.meta_id LIMIT 1) AS actual
				FROM %i AS p FORCE INDEX (PRIMARY)
				LEFT JOIN %i AS parent ON p.post_type = 'product_variation' AND parent.ID = p.post_parent AND parent.post_type = 'product'
				JOIN %i AS last ON last.id = (SELECT l.id FROM %i AS l WHERE l.product_id = p.ID ORDER BY l.id DESC LIMIT 1)
				WHERE p.ID > %d AND p.ID <= %d AND p.post_type IN ('product', 'product_variation')
				AND p.post_status NOT IN ('trash', 'auto-draft', 'importing')
				AND CAST(LOWER((SELECT manage.meta_value FROM %i AS manage WHERE manage.post_id = p.ID
					AND manage.meta_key = '_manage_stock' ORDER BY manage.meta_id LIMIT 1)) AS BINARY) IN ('yes', 'true', '1')
				ORDER BY p.ID",
				$wpdb->postmeta, $wpdb->postmeta, $wpdb->posts, $wpdb->posts,
				Ledger::table(), Ledger::table(), $after, $end, $wpdb->postmeta
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( 'drift_read_failed' ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		$issues = array();
		$unsupported = Stock::unsupported_types( $after, $end );
		foreach ( $unsupported as $id => $row ) {
			if ( ! in_array( $row['post_status'], array( 'trash', 'auto-draft', 'importing' ), true ) ) {
				$issues[ $id ] = $row + array( 'issue' => 'unsupported_type', 'qty_after' => null, 'actual' => null, 'diff' => null );
			}
		}
		foreach ( $rows as $row ) {
			$id = (int) $row['product_id'];
			if ( isset( $unsupported[ $id ] ) ) {
				continue;
			}
			$recorded = Ledger::observed_balance( $row );
			if ( ! $row['owner_available'] ) {
				$row['issue'] = 'unavailable';
				$row['qty_after'] = $recorded;
				$row['actual'] = $row['diff'] = null;
				$issues[ $id ] = $row;
				continue;
			}
			$count = (int) $row['stock_rows'];
			$mismatch = false;
			$actual = 1 === $count ? Stock::live_quantity( $row['actual'], $mismatch ) : null;
			$row['diff'] = null === $recorded || null === $actual ? null : Quantity::normalize( $actual - $recorded );
			if ( 0 === $count ) {
				$row['issue'] = 'missing';
			} elseif ( $count > 1 ) {
				$row['issue'] = 'duplicate';
			} elseif ( $mismatch ) {
				$row['issue'] = 'stock_amount_mismatch';
			} elseif ( null === $actual ) {
				$row['issue'] = '' === $row['actual'] || null === $row['actual'] ? 'unavailable' : 'invalid';
			} elseif ( null === $recorded ) {
				$row['issue'] = 'observation';
			} elseif ( $recorded !== $actual ) {
				$row['issue'] = 'difference';
			} else {
				continue;
			}
			$row['actual'] = 1 === $count ? $actual : null;
			$row['qty_after'] = $recorded;
			$issues[ $id ] = $row;
		}
		ksort( $issues, SORT_NUMERIC );
		return array( 'rows' => array_values( $issues ), 'next' => $more ? $end : 0, 'end' => $end );
	}
}
