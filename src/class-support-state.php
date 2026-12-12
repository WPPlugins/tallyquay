<?php
/**
 * Local support card preferences shared by the admin screen and privacy tools.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

defined( 'ABSPATH' ) || exit;

final class Support_State {
	public const KEY = 'tallyquay_support';
	public const MIN_USES = 5;
	private const DEFAULTS = array( 'first' => 0, 'uses' => 0, 'quiet_until' => 0, 'clicked' => false );

	public static function get( int $user ): ?array {
		$rows = self::rows( $user );
		if ( ! $rows ) {
			return null;
		}
		$state = self::normalize( maybe_unserialize( $rows[0]['meta_value'] ) );
		if ( 1 === count( $rows ) && null !== $state ) {
			return $state;
		}
		return self::locked( $user, static function () use ( $user ): ?array {
			list( $state ) = self::repair( $user );
			return $state;
		} );
	}

	public static function change( int $user, callable $transition ): bool {
		return self::locked( $user, static function () use ( $user, $transition ): bool {
			list( $stored, $id ) = self::repair( $user );
			$state = $stored ?? self::DEFAULTS;
			list( $next, $show ) = $transition( $state );
			if ( $next !== $state ) {
				if ( ! $id ) {
					self::add( $user, $next );
				} elseif ( ! update_metadata_by_mid( 'user', $id, $next ) ) {
					throw new \RuntimeException( 'support_update_failed' );
				}
			}
			return $show;
		} );
	}

	public static function erase( int $user ): bool {
		return self::locked( $user, static function () use ( $user ): bool {
			if ( ! self::rows( $user ) ) {
				return false;
			}
			if ( ! delete_user_meta( $user, self::KEY ) ) {
				throw new \RuntimeException( 'support_erase_failed' );
			}
			return true;
		} );
	}

	private static function locked( int $user, callable $operation ) {
		global $wpdb;
		// The usermeta table is shared across sites. The lock also covers the first insert.
		$name = hash( 'sha256', DB_NAME . ':' . $wpdb->usermeta . ':' . self::KEY . ':' . $user );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session lock for this user's card.
			if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 2 ) ) ) {
				throw new \RuntimeException( 'support_lock_unavailable' );
			}
			try {
				return $operation();
			} finally {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the session lock.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	private static function rows( int $user ): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Read fresh values and stable row IDs for one user's card.
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id',
				$wpdb->usermeta, $user, self::KEY
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'support_read_failed' );
			}
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
		return $rows;
	}

	private static function normalize( $record ): ?array {
		if ( ! is_array( $record ) || count( $record ) !== count( self::DEFAULTS ) || ! is_bool( $record['clicked'] ?? null ) ) {
			return null;
		}
		foreach ( array( 'first', 'uses', 'quiet_until' ) as $field ) {
			if ( ! is_int( $record[ $field ] ?? null ) || $record[ $field ] < 0 ) {
				return null;
			}
		}
		if ( $record['uses'] > self::MIN_USES || ( ! $record['first'] && $record['uses'] )
			|| ( $record['quiet_until'] && ( self::MIN_USES !== $record['uses'] || $record['quiet_until'] < $record['first'] ) ) ) {
			return null;
		}
		return array_replace( self::DEFAULTS, $record );
	}

	/** Preserve the merged state before removing any duplicate that contributed to it. */
	private static function repair( int $user ): array {
		$rows = self::rows( $user );
		if ( ! $rows ) {
			return array( null, 0 );
		}
		$merged = self::DEFAULTS;
		$keeper = null;
		foreach ( $rows as $row ) {
			$state = self::normalize( maybe_unserialize( $row['meta_value'] ) );
			if ( null === $state ) {
				continue;
			}
			$keeper = $keeper ?? array( 'id' => (int) $row['umeta_id'], 'state' => $state );
			if ( $state['first'] && ( ! $merged['first'] || $state['first'] < $merged['first'] ) ) {
				$merged['first'] = $state['first'];
			}
			$merged['uses'] = max( $merged['uses'], $state['uses'] );
			$merged['quiet_until'] = max( $merged['quiet_until'], $state['quiet_until'] );
			$merged['clicked'] = $merged['clicked'] || $state['clicked'];
		}
		$id = $keeper['id'] ?? 0;
		if ( $keeper && $merged !== $keeper['state'] && ! update_metadata_by_mid( 'user', $id, $merged ) ) {
			throw new \RuntimeException( 'support_merge_failed' );
		}
		foreach ( $rows as $row ) {
			$row_id = (int) $row['umeta_id'];
			if ( $row_id !== $id && ! delete_metadata_by_mid( 'user', $row_id ) ) {
				throw new \RuntimeException( 'support_repair_failed' );
			}
		}
		return array( $merged, $id ?: self::add( $user, $merged ) );
	}

	private static function add( int $user, array $state ): int {
		$id = add_user_meta( $user, self::KEY, $state );
		if ( ! $id ) {
			throw new \RuntimeException( 'support_insert_failed' );
		}
		return (int) $id;
	}
}
