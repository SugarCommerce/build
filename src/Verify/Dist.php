<?php
/**
 * What must not be in a plugin's zip.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Verify;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SugarCommerce\Build\Target;
use SugarCommerce\Build\TextDomain\Domains;

/**
 * Checks an unpacked zip, the copy a customer gets: no development file in
 * it and no hidden one anywhere, the prefixed autoloader there, no library
 * text domain left and no `SugarCommerce\` name Strauss did not rename.
 *
 * @since 1.0.0
 */
final class Dist {

	/**
	 * What only builds the plugin, never the customer's copy.
	 *
	 * @since 1.0.0
	 */
	public const array DEVELOPMENT = array(
		'.git',
		'.github',
		'bin',
		'build',
		'node_modules',
		'tests',
		'vendor',
		'composer.json',
		'composer.lock',
		'phpunit.xml.dist',
		'phpunit-integration.xml.dist',
		'phpcs.xml.dist',
		'phpcs-format.xml.dist',
		'CLAUDE.md',
		'HANDOVER.md',
	);

	/**
	 * Everything wrong with an unpacked zip.
	 *
	 * @since 1.0.0
	 *
	 * A plugin whose runtime is one of the development names -- the blocks
	 * wp-scripts compiles into `build/`, which the plugin registers from
	 * there -- names it in `$ships`, and it is not a failure.
	 *
	 * @param string       $dist   The unpacked plugin folder, named for its slug.
	 * @param string       $target The folder Strauss wrote to, relative to the plugin.
	 * @param list<string> $ships  Development names this plugin ships on purpose.
	 *
	 * @return list<string> One line for each failure; none when the zip is
	 *                      shippable.
	 */
	public static function failures( string $dist, string $target = Target::DEFAULT, array $ships = array() ): array {
		$dist     = rtrim( $dist, '/' );
		$failures = array();
		$ships    = array_map( static fn ( string $name ): string => trim( $name, '/ ' ), $ships );

		foreach ( array_diff( self::DEVELOPMENT, $ships ) as $dev ) {
			if ( file_exists( $dist . '/' . $dev ) ) {
				$failures[] = "a development file shipped: {$dev}";
			}
		}

		// .git and .github are named above, as what they are.
		foreach ( array_diff( self::hidden( $dist ), $ships, self::DEVELOPMENT ) as $hidden ) {
			$failures[] = "a hidden file shipped: {$hidden}";
		}

		if ( ! is_file( $dist . '/' . $target . '/autoload.php' ) ) {
			$failures[] = $target . '/autoload.php is missing';
		}

		// The libraries' strings must carry the plugin's text domain, or its
		// language pack never translates them.
		foreach ( Domains::leftovers( $dist ) as $where ) {
			$failures[] = "a library text domain is left in {$where}";
		}

		foreach ( self::unprefixed( $dist ) as $where ) {
			$failures[] = "an unprefixed SugarCommerce\\ name is left in {$where}";
		}

		return $failures;
	}

	/**
	 * Every hidden file or folder in a folder, however deep: a name that
	 * starts with a dot.
	 *
	 * None belongs in a zip. WordPress.org refuses a plugin for one (Plugin
	 * Check's `hidden_files`), and what leaves one is always somebody's
	 * tooling -- a browser test's `.last-run.json` inside a bundled library,
	 * mirrored from a clone, is how the first was found. A hidden folder is
	 * named once, not once a file in it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir The folder.
	 *
	 * @return list<string> Paths relative to the folder, sorted.
	 */
	public static function hidden( string $dir ): array {
		$hidden = array();
		$dir    = rtrim( $dir, '/' );
		$walk   = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				static function ( $file ) use ( &$hidden, $dir ): bool {
					if ( ! str_starts_with( $file->getFilename(), '.' ) ) {
						return true;
					}

					$hidden[] = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $dir ) + 1 );

					// Named; nothing inside it is looked at.
					return false;
				}
			),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $walk as $unused ) {
			unset( $unused );
		}

		sort( $hidden );

		return $hidden;
	}

	/**
	 * Whether a folder is an unpacked plugin: it holds a main file named
	 * for it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dist The folder.
	 *
	 * @return bool
	 */
	public static function is_plugin( string $dist ): bool {
		$dist = rtrim( $dist, '/' );

		return is_file( $dist . '/' . basename( $dist ) . '.php' );
	}

	/**
	 * Every unprefixed `SugarCommerce\` name left in a folder's PHP.
	 *
	 * Strauss rewrites the namespaces of the packages it bundles. A name it
	 * missed -- a string, or an import of a package the plugin did not
	 * bundle -- stays `SugarCommerce\…`, and with SugarCart active (it loads
	 * the packages unprefixed) finds SugarCart's copy: another plugin's
	 * classes, at another version. A namespace, an import, a class name or
	 * a string all count; comments do not.
	 *
	 * A name written from the root counts too -- `\SugarCommerce\Money\Amount`
	 * inline, or `'\\SugarCommerce\\Money'` in a string. What does not is
	 * the same word further into a name: `Mine\Lib\SugarCommerce\…` has been
	 * renamed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir The folder.
	 *
	 * @return list<string> "file:line name" for each.
	 */
	public static function unprefixed( string $dir ): array {
		$left  = array();
		$dir   = rtrim( $dir, '/' );
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', $file->getPathname() );

			if ( 'php' !== $file->getExtension() || str_contains( $path, '/freemius/' ) ) {
				continue;
			}

			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token )
					&& in_array( $token[0], array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true )
					&& preg_match( '/(?<![\w\\\\])\\\\{0,2}SugarCommerce\\\\{1,2}[A-Za-z]/', $token[1] ) ) {
					$left[] = substr( $path, strlen( $dir ) + 1 ) . ':' . $token[2] . ' ' . $token[1];
				}
			}
		}

		sort( $left );

		return $left;
	}
}
