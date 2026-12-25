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

use SugarCommerce\Build\Loader\Trim;
use SugarCommerce\Build\TextDomain\Domains;
use SugarCommerce\Build\TextDomain\Languages;
use SugarCommerce\Build\TextDomain\Pot;
use SugarCommerce\Build\Verify\Dist;
use SugarCommerce\Build\Verify\References;
use SugarCommerce\Build\Verify\Tree;

/**
 * What `bin/sugar-build` runs:
 *
 *     sugar-build textdomain rewrite <domain> <dir>     give <dir>'s library strings <domain>
 *     sugar-build textdomain check <dir>                exit 1 if a library domain is left in <dir>
 *     sugar-build textdomain pot <domain> <dir> <file>  write <domain>'s strings under <dir> to a .pot
 *     sugar-build languages check <domain> <dir>        exit 1 if a translation in <dir> would break a page
 *     sugar-build languages build <domain> <dir>        write each .po in <dir> as WordPress reads it
 *     sugar-build languages put <domain> <dir> <file>   put the strings in a JSON file in every language
 *     sugar-build clean                                 empty the Strauss target before a build
 *     sugar-build verify                                the working tree's prefixed autoloader,
 *                                                       and the names the code uses
 *     sugar-build verify --dist=<folder>                an unpacked zip
 *     sugar-build verify --dist=<folder> --ships=build  ...that ships build/ on purpose
 *     sugar-build loader <dir> <package>                trim a build's Composer loader for Plugin Check
 *
 * `verify` looks for the prefixed packages where the plugin's composer.json
 * tells Strauss to write them (`extra.strauss.target_directory`), read from
 * the folder it runs in; `--target=<folder>` says so outright. An unpacked
 * zip has no composer.json, so a build script runs it from the plugin.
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
	 * Take the two streams every command writes to.
	 *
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

		if ( 'languages' === $command ) {
			return $this->languages( $args );
		}

		if ( 'loader' === $command ) {
			return $this->loader( $args );
		}

		if ( 'clean' === $command ) {
			return array() === $args ? $this->clean( rtrim( $root, '/' ) ) : $this->usage();
		}

		if ( 'verify' === $command ) {
			$root   = rtrim( $root, '/' );
			$target = Target::of( $root );
			$dist   = null;
			$ships  = array();

			foreach ( $args as $arg ) {
				if ( str_starts_with( $arg, '--dist=' ) ) {
					$dist = rtrim( substr( $arg, 7 ), '/' );
				} elseif ( str_starts_with( $arg, '--ships=' ) && '' !== trim( substr( $arg, 8 ), '/ ' ) ) {
					$ships[] = trim( substr( $arg, 8 ), '/ ' );
				} elseif ( str_starts_with( $arg, '--target=' ) && '' !== trim( substr( $arg, 9 ), '/ ' ) ) {
					$target = trim( substr( $arg, 9 ), '/ ' );
				} else {
					return $this->usage();
				}
			}

			if ( null === $dist && $ships ) {
				return $this->usage();
			}

			return null === $dist ? $this->verify_tree( $root, $target ) : $this->verify_dist( $dist, $target, $ships );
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
			try {
				$entries = Pot::write( $args[1], $args[2], $args[3], Pot::plugin_name( $args[2], $args[1] ) );
			} catch ( \RuntimeException $failed ) {
				fwrite( $this->err, $failed->getMessage() . "\n" );

				return 1;
			}

			fwrite( $this->out, 'textdomain: ' . $entries . " strings written to {$args[3]}\n" );

			return 0;
		}

		return $this->usage();
	}

	/**
	 * The `languages` commands: see TextDomain\Languages.
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $args What follows `languages`.
	 *
	 * @return int
	 */
	private function languages( array $args ): int {
		[ $action, $domain, $dir, $file ] = $args + array( '', '', '', '' );

		$wants = array(
			'check' => 3,
			'build' => 3,
			'put'   => 4,
		);

		if ( count( $args ) !== ( $wants[ $action ] ?? 0 ) || ! is_dir( $dir ) ) {
			return $this->usage();
		}

		try {
			if ( 'put' === $action ) {
				$strings = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;

				if ( ! is_array( $strings ) || ! array_is_list( $strings ) ) {
					throw new \RuntimeException( "languages: {$file} is not a JSON list of strings" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
				}

				fwrite( $this->out, 'languages: ' . Languages::put( $domain, $dir, $strings ) . " put in every language\n" );

				return 0;
			}

			if ( 'build' === $action ) {
				fwrite( $this->out, 'languages: wrote ' . implode( ', ', Languages::build( $domain, $dir ) ) . "\n" );

				return 0;
			}

			$problems = Languages::problems( $domain, $dir );
		} catch ( \RuntimeException $failed ) {
			fwrite( $this->err, $failed->getMessage() . "\n" );

			return 1;
		}

		if ( $problems ) {
			fwrite( $this->err, 'languages: ' . count( $problems ) . " to put right:\n  " . implode( "\n  ", $problems ) . "\n" );

			return 1;
		}

		fwrite( $this->out, 'languages: ' . count( Languages::files( $domain, $dir ) ) . " whole and up to date\n" );

		return 0;
	}

	/**
	 * The `loader` command: see Loader\Trim.
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $args The libraries folder, and the @package tag.
	 *
	 * @return int
	 */
	private function loader( array $args ): int {
		if ( 2 !== count( $args ) || ! is_dir( $args[0] ) || '' === trim( $args[1] ) ) {
			return $this->usage();
		}

		try {
			$changed = Trim::apply( $args[0], $args[1] );
		} catch ( \RuntimeException $failed ) {
			fwrite( $this->err, $failed->getMessage() . "\n" );

			return 1;
		}

		fwrite( $this->out, 'loader: ' . count( $changed ) . " Composer files trimmed and guarded\n" );

		return 0;
	}

	/**
	 * The `clean` command: see Target::clean().
	 *
	 * @since 1.1.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return int
	 */
	private function clean( string $root ): int {
		$target = Target::of( $root );

		try {
			$removed = Target::clean( $root, $target );
		} catch ( \RuntimeException $refused ) {
			fwrite( $this->err, $refused->getMessage() . "\n" );

			return 1;
		}

		fwrite( $this->out, 0 === $removed ? "clean: {$target}/ not built yet, nothing to empty\n" : "clean: {$target}/ emptied ({$removed} files) for Strauss to fill\n" );

		return 0;
	}

	/**
	 * Check an unpacked zip.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $dist   The unpacked plugin folder.
	 * @param string       $target The folder Strauss wrote to.
	 * @param list<string> $ships  Development names it ships on purpose.
	 *
	 * @return int
	 */
	private function verify_dist( string $dist, string $target, array $ships = array() ): int {
		if ( ! Dist::is_plugin( $dist ) ) {
			fwrite( $this->err, "verify-build: {$dist} is not an unpacked plugin.\n" );

			return 1;
		}

		$failures = Dist::failures( $dist, $target, $ships );

		if ( $failures ) {
			fwrite( $this->err, "verify-build: FAILED — the zip is not shippable.\n\n  " . implode( "\n  ", $failures ) . "\n" );

			return 1;
		}

		fwrite( $this->out, "verify-build: OK — the zip holds no development or hidden files, no library text domain (PHP or script) and no unprefixed SugarCommerce\\ name.\n" );

		return 0;
	}

	/**
	 * Check the working tree's prefixed autoloader.
	 *
	 * @since 1.0.0
	 *
	 * @param string $root   The plugin's folder.
	 * @param string $target The folder Strauss wrote to.
	 *
	 * @return int
	 */
	private function verify_tree( string $root, string $target ): int {
		$vendor_dir = $root . '/' . $target;

		if ( ! is_dir( $vendor_dir ) ) {
			fwrite( $this->err, "verify-build: {$target}/ not found — run `composer build` first.\n" );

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

		$absent_packages = Tree::absent_packages( $root, $vendor_dir );

		if ( $absent_packages ) {
			fwrite( $this->err, "verify-build: FAILED — packages Strauss was told to copy are not in {$target}/.\n\n  " . implode( "\n  ", $absent_packages ) . "\n\nThe plugin ships without a dependency it declares.\n" );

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
			fwrite( $this->err, "verify-build: no classes found under {$target}/ — build looks empty.\n" );

			return 1;
		}

		$declared  = $types;
		$reachable = array();
		$missing   = Tree::unresolved( $types, $loader, $vendor_dir, $reachable );
		$checked   = count( $types );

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

		$absent = $this->absent( $root, $target, $declared );

		if ( $absent ) {
			fwrite( $this->err, sprintf( "verify-build: FAILED — %d %s the code uses %s declared nowhere in the build.\n\n", count( $absent ), 1 === count( $absent ) ? 'name' : 'names', 1 === count( $absent ) ? 'is' : 'are' ) );

			foreach ( $absent as $name => $places ) {
				$shown = array_map( static fn( string $place ): string => str_replace( $root . '/', '', $place ), array_slice( $places, 0, 3 ) );
				$more  = count( $places ) > 3 ? ' and ' . ( count( $places ) - 3 ) . ' more' : '';

				fwrite( $this->err, "  {$name}\n    named in: " . implode( ', ', $shown ) . $more . "\n\n" );
			}

			fwrite( $this->err, "A class that moved to another package, or a package missing from the Strauss list, fatals when that line runs.\n" );

			return 1;
		}

		fwrite( $this->out, "verify-build: OK — all {$checked} prefixed types resolve through the autoloader, and every class the code names is in the build.\n" );

		if ( $reachable ) {
			fwrite( $this->err, "verify-build: note — these share a file with a class that does resolve, so they load with it:\n" );

			foreach ( $reachable as $name => $path ) {
				fwrite( $this->err, "  {$name} (" . str_replace( $root . '/', '', $path ) . ")\n" );
			}
		}

		$packages = Tree::packages_shipping_tests( $tests, $vendor_dir );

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
	 * The classes the code names that the build does not declare.
	 *
	 * Two readings. The plugin's own code, against what Strauss wrote: a
	 * prefixed name with no type behind it. And the libraries' code in
	 * vendor/, before Strauss rewrote it, against the runtime packages: a
	 * library naming a class its dependency does not have. See
	 * Verify\References.
	 *
	 * @since 1.1.0
	 *
	 * @param string                $root     The plugin's folder.
	 * @param string                $target   The folder Strauss wrote to.
	 * @param array<string, string> $declared The types Strauss wrote, name => file.
	 *
	 * @return array<string, list<string>> Missing name => "file:line" for each place.
	 */
	private function absent( string $root, string $target, array $declared ): array {
		$absent = References::missing( References::plugin( $root, $target ), $declared, Target::namespaces( $root ) );
		$vendor = Target::runtime( $root );

		if ( array() === $vendor['dirs'] ) {
			return $absent;
		}

		$skip  = $vendor['skip'];
		$keep  = static function ( string $path ) use ( $root, $skip ): bool {
			$relative = substr( $path, strlen( $root . '/vendor/' ) );

			foreach ( $skip as $pattern ) {
				if ( 1 === @preg_match( '~' . $pattern . '~', $relative ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a pattern Strauss rejects too is not this check's to report.
					return false;
				}
			}

			return true;
		};
		$types = array();
		$named = array();

		foreach ( $vendor['dirs'] as $dir ) {
			$types += Tree::types( $dir );
			$named += References::in( $dir, array( 'tests', 'Tests', 'vendor', 'node_modules' ), $keep );
		}

		return array_merge( $absent, References::missing( $named, $types, $vendor['namespaces'] ) );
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
			. "       sugar-build languages check <domain> <dir>\n"
			. "       sugar-build languages build <domain> <dir>\n"
			. "       sugar-build languages put <domain> <dir> <strings.json>\n"
			. "       sugar-build clean\n"
			. "       sugar-build verify [--dist=<folder> [--ships=<name>]...] [--target=<folder>]\n"
			. "       sugar-build loader <dir> <package>\n"
		);

		return 2;
	}
}
