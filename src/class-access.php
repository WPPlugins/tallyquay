<?php
/**
 * Shop-wide stock audit access.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

defined( 'ABSPATH' ) || exit;

final class Access {
	public const AUDIT = 'tallyquay_audit_inventory';
	public const INITIALIZED = 'tallyquay_audit_initialized';
	private const NONCE_METHODS = array(
		'preview' => 'POST',
		'confirm' => 'POST', 'settings' => 'POST', 'repair' => 'POST', 'calculate' => 'POST',
		'variations' => 'GET', 'history_export' => 'GET', 'reorder_export' => 'GET',
	);
	private static string $plugin = 'tallyquay/tallyquay.php';
	private static int $site = 0;
	private static bool $ready = false;

	public static function load_site( string $plugin = '', bool $check = true ): void {
		if ( '' !== $plugin ) {
			self::$plugin = plugin_basename( $plugin );
		}
		self::$site = get_current_blog_id();
		self::$ready = false;
		self::$ready = $check && self::gate( 'ready' ) && Stock::woocommerce_active();
	}

	public static function gate( string $operation, array $context = array() ): bool {
		if ( 'capture' === $operation ) {
			return self::$site === get_current_blog_id() && self::$ready;
		}
		if ( 'uninstall' === $operation ) {
			return defined( 'WP_UNINSTALL_PLUGIN' );
		}
		if ( 'activate' === $operation ) {
			return empty( $context['network'] );
		}
		if ( in_array( $operation, array( 'deactivate', 'privacy' ), true ) ) {
			return true; // WordPress invokes these callbacks under its own authority.
		}
		if ( ! in_array( self::$plugin, (array) get_option( 'active_plugins', array() ), true ) ) {
			return false;
		}
		if ( 'upgrade' === $operation ) {
			return true;
		}
		$ready = Lifecycle::SCHEMA_VERSION === get_option( Lifecycle::SCHEMA_OPTION );
		if ( 'ready' === $operation || 'job' === $operation ) {
			return $ready;
		}
		if ( ! $ready && ! in_array( $operation, array( 'dashboard', 'drift', 'repair' ), true ) ) {
			return false;
		}
		if ( in_array( $operation, array( 'product', 'preview', 'confirm', 'variations' ), true ) ) {
			if ( ! current_user_can( 'edit_products' ) && ! current_user_can( 'manage_woocommerce' ) ) {
				return false;
			}
			foreach ( $context['products'] ?? array( 0 ) as $id ) {
				if ( $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
					return false;
				}
			}
		} elseif ( ! self::can_audit() ) {
			return false;
		}
		$method = self::NONCE_METHODS[ $operation ] ?? '';
		if ( '' !== $method && ( $method !== History::field( $_SERVER, 'REQUEST_METHOD' )
			|| empty( $context['nonce'] ) || ! wp_verify_nonce( $context['value'] ?? '', $context['nonce'] ) ) ) {
			return false;
		}
		return empty( $context['live'] ) || ( Stock::live_enabled() && Stock::standard_storage() );
	}

	public static function site_option_changed( string $option ): void {
		if ( in_array( $option, array( 'active_plugins', Lifecycle::SCHEMA_OPTION ), true ) ) {
			try {
				self::load_site();
			} catch ( \Throwable $error ) {
				// Unknown readiness disables capture.
			}
		}
	}

	public static function can_audit(): bool {
		// Network super admins also need a site-local audit grant.
		return ! empty( wp_get_current_user()->allcaps[ self::AUDIT ] )
			&& current_user_can( 'manage_woocommerce' ) && current_user_can( self::AUDIT );
	}

	public static function initialize( bool $first_install, bool $reinstall ): bool {
		if ( get_option( self::INITIALIZED ) ) {
			return true;
		}
		if ( ! add_option( self::INITIALIZED, '1' ) ) {
			return (bool) get_option( self::INITIALIZED );
		}
		$roles = $first_install ? array( 'administrator', 'shop_manager' ) : ( $reinstall ? array( 'administrator' ) : array() );
		foreach ( $roles as $name ) {
			$role = get_role( $name );
			if ( $role && ! array_key_exists( self::AUDIT, $role->capabilities ) ) {
				$role->add_cap( self::AUDIT );
			}
		}
		return true;
	}

	public static function remove(): bool {
		global $wpdb;
		$roles = wp_roles();
		foreach ( $roles->roles as $name => $role ) {
			if ( ! empty( $role['capabilities'][ self::AUDIT ] ) ) {
				get_role( $name )->remove_cap( self::AUDIT );
				if ( $wpdb->last_error || ( $roles->use_db && ! empty( get_option( $roles->role_key, array() )[ $name ]['capabilities'][ self::AUDIT ] ) ) ) {
					return false;
				}
			}
		}
		$after = 0;
		$key = $wpdb->get_blog_prefix() . 'capabilities';
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek through direct capability records for this site only.
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT umeta_id, user_id, meta_value FROM %i WHERE meta_key = %s AND umeta_id > %d AND meta_value LIKE %s ORDER BY umeta_id LIMIT 100',
				$wpdb->usermeta, $key, $after, '%' . $wpdb->esc_like( '"' . self::AUDIT . '"' ) . '%'
			), ARRAY_A );
			if ( $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['umeta_id'];
				$caps = maybe_unserialize( $row['meta_value'] );
				if ( ! is_array( $caps ) || empty( $caps[ self::AUDIT ] ) ) {
					continue;
				}
				unset( $caps[ self::AUDIT ] );
				// Compare the previous value so a concurrent change, including a denial, is preserved.
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Uninstall only: remove one persisted direct grant by primary key, batched by 100, then invalidate its metadata cache.
				$changed = $wpdb->update(
					$wpdb->usermeta, array( 'meta_value' => maybe_serialize( $caps ) ),
					array( 'umeta_id' => $after, 'meta_key' => $key, 'meta_value' => $row['meta_value'] ),
					array( '%s' ), array( '%d', '%s', '%s' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				if ( 1 !== $changed ) {
					return false;
				}
				wp_cache_delete( (int) $row['user_id'], 'user_meta' );
			}
		} while ( 100 === count( $rows ) );
		return true;
	}
}
