<?php
/**
 * UTC calendar-month retention arithmetic.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Logic;

use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Retention {
	public static function cutoff( DateTimeImmutable $now, int $months ): ?string {
		if ( $months <= 0 ) {
			return null;
		}

		$now    = $now->setTimezone( new DateTimeZone( 'UTC' ) );
		$target = $now->modify( 'first day of this month' )->modify( '-' . $months . ' months' );
		$day    = min( (int) $now->format( 'j' ), (int) $target->format( 't' ) );

		return $target->modify( '+' . ( $day - 1 ) . ' days' )->format( 'Y-m-d H:i:s' );
	}
}
