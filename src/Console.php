<?php
/**
 * The command line.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build;

use SugarCommerce\Build\TextDomain\Domains;
use SugarCommerce\Build\TextDomain\Pot;
use SugarCommerce\Build\Verify\Dist;
use SugarCommerce\Build\Verify\Tree;

/**
 * Class Console
 *
 * What `bin/sugar-build` runs:
 *
 *     sugar-build textdomain rewrite <domain> <dir>     give <dir>'s library strings <domain>
 *     sugar-build textdomain check <dir>                exit 1 if a library domain is left in <dir>
 *     sugar-build textdomain pot <domain> <dir> <file>  write <domain>'s strings under <dir> to a .pot
 *     sugar-build verify                                the working tree's prefixed autoloader
 *     sugar-build verify --dist=<folder>                an unpacked zip
 *
 * Exit 0 when the build is good, 1 when it is not and 2 for a command that
 * is not one of these.
 *
 * @since 1.0.0
 */
final class Console {

	/**
	 * Where what was found is written.
	 *
	 * @var resource
	 */
	private $out;

	/**
	 * Where what is wrong is written.
	 *
	 * @var resource
	 */
	private $err;

	/**
	 * @since 1.0.0
	 *
	 * @param resource $out Standard output.
	 * @param resource $err Standard error.
	 */
	public function __construct( $out, $err ) {
		$this->out = $out;
		$this->err = $err;
	}

	/**
	 * Run a command.
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $args The arguments, without the script's name.
	 * @param string       $root The plugin's folder, for `verify`.
	 *
	 * @return int The exit code.
	 */
	public function run( array $args, string $root ): int {
		$command = array_shift( $args );

		if ( 'textdomain' === $command ) {
			return $this->textdomain( $args );
		}

		if ( 'verify' === $command ) {
			foreach ( $args as $arg ) {
				if ( str_starts_with( $arg, '--dist=' ) ) {
					return $this->verify_dist( rtrim( substr( $arg, 7 ), '/' ) );
				}
			}

			return $this->verify_tree( rtrim( $root, '/' ) );
		}

		return $this->usage();
	}

	/**
	 * The `textdomain` commands.
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $args What follows `textdomain`.
	 *
	 * @return int
	 */
	private function textdomain( array $args ): int {
		$action = $args[0] ?? '';
		$count  = count( $args );

		if ( 'rewrite' === $action && 3 === $count && is_dir( $args[2] ) ) {
			fwrite( $this->out, 'textdomain: ' . Domains::rewrite( $args[1], $args[2] ) . " library strings moved to '{$args[1]}'\n" );

			return 0;
		}

		if ( 'check' === $action && 2 === $count && is_dir( $args[1] ) ) {
			$left = Domains::leftovers( $args[1] );

			if ( $left ) {
				fwrite( $this->err, "textdomain: library text domains left:\n  " . implode( "\n  ", $left ) . "\n" );

				return 1;
			}

			fwrite( $this->out, "textdomain: no library text domain left\n" );

			return 0;
		}

		if ( 'pot' === $action && 4 === $count && is_dir( $args[2] ) ) {
			$entries = Pot::write( $args[1], $args[2], $args[3], Pot::plugin_name( $args[2], $args[1] ) );

			fwrite( $this->out, 'textdomain: ' . $entries . " strings written to {$args[3]}\n" );

			return 0;
		}

		return $this->usage();
	}

	/**
	 * Check an unpacked zip.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dist The unpacked plugin folder.
	 *
	 * @return int
	 */
	private function verify_dist( string $dist ): int {
		if ( ! Dist::is_plugin( $dist ) ) {
			fwrite( $this->err, "verify-build: {$dist} is not an unpacked plugin.\n" );

			return 1;
		}

		$failures = Dist::failures( $dist );

		if ( $failures ) {
			fwrite( $this->err, "verify-build: FAILED — the zip is not shippable.\n\n  " . implode( "\n  ", $failures ) . "\n" );

			return 1;
		}

		fwrite( $this->out, "verify-build: OK — the zip holds no development files, no library text domain (PHP or script) and no unprefixed SugarCommerce\\ name.\n" );

		return 0;
	}

	/**
	 * Check the working tree's prefixed autoloader.
	 *
	 * @since 1.0.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return int
	 */
	private function verify_tree( string $root ): int {
		$vendor_dir = $root . '/vendor-prefixed';

		if ( ! is_dir( $vendor_dir ) ) {
			fwrite( $this->err, "verify-build: vendor-prefixed/ not found — run `composer build` first.\n" );

			return 1;
		}

		$requires = Tree::missing_requires( $root );

		if ( $requires ) {
			fwrite( $this->err, "verify-build: FAILED — the plugin requires files the build does not contain.\n\n" );

			foreach ( $requires as $line ) {
				fwrite( $this->err, '  ' . $line . "\n" );
			}

			fwrite( $this->err, "\nThis fatals on activation.\n" );

			return 1;
		}

		// ABSPATH is deliberately left undefined.
		//
		// Packages guard their WordPress-only files with it, and the ones
		// loaded by Composer's `files` autoload return early without it --
		// which is what this wants, since it needs the ClassLoader and
		// nothing else. Defining it makes those files run instead: the
		// Freemius SDK gets as far as calling a WordPress function and takes
		// the build check down with it.
		$loader = require $vendor_dir . '/autoload.php';
		$tests  = array();
		$types  = Tree::types( $vendor_dir, $tests );

		if ( ! $types ) {
			fwrite( $this->err, "verify-build: no classes found under vendor-prefixed/ — build looks empty.\n" );

			return 1;
		}

		$missing = Tree::unresolved( $types, $loader, $vendor_dir );
		$checked = count( $types );

		if ( $missing ) {
			fwrite( $this->err, sprintf( "verify-build: FAILED — %d of %d types are not autoloadable.\n\n", count( $missing ), $checked ) );

			foreach ( $missing as $name => $path ) {
				$path     = str_replace( $root . '/', '', $path );
				$basename = basename( $path );
				$expected = substr( $name, (int) strrpos( $name, '\\' ) + 1 ) . '.php';

				fwrite( $this->err, "  {$name}\n    declared in: {$path}\n" );

				// The overwhelmingly common cause, so name it outright.
				if ( 0 === strcasecmp( $basename, $expected ) && $basename !== $expected ) {
					fwrite( $this->err, "    cause: filename case does not match class name (expected {$expected}) — PSR-4 violation, skipped by the classmap generator\n" );
				}

				fwrite( $this->err, "\n" );
			}

			return 1;
		}

		fwrite( $this->out, "verify-build: OK — all {$checked} prefixed types resolve through the autoloader.\n" );

		$packages = Tree::packages_shipping_tests( $tests );

		if ( $packages ) {
			fwrite(
				$this->err,
				'verify-build: note — test files are being distributed by: '
				. implode( ', ', $packages )
				. "\n  Add `/tests export-ignore` to that package's .gitattributes.\n"
			);
		}

		return 0;
	}

	/**
	 * Say what the commands are.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	private function usage(): int {
		fwrite(
			$this->err,
			"usage: sugar-build textdomain rewrite <domain> <dir>\n"
			. "       sugar-build textdomain check <dir>\n"
			. "       sugar-build textdomain pot <domain> <dir> <file.pot>\n"
			. "       sugar-build verify [--dist=<folder>]\n"
		);

		return 2;
	}
}
