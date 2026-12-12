<?php
/**
 * Optional studio links and per-user support card.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Access;
use Tallyquay\History;
use Tallyquay\Support_State;
use const Tallyquay\VERSION;

defined( 'ABSPATH' ) || exit;

final class Support {
	private const KEY = Support_State::KEY;
	private const DONATE = 'https://zydeno.com/donate/?from=tallyquay';

	public static function register( string $plugin_file ): void {
		global $wp_textdomain_registry;
		if ( $wp_textdomain_registry instanceof \WP_Textdomain_Registry ) {
			$wp_textdomain_registry->set_custom_path( 'tallyquay', dirname( $plugin_file ) . '/languages' );
		}
		$basename = plugin_basename( $plugin_file );
		add_filter( 'plugin_row_meta', static function ( array $links, string $file ) use ( $basename ): array {
			if ( $basename === $file ) {
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
					esc_url( self::DONATE ), esc_html__( 'Support Zydeno', 'tallyquay' ) );
			}
			return $links;
		}, 10, 2 );
		add_action( 'wp_ajax_' . self::KEY, array( self::class, 'ajax' ) );
	}

	public static function header_link(): void {
		self::support_link( true );
	}

	private static function support_link( bool $button = false ): void {
		?>
		<a href="<?php echo esc_url( self::DONATE ); ?>" target="_blank" rel="noopener noreferrer" data-tallyquay-support
			<?php if ( $button ) : ?>
				id="tallyquay-support-link" class="tallyquay-btn tallyquay-secondary"
				title="<?php esc_attr_e( 'Buy the Zydeno team a coffee. Opens zydeno.com in a new tab.', 'tallyquay' ); ?>"
			<?php endif; ?>
		><?php esc_html_e( 'Support Zydeno ♥', 'tallyquay' ); ?></a>
		<?php
	}

	public static function footer( string $plugin_file, bool $history_viewed ): void {
		?>
		<p class="tallyquay-help">
			<?php esc_html_e( 'by Zydeno', 'tallyquay' ); ?> &middot;
			<a href="<?php echo esc_url( 'https://zydeno.com/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'More from Zydeno', 'tallyquay' ); ?></a>
		</p>
		<?php
		try {
			self::prompt( $plugin_file, $history_viewed );
		} catch ( \Throwable $error ) {
			// The optional card must leave the inventory screen available.
		}
	}

	private static function prompt( string $plugin_file, bool $history_viewed ): void {
		$state = Support_State::get( get_current_user_id() );
		if ( ! empty( $state['clicked'] ) ) {
			return;
		}

		$event = $history_viewed ? 'history' : ( empty( $state['first'] ) ? 'visit' : '' );
		$config = array(
			'url'          => admin_url( 'admin-ajax.php' ),
			'action'       => self::KEY,
			'event'        => $event,
			'eventNonce'   => $event ? wp_create_nonce( self::KEY . '_' . $event ) : '',
			'choiceNonce'  => wp_create_nonce( self::KEY . '_choice' ),
		);
		$script = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$handle = 'tallyquay-support';
		wp_enqueue_script( $handle, plugins_url( 'assets/tallyquay-support.js', $plugin_file ), array( 'wp-i18n' ), VERSION, true );
		wp_set_script_translations( $handle, 'tallyquay', dirname( $plugin_file ) . '/languages' );
		wp_add_inline_script( $handle, 'window.tallyquaySupport = ' . $script . ';', 'before' );

		if ( ! $history_viewed ) {
			return;
		}
		?>
		<section id="tallyquay-support-card" class="tallyquay-support-card" role="region" aria-labelledby="tallyquay-support-message" hidden>
			<p id="tallyquay-support-message"><?php esc_html_e( 'A coffee from you helps us keep improving it.', 'tallyquay' ); ?></p>
			<?php self::support_link(); ?>
			<button class="button" type="button" id="tallyquay-support-dismiss"></button>
		</section>
		<?php
	}

	private static function transition( array $state, string $event, int $now ): array {
		if ( $state['clicked'] ) {
			return array( $state, false );
		}
		$show = false;
		if ( 'click' === $event ) {
			$state['clicked'] = true;
		} elseif ( 'dismiss' === $event ) {
			if ( $state['quiet_until'] ) {
				$state['quiet_until'] = max( $state['quiet_until'], $now + 45 * DAY_IN_SECONDS );
			}
		} else {
			$state['first'] = $state['first'] ?: $now;
			if ( 'history' === $event ) {
				$state['uses'] = min( Support_State::MIN_USES, $state['uses'] + 1 );
				$show = Support_State::MIN_USES === $state['uses'] && $now - $state['first'] >= 3 * DAY_IN_SECONDS
					&& $now >= $state['quiet_until'];
				if ( $show ) {
					$state['quiet_until'] = $now + 45 * DAY_IN_SECONDS;
				}
			}
		}
		return array( $state, $show );
	}

	public static function ajax(): void {
		if ( 'POST' !== History::field( $_SERVER, 'REQUEST_METHOD' ) ) {
			wp_send_json_error( null, 400 );
		}
		if ( ! Access::gate( 'dashboard' ) ) {
			wp_send_json_error( null, 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verify the event-specific nonce before accessing user metadata.
		$event = History::field( $_POST, 'event' );
		$nonce = History::field( $_POST, 'nonce' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $event, array( 'visit', 'history', 'dismiss', 'click' ), true ) ) {
			wp_send_json_error( null, 400 );
		}
		$scope = in_array( $event, array( 'dismiss', 'click' ), true ) ? 'choice' : $event;
		if ( ! wp_verify_nonce( $nonce, self::KEY . '_' . $scope ) ) {
			wp_send_json_error( null, 403 );
		}

		try {
			$show = Support_State::change( get_current_user_id(), static fn( array $state ): array => self::transition( $state, $event, time() ) );
		} catch ( \Throwable $error ) {
			wp_send_json_error( null, 503 );
			return;
		}
		wp_send_json_success( array( 'show' => $show ) );
	}
}
