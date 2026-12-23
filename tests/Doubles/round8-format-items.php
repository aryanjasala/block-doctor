<?php
/**
 * WP-CLI's format_items(), recorded on the WP_CLI double.
 *
 * @package AryanX\Axle\BlockDoctor
 */

namespace WP_CLI\Utils;

if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
	/**
	 * Records the list.
	 *
	 * @param string $format Format.
	 * @param array  $items  Rows.
	 * @param array  $fields Columns.
	 */
	function format_items( $format, $items, $fields ) {
		\WP_CLI::$out[] = 'json' === $format ? (string) \json_encode( $items ) : $format . ' list';
	}
}
