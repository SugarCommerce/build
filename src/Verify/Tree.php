<?php
/**
 * Whether a built working tree can load.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Verify;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Class Tree
 *
 * Strauss rewrites namespaces and Composer regenerates a classmap-authoritative
 * autoloader, which means a class missing from the map is unloadable at
 * runtime even though the file is sitting right there on disk. Composer's
 * classmap generator silently skips any class whose filename does not match
 * its name, so a single typo (SIgner.php) removes a class from the build with
 * no warning anywhere in the build log.
 *
 * That failure only surfaces when a customer activates the plugin. This makes
 * it surface at build time instead: it walks every prefixed package, finds
 * every declared type, and asks the autoloader whether it can resolve it.
 *
 * @since 1.0.0
 */
final class Tree {

	/**
	 * Files the plugin's own entry files require that are not there.
	 *
	 * A `require __DIR__ . '/src/file.php'` of something the build does not
	 * contain is a fatal on activation.
	 *
	 * @since 1.0.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return list<string> "entry.php requires path" for each.
	 */
	public static function missing_requires( string $root ): array {
		$missing = array();

		foreach ( glob( $root . '/*.php' ) ?: array() as $entry ) {
			if ( ! preg_match_all( '/require(?:_once)?\s+__DIR__\s*\.\s*\'([^\']+)\'/', (string) file_get_contents( $entry ), $m ) ) {
				continue;
			}

			foreach ( $m[1] as $target ) {
				if ( ! file_exists( $root . $target ) ) {
					$missing[] = basename( $entry ) . ' requires ' . ltrim( $target, '/' );
				}
			}
		}

		return $missing;
	}

	/**
	 * Every type declared under a folder.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $dir   The folder.
	 * @param list<string> $tests Filled with the test files found on the way,
	 *                            which a distribution should not hold at all.
	 *
	 * @return array<string, string> Fully-qualified name => file path.
	 */
	public static function types( string $dir, array &$tests = array() ): array {
		$found    = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir ) );

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}

			$normalized = str_replace( '\\', '/', $file->getPathname() );

			// Composer's own bootstrap is pulled in by require, never
			// autoloaded, so it is not expected to resolve through the loader.
			if ( str_contains( $normalized, '/composer/' ) ) {
				continue;
			}

			// Test suites are autoload-dev and should not be in a distribution
			// at all -- a package shipping them is missing an export-ignore
			// rule, which is worth reporting separately rather than failing
			// the autoload check.
			if ( preg_match( '#/(tests|Tests)/#', $normalized ) ) {
				$tests[] = $normalized;
				continue;
			}

			$src = file_get_contents( $file->getPathname() );

			if ( false === $src ) {
				continue;
			}

			$namespace = '';

			if ( preg_match( '/^\s*namespace\s+([^;{\s]+)/m', $src, $m ) ) {
				$namespace = $m[1] . '\\';
			}

			// Skip `new class`, `::class`, and similar false positives by
			// requiring the declaration to start a line.
			if ( preg_match_all( '/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $src, $matches ) ) {
				foreach ( $matches[1] as $name ) {
					$found[ $namespace . $name ] = $file->getPathname();
				}
			}
		}

		return $found;
	}

	/**
	 * The types an autoloader cannot resolve.
	 *
	 * The loader's findFile() is asked, never class_exists(): that would
	 * trigger linkage, and anything extending a WordPress core class
	 * (WP_List_Table) fatals outside a WordPress request -- which says
	 * nothing about whether the build is intact.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string> $types      Name => file, from {@see self::types()}.
	 *                                          The ones not expected to resolve
	 *                                          are taken out of it.
	 * @param object                $loader     Composer's ClassLoader for the folder.
	 * @param string                $vendor_dir The prefixed vendor folder.
	 *
	 * @return array<string, string> Name => file for each that should
	 *                               resolve and does not.
	 */
	public static function unresolved( array &$types, object $loader, string $vendor_dir ): array {
		$missing = array();

		foreach ( $types as $name => $path ) {
			// The Freemius SDK requires its own classes from start.php, which
			// Composer knows only as a files-autoload entry, so the class
			// loader is not expected to resolve them. The plugin's build
			// script checks that start.php shipped.
			if ( str_contains( $path, '/freemius/' ) ) {
				unset( $types[ $name ] );
				continue;
			}

			if ( false !== $loader->findFile( $name ) ) {
				continue;
			}

			if ( self::is_required_by_its_package( $path, $vendor_dir ) ) {
				unset( $types[ $name ] );
				continue;
			}

			$missing[ $name ] = $path;
		}

		return $missing;
	}

	/**
	 * Whether another file in the same package requires this one by path.
	 *
	 * edd-registrars declares EDD_Batch_Callback_Processor in the global
	 * namespace, extending an EDD class and behind a class_exists() early
	 * return, and loads it with require_once from the one place that needs
	 * it. PSR-4 cannot map that file and is not meant to, so it is not an
	 * autoload failure -- but a type no file requires and no autoloader
	 * resolves still is.
	 *
	 * The require is `__DIR__ . '/File.php'` or `__DIR__ . '/sub/File.php'`,
	 * in either quote, and has to resolve to this very file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path       The file declaring the type.
	 * @param string $vendor_dir The prefixed vendor folder.
	 *
	 * @return bool
	 */
	public static function is_required_by_its_package( string $path, string $vendor_dir ): bool {
		if ( ! preg_match( '#^' . preg_quote( $vendor_dir, '#' ) . '/[^/]+/[^/]+#', $path, $m ) ) {
			return false;
		}

		$real     = realpath( $path );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $m[0], FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( 'php' !== $file->getExtension() || $file->getPathname() === $path ) {
				continue;
			}

			if ( ! preg_match_all( '/require(?:_once)?\s*\(?\s*__DIR__\s*\.\s*[\'"](\/[^\'"]+\.php)[\'"]/', (string) file_get_contents( $file->getPathname() ), $required ) ) {
				continue;
			}

			foreach ( $required[1] as $target ) {
				if ( false !== $real && realpath( $file->getPath() . $target ) === $real ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The packages distributing test files.
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $tests      Test files, from {@see self::types()}.
	 * @param string       $vendor_dir The prefixed vendor folder.
	 *
	 * @return list<string> "vendor/name" for each.
	 */
	public static function packages_shipping_tests( array $tests, string $vendor_dir ): array {
		$packages = array();

		foreach ( $tests as $path ) {
			if ( preg_match( '#^' . preg_quote( rtrim( $vendor_dir, '/' ), '#' ) . '/([^/]+/[^/]+)/#', $path, $m ) ) {
				$packages[ $m[1] ] = true;
			}
		}

		return array_keys( $packages );
	}
}
