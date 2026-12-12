<?php
/**
 * History filters and streaming CSV export.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\History;
use Tallyquay\Ledger;
use Tallyquay\Logic\Csv;

defined( 'ABSPATH' ) || exit;

final class History_Tab {

	public static function render( History_Table $table ): void {
		$filters = $table->filters();
		$bad_dates = History::reversed_dates( $filters );
		$users = array_column( $table->users(), 'display_name', 'user_id' );
		if ( $filters['user_id'] && ! array_key_exists( $filters['user_id'], $users ) ) {
			if ( count( $users ) >= 100 ) {
				array_pop( $users );
			}
			$users[ $filters['user_id'] ] = null;
		}
		?>
		<?php if ( ! $table->has_history() ) : ?>
			<section class="tallyquay-panel">
				<?php View::empty_state(
					__( 'No stock movements yet', 'tallyquay' ),
					__( 'Tallyquay starts recording from the first change. Place a test order or adjust a product to see it here.', 'tallyquay' ),
					admin_url( 'edit.php?post_type=product' ),
					__( 'Add a stock adjustment', 'tallyquay' )
				); ?>
			</section>
			<?php return; ?>
		<?php endif; ?>
		<section class="tallyquay-panel" aria-labelledby="tallyquay-history-heading">
			<header>
				<div><h2 id="tallyquay-history-heading"><?php esc_html_e( 'Stock history', 'tallyquay' ); ?></h2>
					<p><?php esc_html_e( 'Each row shows a WooCommerce stock report and the balance observed when the row was added. Absolute changes have an estimated delta where a prior value is available. History searches up to 500 entries per page.', 'tallyquay' ); ?></p></div>
				<?php
				if ( ! $bad_dates ) {
					View::export_form( 'tallyquay_export', array_map( 'rawurldecode', History::query_args( $filters ) ) );
				}
				?>
			</header>
			<form class="tallyquay-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="tallyquay">
				<input type="hidden" name="tab" value="history">
				<?php wp_nonce_field( 'tallyquay_filter_history', 'tallyquay_filter_nonce', false ); ?>
				<input type="hidden" name="orderby" value="<?php echo esc_attr( $filters['orderby'] ); ?>">
				<input type="hidden" name="order" value="<?php echo esc_attr( $filters['order'] ); ?>">
				<?php if ( $filters['product_id'] ) : ?>
					<input type="hidden" name="product_id" value="<?php echo esc_attr( $filters['product_id'] ); ?>">
				<?php endif; ?>
				<div class="tallyquay-field tallyquay-search">
					<label for="tallyquay-history-search"><?php esc_html_e( 'Product or SKU', 'tallyquay' ); ?></label>
					<input id="tallyquay-history-search" type="search" name="s" maxlength="150" placeholder="<?php esc_attr_e( 'Search', 'tallyquay' ); ?>" value="<?php echo esc_attr( $filters['s'] ); ?>">
				</div>
				<div class="tallyquay-field">
					<label for="tallyquay-history-reason"><?php esc_html_e( 'Reason', 'tallyquay' ); ?></label>
					<select id="tallyquay-history-reason" name="reason">
							<option value=""><?php esc_html_e( 'All reasons', 'tallyquay' ); ?></option>
							<?php foreach ( View::reasons() as $reason => $label ) : ?>
								<option value="<?php echo esc_attr( $reason ); ?>" <?php selected( $reason, $filters['reason'] ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
					</select>
				</div>
				<div class="tallyquay-field tallyquay-user">
					<label for="tallyquay-history-user"><?php esc_html_e( 'User', 'tallyquay' ); ?></label>
					<select id="tallyquay-history-user" name="user_id">
						<option value=""><?php esc_html_e( 'Anyone', 'tallyquay' ); ?></option>
						<?php foreach ( $users as $id => $name ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $filters['user_id'] ); ?>><?php echo esc_html( $name ?: '#' . $id ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="tallyquay-field">
					<label for="tallyquay-history-from"><?php esc_html_e( 'From', 'tallyquay' ); ?></label>
					<input id="tallyquay-history-from" type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>">
				</div>
				<div class="tallyquay-field">
					<label for="tallyquay-history-to"><?php esc_html_e( 'To', 'tallyquay' ); ?></label>
					<input id="tallyquay-history-to" type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>">
				</div>
				<button type="submit" class="tallyquay-btn"><?php esc_html_e( 'Filter', 'tallyquay' ); ?></button>
				<?php if ( $filters['product_id'] || $filters['user_id'] || $filters['reason'] || $filters['from'] || $filters['to'] || '' !== $filters['s'] ) : ?>
					<a class="tallyquay-filter-clear" href="<?php echo esc_url( View::url( 'history' ) ); ?>"><?php esc_html_e( 'Clear filters', 'tallyquay' ); ?></a>
				<?php endif; ?>
			</form>
			<?php
			if ( $bad_dates ) {
				View::note( self::date_error(), 'err' );
			} else {
				$table->display();
			}
			?>
		</section>
		<?php
	}

	private static function date_error(): string {
		return __( 'The end date must be on or after the start date.', 'tallyquay' );
	}

	public static function export(): void {
		$nonce = History::query_fields( array( '_wpnonce' ) );
		Page::require_manager( 'history_export', array( 'nonce' => 'tallyquay_export', 'value' => History::field( $nonce, '_wpnonce' ) ) );
		if ( ! \Tallyquay\Ledger::available() ) {
			wp_die( esc_html__( 'History is unavailable. Repair the history table in Tallyquay Settings.', 'tallyquay' ), '', array( 'response' => 503 ) );
		}

		$input = History::query_fields( array_merge( History::FILTER_FIELDS, array( 'csv_format', 'csv_after', 'csv_value', 'csv_download' ) ) );
		$filters = History::filters( $input );
		$excel = 'excel' === History::field( $input, 'csv_format' );
		if ( History::reversed_dates( $filters ) ) {
			wp_die( esc_html( self::date_error() ), '', array( 'response' => 400 ) );
		}
		$after = History::id( $input, 'csv_after' );
		$after_value = History::field( $input, 'csv_after' );
		$value = wp_html_excerpt( History::field( $input, 'csv_value' ), 64 );
		if ( ( '' !== $after_value && ! $after && '0' !== $after_value )
			|| ( $after && null === History::cursor( $filters, $after, $value ) ) ) {
			wp_die( esc_html__( 'The CSV continuation is invalid. Start a new export.', 'tallyquay' ), '', array( 'response' => 400 ) );
		}
		$download = '1' === History::field( $input, 'csv_download' );
		Export::run( static function () use ( $filters, $excel, $after, $value, $download ): void {
			$column = $filters['orderby'];
			$cursor = History::cursor( $filters, $after, $value );
			$page = History::chunk( $filters, Export::LIMIT, null, $cursor );
			$rows = $page['rows'];
			$args = array_map( 'rawurldecode', History::query_args( $filters ) ) + array(
				'csv_format' => $excel ? 'excel' : 'comma',
			);
			$next = '';
			if ( $page['next'] ) {
				$last = $page['next'];
				$next = Export::url( 'tallyquay_export', $args + array( 'csv_after' => $last['id'], 'csv_value' => History::cursor_value( $last, $column ) ) );
				if ( ! $download ) {
					$current = Export::url( 'tallyquay_export', $args + array( 'csv_after' => $after, 'csv_value' => $value, 'csv_download' => '1' ) );
					Export::part( $rows ? $current : '', $next, View::url( 'history', History::query_args( $filters ) ) );
					return;
				}
			}
			Export::send( 'tallyquay-history.csv', static fn( $stream ) => self::write_rows( $stream, $rows, $excel ), $next );
		} );
	}

	/** @param resource $stream Destination for one page of this export. */
	public static function write_csv( $stream, array $filters, int $max_id, bool $flush = false, ?array $product_ids = null, bool $excel = false ): void {
		$rows = History::rows( $filters, Export::LIMIT, $max_id, null, $product_ids );
		self::write_rows( $stream, $rows, $excel );
	}

	private static function write_rows( $stream, array $rows, bool $excel ): void {
		$separator = $excel ? ';' : ',';
		Export::header(
			$stream,
			array(
				'id', 'created_gmt', 'product_id', 'parent_id', 'product', 'sku', 'delta', 'qty_after', 'reason', 'order_id',
				'user_id', 'user', 'source', 'note', 'balance_observed', 'reverses_id', 'reason_label', 'balance_status',
				'order_item_id', 'selected_id', 'delta_basis', 'expected_after',
			),
			$separator
		);

		foreach ( $rows as $row ) {
			$cells = array(
				Csv::number( $row['id'] ),
				Csv::escape( $row['created_gmt'] ),
				Csv::number( $row['product_id'] ),
				Csv::number( $row['parent_id'] ),
				Csv::escape( (string) $row['product_title'] ),
				Csv::escape( (string) $row['sku'] ),
				Csv::number( $row['delta'], $excel ),
				Csv::number( $row['qty_after'], $excel ),
				Csv::escape( History::reason( $row ) ),
				Csv::number( $row['order_id'] ),
				Csv::number( $row['user_id'] ),
				Csv::escape( View::user( $row ) ),
				Csv::escape( $row['source'] ),
				Csv::escape( $row['note'] ),
				null !== Ledger::observed_balance( $row ) ? '1' : '0',
				Csv::number( $row['reverses_id'] ?? null ),
				Csv::escape( View::reason( $row ) ),
				'',
				Csv::number( $row['order_item_id'] ),
				Csv::number( $row['selected_id'] ?? null ),
				'set_estimate' === ( $row['detail'] ?? '' ) ? 'estimate' : '',
				'', // Retain the former expected_after CSV column for existing consumers.
			);
			Export::row( $stream, $cells, $separator );
		}
	}
}
