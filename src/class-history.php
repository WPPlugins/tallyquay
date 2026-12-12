<?php
/**
 * Filtered, paginated reads from the stock ledger.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;
use Tallyquay\Logic\Reason;

defined( 'ABSPATH' ) || exit;

final class History {
	public const FILTER_FIELDS = array( 'product_id', 'user_id', 'reason', 'from', 'to', 's', 'orderby', 'order' );

	public static function reason( array $row ): string {
		// Older starting balances have zero delta and no stock-call detail.
		if ( null !== $row['delta'] && 0.0 === (float) $row['delta'] && ! in_array( $row['detail'] ?? '', array( Capture::ZERO_STOCK_CALL, 'set_estimate' ), true ) && empty( $row['selected_id'] ) ) {
			return 'baseline';
		}
		return $row['reason'];
	}

	private const SCAN_LIMIT = 500;
	private const ID_BATCH = 25;
	private const SORT_INDEXES = array(
		'id' => 'PRIMARY', 'created_gmt' => 'created_gmt', 'product_id' => 'product_id_id',
		'delta' => 'delta_id', 'qty_after' => 'qty_after_id', 'reason' => 'reason_id',
	);

	public static function filters( array $input ): array {
		$filters = array(
			'product_id' => self::id( $input, 'product_id' ),
			'user_id'    => self::id( $input, 'user_id' ),
			'reason'     => sanitize_key( self::field( $input, 'reason' ) ),
			'from'       => self::valid_date( self::field( $input, 'from' ) ),
			'to'         => self::valid_date( self::field( $input, 'to' ) ),
			's'          => wp_html_excerpt( self::field( $input, 's' ), 150 ),
			'orderby'    => sanitize_key( self::field( $input, 'orderby' ) ),
			'order'      => strtolower( self::field( $input, 'order' ) ),
		);

		if ( ! in_array( $filters['reason'], Reason::ALL, true ) && 'baseline' !== $filters['reason'] ) {
			$filters['reason'] = '';
		}
		if ( ! isset( self::SORT_INDEXES[ $filters['orderby'] ] ) ) {
			$filters['orderby'] = 'created_gmt';
		}
		$filters['order'] = 'asc' === $filters['order'] ? 'asc' : 'desc';

		return $filters;
	}

	public static function field( array $input, string $key ): string {
		return isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? sanitize_text_field( wp_unslash( $input[ $key ] ) ) : '';
	}

	/** Read allowlisted query values in the form expected by field() and filters(). */
	public static function query_fields( array $keys ): array {
		$input = array();
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Callers verify action nonces or use the fields for read-only notices.
			$input[ $key ] = wp_slash( self::field( $_GET, $key ) );
		}
		return $input;
	}

	public static function id( array $input, string $key ): int {
		$value = ltrim( self::field( $input, $key ), '0' );
		return ctype_digit( $value ) && (string) (int) $value === $value ? (int) $value : 0;
	}

	public static function cursor_value( array $row, string $column ): string {
		return null === ( $row[ $column ] ?? null ) ? 'null' : (string) $row[ $column ];
	}

	public static function cursor( array $filters, int $id, string $value ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		$column = $filters['orderby'];
		if ( 'created_gmt' === $column ) {
			if ( ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value ) ) {
				return null;
			}
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value );
			if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
				return null;
			}
		} elseif ( in_array( $column, array( 'delta', 'qty_after' ), true ) ) {
			if ( 'null' === $value ) {
				return array( $column => null, 'id' => $id );
			}
			$decimal = Quantity::parse( $value );
			if ( null === $decimal ) {
				return null;
			}
			$value = Quantity::format( $decimal );
		} elseif ( 'product_id' === $column && ! self::id( array( 'value' => $value ), 'value' ) ) {
			return null;
		}
		if ( 'reason' === $column && ! preg_match( '/^[a-z0-9_]{1,24}$/D', $value ) ) {
			return null;
		}
		return array( $column => $value, 'id' => $id );
	}

	public static function query_args( array $filters ): array {
		$args = array();
		foreach ( $filters as $key => $value ) {
			if ( '' !== $value && 0 !== $value ) {
				$args[ $key ] = rawurlencode( (string) $value );
			}
		}
		return $args;
	}

	private static function valid_date( string $value ): string {
		if ( ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value ) ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $value === $date->format( 'Y-m-d' ) ? $value : '';
	}

	public static function reversed_dates( array $filters ): bool {
		return '' !== $filters['from'] && '' !== $filters['to'] && $filters['from'] > $filters['to'];
	}

	private static function utc_boundary( string $date, bool $next_day = false ): string {
		$boundary = new \DateTimeImmutable( $date, wp_timezone() );
		if ( $next_day ) {
			$boundary = $boundary->modify( '+1 day' );
		}
		return $boundary->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function max_id(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Establish the current upper bound of a custom ledger export.
		return (int) self::read( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', Ledger::table() ) ) );
	}

	public static function users(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- List current ledger actors and their display names.
		return self::read( static fn() => $wpdb->get_results(
			$wpdb->prepare(
				'SELECT recorded.user_id, u.display_name FROM
				(SELECT DISTINCT user_id FROM %i WHERE user_id > 0 ORDER BY user_id LIMIT 100) AS recorded
			LEFT JOIN %i AS u ON u.ID = recorded.user_id
			ORDER BY u.display_name, recorded.user_id',
				Ledger::table(),
				$wpdb->users
			),
			ARRAY_A
		) );
	}

	public static function rows( array $filters, int $limit, ?int $max_id = null, ?array $cursor = null, ?array $product_ids = null ): array {
		return self::chunk( $filters, $limit, $max_id, $cursor, $product_ids )['rows'];
	}

	/** Advance through at most SCAN_LIMIT keys, including keys rejected by the filters. */
	public static function chunk( array $filters, int $limit, ?int $max_id = null, ?array $cursor = null, ?array $product_ids = null ): array {
		$page = array( 'rows' => array(), 'first' => null, 'next' => null );
		if ( self::reversed_dates( $filters ) || array() === $product_ids ) {
			return $page;
		}

		$keys = self::scan_keys( $filters['orderby'], 'asc' === $filters['order'], $cursor, $max_id );
		if ( ! $keys ) {
			return $page;
		}

		$more = count( $keys ) > self::SCAN_LIMIT;
		$scan = array_slice( $keys, 0, self::SCAN_LIMIT );
		$matches = self::matching_rows( $scan, $filters, $max_id, $product_ids );
		$page['first'] = $scan[0];
		foreach ( $scan as $index => $key ) {
			if ( isset( $matches[ $key['id'] ] ) ) {
				$page['rows'][] = $matches[ $key['id'] ];
				if ( count( $page['rows'] ) >= $limit ) {
					$more = $more || isset( $scan[ $index + 1 ] );
					break;
				}
			}
		}

		$page['next'] = $more ? $key : null;
		return $page;
	}

	private static function scan_keys( string $column, bool $ascending, ?array $cursor, ?int $max_id ): array {
		$remaining = self::SCAN_LIMIT + 1;
		if ( 'id' === $column ) {
			return self::primary_keys( $ascending, $cursor, $max_id ?? PHP_INT_MAX, $remaining );
		}
		if ( null === $cursor ) {
			return self::seek( $column, $ascending, 'all', '', 0, $remaining );
		}
		$id = (int) $cursor['id'];
		$value = (string) ( $cursor[ $column ] ?? '' );

		$nullable = in_array( $column, array( 'delta', 'qty_after' ), true );
		$at_null = $nullable && '' === $value;
		$keys = self::seek( $column, $ascending, $at_null ? 'null' : 'equal', $value, $id, $remaining );
		$remaining -= count( $keys );
		if ( $remaining && ( ! $at_null || $ascending ) ) {
			$next = self::seek( $column, $ascending, $at_null ? 'not_null' : 'range', $value, 0, $remaining );
			$keys = array_merge( $keys, $next );
			$remaining -= count( $next );
		}
		if ( $remaining && $nullable && ! $ascending && ! $at_null ) {
			$keys = array_merge( $keys, self::seek( $column, false, 'null', '', PHP_INT_MAX, $remaining ) );
		}
		return $keys;
	}

	private static function primary_keys( bool $ascending, ?array $cursor, int $max_id, int $limit ): array {
		global $wpdb;
		$table = Ledger::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek within the export anchor in primary key order.
		return self::read( static function () use ( $wpdb, $table, $max_id, $cursor, $ascending, $limit ): array {
			if ( null === $cursor ) {
				return $ascending
					? $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id <= %d ORDER BY id ASC LIMIT %d', $table, $max_id, $limit ), ARRAY_A )
					: $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id <= %d ORDER BY id DESC LIMIT %d', $table, $max_id, $limit ), ARRAY_A );
			}
			return $ascending
				? $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d AND id <= %d ORDER BY id ASC LIMIT %d', $table, $cursor['id'], $max_id, $limit ), ARRAY_A )
				: $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id < %d AND id <= %d ORDER BY id DESC LIMIT %d', $table, $cursor['id'], $max_id, $limit ), ARRAY_A );
		} );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	private static function seek( string $column, bool $ascending, string $part, string $value, int $id, int $limit ): array {
		global $wpdb;
		$table = Ledger::table();
		$index = self::SORT_INDEXES[ $column ];
		// Split ties, strict ranges and NULLs into ordered index reads. Each range stops at LIMIT.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek through bounded ranges of the live custom ledger.
		return self::read( static function () use ( $part, $wpdb, $table, $index, $id, $ascending, $limit, $column, $value ): array {
			switch ( $part ) {
				case 'equal':
					return $ascending
						? $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i = %s AND id > %d ORDER BY id ASC LIMIT %d', $column, $table, $index, $column, $value, $id, $limit ), ARRAY_A )
						: $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i = %s AND id < %d ORDER BY id DESC LIMIT %d', $column, $table, $index, $column, $value, $id, $limit ), ARRAY_A );
				case 'range':
					return $ascending
						? $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i > %s ORDER BY %i ASC, id ASC LIMIT %d', $column, $table, $index, $column, $value, $column, $limit ), ARRAY_A )
						: $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i < %s ORDER BY %i DESC, id DESC LIMIT %d', $column, $table, $index, $column, $value, $column, $limit ), ARRAY_A );
				case 'null':
					return $ascending
						? $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i IS NULL AND id > %d ORDER BY id ASC LIMIT %d', $column, $table, $index, $column, $id, $limit ), ARRAY_A )
						: $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i IS NULL AND id < %d ORDER BY id DESC LIMIT %d', $column, $table, $index, $column, $id, $limit ), ARRAY_A );
				case 'not_null':
					return $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) WHERE %i IS NOT NULL ORDER BY %i ASC, id ASC LIMIT %d', $column, $table, $index, $column, $column, $limit ), ARRAY_A );
				default:
					return $ascending
						? $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) ORDER BY %i ASC, id ASC LIMIT %d', $column, $table, $index, $column, $limit ), ARRAY_A )
						: $wpdb->get_results( $wpdb->prepare( 'SELECT id, %i FROM %i FORCE INDEX (%i) ORDER BY %i DESC, id DESC LIMIT %d', $column, $table, $index, $column, $limit ), ARRAY_A );
			}
		} );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	private static function matching_rows( array $keys, array $filters, ?int $max_id, ?array $product_ids ): array {
		global $wpdb;
		$pattern = '%' . $wpdb->esc_like( $filters['s'] ) . '%';
		$ids = array_map( 'intval', array_column( $keys, 'id' ) );
		$rows = array();
		foreach ( array_chunk( $ids, self::ID_BATCH ) as $batch ) {
			// Ledger IDs start at 1, so padding cannot match a row.
			$batch = array_pad( $batch, self::ID_BATCH, 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the bounded batch of ledger primary keys.
			$batch_rows = self::read( static fn() => $wpdb->get_results( $wpdb->prepare(
				"SELECT l.*, p.post_title AS product_title,
					(SELECT meta_value FROM %i WHERE post_id = l.product_id AND meta_key = '_sku' ORDER BY meta_id LIMIT 1) AS sku,
					u.display_name, parent.post_title AS parent_title, selected.post_title AS selected_title,
					(SELECT meta_value FROM %i WHERE post_id = l.parent_id AND meta_key = '_sku' ORDER BY meta_id LIMIT 1) AS parent_sku,
					(SELECT meta_value FROM %i WHERE post_id = l.selected_id AND meta_key = '_sku' ORDER BY meta_id LIMIT 1) AS selected_sku
				FROM %i AS l FORCE INDEX (PRIMARY)
				LEFT JOIN %i AS p ON p.ID = l.product_id
				LEFT JOIN %i AS u ON u.ID = l.user_id
				LEFT JOIN %i AS parent ON parent.ID = l.parent_id
				LEFT JOIN %i AS selected ON selected.ID = l.selected_id
				WHERE l.id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)
				HAVING %s = '' OR product_title LIKE %s OR sku LIKE %s OR parent_title LIKE %s OR parent_sku LIKE %s
					OR selected_title LIKE %s OR selected_sku LIKE %s",
				$wpdb->postmeta, $wpdb->postmeta, $wpdb->postmeta, Ledger::table(), $wpdb->posts, $wpdb->users, $wpdb->posts, $wpdb->posts,
				$batch[0], $batch[1], $batch[2], $batch[3], $batch[4],
				$batch[5], $batch[6], $batch[7], $batch[8], $batch[9],
				$batch[10], $batch[11], $batch[12], $batch[13], $batch[14],
				$batch[15], $batch[16], $batch[17], $batch[18], $batch[19],
				$batch[20], $batch[21], $batch[22], $batch[23], $batch[24],
				$filters['s'], $pattern, $pattern, $pattern, $pattern, $pattern, $pattern
			), ARRAY_A ) );
			$rows = array_merge( $rows, $batch_rows );
		}
		$from = '' === $filters['from'] ? '' : self::utc_boundary( $filters['from'] );
		$to = '' === $filters['to'] ? '' : self::utc_boundary( $filters['to'], true );
		$reason = $filters['reason'];
		$matches = array();
		foreach ( $rows as $row ) {
			$owner = (int) $row['product_id'];
			$parent = (int) $row['parent_id'];
			if ( ( null !== $max_id && (int) $row['id'] > $max_id )
				|| ( $filters['product_id'] && $filters['product_id'] !== $owner && $filters['product_id'] !== $parent && $filters['product_id'] !== (int) $row['selected_id'] )
				|| ( $filters['user_id'] && $filters['user_id'] !== (int) $row['user_id'] )
				|| ( '' !== $reason && $reason !== self::reason( $row ) )
				|| ( '' !== $from && $row['created_gmt'] < $from )
				|| ( '' !== $to && $row['created_gmt'] >= $to )
				|| ( null !== $product_ids && ! in_array( $owner, $product_ids, true ) && ! in_array( $parent, $product_ids, true ) ) ) {
				continue;
			}
			$matches[ $row['id'] ] = $row;
		}
		return $matches;
	}

	/** @return array|int|string|null */
	private static function read( callable $query ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$result = $query();
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( 'history_read_failed' ) );
			}
			return $result;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}
}
