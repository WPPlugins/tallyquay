<?php
/**
 * Read-only stock drift check.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Consistency;
use Tallyquay\History;
use Tallyquay\Stock;

defined( 'ABSPATH' ) || exit;

final class Consistency_Tab {
	public static function render( bool $available ): void {
		Page::require_manager( 'drift' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$after = History::id( $_GET, 'after' );
		?>
		<section class="tallyquay-panel">
			<header><div>
				<h2 id="tallyquay-consistency-heading"><?php esc_html_e( 'Stock drift', 'tallyquay' ); ?></h2>
				<p><?php esc_html_e( 'Compare the latest recorded balance with the standard WooCommerce _stock metadata.', 'tallyquay' ); ?></p>
				<p><?php esc_html_e( 'This check covers products and variations with history that manage their own stock. Variations that share stock are checked through their parent.', 'tallyquay' ); ?></p>
				<p><?php esc_html_e( 'Direct database edits bypass history. The check can flag their effect when the current balance differs from the last entry. Missing or offsetting movements can leave both balances equal.', 'tallyquay' ); ?></p>
			</div></header>
			<?php
			if ( ! $available ) {
				View::note( __( 'The history table is missing or unavailable.', 'tallyquay' ), 'err' );
				echo '</section>';
				return;
			}
			try {
				$page = Consistency::page( $after );
			} catch ( \DomainException $error ) {
				View::note( 'unsupported_stock_store' === $error->getMessage() ? Stock::storage_notice()
					: __( 'Drift requires an active WooCommerce store with stock management enabled.', 'tallyquay' ), 'info' );
				echo '</section>';
				return;
			} catch ( \Throwable $error ) {
				View::note( __( 'The stock comparison failed. Reload the page to retry.', 'tallyquay' ), 'err' );
				echo '</section>';
				return;
			}
			/* translators: 1: exclusive start product key, 2: last inspected product key. */
			echo '<p>' . esc_html( sprintf( __( 'Checked product keys after %1$d through %2$d.', 'tallyquay' ), $after, $page['end'] ) ) . '</p>';
			if ( ! $page['rows'] ) {
				$message = $page['next'] ? __( 'No issues on this page', 'tallyquay' )
					: ( $after ? __( 'End of consistency results', 'tallyquay' ) : __( 'No issues found in the full scan', 'tallyquay' ) );
				View::empty_state( $message, '', '', '' );
			} else {
				self::table( $page['rows'] );
			}
			?>
			<?php if ( $after || $page['next'] ) : ?>
				<nav class="tallyquay-pager" aria-label="<?php esc_attr_e( 'Consistency results', 'tallyquay' ); ?>">
					<span><?php if ( $after ) : ?><a href="<?php echo esc_url( View::url( 'consistency' ) ); ?>"><?php esc_html_e( 'First results', 'tallyquay' ); ?></a><?php endif; ?></span>
					<?php if ( $page['next'] ) : ?>
						<a rel="next" href="<?php echo esc_url( View::url( 'consistency', array( 'after' => $page['next'] ) ) ); ?>"><?php esc_html_e( 'Next', 'tallyquay' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function table( array $results ): void {
		$labels = array(
			'missing' => __( 'Missing stock metadata', 'tallyquay' ),
			'duplicate' => __( 'Duplicate stock metadata', 'tallyquay' ),
			'invalid' => __( 'Invalid stock quantity', 'tallyquay' ),
			'unavailable' => __( 'Stock quantity unavailable', 'tallyquay' ),
			'stock_amount_mismatch' => Stock::mismatch_notice(),
			'observation' => __( 'Recorded observation unavailable', 'tallyquay' ),
		);
		?>
		<?php View::scroll_hint(); ?>
		<div class="tallyquay-scroll" role="region" aria-labelledby="tallyquay-consistency-heading" tabindex="0">
			<table class="tallyquay-table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Stock differences', 'tallyquay' ); ?></caption>
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Product', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Recorded', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Current stock', 'tallyquay' ); ?></th>
					<th scope="col" class="tallyquay-right"><?php esc_html_e( 'Difference', 'tallyquay' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Issue', 'tallyquay' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php View::product_link( (int) $row['product_id'], $row['post_title'] ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( null === $row['qty_after'] ? '—' : View::number( (float) $row['qty_after'] ) ); ?></td>
						<td class="tallyquay-right tallyquay-num"><?php echo esc_html( View::number( $row['actual'] ) ); ?></td>
						<td class="tallyquay-right">
							<?php
							if ( 'difference' === $row['issue'] && null !== $row['diff'] ) {
								View::delta( $row['diff'] );
							}
							?>
						</td>
						<td><?php echo esc_html( 'unsupported_type' === $row['issue'] ? Stock::unsupported_type_notice( $row['unsupported_type'] ) : ( $labels[ $row['issue'] ] ?? __( 'Stock differs', 'tallyquay' ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
