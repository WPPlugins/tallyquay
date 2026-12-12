<?php
/**
 * Shared admin presentation helpers.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\History;
use Tallyquay\Ledger;
use Tallyquay\Logic\Quantity;
use Tallyquay\Logic\Reason;

defined( 'ABSPATH' ) || exit;

final class View {
	public const SVG_TAGS = array(
		'svg' => array( 'xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'aria-hidden' => true, 'focusable' => true ),
		'path' => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linejoin' => true ),
		'circle' => array( 'cx' => true, 'cy' => true, 'r' => true ),
	);
	public static function reasons(): array {
		return array(
			'baseline'              => __( 'Starting balance', 'tallyquay' ),
			Reason::ORDER_PLACED    => __( 'Order placed', 'tallyquay' ),
			Reason::ORDER_CANCELLED => __( 'Order stock restored', 'tallyquay' ),
			Reason::ORDER_REFUNDED  => __( 'Refund restocked', 'tallyquay' ),
			Reason::MANUAL          => __( 'Manual adjustment', 'tallyquay' ),
			Reason::CORRECTION      => __( 'History correction', 'tallyquay' ),
			Reason::UNDO            => __( 'Adjustment reversed', 'tallyquay' ),
			Reason::PRODUCT_EDIT    => __( 'Product edit', 'tallyquay' ),
			Reason::IMPORT          => __( 'Import', 'tallyquay' ),
			Reason::REST_API        => __( 'REST API', 'tallyquay' ),
			Reason::OTHER           => __( 'Other', 'tallyquay' ),
		);
	}

	public static function reason( array $entry ): string {
		if ( Reason::MANUAL === $entry['reason'] && 'correction' === ( $entry['detail'] ?? '' ) ) {
			return Adjustment_Form::reasons()['correction'];
		}
		if ( Reason::CORRECTION === $entry['reason'] && ! empty( $entry['reverses_id'] ) ) {
			return __( 'Correction undone', 'tallyquay' );
		}
		$key = \Tallyquay\History::reason( $entry );
		return self::reasons()[ $key ] ?? self::reasons()[ Reason::OTHER ];
	}

	public static function user( array $entry ): string {
		if ( $entry['display_name'] || $entry['user_id'] ) {
			return $entry['display_name'] ?: '#' . $entry['user_id'];
		}
		if ( isset( $entry['delta'] ) && 0.0 === (float) $entry['delta'] ) {
			return __( 'System', 'tallyquay' );
		}
		if ( 'frontend' === $entry['source'] && $entry['order_id'] && Reason::ORDER_PLACED === $entry['reason'] ) {
			return __( 'Customer checkout', 'tallyquay' );
		}
		return 'other' === $entry['source'] || ( 'frontend' === $entry['source'] && ! $entry['order_id'] )
			? __( 'Other / script', 'tallyquay' ) : __( 'System', 'tallyquay' );
	}

	public static function date( string $gmt ): string {
		return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}

	public static function number( ?float $value, int $precision = 4 ): string {
		if ( null === $value ) {
			return '—';
		}

		$plain = Quantity::format( round( $value, $precision ) );
		$point = strpos( $plain, '.' );
		return number_format_i18n( $value, false === $point ? 0 : strlen( $plain ) - $point - 1 );
	}

	/** Localize WooCommerce's displayed number without rounding it to ledger precision. */
	public static function stock_number( float $value ): string {
		$plain = (string) json_encode( $value );
		// Very small or large quantities may already be in scientific notation.
		if ( false !== stripos( $plain, 'e' ) ) {
			return $plain;
		}
		$point = strpos( $plain, '.' );
		return number_format_i18n( $value, false === $point ? 0 : strlen( $plain ) - $point - 1 );
	}

	public static function product_link( int $id, string $name, string $sku = '' ): void {
		if ( '' === $name ) {
			/* translators: %d is the product or variation ID. */
			$name = sprintf( __( 'Product #%d', 'tallyquay' ), $id );
		}

		$edit = get_edit_post_link( $id );
		if ( ! $edit && 'product_variation' === get_post_type( $id ) ) {
			$edit = get_edit_post_link( (int) wp_get_post_parent_id( $id ) );
		}

		if ( $edit ) {
			printf( '<a class="tallyquay-prod" href="%s">%s</a>', esc_url( $edit ), esc_html( $name ) );
		} else {
			echo esc_html( $name );
		}
		if ( '' !== $sku ) {
			printf( '<div class="tallyquay-sku">%s</div>', esc_html( $sku ) );
		}
	}

	public static function url( string $tab, array $args = array() ): string {
		if ( in_array( $tab, array( 'history', 'overview' ), true ) ) {
			$args['tallyquay_filter_nonce'] = wp_create_nonce( 'tallyquay_filter_' . $tab );
		}
		return add_query_arg(
			array(
				'page' => 'tallyquay',
				'tab'  => $tab,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	public static function filter_input( string $tab, array $keys ): array {
		$input = History::query_fields( array( 'tallyquay_filter_nonce' ) );
		if ( ! wp_verify_nonce( History::field( $input, 'tallyquay_filter_nonce' ), 'tallyquay_filter_' . $tab ) ) {
			return array();
		}
		return History::query_fields( $keys );
	}

	public static function stylesheet( string $plugin_file ): void {
		wp_enqueue_style( 'tallyquay-admin', plugins_url( 'assets/admin.css', $plugin_file ), array(), \Tallyquay\VERSION );
	}

	public static function brand_icon( int $size ): string {
		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false">'
			. '<path d="M9 5l7-3 6 3v11l-6 3-7-3z M9 5l7 3 6-3 M16 8v11" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>'
			. '<circle cx="2" cy="21" r="0.9"/><circle cx="4.3" cy="18.7" r="1.05"/><circle cx="6.6" cy="16.4" r="1.2"/></svg>',
			$size
		);
	}

	public static function icon( string $name, int $size = 18 ): void {
		$shapes = array(
			'trail' => '<path d="M4 7h10M4 12h16M4 17h7"/><circle cx="18" cy="7" r="2"/><circle cx="14" cy="17" r="2"/>',
			'box'   => '<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>',
			'alert' => '<path d="M12 3.5 21.5 20h-19z"/><path d="M12 10v4.5M12 17.2v.1"/>',
			'down'  => '<path d="M12 4v11M7.5 10.5 12 15l4.5-4.5M5 20h14"/>',
			'pm'    => '<path d="M12 4v8M8 8h8M8 18h8"/>',
			'check' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 3 3 5-6"/>',
		);
		printf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%2$s</svg>',
			absint( $size ),
			wp_kses( $shapes[ $name ] ?? '', self::SVG_TAGS )
		);
	}

	public static function delta( ?float $value ): void {
		$class = $value > 0 ? 'tallyquay-pos' : ( $value < 0 ? 'tallyquay-neg' : '' );
		$text  = null === $value || 0.0 === $value ? '—' : ( $value > 0 ? '+' : '−' ) . self::number( abs( $value ) );
		printf( '<span class="tallyquay-delta tallyquay-num %s">%s</span>', esc_attr( $class ), esc_html( $text ) );
	}

	public static function note( string $text, string $kind = 'ok', string $link = '', string $label = '', string $anchor = '' ): void {
		?>
		<div class="tallyquay-note tallyquay-<?php echo esc_attr( $kind ); ?><?php echo $link ? '' : ' notice inline is-dismissible'; ?>" role="<?php echo 'err' === $kind ? 'alert' : 'status'; ?>"
			<?php if ( $anchor ) : ?>id="<?php echo esc_attr( $anchor ); ?>" tabindex="-1"<?php endif; ?>>
			<?php self::icon( 'err' === $kind ? 'alert' : 'check' ); ?>
			<span><?php echo esc_html( $text ); ?>
				<?php if ( $link ) : ?><a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $label ); ?></a><?php endif; ?>
			</span>
		</div>
		<?php
	}

	public static function empty_state( string $title, string $message, string $url = '', string $label = '' ): void {
		?>
		<div class="tallyquay-empty" role="status">
			<?php self::icon( 'trail', 40 ); ?>
			<h3><?php echo esc_html( $title ); ?></h3>
			<?php if ( '' !== $message ) : ?><p><?php echo esc_html( $message ); ?></p><?php endif; ?>
			<?php if ( $url ) : ?><a class="tallyquay-btn tallyquay-secondary" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a><?php endif; ?>
		</div>
		<?php
	}

	public static function pager( string $summary, string $url, int $page, int $pages, array $args = array() ): void {
		?>
		<nav class="tallyquay-pager" aria-label="<?php esc_attr_e( 'Pagination', 'tallyquay' ); ?>">
			<span class="tallyquay-num"><?php echo esc_html( $summary ); ?></span>
			<div class="tallyquay-page-links">
				<?php if ( $page > 1 ) : ?>
					<a rel="prev" href="<?php echo esc_url( add_query_arg( array( 'paged' => $page - 1 ) + $args, $url ) ); ?>"><?php esc_html_e( 'Previous', 'tallyquay' ); ?></a>
				<?php endif; ?>
				<span class="tallyquay-num"><?php
					/* translators: 1: current page, 2: total pages. */
					echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'tallyquay' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) );
				?></span>
				<?php if ( $page < $pages ) : ?>
					<a rel="next" href="<?php echo esc_url( add_query_arg( array( 'paged' => $page + 1 ) + $args, $url ) ); ?>"><?php esc_html_e( 'Next', 'tallyquay' ); ?></a>
				<?php endif; ?>
			</div>
		</nav>
		<?php
	}

	public static function entry_reason( array $entry, bool $details = true ): void {
		$reason = self::reason( $entry );
		if ( ! empty( $entry['reverses_id'] ) ) {
			/* translators: 1: movement reason, 2: original ledger entry number. */
			$reason = sprintf( __( '%1$s · reverses #%2$d', 'tallyquay' ), $reason, $entry['reverses_id'] );
		}
		echo esc_html( $reason );
		if ( $details && $entry['order_id'] ) {
			$order_id = (int) $entry['order_id'];
			$url      = current_user_can( 'edit_shop_order', $order_id ) ? get_edit_post_link( $order_id, 'raw' ) : '';
			if ( current_user_can( 'edit_shop_orders' ) && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$url = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order_id );
			}
			echo ' ';
			if ( $url ) {
				printf( '<a href="%s">#%d</a>', esc_url( $url ), absint( $order_id ) );
			} else {
				printf( '#%d', absint( $order_id ) );
			}
			if ( ! empty( $entry['order_item_id'] ) ) {
				/* translators: %d is the WooCommerce order item ID. */
				echo esc_html( ' · ' . sprintf( __( 'Item #%d', 'tallyquay' ), $entry['order_item_id'] ) );
			}
		}
		if ( 'set_estimate' === ( $entry['detail'] ?? '' ) ) {
			echo ' ' . esc_html__( '(estimated change)', 'tallyquay' );
		}
		$detail = $entry['detail'] ?? '';
		$detail = 'correction' === $detail ? '' : ( Adjustment_Form::reasons()[ $detail ] ?? '' );
		foreach ( array_filter( array( $detail, $details ? $entry['note'] : '' ) ) as $text ) {
			echo esc_html( ' · ' . $text );
		}
		if ( in_array( $entry['reason'], array( Reason::MANUAL, Reason::CORRECTION, Reason::UNDO ), true ) ) {
			/* translators: %d is the stock history entry ID. */
			printf( '<div class="tallyquay-help">%s</div>', esc_html( sprintf( __( 'Entry #%d', 'tallyquay' ), $entry['id'] ) ) );
		}
	}

	public static function balance( array $entry ): void {
		echo esc_html( self::number( Ledger::observed_balance( $entry ) ) );
	}

	public static function export_form( string $action, array $args = array() ): void {
		?>
		<form class="tallyquay-actions tallyquay-export" method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action, '_wpnonce', false ); ?>
			<?php foreach ( $args as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>
			<div class="tallyquay-field">
				<label for="tallyquay-csv-format"><?php esc_html_e( 'CSV format', 'tallyquay' ); ?></label>
				<select id="tallyquay-csv-format" name="csv_format">
					<option value="comma"><?php esc_html_e( 'CSV (comma)', 'tallyquay' ); ?></option>
					<option value="excel"><?php esc_html_e( 'CSV for Excel (semicolon)', 'tallyquay' ); ?></option>
				</select>
			</div>
			<button class="tallyquay-btn tallyquay-secondary" type="submit"><?php self::icon( 'down', 16 ); ?><?php esc_html_e( 'Export CSV', 'tallyquay' ); ?></button>
		</form>
		<?php
		Export::sku_import_hint();
	}

	public static function scroll_hint(): void {
		echo '<p class="tallyquay-scroll-hint tallyquay-help">' . esc_html__( 'Scroll sideways to see more columns.', 'tallyquay' ) . '</p>';
	}
}
