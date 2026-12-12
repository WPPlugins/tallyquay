<?php
/**
 * Sortable stock history and its pagination.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\History;

defined( 'ABSPATH' ) || exit;

final class History_Table {
	private const PER_PAGE = 30;
	private array $filters;
	private array $items = array();
	private ?array $cursor = null;
	private bool $backward = false;
	private ?array $next = null;
	private ?array $first = null;
	private bool $has_history = false;
	private array $users = array();

	public function __construct() {
		$input = View::filter_input( 'history', array_merge( History::FILTER_FIELDS, array( 'cursor_id', 'cursor_value', 'cursor_dir' ) ) );
		$this->filters = History::filters( $input );
		$id = History::id( $input, 'cursor_id' );
		$this->cursor = History::cursor( $this->filters, $id, wp_html_excerpt( History::field( $input, 'cursor_value' ), 64 ) );
		$this->backward = null !== $this->cursor && 'prev' === History::field( $input, 'cursor_dir' );
	}

	public function filters(): array {
		return $this->filters;
	}

	public function has_history(): bool {
		return $this->has_history;
	}

	/** True when this view displayed stock movements. */
	public function has_entries(): bool {
		return ! empty( $this->items ) && ! History::reversed_dates( $this->filters );
	}

	public function users(): array {
		return $this->users;
	}

	public function get_columns(): array {
		return array(
			'created_gmt' => esc_html__( 'Date', 'tallyquay' ),
			'product_id'  => esc_html__( 'Product', 'tallyquay' ),
			'delta'       => esc_html__( 'Change', 'tallyquay' ),
			'qty_after'   => esc_html__( 'Observed after', 'tallyquay' ),
			'reason'      => esc_html__( 'Reason', 'tallyquay' ),
			'user_id'     => esc_html__( 'By', 'tallyquay' ),
		);
	}

	public function prepare_items(): void {
		/** Filters the number of stock movements shown on each History page. */
		$limit = max( 1, min( 100, (int) apply_filters( 'tallyquay_history_per_page', self::PER_PAGE ) ) );
		$query = $this->filters;
		if ( $this->backward ) {
			$query['order'] = 'asc' === $query['order'] ? 'desc' : 'asc';
		}
		$page = History::chunk( $query, $limit, null, $this->cursor );
		$this->next = $page['next'];
		$this->first = $page['first'];
		$this->items = $this->backward ? array_reverse( $page['rows'] ) : $page['rows'];
		$this->has_history = $this->items || History::max_id();
		$this->users = $this->has_history ? History::users() : array();
	}

	private function headers(): void {
		$sortable = array( 'created_gmt', 'delta', 'qty_after' );
		foreach ( $this->get_columns() as $key => $label ) {
			$active = $key === $this->filters['orderby'];
			$is_sortable = in_array( $key, $sortable, true );
			$class = 'column-' . $key;
			if ( $is_sortable ) {
				$class .= $active ? ' sorted ' . $this->filters['order'] : ' sortable';
			}
			$order = $active && 'desc' === $this->filters['order'] ? 'asc' : 'desc';
			$args = array( 'orderby' => $key, 'order' => $order ) + History::query_args( $this->filters );
			$sort = $active ? ( 'asc' === $this->filters['order'] ? 'ascending' : 'descending' ) : 'none';
			?>
			<th scope="col" class="<?php echo esc_attr( $class ); ?>" aria-sort="<?php echo esc_attr( $sort ); ?>">
				<?php if ( $is_sortable ) : ?>
					<a href="<?php echo esc_url( View::url( 'history', $args ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $label ); ?>
				<?php endif; ?>
			</th>
			<?php
		}
	}

	private function page_url( array $row, string $direction ): string {
		return View::url( 'history', History::query_args( $this->filters ) + array(
			'cursor_id' => $row['id'], 'cursor_value' => rawurlencode( History::cursor_value( $row, $this->filters['orderby'] ) ),
			'cursor_dir' => $direction,
		) );
	}

	public function display(): void {
		if ( ! $this->items && ( $this->next || $this->cursor ) ) {
			View::note( __( 'No matching stock movements in this part of history.', 'tallyquay' ), 'info' );
		} elseif ( ! $this->items ) {
			View::empty_state(
				__( 'No stock history matches these filters.', 'tallyquay' ),
				__( 'Try a different product, user, reason or date range.', 'tallyquay' ),
				View::url( 'history' ),
				__( 'Clear filters', 'tallyquay' )
			);
			return;
		}
		?>
		<?php if ( $this->items ) : ?>
		<div class="tallyquay-scroll" role="region" aria-labelledby="tallyquay-history-heading" tabindex="0">
			<table class="tallyquay-table tallyquay-history-table" role="table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Stock movements', 'tallyquay' ); ?></caption>
				<thead role="rowgroup"><tr role="row"><?php $this->headers(); ?></tr></thead>
				<tbody role="rowgroup">
				<?php foreach ( $this->items as $item ) : ?>
					<tr role="row">
						<td role="cell" class="tallyquay-history-date tallyquay-num" data-label="<?php esc_attr_e( 'Date', 'tallyquay' ); ?>"><?php echo esc_html( View::date( $item['created_gmt'] ) ); ?></td>
						<td role="cell" class="tallyquay-history-product"><?php View::product_link( (int) $item['product_id'], (string) $item['product_title'] ); ?></td>
						<td role="cell" class="tallyquay-history-delta tallyquay-right" data-label="<?php esc_attr_e( 'Change', 'tallyquay' ); ?>"><?php View::delta( null === $item['delta'] ? null : (float) $item['delta'] ); ?></td>
						<td role="cell" class="tallyquay-history-balance tallyquay-right tallyquay-num" data-label="<?php esc_attr_e( 'Observed after', 'tallyquay' ); ?>"><?php View::balance( $item ); ?></td>
						<td role="cell" class="tallyquay-history-reason" data-label="<?php esc_attr_e( 'Reason', 'tallyquay' ); ?>"><?php View::entry_reason( $item ); ?></td>
						<td role="cell" class="tallyquay-history-actor" data-label="<?php esc_attr_e( 'By', 'tallyquay' ); ?>"><?php echo esc_html( View::user( $item ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php endif; ?>
		<?php
		$opposite = $this->cursor ? ( $this->first ?? $this->cursor ) : null;
		$previous = $this->backward ? $this->next : $opposite;
		$next = $this->backward ? $opposite : $this->next;
		?>
		<?php if ( $previous || $next ) : ?>
			<nav class="tallyquay-pager" aria-label="<?php esc_attr_e( 'History pages', 'tallyquay' ); ?>">
				<span><?php if ( $previous ) : ?>
					<a rel="prev" href="<?php echo esc_url( $this->page_url( $previous, 'prev' ) ); ?>"><?php echo $this->backward && ! $this->items ? esc_html__( 'Continue searching', 'tallyquay' ) : esc_html__( 'Previous', 'tallyquay' ); ?></a>
				<?php endif; ?></span>
				<?php if ( $next ) : ?>
					<a rel="next" href="<?php echo esc_url( $this->page_url( $next, 'next' ) ); ?>"><?php echo ! $this->backward && ! $this->items ? esc_html__( 'Continue searching', 'tallyquay' ) : esc_html__( 'Next', 'tallyquay' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif;
	}
}
