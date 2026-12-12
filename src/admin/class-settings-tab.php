<?php
/**
 * Reorder planning, retention, uninstall and ledger repair.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\History;
use Tallyquay\Ledger;
use Tallyquay\Lifecycle;
use Tallyquay\Settings;

defined( 'ABSPATH' ) || exit;

final class Settings_Tab {
	private const FIELDS = array( 'lead_days', 'buffer_days', 'low_threshold', 'retention_months', 'custom_months', 'delete_data' );

	public static function render( bool $available ): void {
		$settings = Settings::get();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display a fixed message after redirect.
		$status = History::field( $_GET, 'tallyquay_status' );
		if ( 'invalid' === $status ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display the submitted values without saving them.
			$settings = self::fields( $_GET, 'tallyquay_' );
			$errors = array(
				'lead_days' => __( 'Supplier lead time must be a whole number from 0 to 3,650.', 'tallyquay' ),
				'buffer_days' => __( 'Safety cover must be a whole number from 0 to 3,650.', 'tallyquay' ),
				'low_threshold' => __( 'Enter a non-negative low-stock threshold with up to four decimal places, or leave it blank.', 'tallyquay' ),
				'retention_months' => __( 'Choose a retention period.', 'tallyquay' ),
				'custom_months' => __( 'Custom retention must be a whole number from 1 to 1,200 months.', 'tallyquay' ),
			);
			foreach ( Settings::errors( $settings ) as $field ) {
				View::note( $errors[ $field ], 'err' );
			}
		}
		$messages = array(
			'saved' => array( 'ok', __( 'Settings saved.', 'tallyquay' ) ),
			'repaired' => array( 'ok', __( 'The history table is ready.', 'tallyquay' ) ),
			'failed' => array( 'err', __( 'The settings could not be saved. Try again.', 'tallyquay' ) ),
			'repair_failed' => array( 'err', __( 'Tallyquay could not repair the history table. Check the database user’s permissions and retry.', 'tallyquay' ) ),
		);
		if ( isset( $messages[ $status ] ) ) {
			View::note( $messages[ $status ][1], $messages[ $status ][0] );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tallyquay_save_settings">
			<?php wp_nonce_field( 'tallyquay_save_settings' ); ?>
			<section class="tallyquay-panel">
				<header><div><h2><?php esc_html_e( 'Reorder planning', 'tallyquay' ); ?></h2>
					<p><?php esc_html_e( 'Used for the “Suggested order” column.', 'tallyquay' ); ?></p></div></header>
				<?php
				self::number_row( 'lead_days', __( 'Supplier lead time', 'tallyquay' ), __( 'Days between ordering and receiving.', 'tallyquay' ), $settings['lead_days'] );
				self::number_row( 'buffer_days', __( 'Safety cover', 'tallyquay' ), __( 'Extra days of sales to keep on the shelf.', 'tallyquay' ), $settings['buffer_days'] );
				?>
				<div class="tallyquay-row">
					<div>
						<label for="tallyquay-threshold"><?php esc_html_e( 'Low-stock threshold', 'tallyquay' ); ?></label>
						<div class="tallyquay-help" id="tallyquay-threshold-help"><?php
							/* translators: %s is the current WooCommerce low-stock threshold. */
							echo esc_html( sprintf( __( 'Leave blank to use the WooCommerce threshold of %s.', 'tallyquay' ), View::number( Settings::low_threshold( array( 'low_threshold' => '' ) ) ) ) );
						?></div>
					</div>
					<div class="tallyquay-field tallyquay-small">
						<input type="text" inputmode="decimal" id="tallyquay-threshold" name="low_threshold" maxlength="16" value="<?php echo esc_attr( $settings['low_threshold'] ); ?>" aria-describedby="tallyquay-threshold-help">
					</div>
				</div>
			</section>
			<section class="tallyquay-panel">
				<header><h2><?php esc_html_e( 'History & data', 'tallyquay' ); ?></h2></header>
				<div class="tallyquay-row">
					<label for="tallyquay-retention"><?php esc_html_e( 'Keep history', 'tallyquay' ); ?></label>
					<div class="tallyquay-field tallyquay-retention">
						<?php
						$presets = array( 24, 12, 6, 3 );
						$months = (int) $settings['retention_months'];
						$choice = 'custom' !== $settings['retention_months'] && in_array( $months, array_merge( array( 0 ), $presets ), true ) ? (string) $months : 'custom';
						?>
						<select id="tallyquay-retention" name="retention_months">
							<option value="0" <?php selected( '0', $choice ); ?>><?php esc_html_e( 'Forever', 'tallyquay' ); ?></option>
							<?php foreach ( $presets as $preset ) : ?>
								<option value="<?php echo esc_attr( $preset ); ?>" <?php selected( (string) $preset, $choice ); ?>><?php
									/* translators: %d is the number of months, always greater than one. */
									echo esc_html( sprintf( __( '%d months', 'tallyquay' ), $preset ) );
								?></option>
							<?php endforeach; ?>
							<option value="custom" <?php selected( 'custom', $choice ); ?>><?php esc_html_e( 'Custom', 'tallyquay' ); ?></option>
						</select>
						<div class="tallyquay-field tallyquay-custom-retention">
							<label for="tallyquay-custom-months"><?php esc_html_e( 'Custom retention in months (1–1,200)', 'tallyquay' ); ?></label>
							<input class="tallyquay-small" id="tallyquay-custom-months" name="custom_months" inputmode="numeric" maxlength="4" value="<?php echo esc_attr( $settings['custom_months'] ?? ( 'custom' === $choice ? $months : 12 ) ); ?>">
						</div>
					</div>
				</div>
				<div class="tallyquay-row">
					<span class="tallyquay-setting-label"><?php esc_html_e( 'On uninstall', 'tallyquay' ); ?></span>
					<div>
						<label class="tallyquay-checkbox">
							<input type="checkbox" name="delete_data" value="1" aria-describedby="tallyquay-uninstall-help" <?php checked( in_array( $settings['delete_data'], array( true, '1' ), true ) ); ?>>
							<?php esc_html_e( 'Delete the history table on uninstall', 'tallyquay' ); ?>
						</label>
						<div class="tallyquay-help" id="tallyquay-uninstall-help"><?php esc_html_e( 'Uninstall clears settings and positive audit grants. Explicit denials are kept. Reinstalling with retained history restores the Administrator role grant when it has no explicit denial. Grant Shop Managers access again as needed.', 'tallyquay' ); ?></div>
					</div>
				</div>
				<div class="tallyquay-form tallyquay-save"><div><button class="tallyquay-btn" type="submit"><?php esc_html_e( 'Save changes', 'tallyquay' ); ?></button></div></div>
			</section>
		</form>
		<section class="tallyquay-panel">
			<header><h2><?php esc_html_e( 'History table maintenance', 'tallyquay' ); ?></h2></header>
			<?php if ( ! $available ) : ?>
				<?php View::note( __( 'The history table is missing or unavailable.', 'tallyquay' ), 'err' ); ?>
			<?php endif; ?>
			<?php self::repair_form( __( 'Repair tables', 'tallyquay' ) ); ?>
		</section>
		<?php
	}

	public static function repair_form( string $label ): void {
		?>
		<form class="tallyquay-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tallyquay_repair">
			<?php wp_nonce_field( 'tallyquay_repair' ); ?>
			<p><button class="tallyquay-btn button" type="submit"><?php echo esc_html( $label ); ?></button></p>
		</form>
		<?php
	}

	private static function number_row( string $name, string $label, string $help, string $value ): void {
		$id = 'tallyquay-setting-' . $name;
		?>
		<div class="tallyquay-row">
			<div>
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<div class="tallyquay-help" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?></div>
			</div>
			<div class="tallyquay-field tallyquay-small">
				<input id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" inputmode="numeric" maxlength="4"
					value="<?php echo esc_attr( $value ); ?>" aria-describedby="<?php echo esc_attr( $id . '-help' ); ?>" required>
			</div>
		</div>
		<?php
	}

	public static function save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The gate validates the action nonce.
		Page::require_manager( 'settings', array( 'method' => 'POST', 'nonce' => 'tallyquay_save_settings', 'value' => History::field( $_POST, '_wpnonce' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorized above. Each field is sanitized in fields().
		$fields = self::fields( $_POST );
		$settings = Settings::parse( $fields );
		if ( null === $settings ) {
			$args = array();
			foreach ( $fields as $key => $value ) {
				$args[ 'tallyquay_' . $key ] = rawurlencode( $value );
			}
			self::redirect( 'invalid', $args );
		}
		$status = Settings::get() === $settings || update_option( Settings::OPTION, $settings, false ) ? 'saved' : 'failed';
		self::redirect( $status );
	}

	public static function repair(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The gate validates the action nonce.
		Page::require_manager( 'repair', array( 'method' => 'POST', 'nonce' => 'tallyquay_repair', 'value' => History::field( $_POST, '_wpnonce' ) ) );
		try {
			$repaired = Lifecycle::upgrade( true ) && Ledger::available();
		} catch ( \Throwable $error ) {
			$repaired = false;
		}
		self::redirect( $repaired ? 'repaired' : 'repair_failed' );
	}

	private static function fields( array $input, string $prefix = '' ): array {
		$fields = array();
		foreach ( self::FIELDS as $key ) {
			$fields[ $key ] = wp_html_excerpt( History::field( $input, $prefix . $key ), 32 );
		}
		return $fields;
	}

	private static function redirect( string $status, array $fields = array() ): void {
		wp_safe_redirect( View::url( 'settings', array( 'tallyquay_status' => $status ) + $fields ) );
		exit;
	}
}

