<?php
/**
 * Input validation and ledger quantity precision.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Logic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Quantity {
	/** @param mixed $value Quantity from WooCommerce or a form. */
	public static function normalize( $value ): ?float {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		$quantity = round( (float) $value, 4 );
		return is_finite( $quantity ) && abs( $quantity ) < 10000000000 ? $quantity : null;
	}

	public static function parse( string $value ): ?float {
		if ( ! preg_match( '/^[+-]?(?:[0-9]+(?:[.,][0-9]{1,4})?|[.,][0-9]{1,4})$/D', $value ) ) {
			return null;
		}

		return self::normalize( str_replace( ',', '.', $value ) );
	}

	/** @param mixed $value A stored quantity that must fit the ledger without rounding. */
	public static function exact( $value ): ?float {
		if ( is_string( $value ) && ! preg_match( '/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D', $value ) ) {
			return null;
		}
		$quantity = self::normalize( $value );
		return null !== $quantity && (float) $value === $quantity ? $quantity : null;
	}

	public static function format( float $quantity ): string {
		return rtrim( rtrim( number_format( $quantity, 4, '.', '' ), '0' ), '.' );
	}
}
