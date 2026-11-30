<?php
/**
 * The bundled libraries' text domain.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Class Domains
 *
 * The SugarCommerce packages write their strings in the `sugarcommerce` text
 * domain and arraypress/edd-registrars in `arraypress`. Shipped that way, a
 * language pack for the plugin that bundles them never translates them. A
 * build gives them the plugin's own domain in its copy of the libraries,
 * never the working tree.
 *
 * Only the domain argument of a gettext call is rewritten, so the same word
 * as an ordinary string is left alone. The libraries' scripts are the same:
 * their `__( '…', 'sugarcommerce' )` calls, built or not, and the domain
 * their PHP hands to `wp_set_script_translations()` -- otherwise the strings
 * a script draws are the one part of the screen a language pack never
 * reaches.
 *
 * @since 1.0.0
 */
final class Domains {

	/**
	 * The text domains the bundled libraries write their strings in.
	 *
	 * @since 1.0.0
	 */
	public const array LIBRARIES = array( 'sugarcommerce', 'arraypress' );

	/**
	 * Every PHP (or script) file under a folder, sorted, minus the ones no
	 * plugin string is in.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir       The folder.
	 * @param string $extension `php`, or `js` for the scripts.
	 *
	 * @return list<string>
	 */
	public static function files( string $dir, string $extension = 'php' ): array {
		$files = array();

		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$path = str_replace( '\\', '/', $file->getPathname() );

			if ( $extension !== $file->getExtension() || preg_match( '#/(vendor|node_modules|tests|freemius)/#', substr( $path, strlen( $dir ) ) ) ) {
				continue;
			}

			$files[] = $path;
		}

		sort( $files );

		return $files;
	}

	/**
	 * Give the library strings under a folder a domain.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The plugin's text domain.
	 * @param string $dir    The folder.
	 *
	 * @return int How many were moved.
	 */
	public static function rewrite( string $domain, string $dir ): int {
		$changed = 0;

		foreach ( self::files( $dir ) as $path ) {
			$tokens = token_get_all( (string) file_get_contents( $path ) );
			$found  = Php::domains( $tokens, self::LIBRARIES );

			if ( ! $found ) {
				continue;
			}

			foreach ( $found as $hit ) {
				$tokens[ $hit['index'] ][1] = "'" . $domain . "'";
			}

			file_put_contents( $path, implode( '', array_map( static fn( $t ) => is_array( $t ) ? $t[1] : $t, $tokens ) ) );
			$changed += count( $found );
		}

		foreach ( self::files( $dir, 'js' ) as $path ) {
			$js    = (string) file_get_contents( $path );
			$found = Js::domains( $js, self::LIBRARIES );

			if ( ! $found ) {
				continue;
			}

			// From the end, so each offset still points where it did.
			foreach ( array_reverse( $found ) as $hit ) {
				$js = substr_replace( $js, $hit['quote'] . $domain . $hit['quote'], $hit['start'], $hit['length'] );
			}

			file_put_contents( $path, $js );
			$changed += count( $found );
		}

		return $changed;
	}

	/**
	 * Every library-domain call left under a folder.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir The folder.
	 *
	 * @return list<string> "file:line" for each.
	 */
	public static function leftovers( string $dir ): array {
		$left = array();
		$base = strlen( rtrim( $dir, '/' ) ) + 1;

		foreach ( self::files( $dir ) as $path ) {
			foreach ( Php::domains( token_get_all( (string) file_get_contents( $path ) ), self::LIBRARIES ) as $hit ) {
				$left[] = substr( $path, $base ) . ':' . $hit['line'];
			}
		}

		foreach ( self::files( $dir, 'js' ) as $path ) {
			foreach ( Js::domains( (string) file_get_contents( $path ), self::LIBRARIES ) as $hit ) {
				$left[] = substr( $path, $base ) . ':' . $hit['line'];
			}
		}

		return $left;
	}
}
