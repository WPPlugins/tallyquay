<?php
/**
 * Inventory summary, reorder list and stock planning export.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Catalog;
use Tallyquay\History;
use Tallyquay\Order_Sales;
use Tallyquay\Settings;
use Tallyquay\Stock;
use Tallyquay\Logic\Csv;

defined( 'ABSPATH' ) || exit;

final class Overview_Tab {
	public static function render( bool $history_available = true ): void {
		$input = View::filter_input( 'overview', array( 'paged', 'reorder_only', 'q', 'after' ) );
		$page = max( 1, History::id( $input, 'paged' ) );
		$reorder_only = '0' !== History::field( $input, 'reorder_only' );
		$search = wp_html_excerpt( History::field( $input, 'q' ), 150 );
		$after = History::id( $input, 'after' );
		$args = array( 'after' => $after, 'reorder_only' => $reorder_only ? '1' : '0', 'q' => $search );
		try {
			$data = Catalog::overview( $page, $reorder_only, $search, $after, $history_available );
		} catch ( \Throwable $error ) {
			echo '<section class="tallyquay-panel">';
			View::note( __( 'The inventory overview could not load. Check WooCommerce and reload the page.', 'tallyquay' ), 'err' );
			echo '</section>';
			return;
		}
		$movements = $data['movements'];
		$cards = $data['stock_available'] ? array(
			array( 'alert', __( 'Running low', 'tallyquay' ), number_format_i18n( $data['low'] ), __( 'products at or below their threshold', 'tallyquay' ) ),
			array( 'box', __( 'Out of stock', 'tallyquay' ), number_format_i18n( $data['out'] ), '' ),
		) : array();
		if ( $movements ) {
			$cards[] = array(
				'pm', __( 'Movements, 7 days', 'tallyquay' ),
				number_format_i18n( $movements['total'] ) . ( $movements['limited'] ? '+' : '' ),
				/* translators: 1: quantity added, 2: quantity removed. */
				sprintf( __( 'Stock units: +%1$s in · −%2$s out', 'tallyquay' ), View::number( $movements['added'] ), View::number( $movements['removed'] ) )
					. ' ' . __( 'Excludes history corrections and changes with zero or unknown quantities.', 'tallyquay' )
			);
		}
		if ( $cards ) :
			?>
		<div class="tallyquay-grid">
			<?php foreach ( $cards as list( $icon, $label, $value, $sub ) ) : ?>
				<section class="tallyquay-card">
					<h2><?php View::icon( $icon ); ?><?php echo esc_html( $label ); ?></h2>
					<div class="tallyquay-big tallyquay-num"><?php echo esc_html( $value ); ?></div>
					<?php if ( '' !== $sub ) : ?><div class="tallyquay-sub"><?php echo esc_html( $sub ); ?></div><?php endif; ?>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
		endif;
		if ( ! $data['stock_available'] ) {
			echo '<section class="tallyquay-panel">';
			View::note( Stock::storage_notice(), 'info' );
			echo '</section>';
			return;
		}
		?>
		<section class="tallyquay-panel" aria-labelledby="tallyquay-reorder-heading">
			<header>
				<div><h2 id="tallyquay-reorder-heading"><?php esc_html_e( 'Reorder list', 'tallyquay' ); ?></h2>
					<p><?php
						/* translators: 1: supplier lead time in days, 2: safety cover in days. */
						echo esc_html( sprintf( __( 'Lead time %1$s days + %2$s days cover. Sales estimate from 30 days of WooCommerce orders.', 'tallyquay' ), number_format_i18n( $data['settings']['lead_days'] ), number_format_i18n( $data['settings']['buffer_days'] ) ) );
						?> <a href="<?php echo esc_url( View::url( 'settings' ) ); ?>"><?php esc_html_e( 'Change settings', 'tallyquay' ); ?></a>
					</p>
					<?php if ( $data['managed'] || $data['next'] || $after ) : ?>
						<p><?php esc_html_e( 'The CSV uses current stock and the latest available sales estimate for this catalog batch. It can differ from the displayed list.', 'tallyquay' ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( $data['managed'] || $data['next'] || $after ) : ?>
					<?php View::export_form( 'tallyquay_export_reorder', $args + array( 'before' => $data['before'] ) ); ?>
				<?php endif; ?>
			</header>
			<?php if ( $data['managed'] ) : ?>
				<form class="tallyquay-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="tallyquay">
					<input type="hidden" name="tab" value="overview">
					<?php wp_nonce_field( 'tallyquay_filter_overview', 'tallyquay_filter_nonce', false ); ?>
					<div class="tallyquay-field tallyquay-search">
						<label for="tallyquay-reorder-search"><?php esc_html_e( 'Product or SKU', 'tallyquay' ); ?></label>
						<input type="search" id="tallyquay-reorder-search" name="q" maxlength="150" value="<?php echo esc_attr( $search ); ?>">
					</div>
					<input type="hidden" name="reorder_only" value="0">
					<label class="tallyquay-filter-check"><input type="checkbox" name="reorder_only" value="1" <?php checked( $reorder_only ); ?>> <?php esc_html_e( 'Needs reorder only', 'tallyquay' ); ?></label>
					<button class="tallyquay-btn" type="submit"><?php esc_html_e( 'Filter', 'tallyquay' ); ?></button>
					<?php if ( ! $reorder_only || '' !== $search ) : ?>
						<a class="tallyquay-filter-clear" href="<?php echo esc_url( View::url( 'overview' ) ); ?>"><?php esc_html_e( 'Clear filters', 'tallyquay' ); ?></a>
					<?php endif; ?>
				</form>
			<?php endif; ?>
			<?php
			if ( $data['limited'] ) {
				View::note( __( 'Estimate limited. Some order or refund data could not be included.', 'tallyquay' ), 'info' );
			}
			if ( $data['cutoff'] ) {
				/* translators: %s is the date and time through which orders were selected. */
				View::note( sprintf( __( 'Order estimate through %s UTC.', 'tallyquay' ), gmdate( 'Y-m-d H:i:s', $data['cutoff'] ) ), 'info' );
			}
			if ( $data['pending'] || $data['refreshing'] || $data['sales_error'] || $data['sales_paused'] || $data['order_limited'] ) {
				self::calculation_status();
			}
			if ( ! $data['managed'] && ( $after || $data['next'] ) ) {
				View::note( __( 'No stock-managed products in this catalog batch.', 'tallyquay' ), 'info' );
			} elseif ( ! $data['managed'] ) {
				View::empty_state( __( 'No products manage stock', 'tallyquay' ), __( 'Enable stock management in WooCommerce and on a product to see it here.', 'tallyquay' ), admin_url( 'edit.php?post_type=product' ), __( 'View products', 'tallyquay' ) );
			} elseif ( $data['items'] ) {
				self::table( $data['items'], $data['order_limited'] );
				$first = ( $data['page'] - 1 ) * Catalog::PAGE_SIZE + 1;
				/* translators: 1: first row, 2: last row, 3: total products. */
				$summary = sprintf( __( '%1$s–%2$s of %3$s products', 'tallyquay' ), number_format_i18n( $first ), number_format_i18n( $first + count( $data['items'] ) - 1 ), number_format_i18n( $data['total'] ) );
				View::pager( $summary, View::url( 'overview' ), $data['page'], $data['total_pages'], array_map( 'rawurlencode', $args ) );
			} elseif ( ! $data['pending'] ) {
				View::empty_state(
					__( 'No products match these filters.', 'tallyquay' ),
					__( 'Search for a different product or clear “Needs reorder only” to see more products.', 'tallyquay' ),
					View::url( 'overview', array( 'reorder_only' => '0' ) ),
					__( 'Show all products', 'tallyquay' )
				);
			}
			if ( $data['next'] || $after ) {
				View::note( __( 'Inventory counts, sorting and filters apply to this catalog batch.', 'tallyquay' ), 'info' );
				if ( $data['next'] ) {
					View::note( __( 'More products may be available.', 'tallyquay' ), 'info', View::url( 'overview', array_replace( $args, array( 'after' => $data['next'] ) ) ), __( 'Next catalog batch', 'tallyquay' ) );
				}
			}
			?>
		</section>
		<?php
	}

	private static function calculation_status(): void {
		$now = time();
		$status = Order_Sales::status( $now );
		if ( Order_Sales::PAUSED === $status ) {
			View::note( __( 'Paused: stock management off.', 'tallyquay' ), 'info' );
			return;
		}
		if ( Order_Sales::ORDER_LIMITED === $status ) {
			/* translators: %s is the maximum number of orders per forecast window. */
			View::note( sprintf( __( 'Forecast limited: more than %s orders in the window', 'tallyquay' ), number_format_i18n( Order_Sales::ORDER_LIMIT ) ), 'info' );
			return;
		}
		if ( 'failed' === $status ) {
			View::note( __( 'The forecast encountered a storage error. Try calculating again.', 'tallyquay' ), 'err' );
		}
		$scheduled = Order_Sales::next_run();
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$message = __( 'Automatic WP-Cron spawning is disabled. A server cron can still run the calculation.', 'tallyquay' );
		} elseif ( ! $scheduled ) {
			$message = __( 'WordPress has no scheduled run for the reorder calculation.', 'tallyquay' );
		} elseif ( $scheduled < $now - 5 * MINUTE_IN_SECONDS ) {
			$message = __( 'The scheduled reorder calculation is overdue. WP-Cron may be delayed or unable to run.', 'tallyquay' );
		} else {
			/* translators: %s: scheduled date and time in the site timezone. */
			$message = sprintf( __( 'Next scheduled reorder calculation: %s.', 'tallyquay' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $scheduled ) );
		}
		View::note( $message, 'info' );
		?>
		<form class="tallyquay-filters" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tallyquay_calculate_reorder">
			<?php wp_nonce_field( 'tallyquay_calculate_reorder' ); ?>
			<button class="tallyquay-btn" type="submit"><?php esc_html_e( 'Calculate now', 'tallyquay' ); ?></button>
			<span><?php esc_html_e( 'Processes one sales batch. Repeat while reorder quantities are still pending.', 'tallyquay' ); ?></span>
		</form>
		<?php
	}

	public static function calculate(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The gate validates the action nonce.
		Page::require_manager( 'calculate', array( 'method' => 'POST', 'nonce' => 'tallyquay_calculate_reorder', 'value' => History::field( $_POST, '_wpnonce' ) ) );
		$status = Order_Sales::refresh();
		if ( 'failed' === $status ) {
			wp_die( esc_html__( 'The reorder calculation failed. Return to Overview and try again.', 'tallyquay' ), '', array( 'response' => 503, 'back_link' => true ) );
		}
		wp_safe_redirect( View::url( 'overview' ) );
		exit;
	}

	private static function table( array $items, bool $order_limited ): void {
		?>
		<?php View::scroll_hint(); ?>
		<div class="tallyquay-scroll" role="region" aria-labelledby="tallyquay-reorder-heading" tabindex="0">
			<table class="tallyquay-table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Products to reorder', 'tallyquay' ); ?></caption>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Product', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'In stock', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Sold, 30 days', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Per day', 'tallyquay' ); ?></th>
					<th scope="col" aria-sort="ascending" class="tallyquay-right"><?php esc_html_e( 'Days left', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Suggested order', 'tallyquay' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'tallyquay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td><?php View::product_link( $item['id'], $item['title'], $item['sku'] ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( View::number( $item['stock'] ) ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( View::number( $item['sold'] ) ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( View::number( $item['velocity'], 1 ) ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( View::number( $item['days_left'], 0 ) ); ?></td>
						<td class="tallyquay-right tallyquay-num"><strong><?php echo esc_html( View::number( $item['recommended'], 0 ) ); ?></strong></td>
						<td><span class="tallyquay-badge tallyquay-<?php echo esc_attr( $order_limited ? 'info' : $item['status'] ); ?>"><?php echo esc_html( $order_limited ? self::limit_label() : self::status( $item ) ); ?></span></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function limit_label(): string {
		return __( 'Forecast limited', 'tallyquay' );
	}

	private static function status( array $item ): string {
		if ( 'unsupported_type' === $item['status'] ) {
			return Stock::unsupported_type_notice( $item['unsupported_type'] );
		}
		$labels = array(
			'out' => __( 'Reorder now', 'tallyquay' ),
			'low' => __( 'Low', 'tallyquay' ),
			'ok'  => __( 'Enough', 'tallyquay' ),
			'info' => __( 'Calculating', 'tallyquay' ),
			'unknown' => __( 'Unknown', 'tallyquay' ),
			'stock_amount_mismatch' => Stock::mismatch_notice(),
		);
		return $labels[ $item['status'] ];
	}

	public static function export(): void {
		$nonce = History::query_fields( array( '_wpnonce' ) );
		Page::require_manager( 'reorder_export', array( 'nonce' => 'tallyquay_export_reorder', 'value' => History::field( $nonce, '_wpnonce' ) ) );
		$input = History::query_fields( array( 'csv_format', 'reorder_only', 'q', 'after', 'before', 'csv_download' ) );
		$excel = 'excel' === History::field( $input, 'csv_format' );
		$reorder_only = '0' !== History::field( $input, 'reorder_only' );
		$search = wp_html_excerpt( History::field( $input, 'q' ), 150 );
		if ( ! \Tallyquay\Ledger::available() ) {
			wp_die( esc_html__( 'History is unavailable. Repair the history table in Tallyquay Settings.', 'tallyquay' ), '', array( 'response' => 503 ) );
		}
		$after = History::id( $input, 'after' );
		$before = History::field( $input, 'before' );
		$download = '1' === History::field( $input, 'csv_download' );
		Export::run( static function () use ( $excel, $reorder_only, $search, $after, $before, $download ): void {
			$before = '' === $before ? Catalog::overview( 1, $reorder_only, $search, $after, false )['before'] : History::id( array( 'before' => $before ), 'before' );
			$batch = Catalog::inventory( $after, Export::LIMIT, $before );
			$rows = $batch['rows'];
			$more = $batch['next'] > 0;
			$next = '';
			if ( $more ) {
				$args = array( 'csv_format' => $excel ? 'excel' : 'comma', 'q' => $search, 'reorder_only' => $reorder_only ? '1' : '0', 'before' => $before );
				$next = Export::url( 'tallyquay_export_reorder', $args + array( 'after' => $batch['next'] ) );
				if ( ! $download ) {
					$current = Export::url( 'tallyquay_export_reorder', $args + array( 'after' => $after, 'csv_download' => '1' ) );
					Export::part( $current, $next, View::url( 'overview' ) );
					return;
				}
			}
			Export::send( 'tallyquay-reorder.csv', static function ( $stream ) use ( $rows, $reorder_only, $search, $excel ): void {
				self::write_csv( $stream, $rows, $reorder_only, $search, $excel );
			}, $next );
		} );
	}

	/** @param resource $stream The CSV output stream. */
	public static function write_csv( $stream, array $rows, bool $reorder_only, string $search, bool $excel ): void {
		$now = time();
		$settings = Settings::get();
		$threshold = Settings::low_threshold( $settings );
		$estimate = Order_Sales::estimate( $now );
		$sales = $estimate['sales'] ?? null;
		$limited = 'limited' === ( $estimate['status'] ?? '' );
		$job_status = Order_Sales::status( $now );
		$estimate_status = $estimate['status'] ?? ( 'pending' === $job_status ? 'pending' : 'unavailable' );
		$calculation_status = array(
			'failed' => 'storage_error', 'pending' => 'pending',
			Order_Sales::PAUSED => Order_Sales::PAUSED, Order_Sales::ORDER_LIMITED => Order_Sales::ORDER_LIMITED,
		)[ $job_status ] ?? 'idle';
		$cutoff = empty( $estimate['cutoff'] ) ? '' : gmdate( 'Y-m-d H:i:s', $estimate['cutoff'] );
		$estimate_cells = array( Csv::escape( $estimate_status ), Csv::escape( $cutoff ), Csv::escape( $calculation_status ) );
		$limit_label = Order_Sales::ORDER_LIMITED === $job_status ? self::limit_label() : null;
		$separator = $excel ? ';' : ',';
		Export::header( $stream, array( 'product_id', 'product', 'sku', 'stock', 'sold_30_days', 'per_day', 'days_left', 'suggested_order', 'status', 'estimate_status', 'estimate_cutoff_gmt', 'calculation_status' ), $separator );
		$has_matches = false;
		foreach ( $rows as $item ) {
			$row = Catalog::forecast( $item, $settings, $threshold, $sales, $limited );
			if ( ! Catalog::matches( $row, $reorder_only, $search ) ) {
				continue;
			}
			$has_matches = true;
			$velocity = null === $row['velocity'] ? null : round( $row['velocity'], 1 );
			$days = null === $row['days_left'] ? null : round( $row['days_left'] );
			Export::row( $stream, array_merge( array(
				Csv::number( $row['id'] ), Csv::escape( $row['title'] ), Csv::escape( $row['sku'] ),
				Csv::number( $row['stock'], $excel ), Csv::number( $row['sold'], $excel ),
				Csv::number( $velocity, $excel ), Csv::number( $days, $excel ),
				Csv::number( $row['recommended'], $excel ), Csv::escape( $limit_label ?? self::status( $row ) ),
			), $estimate_cells ), $separator );
		}
		if ( null !== $limit_label && ! $has_matches ) {
			// Keep the calculation metadata in its own columns, even without product rows.
			Export::row( $stream, array_merge( array_fill( 0, 8, '' ), array( Csv::escape( $limit_label ) ), $estimate_cells ), $separator );
		}
	}
}
