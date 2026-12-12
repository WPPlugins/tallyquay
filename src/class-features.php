<?php
/**
 * Internal extension point for future licence checks.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

defined( 'ABSPATH' ) || exit;

/** @internal */
final class Features {
	public static function has( string $feature ): bool {
		return false;
	}
}
