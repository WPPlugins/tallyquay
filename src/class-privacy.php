<?php
/**
 * WordPress privacy guide and personal-data requests.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

defined( 'ABSPATH' ) || exit;

final class Privacy {
	private const BATCH = 100;
	private const CURSOR = 'tallyquay_privacy_cursor_';

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'policy' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	public static function policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Tallyquay',
				'<p>' . esc_html__( 'Tallyquay stores inventory movements locally. Its ledger can include staff user IDs, order references and notes entered by staff. The dashboard and CSV are available to roles granted shop-wide inventory audit access. Product editors can see the history of products they are allowed to edit.', 'tallyquay' ) . '</p><p>'
				. esc_html__( 'The ledger is retained indefinitely by default. You can set a retention period in Tallyquay Settings. WordPress personal data requests can export entries attributed to a user and remove that user’s attribution and notes. Inventory quantities and order references remain in the ledger. WooCommerce handles personal data in the orders themselves.', 'tallyquay' ) . '</p><p>'
				. esc_html__( 'The optional support card stores the first visit date, a history view count, a pause-until date and whether the support link was clicked in each staff member’s local WordPress user metadata. These fields control when the card appears. The standard WordPress personal data tools can export and erase this record.', 'tallyquay' ) . '</p>'
			);
		}
	}

	public static function exporters( array $exporters ): array {
		$exporters['tallyquay'] = array(
			'exporter_friendly_name' => __( 'Tallyquay inventory history', 'tallyquay' ),
			'callback' => array( self::class, 'export' ),
		);
		return $exporters;
	}

	public static function erasers( array $erasers ): array {
		$erasers['tallyquay'] = array(
			'eraser_friendly_name' => __( 'Tallyquay inventory history', 'tallyquay' ),
			'callback' => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/** @return array|\WP_Error */
	public static function export( string $email, int $page = 1 ) {
		$email = strtolower( trim( $email ) );
		try {
			$user = self::request_user( $email );
			list( $rows, $done ) = self::batch( 'export', $email, $page, $user );
		} catch ( \DomainException $error ) {
			return new \WP_Error( 'tallyquay_export_cursor', self::restart_message() );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'tallyquay_history_unavailable', __( 'Tallyquay could not read the inventory history for this request.', 'tallyquay' ) );
		}
		$labels = array(
			'created_gmt' => __( 'Date (UTC)', 'tallyquay' ),
			'product_id' => __( 'Product ID', 'tallyquay' ),
			'order_id' => __( 'Order ID', 'tallyquay' ),
			'delta' => __( 'Change', 'tallyquay' ),
			'qty_after' => __( 'Stock after', 'tallyquay' ),
			'reason' => __( 'Reason', 'tallyquay' ),
			'note' => __( 'Note', 'tallyquay' ),
		);
		$data = array();
		foreach ( $rows as $row ) {
			$fields = array();
			foreach ( $labels as $key => $label ) {
				$fields[] = array( 'name' => $label, 'value' => (string) $row[ $key ] );
			}
			$data[] = array(
				'group_id' => 'tallyquay',
				'group_label' => __( 'Tallyquay inventory history', 'tallyquay' ),
				'item_id' => 'tallyquay-' . $row['id'],
				'data' => $fields,
			);
		}
		if ( 1 === $page && $user ) {
			try {
				$card = Support_State::get( (int) $user->ID );
			} catch ( \Throwable $error ) {
				return new \WP_Error( 'tallyquay_support_unavailable', __( 'Tallyquay could not read the support card record for this request.', 'tallyquay' ) );
			}
			if ( null !== $card ) {
				$unset = __( 'Not set', 'tallyquay' );
				$data[] = array(
					'group_id' => 'tallyquay-support',
					'group_label' => __( 'Tallyquay support card', 'tallyquay' ),
					'item_id' => 'tallyquay-support-' . $user->ID,
					'data' => array(
						array( 'name' => __( 'First visit (UTC)', 'tallyquay' ), 'value' => $card['first'] ? \gmdate( 'Y-m-d H:i:s', $card['first'] ) : $unset ),
						array( 'name' => __( 'History views', 'tallyquay' ), 'value' => (string) $card['uses'] ),
						array( 'name' => __( 'Pause until (UTC)', 'tallyquay' ), 'value' => $card['quiet_until'] ? \gmdate( 'Y-m-d H:i:s', $card['quiet_until'] ) : $unset ),
						array( 'name' => __( 'Support link clicked', 'tallyquay' ), 'value' => $card['clicked'] ? __( 'Yes', 'tallyquay' ) : __( 'No', 'tallyquay' ) ),
					),
				);
			}
		}
		return array( 'data' => $data, 'done' => $done );
	}

	public static function erase( string $email, int $page = 1 ): array {
		$email = strtolower( trim( $email ) );
		$user = false;
		$removed = 0;
		$done = true;
		$messages = array();
		try {
			$user = self::request_user( $email );
			list( $removed, $done ) = self::batch( 'erase', $email, $page, $user );
		} catch ( \DomainException $error ) {
			$messages[] = self::restart_message();
		} catch ( \Throwable $error ) {
			$messages[] = __( 'Tallyquay could not anonymize the inventory history for this request.', 'tallyquay' );
		}
		$card_removed = false;
		if ( 1 === $page && $user ) {
			try {
				$card_removed = Support_State::erase( (int) $user->ID );
			} catch ( \Throwable $error ) {
				$messages[] = __( 'Tallyquay could not erase the support card record for this request.', 'tallyquay' );
			}
		}
		return array( 'items_removed' => $removed > 0 || $card_removed, 'items_retained' => ! empty( $messages ), 'messages' => $messages, 'done' => $done );
	}

	/** @return \WP_User|false */
	private static function request_user( string $email ) {
		return Access::gate( 'privacy' ) ? get_user_by( 'email', $email ) : false;
	}

	private static function batch( string $operation, string $email, int $page, $user ): array {
		global $wpdb;
		$erase = 'erase' === $operation;
		$empty = array( $erase ? 0 : array(), true );
		if ( ! $user ) {
			return $empty;
		}

		$key = self::CURSOR . $operation . '_' . hash( 'sha256', $email );
		$after = 0;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			if ( ! Ledger::exists() ) {
				if ( $wpdb->last_error ) {
					throw new \RuntimeException( esc_html( 'ledger_lookup_failed' ) );
				}
				// SHOW TABLES can hide an existing table when the account lacks SELECT.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Distinguish an absent ledger from a permissions error.
				if ( false === $wpdb->query( $wpdb->prepare( 'SELECT id FROM %i LIMIT 0', Ledger::table() ) ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the last database error number without relying on its language.
					if ( 1146 === (int) $wpdb->get_var( $wpdb->prepare( 'SHOW ERRORS LIMIT %d', 1 ), 1 ) ) {
						return $empty;
					}
					throw new \RuntimeException( esc_html( 'ledger_access_failed' ) );
				}
			}
			if ( $page > 1 ) {
				$cursor = get_option( $key );
				if ( ! is_array( $cursor ) || $page !== $cursor['page'] + 1
					|| (int) $user->ID !== $cursor['user'] || time() >= $cursor['expires'] ) {
					throw new \DomainException( esc_html( 'missing_cursor' ) );
				}
				$after = $cursor['last'];
			} elseif ( 1 !== $page ) {
				throw new \DomainException( esc_html( 'invalid_page' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek a bounded batch of attributable custom history.
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d AND id > %d ORDER BY id LIMIT %d',
				Ledger::table(), $user->ID, $after, self::BATCH
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( 'ledger_read_failed' ) );
			}

			$last = (int) ( end( $rows )['id'] ?? $after );
			$result = $rows;
			if ( $erase ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear attribution only while the matching user still owns it.
				$result = $rows ? $wpdb->query( $wpdb->prepare(
					"UPDATE %i SET user_id = 0, note = '' WHERE user_id = %d AND id > %d AND id <= %d",
					Ledger::table(), $user->ID, $after, $last
				) ) : 0;
				if ( false === $result ) {
					throw new \RuntimeException( esc_html( 'ledger_erasure_failed' ) );
				}
			}
			$done = count( $rows ) < self::BATCH;
			$state = array( 'page' => $page, 'last' => $last, 'user' => (int) $user->ID, 'expires' => time() + HOUR_IN_SECONDS );
			$saved = $done ? Lifecycle::delete_options( array( $key ) )
				: update_option( $key, $state, false ) || $state === get_option( $key );
			if ( ! $saved ) {
				throw new \RuntimeException( esc_html( 'privacy_cursor_write_failed' ) );
			}
			return array( $result, $done );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	private static function restart_message(): string {
		return __( 'Tallyquay could not continue this personal data request. Restart from the first page.', 'tallyquay' );
	}

	public static function clear( int $until = PHP_INT_MAX ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear stored cursors during lifecycle maintenance.
		$keys = $wpdb->get_col( $wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s',
			$wpdb->options, $wpdb->esc_like( self::CURSOR ) . '%'
		) );
		if ( $wpdb->last_error ) {
			return false;
		}
		foreach ( $keys as $key ) {
			$cursor = get_option( $key );
			if ( ( $cursor['expires'] ?? 0 ) <= $until && ! Lifecycle::delete_options( array( $key ) ) ) {
				return false;
			}
		}
		return true;
	}
}
