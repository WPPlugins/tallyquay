<?php
/**
 * Spreadsheet-safe CSV cells.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Logic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Csv {
	/** @param string|int|float|null $value A value from a numeric column. */
	public static function number( $value, bool $excel = false ): string {
		if ( is_float( $value ) ) {
			$value = is_finite( $value ) ? rtrim( rtrim( sprintf( '%.12F', $value ), '0' ), '.' ) : '';
		}
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( ! preg_match( '/^[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)$/D', $value ) ) {
			return '';
		}
		$value = ltrim( $value, '+' );
		if ( '.' === $value[0] ) {
			$value = '0' . $value;
		} elseif ( 0 === strpos( $value, '-.' ) ) {
			$value = '-0' . substr( $value, 1 );
		}
		if ( false !== strpos( $value, '.' ) ) {
			$value = rtrim( rtrim( $value, '0' ), '.' );
		}
		return $excel ? str_replace( '.', ',', $value ) : $value;
	}

	public static function escape( string $value ): string {
		// Spreadsheets may ignore leading whitespace, controls or a BOM when detecting formulas.
		$prefix = '/^(?:[\s\p{Z}\p{Cf}\p{Cc}]*[=+@\-＝＋＠－]|[\x00-\x1f])/u';
		$match  = preg_match( $prefix, $value );
		return 0 === $match ? $value : "'" . $value;
	}
}
