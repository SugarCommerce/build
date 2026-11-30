<?php
/**
 * Gettext calls in PHP.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

/**
 * Class Php
 *
 * Finds the gettext calls in a PHP file with the tokenizer, so that only an
 * argument of a call is ever read or rewritten: the word `sugarcommerce` as
 * an ordinary string, in a comment or in a method named `__()` is left alone.
 *
 * @since 1.0.0
 */
final class Php {

	/**
	 * Gettext functions: the argument each string sits in, counted from zero.
	 *
	 * `wp_set_script_translations()` has no string of its own: its domain is
	 * the one a script's strings are looked up in.
	 *
	 * @since 1.0.0
	 */
	public const array FUNCTIONS = array(
		'__'                         => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'_e'                         => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'esc_html__'                 => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'esc_html_e'                 => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'esc_attr__'                 => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'esc_attr_e'                 => array(
			'msgid'  => 0,
			'domain' => 1,
		),
		'_x'                         => array(
			'msgid'   => 0,
			'msgctxt' => 1,
			'domain'  => 2,
		),
		'_ex'                        => array(
			'msgid'   => 0,
			'msgctxt' => 1,
			'domain'  => 2,
		),
		'esc_html_x'                 => array(
			'msgid'   => 0,
			'msgctxt' => 1,
			'domain'  => 2,
		),
		'esc_attr_x'                 => array(
			'msgid'   => 0,
			'msgctxt' => 1,
			'domain'  => 2,
		),
		'_n'                         => array(
			'msgid'  => 0,
			'plural' => 1,
			'domain' => 3,
		),
		'_nx'                        => array(
			'msgid'   => 0,
			'plural'  => 1,
			'msgctxt' => 3,
			'domain'  => 4,
		),
		'_n_noop'                    => array(
			'msgid'  => 0,
			'plural' => 1,
			'domain' => 2,
		),
		'_nx_noop'                   => array(
			'msgid'   => 0,
			'plural'  => 1,
			'msgctxt' => 2,
			'domain'  => 3,
		),
		'wp_set_script_translations' => array(
			'domain' => 1,
		),
	);

	/**
	 * Tokens that are not part of an argument.
	 *
	 * @since 1.0.0
	 */
	private const array BLANK = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );

	/**
	 * The gettext calls in a token list.
	 *
	 * @since 1.0.0
	 *
	 * @param array $tokens token_get_all() output.
	 *
	 * @return list<array{name: string, line: int, index: int, args: list<list<int>>}>
	 *         Each argument as its token indexes, whitespace and comments
	 *         left out.
	 */
	public static function calls( array $tokens ): array {
		$calls = array();
		$count = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}

			$name = ltrim( $tokens[ $i ][1], '\\' );

			if ( ! isset( self::FUNCTIONS[ $name ] ) ) {
				continue;
			}

			// Not a method, a declaration or a constant.
			$p = $i - 1;

			while ( $p >= 0 && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], self::BLANK, true ) ) {
				--$p;
			}

			if ( $p >= 0 && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ), true ) ) {
				continue;
			}

			$j = $i + 1;

			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				++$j;
			}

			if ( '(' !== ( $tokens[ $j ] ?? null ) ) {
				continue;
			}

			$calls[] = array(
				'name'  => $name,
				'line'  => $tokens[ $i ][2],
				'index' => $i,
				'args'  => self::arguments( $tokens, $j ),
			);
		}

		return $calls;
	}

	/**
	 * The value of an argument that is one plain string literal, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param array     $tokens The tokens.
	 * @param list<int> $arg    The argument's token indexes.
	 *
	 * @return string|null Null for a variable, a concatenation or anything
	 *                     else that is not a single literal.
	 */
	public static function literal( array $tokens, array $arg ): ?string {
		if ( 1 !== count( $arg ) || ! is_array( $tokens[ $arg[0] ] ) || T_CONSTANT_ENCAPSED_STRING !== $tokens[ $arg[0] ][0] ) {
			return null;
		}

		$raw = $tokens[ $arg[0] ][1];

		if ( "'" === $raw[0] ) {
			return strtr(
				substr( $raw, 1, -1 ),
				array(
					'\\\\' => '\\',
					"\\'"  => "'",
				)
			);
		}

		return stripcslashes( str_replace( '\\$', '$', substr( $raw, 1, -1 ) ) );
	}

	/**
	 * The domain arguments in a token list that name one of some domains.
	 *
	 * @since 1.0.0
	 *
	 * @param array        $tokens  The tokens.
	 * @param list<string> $domains The text domains to look for.
	 *
	 * @return list<array{index: int, line: int}> The token each sits in, and
	 *                                            the line of its call.
	 */
	public static function domains( array $tokens, array $domains ): array {
		$found = array();

		foreach ( self::calls( $tokens ) as $call ) {
			$arg = $call['args'][ self::FUNCTIONS[ $call['name'] ]['domain'] ] ?? null;

			if ( null !== $arg && in_array( self::literal( $tokens, $arg ), $domains, true ) ) {
				$found[] = array(
					'index' => $arg[0],
					'line'  => $call['line'],
				);
			}
		}

		return $found;
	}

	/**
	 * A call's arguments, from its opening bracket.
	 *
	 * @since 1.0.0
	 *
	 * @param array $tokens The tokens.
	 * @param int   $open   The index of the call's `(`.
	 *
	 * @return list<list<int>>
	 */
	private static function arguments( array $tokens, int $open ): array {
		$args  = array( array() );
		$depth = 0;
		$count = count( $tokens );

		for ( $k = $open; $k < $count; $k++ ) {
			$t    = $tokens[ $k ];
			$last = count( $args ) - 1;

			if ( in_array( $t, array( '(', '[', '{' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				if ( 0 < $depth ) {
					$args[ $last ][] = $k;
				}

				++$depth;
				continue;
			}

			if ( in_array( $t, array( ')', ']', '}' ), true ) ) {
				--$depth;

				if ( 0 === $depth ) {
					break;
				}

				$args[ $last ][] = $k;
				continue;
			}

			if ( ',' === $t && 1 === $depth ) {
				$args[] = array();
				continue;
			}

			if ( is_array( $t ) && in_array( $t[0], self::BLANK, true ) ) {
				continue;
			}

			$args[ $last ][] = $k;
		}

		// A trailing comma leaves an empty last argument.
		if ( array() === end( $args ) ) {
			array_pop( $args );
		}

		return $args;
	}
}
