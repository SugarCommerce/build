<?php
/**
 * Where Strauss writes a plugin's prefixed packages.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build;

/**
 * Class Target
 *
 * The folder is the plugin's `extra.strauss.target_directory`. Strauss's own
 * default is `vendor-prefixed`, and that is what an unset value means here
 * too, so a plugin that never chose one is read as Strauss built it.
 *
 * @since 1.0.0
 */
final class Target {

	/**
	 * Strauss's default target directory.
	 *
	 * @since 1.0.0
	 */
	public const string DEFAULT = 'vendor-prefixed';

	/**
	 * The target directory a plugin's composer.json names.
	 *
	 * @since 1.0.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return string A folder name relative to the plugin, without slashes
	 *                at either end.
	 */
	public static function of( string $root ): string {
		$file = rtrim( $root, '/' ) . '/composer.json';

		if ( ! is_file( $file ) ) {
			return self::DEFAULT;
		}

		$json   = json_decode( (string) file_get_contents( $file ), true );
		$target = is_array( $json ) ? ( $json['extra']['strauss']['target_directory'] ?? '' ) : '';

		return is_string( $target ) && '' !== trim( $target, '/ ' ) ? trim( $target, '/ ' ) : self::DEFAULT;
	}
}
