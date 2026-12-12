<?php
/**
 * Schema, scheduling and plugin cleanup.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Retention;
use Tallyquay\Logic\Reason;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {
	public const SCHEMA_VERSION = '13';
	public const SCHEMA_OPTION  = 'tallyquay_schema_version';
	public const RETENTION_HOOK = 'tallyquay_prune_ledger';
	public const UPGRADE_HOOK = 'tallyquay_upgrade_schema';
	private const INSTALLING    = 'installing';
	private const UNINSTALL_BATCH = 100;

	public static function activate( bool $network_wide = false ): void {
		if ( ! Access::gate( 'activate', array( 'network' => $network_wide ) ) ) {
			wp_die( esc_html__( 'Activate Tallyquay on a single site from that site’s Plugins screen.', 'tallyquay' ) );
		}
		try {
			$ready = self::upgrade( true );
		} catch ( \Throwable $error ) {
			$ready = false;
		}
		if ( ! $ready ) {
			wp_die( esc_html__( 'Tallyquay could not install its history table. Check the database permissions and retry activation.', 'tallyquay' ) );
		}
	}

	public static function upgrade( bool $repair = false ): bool {
		try {
			if ( self::upgrade_schema( $repair ) ) {
				return true;
			}
		} catch ( \Throwable $error ) {
			// An interrupted schema check also leaves capture disabled.
		}
		if ( $repair && self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) {
			update_option( self::SCHEMA_OPTION, '', true );
		}
		return false;
	}

	private static function needs_upgrade(): bool {
		return Access::gate( 'upgrade' ) && (int) get_option( self::SCHEMA_OPTION ) < (int) self::SCHEMA_VERSION;
	}

	public static function schedule_upgrade(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Recognize the read-only Drift page without acting on its input.
		$drift = 'GET' === History::field( $_SERVER, 'REQUEST_METHOD' ) && 'tallyquay' === History::field( $_GET, 'page' ) && 'consistency' === History::field( $_GET, 'tab' );
		if ( ! $drift && self::needs_upgrade() && ! wp_next_scheduled( self::UPGRADE_HOOK ) ) {
			wp_schedule_single_event( time(), self::UPGRADE_HOOK );
		}
	}

	public static function upgrade_if_needed(): void {
		if ( wp_doing_cron() && self::needs_upgrade() ) {
			self::upgrade();
		}
	}

	private static function upgrade_schema( bool $repair ): bool {
		$version = get_option( self::SCHEMA_OPTION );
		if ( ! $repair && self::SCHEMA_VERSION === $version ) {
			return true;
		}
		$new_install = false === $version;
		$first_install = self::INSTALLING === $version;

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = Ledger::table();
		$suppressed = $wpdb->suppress_errors( true );
		try {
			if ( $new_install ) {
				// A retained ledger, including one left by 0.9.0, identifies a reinstall.
				$first_install = ! Ledger::exists();
				if ( $wpdb->last_error || ( $first_install && ! update_option( self::SCHEMA_OPTION, self::INSTALLING, true ) ) ) {
					return false;
				}
			}
			dbDelta( $wpdb->prepare(
			"CREATE TABLE %i (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NOT NULL,
				parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
				delta decimal(14,4) DEFAULT NULL,
				qty_after decimal(14,4) DEFAULT NULL,
				qty_before decimal(14,4) DEFAULT NULL,
				expected_after decimal(14,4) DEFAULT NULL,
				observed tinyint(1) unsigned DEFAULT NULL,
				observation_origin varchar(24) NOT NULL DEFAULT '',
				reason varchar(24) NOT NULL,
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source varchar(12) NOT NULL,
				note varchar(255) NOT NULL DEFAULT '',
				detail varchar(24) NOT NULL DEFAULT '',
				reverses_id bigint(20) unsigned NOT NULL DEFAULT 0,
				undone_gmt datetime DEFAULT NULL,
				undo_reservation char(32) DEFAULT NULL,
				undo_reserved_until datetime DEFAULT NULL,
				selected_id bigint(20) unsigned NOT NULL DEFAULT 0,
				event_key char(36) DEFAULT NULL,
				created_gmt datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY selected_id_id (selected_id,id),
				KEY user_id_id (user_id,id),
				KEY product_id_id (product_id,id),
				KEY product_id_date (product_id,created_gmt),
				KEY parent_id_id (parent_id,id),
				KEY created_gmt (created_gmt),
				KEY reason_date (reason,created_gmt),
				KEY reason_id (reason,id),
				KEY user_date (user_id,created_gmt),
				KEY delta_id (delta,id),
				KEY qty_after_id (qty_after,id),
				KEY reverses_id (reverses_id),
				KEY order_id (order_id)
			) DEFAULT CHARACTER SET %i COLLATE %i", $table, $wpdb->charset ?: 'utf8mb4', $wpdb->collate ?: 'utf8mb4_unicode_ci'
			) );

			// dbDelta compares types and defaults without checking column nullability.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check whether an older ledger still requires a quantity.
			$quantities = $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM %i WHERE Field IN ('delta', 'qty_after')", $table ), ARRAY_A );
			if ( $wpdb->last_error || 2 !== count( $quantities ) ) {
				return false;
			}
			if ( in_array( 'NO', array_column( $quantities, 'Null' ), true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Allow an unknown stock quantity or delta to remain unknown.
				if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY delta decimal(14,4) DEFAULT NULL, MODIFY qty_after decimal(14,4) DEFAULT NULL', $table ) ) ) {
					return false;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the custom ledger columns after dbDelta.
			$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', array( $table ) ) );
			if ( $wpdb->last_error ) {
				return false;
			}
			if ( in_array( 'stock_observed', $columns, true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep the actual observation from earlier ledger rows during the schema upgrade.
				if ( false === $wpdb->query( $wpdb->prepare(
					'UPDATE %i SET qty_after = stock_observed WHERE stock_observed IS NOT NULL AND NOT (qty_after <=> stock_observed)', $table
				) ) ) {
					return false;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the custom ledger indexes after dbDelta.
			$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', array( $table ) ), ARRAY_A );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
		$required = array( 'id', 'product_id', 'parent_id', 'delta', 'qty_after', 'qty_before', 'expected_after', 'observed', 'observation_origin', 'reason', 'order_id', 'user_id', 'source', 'note', 'detail', 'reverses_id', 'undone_gmt', 'undo_reservation', 'undo_reserved_until', 'selected_id', 'order_item_id', 'event_key', 'created_gmt' );
		if ( ! self::valid_schema( $required, (array) $columns, (array) $indexes ) ) {
			return false;
		}

		if ( ( ! $first_install && (int) $version < 13 && ! self::restore_legacy_observations() )
			|| ! self::clear_obsolete_state() || ! Access::initialize( $first_install, $new_install && ! $first_install ) ) {
			return false;
		}
		if ( ! update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true ) && self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) {
			return false;
		}
		Access::load_site();
		self::schedule();
		return true;
	}

	private static function restore_legacy_observations(): bool {
		global $wpdb;
		// 0.9.1 saved the event-keyed admin balance after a locked read matched the target.
		// Its bookkeeping corrections, including their Undo, both used the correction reason.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restore the observation flag and provenance on legacy confirmations.
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET observed = 1, observation_origin = %s
			WHERE observed = 0 AND qty_after IS NOT NULL AND source = 'admin' AND event_key <> ''
			AND reason IN (%s, %s)",
			Ledger::table(), '0.9.1 adjustment', Reason::MANUAL, Reason::UNDO
		) );
	}

	public static function valid_schema( array $required, array $columns, array $indexes ): bool {
		$keys = array(
			'PRIMARY' => array( 'id' ), 'selected_id_id' => array( 'selected_id', 'id' ), 'user_id_id' => array( 'user_id', 'id' ),
			'product_id_id' => array( 'product_id', 'id' ), 'product_id_date' => array( 'product_id', 'created_gmt' ),
			'parent_id_id' => array( 'parent_id', 'id' ), 'created_gmt' => array( 'created_gmt' ),
			'reason_date' => array( 'reason', 'created_gmt' ), 'reason_id' => array( 'reason', 'id' ), 'user_date' => array( 'user_id', 'created_gmt' ),
			'delta_id' => array( 'delta', 'id' ), 'qty_after_id' => array( 'qty_after', 'id' ), 'reverses_id' => array( 'reverses_id' ), 'order_id' => array( 'order_id' ),
		);
		$actual = array();
		foreach ( $indexes as $index ) {
			$key = $index['Key_name'];
			if ( 'PRIMARY' === $key && 0 !== (int) $index['Non_unique'] ) {
				return false;
			}
			$actual[ $key ][ (int) $index['Seq_in_index'] - 1 ] = $index['Column_name'];
		}
		foreach ( $keys as $key => $expected ) {
			if ( $expected != ( $actual[ $key ] ?? array() ) ) {
				return false;
			}
		}
		return ! array_diff( $required, $columns );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::RETENTION_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RETENTION_HOOK );
		}
	}

	public static function prune(): void {
		if ( ! Access::gate( 'job' ) ) {
			return;
		}
		Adjustments::prune_tokens( time() );
		Privacy::clear( time() );
		$settings = Settings::get();
		$cutoff   = Retention::cutoff( new \DateTimeImmutable(), (int) $settings['retention_months'] );
		if ( null === $cutoff ) {
			return;
		}

		// Bound the work per cron run and continue a large first purge on later ticks.
		$removed = Ledger::prune( $cutoff );
		if ( Ledger::PRUNE_BATCH === $removed && ! wp_next_scheduled( self::RETENTION_HOOK, array( 'continue' ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETENTION_HOOK, array( 'continue' ) );
		}
	}

	public static function deactivate(): void {
		if ( Access::gate( 'deactivate' ) ) {
			self::clear_runtime_state( false );
		}
		Access::load_site( '', false );
	}

	private static function clear_runtime_state( bool $delete_estimate = true ): bool {
		return false !== wp_clear_scheduled_hook( self::UPGRADE_HOOK )
			&& false !== wp_clear_scheduled_hook( self::RETENTION_HOOK )
			&& false !== wp_clear_scheduled_hook( self::RETENTION_HOOK, array( 'continue' ) )
			&& Order_Sales::clear( $delete_estimate )
			&& self::delete_transients( array( Catalog::SNAPSHOT ) );
	}

	public static function delete_options( array $options ): bool {
		global $wpdb;
		foreach ( $options as $option ) {
			if ( ! delete_option( $option ) && ( $wpdb->last_error || false !== get_option( $option ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function delete_transients( array $transients ): bool {
		global $wpdb;
		foreach ( $transients as $transient ) {
			$deleted = delete_transient( $transient );
			if ( $wpdb->last_error || ( ! $deleted && false !== get_transient( $transient ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function uninstall(): void {
		if ( ! Access::gate( 'uninstall' ) ) {
			return;
		}
		if ( ! is_multisite() ) {
			$error = self::uninstall_site();
			if ( null !== $error ) {
				wp_die( esc_html( $error ), '', array( 'response' => 500 ) );
			}
			return;
		}

		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read all site IDs in bounded pages, including sites where the plugin is inactive.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT blog_id FROM %i WHERE blog_id > %d ORDER BY blog_id LIMIT %d', $wpdb->blogs, $after, self::UNINSTALL_BATCH ) );
			if ( $wpdb->last_error ) {
				wp_die( esc_html__( 'Tallyquay could not list the sites to clean up. Check the database permissions and retry uninstalling.', 'tallyquay' ), '', array( 'response' => 500 ) );
			}
			foreach ( $ids as $id ) {
				$after = (int) $id;
				switch_to_blog( $after );
				try {
					$error = self::uninstall_site();
				} finally {
					restore_current_blog();
				}
				if ( null !== $error ) {
					/* translators: %d is the WordPress site ID. */
					wp_die( esc_html( sprintf( __( 'Cleanup failed on site %d.', 'tallyquay' ), $after ) . ' ' . $error ), '', array( 'response' => 500 ) );
				}
			}
		} while ( self::UNINSTALL_BATCH === count( $ids ) );
	}

	private static function uninstall_site(): ?string {
		try {
			return self::cleanup_site();
		} catch ( \Throwable $error ) {
			return self::cleanup_error();
		}
	}

	private static function cleanup_site(): ?string {
		global $wpdb;
		$settings = Settings::get();
		if ( $wpdb->last_error ) {
			return self::cleanup_error();
		}
		if ( ! self::clear_obsolete_state() || ! Adjustments::prune_tokens() || ! Privacy::clear() || ! self::clear_runtime_state() || ! Access::remove()
			|| ! self::delete_options( array( self::SCHEMA_OPTION, 'tallyquay_capture_failures', 'tallyquay_coverage_start', 'tallyquay_listener_failures', 'tallyquay_last_capture_gap' ) ) ) {
			return self::cleanup_error();
		}

		if ( ! empty( $settings['delete_data'] ) ) {
			$suppressed = $wpdb->suppress_errors( true );
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop only the custom ledger during uninstall when deletion is enabled.
				$dropped = false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', array( Ledger::table() ) ) );
				$dropped = $dropped && ! Ledger::exists() && ! $wpdb->last_error;
			} catch ( \Throwable $error ) {
				$dropped = false;
			} finally {
				$wpdb->suppress_errors( $suppressed );
			}
			if ( ! $dropped ) {
				return __( 'Tallyquay could not delete the history table. Check the database permissions and retry uninstalling.', 'tallyquay' );
			}
		}

		return self::delete_options( array( Access::INITIALIZED, Settings::OPTION ) ) ? null : self::cleanup_error();
	}

	private static function cleanup_error(): string {
		return __( 'Tallyquay cleanup may be incomplete. Check the database permissions and retry uninstalling.', 'tallyquay' );
	}


	private static function clear_obsolete_state(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lifecycle maintenance of option rows used by earlier releases.
		$removed = $wpdb->query( $wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options, $wpdb->esc_like( Adjustments::CLAIM_PREFIX ) . '%',
			$wpdb->esc_like( '_transient_' . Adjustments::DRAFT_PREFIX ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . Adjustments::DRAFT_PREFIX ) . '%'
		) );
		return false !== $removed;
	}
}
