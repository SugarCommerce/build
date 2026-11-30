<?php
/**
 * Gettext calls in a script.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

/**
 * Class Js
 *
 * Finds the `@wordpress/i18n` calls in a script, built or not: `__( … )`,
 * `i18n.__( … )` and a bundler's `(0,r.__)( … )`. There is no JavaScript
 * tokenizer in PHP, so this reads just enough of the language to know where
 * a string, a comment, a template literal and a bracket end -- which is all
 * that finding a call's arguments needs.
 *
 * @since 1.0.0
 */
final class Js {

	/**
	 * `@wordpress/i18n`'s functions: the argument each string sits in.
	 *
	 * @since 1.0.0
	 */
	public const array FUNCTIONS = array(
		'__'  => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'_x'  => array(
			'msgid'   => 0,
			'msgctxt' => 1,
			'domain'  => 2,
		),
		'_n'  => array(
			'msgid'  => 0,
			'plural' => 1,
			'domain' => 3,
		),
		'_nx' => array(
			'msgid'   => 0,
			'plural'  => 1,
			'msgctxt' => 3,
			'domain'  => 4,
		),
	);

	/**
	 * The i18n calls in a script.
	 *
	 * @since 1.0.0
	 *
	 * @param string $js The script.
	 *
	 * @return list<array{name: string, line: int, args: list<array{int, int}>}>
	 *         Each argument as its start and end offsets.
	 */
	public static function calls( string $js ): array {
		if ( ! preg_match_all( '/(?:(?<![\w$.])|\.)(__|_x|_nx|_n)\s*(?:\)\s*)?\(/', $js, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$calls = array();
		$len   = strlen( $js );

		foreach ( $m[0] as $k => $match ) {
			$at    = $match[1];
			$open  = $at + strlen( $match[0] ) - 1;
			$start = $open + 1;
			$depth = 0;
			$args  = array();

			for ( $j = $open; $j < $len; $j++ ) {
				$skip = self::skip( $js, $j );

				if ( $skip !== $j ) {
					$j = $skip - 1;
				} elseif ( str_contains( '([{', $js[ $j ] ) ) {
					++$depth;
				} elseif ( str_contains( ')]}', $js[ $j ] ) ) {
					--$depth;

					if ( 0 === $depth ) {
						$args[] = array( $start, $j );
						break;
					}
				} elseif ( ',' === $js[ $j ] && 1 === $depth ) {
					$args[] = array( $start, $j );
					$start  = $j + 1;
				}
			}

			$calls[] = array(
				'name' => $m[1][ $k ][0],
				'line' => substr_count( $js, "\n", 0, $at ) + 1,
				'args' => $args,
			);
		}

		return $calls;
	}

	/**
	 * The value of an argument that is one plain string literal, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $arg The argument as written.
	 *
	 * @return string|null Null for a variable, a template literal or
	 *                     anything else that is not a single literal.
	 */
	public static function literal( string $arg ): ?string {
		$arg = trim( $arg );

		if ( strlen( $arg ) < 2 || ! in_array( $arg[0], array( '"', "'" ), true ) || self::skip( $arg, 0 ) !== strlen( $arg ) || substr( $arg, -1 ) !== $arg[0] ) {
			return null;
		}

		return (string) preg_replace_callback(
			'/\\\\(u\{[0-9a-fA-F]+\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}|.)/s',
			static function ( array $e ): string {
				$e = $e[1];

				return match ( true ) {
					'n' === $e                  => "\n",
					't' === $e                  => "\t",
					'r' === $e                  => "\r",
					str_starts_with( $e, 'u{' ) => (string) mb_chr( (int) hexdec( substr( $e, 2, -1 ) ) ),
					strlen( $e ) > 1            => (string) mb_chr( (int) hexdec( substr( $e, 1 ) ) ),
					default                     => $e,
				};
			},
			substr( $arg, 1, -1 )
		);
	}

	/**
	 * The domain arguments in a script that name one of some domains.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $js      The script.
	 * @param list<string> $domains The text domains to look for.
	 *
	 * @return list<array{start: int, length: int, quote: string, line: int}>
	 *         Where each literal is, the quote it was written in, and the
	 *         line of its call.
	 */
	public static function domains( string $js, array $domains ): array {
		$found = array();

		foreach ( self::calls( $js ) as $call ) {
			$arg = $call['args'][ self::FUNCTIONS[ $call['name'] ]['domain'] ] ?? null;

			if ( null === $arg ) {
				continue;
			}

			$raw = substr( $js, $arg[0], $arg[1] - $arg[0] );

			if ( in_array( self::literal( $raw ), $domains, true ) ) {
				$found[] = array(
					'start'  => $arg[0] + strlen( $raw ) - strlen( ltrim( $raw ) ),
					'length' => strlen( trim( $raw ) ),
					'quote'  => ltrim( $raw )[0],
					'line'   => $call['line'],
				);
			}
		}

		return $found;
	}

	/**
	 * The `translators:` comments in a script, by the line each ends on.
	 *
	 * @since 1.0.0
	 *
	 * @param string $js The script.
	 *
	 * @return array<int, string>
	 */
	public static function translator_comments( string $js ): array {
		$comments = array();

		if ( ! preg_match_all( '#/\*.*?\*/|//[^\n]*#s', $js, $found, PREG_OFFSET_CAPTURE ) ) {
			return $comments;
		}

		foreach ( $found[0] as $match ) {
			if ( false === stripos( $match[0], 'translators:' ) ) {
				continue;
			}

			$text = trim( (string) preg_replace( array( '#^/\*+|\*+/$#', '#^\s*(//|\*)\s?#m' ), '', $match[0] ) );
			$text = (string) preg_replace( '/\s*\n\s*/', ' ', $text );
			$end  = substr_count( $js, "\n", 0, $match[1] + strlen( $match[0] ) ) + 1;

			$comments[ $end ] = substr( $text, (int) stripos( $text, 'translators:' ) );
		}

		return $comments;
	}

	/**
	 * Where a string, comment or template literal starting at an offset
	 * ends; the offset itself when none starts there.
	 *
	 * @since 1.0.0
	 *
	 * @param string $js The script.
	 * @param int    $i  The offset.
	 *
	 * @return int The offset just past it.
	 */
	private static function skip( string $js, int $i ): int {
		$c   = $js[ $i ];
		$n   = $js[ $i + 1 ] ?? '';
		$len = strlen( $js );

		if ( '/' === $c && ( '/' === $n || '*' === $n ) ) {
			$end = '/' === $n ? strpos( $js, "\n", $i ) : strpos( $js, '*/', $i + 2 );

			if ( false === $end ) {
				return $len;
			}

			return '/' === $n ? $end : $end + 2;
		}

		if ( '"' !== $c && "'" !== $c && '`' !== $c ) {
			return $i;
		}

		for ( $j = $i + 1; $j < $len; $j++ ) {
			if ( '\\' === $js[ $j ] ) {
				++$j;
			} elseif ( $c === $js[ $j ] || ( '`' !== $c && "\n" === $js[ $j ] ) ) {
				return $j + 1;
			} elseif ( '`' === $c && '$' === $js[ $j ] && '{' === ( $js[ $j + 1 ] ?? '' ) ) {
				$j = self::close( $js, $j + 1 ) - 1;
			}
		}

		return $len;
	}

	/**
	 * Where the bracket opening at an offset is closed, past strings and
	 * comments.
	 *
	 * @since 1.0.0
	 *
	 * @param string $js   The script.
	 * @param int    $open The offset of `(`, `[` or `{`.
	 *
	 * @return int The offset just past its closer.
	 */
	private static function close( string $js, int $open ): int {
		$depth = 0;
		$len   = strlen( $js );

		for ( $j = $open; $j < $len; $j++ ) {
			$skip = self::skip( $js, $j );

			if ( $skip !== $j ) {
				$j = $skip - 1;
			} elseif ( str_contains( '([{', $js[ $j ] ) ) {
				++$depth;
			} elseif ( str_contains( ')]}', $js[ $j ] ) ) {
				--$depth;

				if ( 0 === $depth ) {
					return $j + 1;
				}
			}
		}

		return $len;
	}
}
