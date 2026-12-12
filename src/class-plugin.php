<?php
/**
 * Connect plugin services to WordPress and WooCommerce.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Admin\Page;
use Tallyquay\Admin\Product_Box;
use Tallyquay\Admin\Adjustment_Form;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static ?Capture $capture = null;
	private static bool $admin_registered = false;
	private static bool $capture_registered = false;

	public static function register( string $plugin_file ): void {
		Privacy::register();
		Access::load_site( $plugin_file, false );
		add_action( Lifecycle::UPGRADE_HOOK, array( Lifecycle::class, 'upgrade_if_needed' ), 10, 0 );
		Lifecycle::schedule_upgrade();

		add_action(
			'init',
			static fn() => self::boot( $plugin_file ),
			-10
		);
	}

	public static function boot( string $plugin_file ): void {
		self::$capture = self::$capture ?? new Capture();
		if ( is_admin() && ! self::$admin_registered ) {
			( new Page( $plugin_file ) )->register();
			( new Product_Box( $plugin_file ) )->register();
			( new Adjustment_Form( new Adjustments( self::$capture ), $plugin_file ) )->register();
			add_action( 'admin_notices', array( Page::class, 'schema_notice' ) );
			self::$admin_registered = true;
		}
		if ( self::$capture_registered ) {
			return;
		}
		try {
			Access::load_site( $plugin_file );
		} catch ( \Throwable $error ) {
			// A site with unreadable readiness cannot capture.
		}
		foreach ( array( 'updated_option', 'added_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( Access::class, 'site_option_changed' ) );
		}
		self::$capture->register();
		self::$capture_registered = true;

		add_action( Order_Sales::HOOK, array( Order_Sales::class, 'refresh' ), 10, 0 );
		add_action( Order_Sales::CONTINUE_HOOK, array( Order_Sales::class, 'refresh' ), 10, 0 );
		add_action( 'update_option_' . Order_Sales::STOCK_OPTION, array( Order_Sales::class, 'stock_management_changed' ), 10, 2 );
		add_action( Lifecycle::RETENTION_HOOK, array( Lifecycle::class, 'prune' ), 10, 0 );
	}
}
