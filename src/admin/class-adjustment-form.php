<?php
/**
 * Manual stock adjustment preview and confirmation.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Access;
use Tallyquay\Adjustments;
use Tallyquay\History;
use Tallyquay\Stock;

defined( 'ABSPATH' ) || exit;

final class Adjustment_Form {
	private Adjustments $adjustments;
	private string $plugin_file;

	public function __construct( Adjustments $adjustments, string $plugin_file ) {
		$this->adjustments = $adjustments;
		$this->plugin_file = $plugin_file;
	}

	public function register(): void {
		add_action( 'admin_post_tallyquay_preview', array( $this, 'preview' ) );
		add_action( 'admin_post_tallyquay_confirm', array( $this, 'confirm' ) );
	}

	public static function reasons( bool $ordinary = false ): array {
		$reasons = array(
			'delivery' => __( 'Delivery', 'tallyquay' ),
			'stocktake' => __( 'Stocktake', 'tallyquay' ),
			'damaged' => __( 'Damaged', 'tallyquay' ),
			'return' => __( 'Return', 'tallyquay' ),
			'other' => __( 'Other', 'tallyquay' ),
			'correction' => __( 'Correction', 'tallyquay' ),
		);
		return $ordinary ? array_intersect_key( $reasons, array_flip( Adjustments::DETAILS ) ) : $reasons;
	}

	public function preview(): void {
		if ( 'POST' !== History::field( $_SERVER, 'REQUEST_METHOD' ) ) {
			wp_die( esc_html__( 'This stock adjustment is unavailable.', 'tallyquay' ), '', array( 'response' => 403 ) );
		}
		$this->render_request();
		exit;
	}

	public function render_request(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The gate validates the request method and action nonce before using the payload.
		$input = $_POST;
		$id = History::id( $input, 'product' );
		$selected = History::id( $input, 'variation_id' );
		$kind = History::field( $input, 'kind' ) ?: 'manual';
		$context = array(
			'products' => array_filter( array( $id, $selected ) ),
			'nonce' => 'tallyquay_preview_' . $id, 'value' => History::field( $input, '_wpnonce' ),
		);
		if ( ! $id || ! Access::gate( 'preview', $context ) ) {
			wp_die( esc_html__( 'This stock adjustment is unavailable.', 'tallyquay' ), '', array( 'response' => 403 ) );
		}
		try {
			if ( isset( $input['variation_id'] ) && ( ! is_string( $input['variation_id'] )
				|| ( '' !== History::field( $input, 'variation_id' ) && ! $selected ) ) ) {
				throw new \DomainException( esc_html( 'invalid_fields' ) );
			}
			if ( $selected ) {
				$variation = wc_get_product( $selected );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || $variation->get_parent_id() !== $id ) {
					throw new \DomainException( esc_html( 'invalid_product' ) );
				}
			}
			$preview = Adjustments::preview( $selected ?: $id, $kind, $input );
			$token = Adjustments::issue( $preview );
		} catch ( \DomainException $error ) {
			self::redirect( $id, self::error_status( $error ) );
			return;
		} catch ( \Throwable $error ) {
			self::redirect( $id, 'unavailable' );
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		View::stylesheet( $this->plugin_file );
		nocache_headers();
		$product = wc_get_product( $id );
		$back = get_edit_post_link( $product && $product->get_parent_id() ? $product->get_parent_id() : $id, 'raw' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Confirm stock adjustment', 'tallyquay' ); ?></title>
			<?php wp_print_styles( 'tallyquay-admin' ); ?>
		</head>
		<body class="tallyquay-app">
		<main class="tallyquay-preview">
			<h1><?php esc_html_e( 'Confirm stock adjustment', 'tallyquay' ); ?></h1>
			<section class="tallyquay-panel">
				<p><?php
					/* translators: 1: selected product name, 2: product ID. */
					echo esc_html( sprintf( __( 'Selected product: %1$s (#%2$d)', 'tallyquay' ), $preview['product_name'], $preview['requested'] ) );
				?></p>
				<p><?php
					/* translators: 1: stock owner's product name, 2: product ID. */
					echo esc_html( sprintf( __( 'Stock owner: %1$s (#%2$d)', 'tallyquay' ), $preview['owner_name'], $preview['route']['owner'] ) );
				?></p>
				<p><?php esc_html_e( 'Estimated stock after adjustment', 'tallyquay' ); ?></p>
				<div class="tallyquay-big tallyquay-num"><?php echo esc_html( View::number( $preview['before'] ) . ' → ' . View::number( $preview['after'] ) ); ?>
							(<?php View::delta( $preview['delta'] ); ?>)</div>
				<p><?php esc_html_e( 'Relative change sent to WooCommerce:', 'tallyquay' ); ?> <?php View::delta( $preview['delta'] ); ?></p>
				<p><?php echo esc_html( self::reasons()[ $preview['detail'] ] ); ?></p>
				<?php if ( '' !== $preview['note'] ) : ?><p><?php echo esc_html( $preview['note'] ); ?></p><?php endif; ?>
				<?php if ( $preview['prior_reversal'] ) : ?>
					<p><?php
						/* translators: 1: original adjustment ID, 2: reversal ID. */
						echo esc_html( sprintf( __( 'Entry #%1$d was already reversed by #%2$d', 'tallyquay' ), $preview['reverses_id'], $preview['prior_reversal'] ) );
					?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Concurrent changes can alter the resulting balance and stock can go below zero. WooCommerce applies its own quantity precision.', 'tallyquay' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="tallyquay_confirm">
					<input type="hidden" name="product" value="<?php echo esc_attr( $preview['requested'] ); ?>">
					<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
					<?php wp_nonce_field( 'tallyquay_confirm_' . $preview['requested'], '_wpnonce', false ); ?>
					<button type="submit" class="tallyquay-btn"><?php esc_html_e( 'Apply adjustment', 'tallyquay' ); ?></button>
					<a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'tallyquay' ); ?></a>
				</form>
			</section>
		</main>
		</body>
		</html>
		<?php
	}

	public function confirm(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The gate verifies this action nonce before consuming a confirmation.
		$id = History::id( $_POST, 'product' );
		if ( ! Access::gate( 'confirm', array(
			'products' => array( $id ),
			'nonce' => 'tallyquay_confirm_' . $id, 'value' => History::field( $_POST, '_wpnonce' ),
		) ) ) {
			wp_die( esc_html__( 'This stock adjustment is unavailable.', 'tallyquay' ), '', array( 'response' => 403 ) );
		}
		try {
			$token = isset( $_POST['token'] ) && is_string( $_POST['token'] )
				? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
			$reported = $this->adjustments->confirm( $id, $token );
		} catch ( \DomainException $error ) {
			self::redirect( $id, self::error_status( $error ) );
			return;
		} catch ( \Throwable $error ) {
			self::redirect( $id, 'unavailable' );
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::redirect( $id, $reported ? 'sent' : 'no_report', true );
	}

	private static function error_status( \DomainException $error ): string {
		$status = $error->getMessage();
		return in_array( $status, array(
			'unsupported_stock_store', 'stock_amount_mismatch', 'stock_unavailable', 'stock_read_mismatch',
			'product_type_unknown', 'stock_precision_whole', 'stock_precision',
			'stock_route_changed', 'reverse_stock_changed',
		), true ) ? $status : 'invalid';
	}

	private static function redirect( int $id, string $status, bool $sent = false ): void {
		$target = wp_get_post_parent_id( $id ) ?: $id;
		$args = array( 'tallyquay_adjustment' => $status );
		if ( $sent ) {
			$args['tallyquay_requested'] = $id;
		}
		wp_safe_redirect( add_query_arg( $args, get_edit_post_link( $target, 'raw' ) ) );
		exit;
	}

	public static function reverse_button( array $entry ): void {
		if ( ! Adjustments::can_reverse( $entry ) ) {
			return;
		}
		$id = (int) $entry['product_id'];
		static $forms = 0;
		$form = 'tallyquay-reverse-' . ++$forms;
		// The product meta box is inside the product editor's form.
		add_action( 'admin_footer', static function () use ( $form, $id, $entry ): void {
			?>
			<form id="<?php echo esc_attr( $form ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tallyquay_preview">
				<input type="hidden" name="product" value="<?php echo esc_attr( $id ); ?>">
				<input type="hidden" name="kind" value="reverse">
				<input type="hidden" name="entry" value="<?php echo esc_attr( $entry['id'] ); ?>">
				<?php wp_nonce_field( 'tallyquay_preview_' . $id, '_wpnonce', false ); ?>
			</form>
			<?php
		} );
		?>
		<button type="submit" class="button-link" form="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Reverse', 'tallyquay' ); ?></button>
		<?php
	}

	public static function notice( string $origin, int $context = 0, bool $custom_storage = false ): void {
		if ( 'product' !== $origin || ! Adjustments::can_edit( $context ) ) {
			return;
		}
		$input = History::query_fields( array( 'tallyquay_adjustment', 'tallyquay_requested' ) );
		$status = History::field( $input, 'tallyquay_adjustment' );
		if ( 'sent' === $status || 'no_report' === $status ) {
			self::stock_notice( $context, History::id( $input, 'tallyquay_requested' ) );
			if ( 'no_report' === $status ) {
				View::note( __( 'WooCommerce did not report a stock change. Check the product before trying again.', 'tallyquay' ), 'info' );
			}
		}
		if ( $custom_storage || 'unsupported_stock_store' === $status ) {
			View::note( Stock::storage_notice(), 'info' );
		} elseif ( 'stock_amount_mismatch' === $status ) {
			View::note( Stock::mismatch_notice(), 'err' );
		} elseif ( 'stock_read_mismatch' === $status ) {
			View::note( __( 'The stock quantity read from WooCommerce differed from the quantity read from the database. The adjustment was not sent. Open a new preview to try again.', 'tallyquay' ), 'info' );
		} elseif ( 'product_type_unknown' === $status ) {
			View::note( Stock::unsupported_type_notice( '' ), 'info' );
		} elseif ( 'stock_unavailable' === $status ) {
			View::note( __( 'The current stock could not be verified. Open a new preview to try again.', 'tallyquay' ), 'info' );
		} elseif ( 'stock_precision_whole' === $status ) {
			View::note( __( 'This change is not possible with the store\'s stock precision (whole units only).', 'tallyquay' ), 'info' );
		} elseif ( 'stock_precision' === $status ) {
			View::note( __( 'This change is not possible with the store\'s stock precision (up to four decimal places).', 'tallyquay' ), 'info' );
		} elseif ( 'stock_route_changed' === $status ) {
			View::note( __( 'The product\'s stock settings changed. Open a new preview.', 'tallyquay' ), 'info' );
		} elseif ( 'reverse_stock_changed' === $status ) {
			View::note( __( 'This entry was recorded on a different stock (the product\'s stock settings changed since). Make a manual adjustment instead.', 'tallyquay' ), 'info' );
		} elseif ( 'invalid' === $status ) {
			View::note( __( 'This confirmation is invalid or expired. Open a new preview to make an adjustment.', 'tallyquay' ), 'err' );
		} elseif ( 'unavailable' === $status ) {
			View::note( __( 'The adjustment request encountered an error. Check current stock before making another adjustment.', 'tallyquay' ), 'err' );
		}
	}

	private static function stock_notice( int $context, int $requested ): void {
		try {
			if ( $requested && ( $requested === $context || $context === wp_get_post_parent_id( $requested ) )
				&& function_exists( 'wc_get_product' ) && Adjustments::can_edit( $requested ) ) {
				clean_post_cache( $context );
				if ( $requested !== $context ) {
					clean_post_cache( $requested );
				}
				$product = wc_get_product( $requested );
				$owner_id = $product ? $product->get_stock_managed_by_id() : 0;
				if ( $owner_id && Adjustments::can_edit( $owner_id ) ) {
					clean_post_cache( $owner_id );
					$owner = wc_get_product( $owner_id );
					$stock = $owner ? $owner->get_stock_quantity() : null;
					if ( is_numeric( $stock ) && is_finite( (float) $stock ) ) {
						/* translators: 1: current stock owner's product name, 2: current stock. */
						View::note( sprintf( __( 'Sent to WooCommerce. Current stock of %1$s: %2$s.', 'tallyquay' ),
							$owner->get_name(), View::stock_number( (float) $stock ) ), 'info' );
						return;
					}
				}
			}
		} catch ( \Throwable $error ) {
			// A later stock read can fail independently of dispatch.
		}
		View::note( __( 'Sent to WooCommerce. Current stock is unavailable.', 'tallyquay' ), 'info' );
	}
}
