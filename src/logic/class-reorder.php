<?php
/**
 * Thirty-day stock forecast.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Logic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reorder {
	public const WINDOW_DAYS = 30;

	/**
	 * @return array{velocity: float, days_left: ?float, recommended: float}
	 */
	public static function calculate( float $stock, float $sold, int $lead_days, int $buffer_days ): array {
		$velocity = max( 0.0, $sold ) / self::WINDOW_DAYS;
		$target   = ( max( 0, $lead_days ) + max( 0, $buffer_days ) ) * $velocity;

		return array(
			'velocity'    => $velocity,
			'days_left'   => $velocity > 0.0 ? max( 0.0, $stock ) / $velocity : null,
			// Remove floating-point drift at integer boundaries before rounding up.
			'recommended' => max( 0.0, ceil( round( $target - $stock, 10 ) ) ),
		);
	}
}
