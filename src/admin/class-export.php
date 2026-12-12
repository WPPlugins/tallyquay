<?php
/**
 * CSV downloads with bounded continuation pages.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Admin;

use Tallyquay\Stock;

defined( 'ABSPATH' ) || exit;

final class Export {
	public const LIMIT = 250;

	public static function run( callable $export ): void {
		try {
			$export();
		} catch ( \Throwable $error ) {
			if ( ! headers_sent() ) {
				$custom_storage = $error instanceof \DomainException && 'unsupported_stock_store' === $error->getMessage();
				$message = $custom_storage ? Stock::storage_notice() : __( 'The CSV part could not be generated. Try the same part again.', 'tallyquay' );
				wp_die( esc_html( $message ), '', array( 'response' => $custom_storage ? 409 : 503, 'back_link' => true ) );
			}
		}
		exit;
	}

	public static function url( string $action, array $args ): string {
		$args['action'] = $action;
		$args['_wpnonce'] = wp_create_nonce( $action );
		return add_query_arg( array_map( static fn( $value ): string => rawurlencode( (string) $value ), $args ), admin_url( 'admin-post.php' ) );
	}

	public static function sku_import_hint(): void {
		echo '<p class="tallyquay-help">' . esc_html__( 'To keep SKUs like 00123 exactly, import the CSV in Excel via Data → From Text/CSV and set the SKU column to Text.', 'tallyquay' ) . '</p>';
	}

	public static function part( string $download, string $next, string $return ): void {
		nocache_headers();
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head><meta charset="UTF-8"><title><?php esc_html_e( 'Tallyquay CSV export', 'tallyquay' ); ?></title></head>
		<body>
			<h1><?php esc_html_e( 'Tallyquay CSV export', 'tallyquay' ); ?></h1>
			<?php if ( '' === $download ) : ?>
				<p><?php esc_html_e( 'No matching rows in this part.', 'tallyquay' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Download this part, then continue to the next part of the export.', 'tallyquay' ); ?></p>
			<?php endif; ?>
			<ul>
				<?php if ( '' !== $download ) : ?>
				<li>
					<a href="<?php echo esc_url( $download ); ?>"><?php esc_html_e( 'Download CSV part', 'tallyquay' ); ?></a>
					<?php self::sku_import_hint(); ?>
				</li>
				<?php endif; ?>
				<li><a rel="next" href="<?php echo esc_url( $next ); ?>"><?php echo '' === $download ? esc_html__( 'Continue searching', 'tallyquay' ) : esc_html__( 'Next CSV part', 'tallyquay' ); ?></a></li>
				<li><a href="<?php echo esc_url( $return ); ?>"><?php esc_html_e( 'Return to Tallyquay', 'tallyquay' ); ?></a></li>
			</ul>
		</body>
		</html>
		<?php
	}

	public static function send( string $filename, callable $write, string $next = '' ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the HTTP body.
		$stream = fopen( 'php://output', 'wb' );
		if ( false === $stream ) {
			throw new \RuntimeException( esc_html( 'csv_open_failed' ) );
		}
		nocache_headers();
		header( 'X-Accel-Buffering: no' );
		header( 'Content-Type: text/csv; charset=UTF-8' );
		$utc = gmdate( 'Y-m-d\TH:i:s\Z' );
		header( 'X-Tallyquay-Exported-UTC: ' . $utc );
		$name = pathinfo( $filename, PATHINFO_FILENAME ) . '-' . gmdate( 'Ymd-His\Z' ) . '.csv';
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '"' );
		if ( '' !== $next ) {
			header( 'Link: <' . esc_url_raw( $next ) . '>; rel="next"' );
		}
		try {
			$write( $stream );
		} catch ( \Throwable $error ) {
			if ( ! headers_sent() ) {
				status_header( 503 );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close HTTP output.
			fclose( $stream );
		}
	}

	/** @param resource $stream The CSV output stream. */
	public static function header( $stream, array $columns, string $separator ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 marker for Excel.
		if ( 3 !== fwrite( $stream, "\u{FEFF}" ) ) {
			throw new \RuntimeException( esc_html( 'csv_write_failed' ) );
		}
		self::row( $stream, $columns, $separator );
	}

	/** @param resource $stream The CSV output stream. */
	public static function row( $stream, array $cells, string $separator ): void {
		if ( connection_aborted() || false === fputcsv( $stream, $cells, $separator, '"', '' ) ) {
			throw new \RuntimeException( esc_html( 'csv_write_failed' ) );
		}
	}
}
