<?php
/**
 * Stock ledger storage.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;
use Tallyquay\Logic\Reason;

defined( 'ABSPATH' ) || exit;

final class Ledger {
	public const PRUNE_BATCH = 5000;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tallyquay_ledger';
	}

	/** Save the stock observation in the insert and return its ledger row ID. */
	public static function append( array $entry ): int {
		global $wpdb;
		$delta = $entry['delta'];
		$baseline = 'baseline' === $entry['reason'];
		$reported = $entry['reported_after'] ?? null;
		// The aggregate yields NULL for missing, duplicate or unsupported stock values.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Observe live WooCommerce stock in the ledger insert itself.
		$written = $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (product_id, parent_id, delta, qty_after, reason, order_id, order_item_id, user_id, source, note, created_gmt, detail, selected_id, observed, reverses_id)
			SELECT %d, %d, NULLIF(%s, ''), observation.qty, %s, %d, %d, %d, %s, %s, %s, %s, %d, observation.qty IS NOT NULL,
				%d
			FROM (
				SELECT COALESCE(CAST(NULLIF(%s, '') AS DECIMAL(14,4)), CASE WHEN COUNT(*) = 1 THEN MAX(CASE
					WHEN meta_value NOT REGEXP '[^0-9+.-]'
						AND meta_value REGEXP '^[+-]?(0*[0-9]{1,10}([.][0-9]{0,4}0*)?|[.][0-9]{1,4}0*)$'
					THEN CAST(meta_value AS DECIMAL(14,4)) END) END) AS qty
				FROM (SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = '_stock' AND %d = 0 ORDER BY meta_id LIMIT 2) AS stock
			) AS observation
			WHERE %d = 0 OR observation.qty IS NOT NULL",
			self::table(), $entry['product_id'], $entry['parent_id'],
			null === $delta ? '' : Quantity::format( $delta ),
			$entry['reason'], $entry['order_id'], $entry['item'], $entry['user_id'], $entry['source'],
			$entry['note'], $entry['created_gmt'], $entry['detail'], $entry['selected'], $entry['reverses_id'] ?? 0,
			null === $reported ? '' : Quantity::format( $reported ),
			$wpdb->postmeta, $entry['product_id'], (int) ! empty( $entry['stock_unavailable'] ), (int) $baseline
		) );
		if ( $baseline && 0 === $written ) {
			return 0;
		}
		if ( 1 !== $written ) {
			throw new \RuntimeException( esc_html( 'ledger_insert_failed' ) );
		}
		return (int) $wpdb->insert_id;
	}

	/** The stored balance of a historical correction may be a bookkeeping value. */
	public static function observed_balance( array $entry ): ?float {
		return empty( $entry['observed'] ) ? null : Quantity::exact( $entry['qty_after'] ?? null );
	}

	public static function entry( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Load the source row for a reversal preview.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'ledger_read_failed' ) );
		}
		return $row;
	}

	public static function reversal_id( int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the persisted reversal link.
		$reversal = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE reverses_id = %d ORDER BY id LIMIT 1', self::table(), $id ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'ledger_read_failed' ) );
		}
		return (int) $reversal;
	}

	public static function latest( int $product_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the last ledger row for this stock owner.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d ORDER BY id DESC LIMIT 1', self::table(), $product_id ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'ledger_read_failed' ) );
		}
		return $row;
	}

	public static function exists(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check for a retained ledger or verify its removal.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', array( $wpdb->esc_like( self::table() ) ) ) );
	}

	public static function available(): bool {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify that the current custom ledger schema is readable.
			$wpdb->get_row( $wpdb->prepare( 'SELECT id, detail, order_item_id, qty_after, observed, selected_id, reverses_id FROM %i LIMIT 1', self::table() ) );
			return '' === $wpdb->last_error;
		} catch ( \Throwable $error ) {
			return false;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public static function recent( int $product_id ): array {
		$entries = array();
		$before = PHP_INT_MAX;
		$batches = 0;
		do {
			$rows = self::recent_batch( $product_id, $before );
			foreach ( $rows as $entry ) {
				$before = (int) $entry['id'];
				if ( Adjustments::can_read_entry( $entry ) ) {
					$entries[] = $entry;
					if ( 20 === count( $entries ) ) {
						return $entries;
					}
				}
			}
		} while ( 20 === count( $rows ) && ++$batches < 5 );
		return $entries;
	}

	private static function recent_batch( int $product_id, int $before ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest custom ledger rows from both product indexes.
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.*
				FROM (
					SELECT * FROM (SELECT * FROM %i WHERE product_id = %d AND id < %d ORDER BY id DESC LIMIT 20) AS direct
					UNION ALL
					SELECT * FROM (SELECT * FROM %i WHERE parent_id = %d AND product_id <> %d AND id < %d ORDER BY id DESC LIMIT 20) AS variants
					UNION ALL
					SELECT * FROM (SELECT * FROM %i WHERE selected_id = %d AND product_id <> %d AND parent_id <> %d AND id < %d ORDER BY id DESC LIMIT 20) AS selected
				) AS l ORDER BY l.id DESC LIMIT 20',
				array( self::table(), $product_id, $before, self::table(), $product_id, $product_id, $before, self::table(), $product_id, $product_id, $product_id, $before )
			),
			ARRAY_A
		);
	}

	private const SUMMARY_LIMIT = 1000;

	public static function movements( string $since ): array {
		$rows = self::summary_rows( $since );
		$limited = count( $rows ) > self::SUMMARY_LIMIT;
		$summary = array( 'total' => 0, 'added' => 0.0, 'removed' => 0.0, 'limited' => $limited );
		foreach ( array_slice( $rows, 0, self::SUMMARY_LIMIT ) as $row ) {
			$delta = (float) $row['delta'];
			if ( 0.0 === $delta || Reason::CORRECTION === $row['reason'] ) {
				continue;
			}
			++$summary['total'];
			$summary['added'] += max( 0.0, $delta );
			$summary['removed'] += max( 0.0, -$delta );
		}
		return $summary;
	}

	private static function summary_rows( string $since ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded slice of the indexed activity window.
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT delta, reason FROM %i
			WHERE created_gmt >= %s ORDER BY created_gmt DESC, id DESC LIMIT %d',
			self::table(), $since, self::SUMMARY_LIMIT + 1
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'ledger_activity_read_failed' ) );
		}
		return $rows;
	}

	public static function prune( string $cutoff ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove expired rows from the custom ledger in bounded batches.
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s ORDER BY created_gmt LIMIT %d', array( self::table(), $cutoff, self::PRUNE_BATCH ) )
		);
		return (int) $deleted;
	}
}
