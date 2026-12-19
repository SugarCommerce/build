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
	 * Folders clean() never empties, whatever composer.json says: a plugin's
	 * own code and Composer's.
	 *
	 * @since 1.1.0
	 */
	private const array NEVER = array( 'vendor', 'src', 'functions', 'includes', 'templates', 'assets', 'blocks', 'languages', 'tests', 'bin', '.git' );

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

	/**
	 * Empty the target directory, so Strauss starts from nothing.
	 *
	 * Strauss copies what the packages hold now and deletes nothing, so a
	 * file a package dropped or moved stays in the build from the last run:
	 * a class that no longer exists keeps loading, and the build passes on
	 * code no release has. Emptying the folder first means the build holds
	 * what this run copied and nothing else.
	 *
	 * Refused unless the target is a plain folder inside the plugin that
	 * Strauss has built before (it holds `autoload.php`), so a mistyped
	 * `target_directory` cannot take the plugin's own code with it. A folder
	 * not built yet is left alone: there is nothing stale in it.
	 *
	 * @since 1.1.0
	 *
	 * @param string $root   The plugin's folder.
	 * @param string $target The folder Strauss writes to, relative to it.
	 *
	 * @return int The files removed.
	 * @throws \RuntimeException When the folder is not one to empty.
	 */
	public static function clean( string $root, string $target ): int {
		$target = trim( $target, '/ ' );

		if ( '' === $target || '.' === $target || str_contains( $target, '..' ) || in_array( strtok( $target, '/' ), self::NEVER, true ) ) {
			throw new \RuntimeException( "clean: refusing to empty '{$target}/': it is not a folder Strauss writes to." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		$dir = rtrim( $root, '/' ) . '/' . $target;

		if ( ! is_dir( $dir ) || ! is_file( $dir . '/autoload.php' ) ) {
			return 0;
		}

		$removed = 0;
		$items   = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() );
				continue;
			}

			unlink( $item->getPathname() );
			++$removed;
		}

		return $removed;
	}

	/**
	 * The namespaces the build's packages live in.
	 *
	 * Strauss's prefix, and each namespace the plugin tells it to leave
	 * unprefixed (SugarCart keeps `SugarCommerce\` so its add-ons can use
	 * its copy by those names).
	 *
	 * @since 1.1.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return list<string> Each ending in `\`.
	 */
	public static function namespaces( string $root ): array {
		$file = rtrim( $root, '/' ) . '/composer.json';
		$json = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;

		if ( ! is_array( $json ) ) {
			return array();
		}

		$strauss = (array) ( $json['extra']['strauss'] ?? array() );
		$names   = array_merge(
			array( $strauss['namespace_prefix'] ?? '' ),
			(array) ( $strauss['exclude_from_prefix']['namespaces'] ?? array() )
		);

		$names = array_map( static fn( $name ): string => is_string( $name ) ? trim( $name, '\\ ' ) : '', $names );

		return array_values( array_unique( array_map( static fn( string $name ): string => $name . '\\', array_filter( $names ) ) ) );
	}

	/**
	 * What the libraries' own code is checked against: the runtime
	 * packages installed in `vendor/`, and their namespaces.
	 *
	 * Before Strauss rewrites anything, so a library naming a class its
	 * dependency does not have is caught whatever the prefix. The files a
	 * plugin keeps out of its copy (`exclude_from_copy.file_patterns`) are
	 * left out here too: what they name was left out on purpose.
	 *
	 * @since 1.1.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return array{dirs: list<string>, namespaces: list<string>, skip: list<string>}
	 *         The packages' folders, their PSR-4 namespaces (each ending in
	 *         `\`) and the patterns of files left out. Empty when there is
	 *         no vendor/ to read.
	 */
	public static function runtime( string $root ): array {
		$none      = array(
			'dirs'       => array(),
			'namespaces' => array(),
			'skip'       => array(),
		);
		$root      = rtrim( $root, '/' );
		$installed = $root . '/vendor/composer/installed.json';

		if ( ! is_file( $installed ) ) {
			return $none;
		}

		$json     = json_decode( (string) file_get_contents( $installed ), true );
		$packages = is_array( $json ) ? (array) ( $json['packages'] ?? $json ) : array();
		$dev      = is_array( $json ) ? (array) ( $json['dev-package-names'] ?? array() ) : array();
		$found    = $none;

		foreach ( $packages as $package ) {
			$name = is_array( $package ) ? (string) ( $package['name'] ?? '' ) : '';

			if ( '' === $name || in_array( $name, $dev, true ) || ! is_dir( $root . '/vendor/' . $name ) ) {
				continue;
			}

			$found['dirs'][] = $root . '/vendor/' . $name;

			foreach ( array_keys( (array) ( $package['autoload']['psr-4'] ?? array() ) ) as $space ) {
				if ( '' !== trim( (string) $space, '\\' ) ) {
					$found['namespaces'][] = trim( (string) $space, '\\' ) . '\\';
				}
			}
		}

		$composer = $root . '/composer.json';
		$config   = is_file( $composer ) ? json_decode( (string) file_get_contents( $composer ), true ) : null;

		foreach ( (array) ( is_array( $config ) ? ( $config['extra']['strauss']['exclude_from_copy']['file_patterns'] ?? array() ) : array() ) as $pattern ) {
			if ( is_string( $pattern ) && '' !== $pattern ) {
				$found['skip'][] = $pattern;
			}
		}

		$found['namespaces'] = array_values( array_unique( $found['namespaces'] ) );

		return $found;
	}
}
