<?php
/**
 * Recent movements and adjustment fields on the WooCommerce product editor.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Access;
use Tallyquay\Adjustments;
use Tallyquay\Ledger;
use Tallyquay\Settings;
use Tallyquay\Stock;
use Tallyquay\History;
use WC_Product;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Product_Box {
	private const VARIATION_LIMIT = 20;
	private string $plugin_file;
	private int $form_product_id = 0;

	public function __construct( string $plugin_file ) {
		$this->plugin_file = $plugin_file;
	}

	public function register(): void {
		add_action( 'add_meta_boxes_product', array( $this, 'add' ) );
		add_action( 'admin_footer-post.php', array( $this, 'form' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_tallyquay_variations', array( self::class, 'load_variations' ) );
	}

	public function enqueue( string $hook ): void {
		$screen = get_current_screen();
		if ( Access::gate( 'ready' ) && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && $screen && 'product' === $screen->post_type ) {
			View::stylesheet( $this->plugin_file );
			wp_enqueue_script( 'tallyquay-variations', plugins_url( 'assets/variations.js', $this->plugin_file ), array(), \Tallyquay\VERSION, true );
		}
	}

	public function add( WP_Post $post ): void {
		if ( Adjustments::can_edit( $post->ID ) ) {
			add_meta_box( 'tallyquay-history', esc_html__( 'Stock history', 'tallyquay' ), array( $this, 'render' ), 'product', 'normal', 'high' );
		}
	}

	public function render( WP_Post $post ): void {
		if ( ! Adjustments::can_edit( $post->ID ) ) {
			return;
		}
		$qty = null;
		$live = Stock::live_enabled();
		$custom_storage = Stock::woocommerce_active() && ! Stock::standard_storage();
		$product = ! $custom_storage && function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : false;
		$live = $live && ! $custom_storage;
		if ( $live && $product && $product->managing_stock() ) {
			try {
				$qty = Stock::current( Adjustments::owner( $post->ID )->get_id() );
			} catch ( \DomainException $error ) {
				$custom_storage = 'unsupported_stock_store' === $error->getMessage();
				$live = false;
			} catch ( \Throwable $error ) {
				$live = false;
			}
		}
		$status  = null === $qty ? '' : ( $qty <= 0 ? 'out' : ( $qty <= Settings::low_threshold( Settings::get() ) ? 'low' : 'ok' ) );
		$labels  = array( 'out' => __( 'Out of stock', 'tallyquay' ), 'low' => __( 'Low', 'tallyquay' ), 'ok' => __( 'In stock', 'tallyquay' ) );
		?>
		<div class="tallyquay-app">
			<div class="tallyquay-meta">
				<?php Adjustment_Form::notice( 'product', $post->ID, $custom_storage ); ?>
				<?php if ( $status ) : ?>
					<div class="tallyquay-meta-status">
						<span class="tallyquay-badge tallyquay-<?php echo esc_attr( $status ); ?>"><?php
							/* translators: 1: stock status, 2: current stock. */
							echo esc_html( sprintf( __( '%1$s · %2$s left', 'tallyquay' ), $labels[ $status ], View::number( (float) $qty ) ) );
						?></span>
					</div>
				<?php endif; ?>
				<?php
				if ( ! Ledger::available() ) {
					View::note( __( 'The history table is missing or unavailable. Ask a shop manager to repair it in Tallyquay Settings.', 'tallyquay' ), 'err' );
				} else {
					if ( ! $custom_storage ) {
						if ( ! $product || 'auto-draft' === $post->post_status ) {
							View::note( __( 'Save this product before adjusting stock.', 'tallyquay' ), 'info' );
						} elseif ( ! $product->managing_stock() && ! $product->is_type( 'variable' ) ) {
							View::note( __( 'Enable stock management for this product to adjust its stock.', 'tallyquay' ), 'info' );
						} elseif ( ! $live ) {
							View::note( __( 'Live stock is unavailable.', 'tallyquay' ), 'info' );
						} elseif ( self::fields( $product ) ) {
							$this->form_product_id = $post->ID;
						}
					}
					$entries = Ledger::recent( $post->ID );
					if ( $entries ) {
						self::history( $entries, $post->ID, $live );
					} else {
						View::empty_state( __( 'No stock movements yet', 'tallyquay' ), __( 'Stock history appears here after the first recorded change.', 'tallyquay' ) );
					}
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function history( array $entries, int $product_id, bool $live ): void {
		?>
		<div class="tallyquay-scroll" role="region" aria-label="<?php esc_attr_e( 'Recent stock history', 'tallyquay' ); ?>" tabindex="0">
			<table class="tallyquay-table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Recent stock history', 'tallyquay' ); ?></caption>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Date', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Change', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Observed after', 'tallyquay' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'tallyquay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<tr>
						<td class="tallyquay-num"><?php echo esc_html( View::date( $entry['created_gmt'] ) ); ?></td>
						<td class="tallyquay-right"><?php View::delta( null === $entry['delta'] ? null : (float) $entry['delta'] ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php View::balance( $entry ); ?></td>
						<td>
							<?php View::entry_reason( $entry, Access::can_audit() ); ?>
							<?php if ( $live ) { Adjustment_Form::reverse_button( $entry ); } ?>
							<?php if ( $product_id !== (int) $entry['product_id'] ) : ?>
								<div class="tallyquay-help"><?php
									/* translators: %d is the ID of the variation with its own stock. */
									echo esc_html( sprintf( __( 'Variation #%d', 'tallyquay' ), $entry['product_id'] ) );
								?></div>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="tallyquay-pager">
			<?php if ( Access::can_audit() ) : ?>
				<a href="<?php echo esc_url( View::url( 'history', array( 'product_id' => $product_id ) ) ); ?>"><?php esc_html_e( 'View full history', 'tallyquay' ); ?></a>
			<?php else : ?><span></span><?php endif; ?>
			<span class="tallyquay-num"><?php esc_html_e( 'Last 20 entries', 'tallyquay' ); ?></span>
		</div>
		<?php
	}

	public static function load_variations(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The gate checks the AJAX nonce before a product is loaded.
		$id = History::id( $_GET, 'product' );
		$authorized = Access::gate( 'variations', array(
			'products' => array( $id ), 'live' => true, 'method' => 'GET',
			'nonce' => 'tallyquay_variations_' . $id, 'value' => History::field( $_GET, '_ajax_nonce' ),
		) );
		$product = $authorized ? wc_get_product( $id ) : false;
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			wp_send_json_error( null, 403 );
		}
		try {
			wp_send_json_success( self::variations( $product, History::id( $_GET, 'after' ) ) );
		} catch ( \Throwable $error ) {
			wp_send_json_error( null, 503 );
		}
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	private static function variations( WC_Product $product, int $after = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seek through a bounded page of this product's variation IDs.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'product_variation' AND ID > %d ORDER BY ID LIMIT %d",
			$wpdb->posts, $product->get_id(), $after, self::VARIATION_LIMIT + 1
		) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( 'variation_read_failed' ) );
		}
		$options = array();
		foreach ( array_slice( $ids, 0, self::VARIATION_LIMIT ) as $id ) {
			$after = (int) $id;
			$label = self::variation_label( $product, $after );
			if ( null !== $label ) {
				$options[] = array( 'id' => $after, 'label' => $label );
			}
		}
		return array( 'options' => $options, 'next' => count( $ids ) > self::VARIATION_LIMIT ? $after : 0 );
	}

	private static function variation_label( WC_Product $product, int $id ): ?string {
		try {
			$owner = Adjustments::owner( $id );
		} catch ( \DomainException $error ) {
			return null;
		}
		$variation = $owner->get_id() === $id ? $owner : wc_get_product( $id );
		if ( ! $variation || ! $variation->is_type( 'variation' ) || $product->get_id() !== $variation->get_parent_id() ) {
			return null;
		}
		$attributes = wc_get_formatted_variation( $variation, true, true );
		$stock = Stock::current( $owner->get_id() );
		return implode( ' · ', array_filter( array(
			$attributes ? wp_strip_all_tags( $attributes ) : '#' . $id,
			$variation->get_sku(),
			/* translators: %s: available stock quantity. */
			sprintf( __( 'Stock: %s', 'tallyquay' ), View::number( null === $stock ? null : (float) $stock ) ),
		) ) );
	}

	private static function fields( WC_Product $product ): bool {
		$variable   = $product->is_type( 'variable' );
		try {
			$page = $variable ? self::variations( $product ) : array( 'options' => array(), 'next' => 0 );
		} catch ( \Throwable $error ) {
			View::note( __( 'Variations could not be loaded. Reload to try again.', 'tallyquay' ), 'err' );
			return false;
		}
		$variations = $page['options'];
		$shared = $product->managing_stock();
		if ( $variable && ! $shared && ! $variations && ! $page['next'] ) {
			View::note( __( 'Enable stock management for the product or one of its variations to adjust stock.', 'tallyquay' ), 'info' );
			return false;
		}
		?>
		<div class="tallyquay-two">
			<?php if ( $variable ) : ?>
				<div class="tallyquay-field tallyquay-full">
					<label for="tallyquay-adjust-variation"><?php esc_html_e( 'Adjust stock for', 'tallyquay' ); ?></label>
					<select id="tallyquay-adjust-variation" name="variation_id" form="tallyquay-adjust-form" <?php echo $shared ? '' : 'required'; ?>>
						<option value=""><?php echo esc_html( $shared ? __( 'Product (shared stock)', 'tallyquay' ) : __( 'Choose a variation', 'tallyquay' ) ); ?></option>
						<?php foreach ( $variations as $variation ) : ?>
							<option value="<?php echo esc_attr( $variation['id'] ); ?>"><?php echo esc_html( $variation['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( $page['next'] ) : ?>
						<button type="button" class="tallyquay-btn tallyquay-secondary" id="tallyquay-more-variations" aria-controls="tallyquay-adjust-variation"
							data-product="<?php echo esc_attr( $product->get_id() ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'tallyquay_variations_' . $product->get_id() ) ); ?>"
							data-after="<?php echo esc_attr( $page['next'] ); ?>"><?php esc_html_e( 'Show more variations', 'tallyquay' ); ?></button>
						<span class="tallyquay-help" id="tallyquay-variation-error" role="status" hidden><?php esc_html_e( 'Variations could not be loaded. Try again.', 'tallyquay' ); ?></span>
					<?php endif; ?>
					<?php if ( $shared && $variations ) : ?>
						<span class="tallyquay-help"><?php esc_html_e( 'Variations with shared stock use the product balance.', 'tallyquay' ); ?></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="tallyquay-field">
				<label for="tallyquay-adjust-type"><?php esc_html_e( 'Change', 'tallyquay' ); ?></label>
				<select id="tallyquay-adjust-type" name="operation" form="tallyquay-adjust-form">
					<option value="increase"><?php esc_html_e( 'Add stock', 'tallyquay' ); ?></option>
					<option value="decrease"><?php esc_html_e( 'Remove stock', 'tallyquay' ); ?></option>
					<option value="set"><?php esc_html_e( 'Set stock quantity', 'tallyquay' ); ?></option>
				</select>
			</div>
			<div class="tallyquay-field">
				<label for="tallyquay-adjust-quantity"><?php esc_html_e( 'Quantity', 'tallyquay' ); ?></label>
				<input id="tallyquay-adjust-quantity" type="text" inputmode="decimal" name="quantity" form="tallyquay-adjust-form" maxlength="16" required>
			</div>
			<div class="tallyquay-field">
				<label for="tallyquay-adjust-reason"><?php esc_html_e( 'Reason', 'tallyquay' ); ?></label>
				<select id="tallyquay-adjust-reason" name="reason" form="tallyquay-adjust-form">
					<?php foreach ( Adjustment_Form::reasons( true ) as $key => $reason ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $reason ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="tallyquay-field">
				<label for="tallyquay-adjust-note"><?php esc_html_e( 'Note (optional)', 'tallyquay' ); ?></label>
				<input id="tallyquay-adjust-note" type="text" name="note" form="tallyquay-adjust-form" maxlength="255">
			</div>
			<div><button class="tallyquay-btn" form="tallyquay-adjust-form" type="submit"><?php esc_html_e( 'Preview adjustment', 'tallyquay' ); ?></button></div>
		</div>
		<?php
		return true;
	}

	public function form(): void {
		if ( ! Adjustments::can_edit( $this->form_product_id ) ) {
			return;
		}
		// The product editor has its own form. The stock controls belong to this sibling.
		?>
		<form id="tallyquay-adjust-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tallyquay_preview">
			<input type="hidden" name="kind" value="manual">
			<input type="hidden" name="product" value="<?php echo esc_attr( $this->form_product_id ); ?>">
			<?php wp_nonce_field( 'tallyquay_preview_' . $this->form_product_id, '_wpnonce', false ); ?>
		</form>
		<?php
	}
}

