<?php
/**
 * Whether the names code refers to are there.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.1.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Verify;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;

/**
 * Tree checks that every type a build declares can load. This checks the
 * other way round: that every type the code names is declared somewhere.
 *
 * A class that moved to another package, or a package a plugin forgot to
 * list, leaves code naming something no file declares. PHP says nothing
 * until the line runs, which can be a customer's checkout. The names are
 * read with PHP's own tokenizer, so comments and strings never count:
 * imports (grouped and aliased), qualified and fully-qualified names,
 * `namespace\` names, and a short name where it can only be a class (before
 * `::`, after `new`, `instanceof`, `extends`, `implements`, in a `catch` and
 * in a trait's `use`). Function calls and `use function` / `use const` are
 * not classes and are left alone.
 *
 * @since 1.1.0
 */
final class References {

	/**
	 * Folders of a plugin that are not its shipped code.
	 *
	 * @since 1.1.0
	 */
	private const array SKIP = array( 'vendor', 'node_modules', 'tests', 'build', 'bin', 'dist', 'languages' );

	/**
	 * Tokens that open a brace the matching `}` closes.
	 *
	 * @since 1.1.0
	 */
	private const array OPENS = array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES );

	/**
	 * Short names that are never a class of the file's namespace.
	 *
	 * @since 1.1.0
	 */
	private const array RESERVED = array( 'self', 'static', 'parent' );

	/**
	 * Tokens after which a word is a member's name, not a class or a
	 * keyword: `$x->name`, `Foo::name`, `function use()`.
	 *
	 * @since 1.1.0
	 */
	private const array MEMBER = array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST );

	/**
	 * The names a file's code refers to as classes, resolved.
	 *
	 * @since 1.1.0
	 *
	 * @param string $code A PHP file's contents.
	 *
	 * @return list<array{0: string, 1: int}> Fully-qualified name (no leading
	 *                                        backslash) and its line, for each.
	 */
	public static function names( string $code ): array {
		$tokens    = array_values(
			array_filter(
				token_get_all( $code ),
				static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);
		$count     = count( $tokens );
		$found     = array();
		$namespace = '';
		$imports   = array();
		$depth     = 0;
		$top       = 0;
		$listing   = false;

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( ! is_array( $token ) ) {
				if ( '{' === $token ) {
					++$depth;
					$listing = false;
				} elseif ( '}' === $token ) {
					--$depth;
				} elseif ( ';' === $token || ')' === $token ) {
					$listing = false;
				} elseif ( '(' === $token ) {
					// `catch (` opens its list; any other `(` ends one.
					$listing = is_array( $tokens[ $i - 1 ] ?? null ) && T_CATCH === $tokens[ $i - 1 ][0];
				}

				continue;
			}

			[ $id, $text, $line ] = $token;

			if ( in_array( $id, self::OPENS, true ) ) {
				++$depth;
				continue;
			}

			// A method or property named like a keyword or a class: never
			// a name this reads. `function use()`, `$this->schema::class`.
			$before = $tokens[ $i - 1 ] ?? null;

			if ( is_array( $before ) && in_array( $before[0], self::MEMBER, true ) ) {
				continue;
			}

			if ( T_NAMESPACE === $id ) {
				$next = $tokens[ $i + 1 ] ?? null;

				if ( is_array( $next ) && in_array( $next[0], array( T_STRING, T_NAME_QUALIFIED ), true ) ) {
					$namespace = $next[1];
					$imports   = array();
					$top       = '{' === ( $tokens[ $i + 2 ] ?? null ) ? $depth + 1 : $depth;
					++$i;
				} elseif ( '{' === $next ) {
					$namespace = '';
					$imports   = array();
					$top       = $depth + 1;
				}

				continue;
			}

			if ( T_USE === $id ) {
				// A closure's `use ( $x )`.
				if ( ')' === ( $tokens[ $i - 1 ] ?? null ) ) {
					continue;
				}

				if ( $depth === $top ) {
					$i = self::imports( $tokens, $i + 1, $imports, $found );
				} else {
					// A trait: the names up to `;` or `{` are classes.
					$listing = true;
				}

				continue;
			}

			if ( in_array( $id, array( T_EXTENDS, T_IMPLEMENTS, T_CATCH ), true ) ) {
				$listing = true;
				continue;
			}

			if ( ! in_array( $id, array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ), true ) ) {
				continue;
			}

			$previous = $tokens[ $i - 1 ] ?? null;
			$next     = $tokens[ $i + 1 ] ?? null;
			$after_new = is_array( $previous ) && in_array( $previous[0], array( T_NEW, T_INSTANCEOF ), true );

			// A function call, unless it is `new Name(`.
			if ( '(' === $next && ! $after_new ) {
				continue;
			}

			// A short name is a class only where nothing else can stand.
			if ( T_STRING === $id && ! ( $listing || $after_new || ( is_array( $next ) && T_DOUBLE_COLON === $next[0] ) ) ) {
				continue;
			}

			if ( T_STRING === $id && in_array( strtolower( $text ), self::RESERVED, true ) ) {
				continue;
			}

			$name = self::resolve( $id, $text, $namespace, $imports );

			// A namespaced constant, `\Some\Space\LIMIT`, is not a class.
			if ( T_STRING !== $id && preg_match( '/\\\\[A-Z0-9_]+$/', $name ) && ! $after_new && ! ( is_array( $next ) && T_DOUBLE_COLON === $next[0] ) ) {
				continue;
			}

			$found[] = array( $name, $line );
		}

		return $found;
	}

	/**
	 * Read one `use` statement's imports.
	 *
	 * `use A\B;`, `use A\B as C;`, `use A\{B, C as D};` and several of them
	 * separated by commas. `use function` and `use const` import no class.
	 *
	 * @since 1.1.0
	 *
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens  The file's tokens.
	 * @param int                                           $i       The token after `use`.
	 * @param array<string, string>                         $imports Alias (lower case) => name, added to.
	 * @param list<array{0: string, 1: int}>                $found   The names found, added to.
	 *
	 * @return int The index of the statement's `;`.
	 */
	private static function imports( array $tokens, int $i, array &$imports, array &$found ): int {
		$count  = count( $tokens );
		$kind   = 'class';
		$group  = '';
		$inside = false;

		if ( is_array( $tokens[ $i ] ?? null ) && in_array( $tokens[ $i ][0], array( T_FUNCTION, T_CONST ), true ) ) {
			$kind = 'other';
			++$i;
		}

		for ( ; $i < $count && ';' !== $tokens[ $i ]; $i++ ) {
			$token = $tokens[ $i ];

			if ( '}' === $token ) {
				$inside = false;
				$group  = '';
				continue;
			}

			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}

			// The prefix of a group: `A\B` then `\` then `{`.
			if ( ! $inside && is_array( $tokens[ $i + 1 ] ?? null ) && T_NS_SEPARATOR === $tokens[ $i + 1 ][0] && '{' === ( $tokens[ $i + 2 ] ?? null ) ) {
				$group  = ltrim( $token[1], '\\' ) . '\\';
				$inside = true;
				$i     += 2;
				continue;
			}

			$entry_kind = $kind;

			if ( $inside && is_array( $tokens[ $i - 1 ] ?? null ) && in_array( $tokens[ $i - 1 ][0], array( T_FUNCTION, T_CONST ), true ) ) {
				$entry_kind = 'other';
			}

			$name  = ( $inside ? $group : '' ) . ltrim( $token[1], '\\' );
			$alias = substr( $name, (int) strrpos( '\\' . $name, '\\' ) );

			if ( is_array( $tokens[ $i + 1 ] ?? null ) && T_AS === $tokens[ $i + 1 ][0] && is_array( $tokens[ $i + 2 ] ?? null ) ) {
				$alias = $tokens[ $i + 2 ][1];
				$i    += 2;
			}

			if ( 'class' === $entry_kind ) {
				$imports[ strtolower( $alias ) ] = $name;
				$found[]                         = array( $name, $token[2] );
			}
		}

		return $i;
	}

	/**
	 * A name as PHP resolves it in the file.
	 *
	 * @since 1.1.0
	 *
	 * @param int                   $id        The token's kind.
	 * @param string                $text      The name as written.
	 * @param string                $space     The file's namespace.
	 * @param array<string, string> $imports   Alias (lower case) => name.
	 *
	 * @return string
	 */
	private static function resolve( int $id, string $text, string $space, array $imports ): string {
		if ( T_NAME_FULLY_QUALIFIED === $id ) {
			return ltrim( $text, '\\' );
		}

		if ( T_NAME_RELATIVE === $id ) {
			return ltrim( $space . '\\' . substr( $text, strlen( 'namespace\\' ) ), '\\' );
		}

		$first = strstr( $text, '\\', true );
		$first = false === $first ? $text : $first;
		$key   = strtolower( $first );

		if ( isset( $imports[ $key ] ) ) {
			return $imports[ $key ] . substr( $text, strlen( $first ) );
		}

		return '' === $space ? $text : $space . '\\' . $text;
	}

	/**
	 * The names under the given namespaces that nothing declares.
	 *
	 * A name is there when a type of that name is declared, or when it is a
	 * namespace a declared type sits in (`use Some\Package;` then
	 * `Package\Thing`). Names compare without regard to case, as PHP's do.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, list<array{0: string, 1: int}>> $named    File => its names, from {@see self::names()}.
	 * @param array<string, string>                         $declared Type name => file, from {@see Tree::types()}.
	 * @param list<string>                                  $roots    Namespaces to check, each ending in `\`.
	 *
	 * @return array<string, list<string>> Missing name => "file:line" for each place.
	 */
	public static function missing( array $named, array $declared, array $roots ): array {
		$known  = array();
		$spaces = array();

		foreach ( array_keys( $declared ) as $type ) {
			$known[ strtolower( $type ) ] = true;

			// Every namespace above it: A\B\C sits in A\B and in A.
			$parts = explode( '\\', $type );

			while ( count( $parts ) > 1 ) {
				array_pop( $parts );
				$spaces[ strtolower( implode( '\\', $parts ) ) ] = true;
			}
		}

		$roots   = array_map( 'strtolower', $roots );
		$missing = array();

		foreach ( $named as $file => $names ) {
			foreach ( $names as [ $name, $line ] ) {
				$lower = strtolower( $name );

				if ( isset( $known[ $lower ] ) || isset( $spaces[ $lower ] ) ) {
					continue;
				}

				foreach ( $roots as $root ) {
					if ( str_starts_with( $lower, $root ) ) {
						$missing[ $name ][] = $file . ':' . $line;
						break;
					}
				}
			}
		}

		ksort( $missing );

		return $missing;
	}

	/**
	 * The names in every PHP file under a folder.
	 *
	 * @since 1.1.0
	 *
	 * @param string             $dir    The folder.
	 * @param list<string>       $skip   Folder names to pass over anywhere below it.
	 * @param ?callable(string): bool $keep   Whether to read a file, given its path; every file when null.
	 *
	 * @return array<string, list<array{0: string, 1: int}>> File => its names.
	 */
	public static function in( string $dir, array $skip = array(), ?callable $keep = null ): array {
		$named = array();

		if ( ! is_dir( $dir ) ) {
			return $named;
		}

		$folders = new \RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			static fn( \SplFileInfo $file ): bool => ! $file->isDir() || ( ! in_array( $file->getFilename(), $skip, true ) && ! str_starts_with( $file->getFilename(), '.' ) )
		);

		foreach ( new RecursiveIteratorIterator( $folders ) as $file ) {
			$path = $file->getPathname();

			if ( 'php' !== $file->getExtension() || ( null !== $keep && ! $keep( $path ) ) ) {
				continue;
			}

			$named[ $path ] = self::names( (string) file_get_contents( $path ) );
		}

		return $named;
	}

	/**
	 * The plugin's own code: every PHP file but its libraries, its
	 * dependencies and what never ships.
	 *
	 * @since 1.1.0
	 *
	 * @param string $root   The plugin's folder.
	 * @param string $target The folder Strauss wrote to.
	 *
	 * @return array<string, list<array{0: string, 1: int}>> File => its names.
	 */
	public static function plugin( string $root, string $target ): array {
		$root    = rtrim( $root, '/' );
		$ignored = self::distignore( $root );

		return self::in(
			$root,
			self::SKIP,
			// The target's name is skipped only at the top: a src/libraries/
			// folder of the plugin's own is still its code.
			static fn( string $path ): bool => ! str_starts_with( $path, $root . '/' . trim( $target, '/' ) . '/' )
				&& ! self::ignored( substr( $path, strlen( $root ) + 1 ), $ignored )
		);
	}

	/**
	 * The lines of the plugin's .distignore: what never goes in its zip,
	 * so cannot fatal on a site.
	 *
	 * @since 1.1.0
	 *
	 * @param string $root The plugin's folder.
	 *
	 * @return list<string>
	 */
	private static function distignore( string $root ): array {
		$file = $root . '/.distignore';

		if ( ! is_file( $file ) ) {
			return array();
		}

		$lines = array_map( 'trim', (array) file( $file, FILE_IGNORE_NEW_LINES ) );

		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line && '#' !== $line[0] && '/' !== $line ) );
	}

	/**
	 * Whether a path matches a .distignore line, as rsync reads one: a line
	 * opening with `/` matches from the plugin's root, any other at any
	 * depth; a folder matched takes everything in it.
	 *
	 * @since 1.1.0
	 *
	 * @param string       $relative The path, from the plugin's root.
	 * @param list<string> $patterns The .distignore lines.
	 *
	 * @return bool
	 */
	private static function ignored( string $relative, array $patterns ): bool {
		$parts = explode( '/', $relative );
		$count = count( $parts );

		foreach ( $patterns as $line ) {
			$anchored = '/' === $line[0];
			$pattern  = trim( $line, '/' );

			for ( $start = 0; $start < ( $anchored ? 1 : $count ); $start++ ) {
				for ( $end = $start + 1; $end <= $count; $end++ ) {
					if ( fnmatch( $pattern, implode( '/', array_slice( $parts, $start, $end - $start ) ), FNM_PATHNAME ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}
}
