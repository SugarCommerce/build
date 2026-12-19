<?php
/**
 * Composer's generated loader, made fit to ship in a plugin zip.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Loader;

use RuntimeException;

/**
 * What `sugar-build loader` does to a build's copy of the libraries folder.
 *
 * Plugin Check (the checks wordpress.org runs on an upload) refuses Composer's
 * generated files as they come: autoload.php echoes and triggers errors for a
 * PHP older than 5.6, platform_check.php echoes, and none of them refuses to
 * run outside WordPress. So, in the staging copy only:
 *
 * - InstalledVersions and the data only it reads are removed, with their
 *   lines in the class maps. Nothing in a plugin asks Composer what is
 *   installed.
 * - platform_check.php is removed, with the line that loads it. The plugin
 *   states its PHP version in its header, which WordPress checks first.
 * - autoload.php becomes the two lines that load the classes.
 * - Every file left that is not namespaced gets `defined( 'ABSPATH' ) ||
 *   exit;` after its opening tag. A namespaced file (ClassLoader,
 *   autoload_static) only declares a class, and nothing may come before its
 *   namespace line.
 *
 * @since 1.0.0
 */
final class Trim {

	/**
	 * The line every guarded file gets.
	 *
	 * @since 1.0.0
	 */
	public const string GUARD = "defined( 'ABSPATH' ) || exit;";

	/**
	 * Trim the loader in a libraries folder.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir     The folder holding autoload.php and composer/.
	 * @param string $package The @package tag for the new autoload.php.
	 *
	 * @return list<string> The files changed or removed, relative to $dir.
	 *
	 * @throws RuntimeException When the folder holds no Composer loader.
	 */
	public static function apply( string $dir, string $package ): array {
		$dir      = rtrim( $dir, '/' );
		$autoload = $dir . '/autoload.php';

		if ( ! is_file( $autoload ) || ! is_dir( $dir . '/composer' ) ) {
			throw new RuntimeException( "loader: {$dir} holds no Composer autoload.php and composer/ folder." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		$class = self::loader_class( (string) file_get_contents( $autoload ) );

		if ( null === $class ) {
			throw new RuntimeException( "loader: could not find Composer's loader class in {$autoload}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		$changed = array();

		foreach ( array( 'InstalledVersions.php', 'installed.php', 'installed.json', 'platform_check.php' ) as $extra ) {
			if ( is_file( $dir . '/composer/' . $extra ) ) {
				unlink( $dir . '/composer/' . $extra );
				$changed[] = 'composer/' . $extra;
			}
		}

		foreach ( array( 'autoload_classmap.php', 'autoload_static.php' ) as $map ) {
			if ( self::rewrite( $dir . '/composer/' . $map, static fn( string $s ): string => (string) preg_replace( '/^.*InstalledVersions.*\R/m', '', $s ) ) ) {
				$changed[] = 'composer/' . $map;
			}
		}

		if ( self::rewrite( $dir . '/composer/autoload_real.php', static fn( string $s ): string => (string) preg_replace( '/^.*platform_check\.php.*\R/m', '', $s ) ) ) {
			$changed[] = 'composer/autoload_real.php';
		}

		file_put_contents( $autoload, self::autoload( $class, $package ) );
		$changed[] = 'autoload.php';

		foreach ( array_merge( array( $autoload ), (array) glob( $dir . '/composer/*.php' ) ) as $file ) {
			if ( self::rewrite( (string) $file, array( self::class, 'guard' ) ) ) {
				$changed[] = substr( (string) $file, strlen( $dir ) + 1 );
			}
		}

		return array_values( array_unique( $changed ) );
	}

	/**
	 * The class autoload.php hands the work to, e.g. ComposerAutoloaderInit0a1b….
	 *
	 * @since 1.0.0
	 *
	 * @param string $source autoload.php.
	 *
	 * @return string|null
	 */
	public static function loader_class( string $source ): ?string {
		return preg_match( '/\bComposerAutoloaderInit[0-9A-Za-z_]+/', $source, $match ) ? $match[0] : null;
	}

	/**
	 * The replacement autoload.php.
	 *
	 * @since 1.0.0
	 *
	 * @param string $loader  Composer's loader class.
	 * @param string $package The @package tag.
	 *
	 * @return string
	 */
	public static function autoload( string $loader, string $package ): string {
		return "<?php\n/**\n * Loads the bundled libraries' classes.\n *\n * @package {$package}\n */\n\n"
			. self::GUARD . "\n\nrequire_once __DIR__ . '/composer/autoload_real.php';\n\nreturn {$loader}::getLoader();\n";
	}

	/**
	 * A file with the guard after its opening tag, unless it has one or is
	 * namespaced.
	 *
	 * @since 1.0.0
	 *
	 * @param string $source The file.
	 *
	 * @return string
	 */
	public static function guard( string $source ): string {
		if ( str_contains( $source, 'ABSPATH' ) || preg_match( '/^namespace\s/m', $source ) ) {
			return $source;
		}

		return (string) preg_replace( '/^<\?php\s*/', "<?php\n\n" . self::GUARD . "\n\n", $source, 1 );
	}

	/**
	 * Put a file through a change, writing it only when it changed.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $file   The file.
	 * @param callable $change Source in, source out.
	 *
	 * @return bool Whether it changed.
	 */
	private static function rewrite( string $file, callable $change ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}

		$before = (string) file_get_contents( $file );
		$after  = $change( $before );

		if ( $after === $before ) {
			return false;
		}

		file_put_contents( $file, $after );

		return true;
	}
}
