<?php
/**
 * WooCommerce admin menu and Tallyquay tabs.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Access;
use Tallyquay\History;
use Tallyquay\Ledger;

defined( 'ABSPATH' ) || exit;

final class Page {
	private string $plugin_file;
	private string $tab = 'overview';
	private bool $available = false;
	private ?History_Table $history = null;
	private string $support_screen = '';

	public function __construct( string $plugin_file ) {
		$this->plugin_file = $plugin_file;
	}

	public function register(): void {
		require_once __DIR__ . '/support.php';
		Support::register( $this->plugin_file );
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
		add_action( 'admin_post_tallyquay_export', array( History_Tab::class, 'export' ) );
		add_action( 'admin_post_tallyquay_export_reorder', array( Overview_Tab::class, 'export' ) );
		add_action( 'admin_post_tallyquay_calculate_reorder', array( Overview_Tab::class, 'calculate' ) );
		add_action( 'admin_post_tallyquay_save_settings', array( Settings_Tab::class, 'save' ) );
		add_action( 'admin_post_tallyquay_repair', array( Settings_Tab::class, 'repair' ) );
	}

	public static function schema_notice(): void {
		if ( Access::gate( 'ready' ) || ! Access::gate( 'upgrade' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && ( in_array( $screen->post_type, array( 'product', 'shop_order', 'shop_coupon' ), true )
			|| false !== strpos( $screen->id, 'woocommerce' )
			|| 0 === strpos( $screen->id, 'analytics_page_' ) || 0 === strpos( $screen->id, 'marketing_page_' ) ) ) {
			echo '<div class="notice notice-warning"><p>';
			esc_html_e( 'Tallyquay stock capture is paused until the history schema is ready.', 'tallyquay' );
			echo '</p>';
			if ( Access::can_audit() ) {
				Settings_Tab::repair_form( __( 'Update database', 'tallyquay' ) );
			}
			echo '</div>';
		}
	}

	public function menu(): void {
		if ( ! Access::gate( 'dashboard' ) ) {
			return;
		}
		// WooCommerce submenus have no icon argument. The mask inherits the link colour.
		$icon = 'data:image/svg+xml,' . rawurlencode( View::brand_icon( 16 ) );
		$menu_title = '<span aria-hidden="true" style="display:inline-block;width:16px;height:16px;vertical-align:-0.2em;'
			. 'background:currentColor;mask:url(' . esc_attr( $icon ) . ') center/contain no-repeat"></span> Tallyquay';
		$woocommerce = \Tallyquay\Stock::woocommerce_active();
		$screen = $woocommerce
			? add_submenu_page( 'woocommerce', 'Tallyquay', $menu_title, Access::AUDIT, 'tallyquay', array( $this, 'render' ) )
			: add_menu_page( 'Tallyquay', 'Tallyquay', Access::AUDIT, 'tallyquay', array( $this, 'render' ) );
		if ( $screen ) {
			$this->support_screen = $woocommerce ? $screen : '';
			add_action( 'load-' . $screen, array( $this, 'load' ) );
		}
	}

	public function load(): void {
		self::require_manager();
		add_action( 'admin_enqueue_scripts', function () {
			View::stylesheet( $this->plugin_file );
		} );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab navigation.
		$tab = History::field( $_GET, 'tab' );
		if ( isset( self::tabs()[ $tab ] ) || 'consistency' === $tab ) {
			$this->tab = $tab;
		}

		$this->available = Access::gate( 'ready' ) && Ledger::available();
		if ( 'history' === $this->tab && $this->available ) {
			try {
				$table = new History_Table();
				$table->prepare_items();
				$this->history = $table;
			} catch ( \Throwable $error ) {
				$this->history = null;
			}
		}
	}

	public function render(): void {
		self::require_manager();
		$show_support = '' !== $this->support_screen && $this->support_screen === ( get_current_screen()->id ?? '' );
		$history_viewed = false;
		?>
		<div class="wrap tallyquay-app">
			<div class="tallyquay-page-heading">
				<h1><?php echo wp_kses( View::brand_icon( 26 ), View::SVG_TAGS ); ?> Tallyquay</h1>
				<?php
				if ( $show_support ) {
					Support::header_link();
				}
				?>
			</div>
			<nav class="tallyquay-tabs" aria-label="<?php esc_attr_e( 'Tallyquay sections', 'tallyquay' ); ?>">
				<?php foreach ( self::tabs() as $key => $label ) : ?>
					<a href="<?php echo esc_url( View::url( $key ) ); ?>" <?php echo $this->tab === $key ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<a class="tallyquay-consistency-link" href="<?php echo esc_url( View::url( 'consistency' ) ); ?>" <?php echo 'consistency' === $this->tab ? 'aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Drift', 'tallyquay' ); ?>
				</a>
			</nav>
			<?php
			if ( 'settings' === $this->tab ) {
				Settings_Tab::render( $this->available );
			} elseif ( 'consistency' === $this->tab ) {
				Consistency_Tab::render( $this->available );
			} elseif ( 'overview' === $this->tab && $this->available ) {
				Overview_Tab::render( $this->available );
			} elseif ( ! $this->available ) {
				echo '<section class="tallyquay-panel">';
				View::note(
					__( 'The history table is missing or unavailable. Open Settings and choose “Repair tables”, or deactivate and reactivate Tallyquay.', 'tallyquay' ),
					'err', View::url( 'settings' ), __( 'Open Settings', 'tallyquay' )
				);
				echo '</section>';
			} elseif ( 'history' === $this->tab ) {
				if ( $this->history ) {
					History_Tab::render( $this->history );
					$history_viewed = $this->history->has_entries();
				} else {
					echo '<section class="tallyquay-panel">';
					View::note( __( 'Stock history could not load. Reload the page to retry.', 'tallyquay' ), 'err' );
					echo '</section>';
				}
			}
			if ( $show_support ) {
				Support::footer( $this->plugin_file, $history_viewed );
			}
			?>
		</div>
		<?php
	}

	public static function require_manager( string $operation = 'dashboard', array $context = array() ): void {
		if ( ! Access::gate( $operation, $context ) ) {
			wp_die( esc_html__( 'This Tallyquay action is unavailable or you do not have permission.', 'tallyquay' ), '', array( 'response' => 403 ) );
		}
	}

	private static function tabs(): array {
		return array(
			'overview' => __( 'Overview', 'tallyquay' ),
			'history'  => __( 'History', 'tallyquay' ),
			'settings' => __( 'Settings', 'tallyquay' ),
		);
	}
}

