<?php
/**
 * A plugin's .pot.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

/**
 * Writes the template translators work from. It reads a built copy of the
 * plugin, so the libraries' strings are in it under the plugin's own domain,
 * and it reads the scripts too, so a language pack can translate what they
 * draw.
 *
 * @since 1.0.0
 */
final class Pot {

	/**
	 * Write a .pot of one domain's strings under a folder.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $dir    The folder (a built copy of the plugin).
	 * @param string $out    The .pot to write.
	 * @param string $name   The plugin's name, for the header.
	 *
	 * @return int How many entries.
	 * @throws \RuntimeException When the template cannot be written.
	 */
	public static function write( string $domain, string $dir, string $out, string $name ): int {
		$dir     = rtrim( $dir, '/' );
		$entries = array();

		foreach ( Domains::files( $dir ) as $path ) {
			$tokens   = token_get_all( (string) file_get_contents( $path ) );
			$comments = self::translator_comments( $tokens );

			foreach ( Php::calls( $tokens ) as $call ) {
				$spec = Php::FUNCTIONS[ $call['name'] ];

				// wp_set_script_translations(): a domain, no string.
				if ( ! isset( $spec['msgid'] ) ) {
					continue;
				}

				$parts = array();

				foreach ( $spec as $part => $position ) {
					$parts[ $part ] = Php::literal( $tokens, $call['args'][ $position ] ?? array() );
				}

				self::add( $entries, $domain, $parts, substr( $path, strlen( $dir ) + 1 ), $call['line'], $comments );
			}
		}

		foreach ( Domains::files( $dir, 'js' ) as $path ) {
			$js       = (string) file_get_contents( $path );
			$comments = Js::translator_comments( $js );

			foreach ( Js::calls( $js ) as $call ) {
				$parts = array();

				foreach ( Js::FUNCTIONS[ $call['name'] ] as $part => $position ) {
					$parts[ $part ] = isset( $call['args'][ $position ] )
						? Js::literal( substr( $js, $call['args'][ $position ][0], $call['args'][ $position ][1] - $call['args'][ $position ][0] ) )
						: null;
				}

				self::add( $entries, $domain, $parts, substr( $path, strlen( $dir ) + 1 ), $call['line'], $comments );
			}
		}

		// The folder is made if it is not there -- a plugin's first template
		// goes into a languages/ nobody has made yet -- and a template that
		// could not be written is said, not counted as written.
		$folder = dirname( $out );

		if ( ! is_dir( $folder ) && ! mkdir( $folder, 0755, true ) && ! is_dir( $folder ) ) {
			throw new \RuntimeException( "textdomain: could not make {$folder}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		if ( false === file_put_contents( $out, self::render( $entries, $domain, $name ) ) ) {
			throw new \RuntimeException( "textdomain: could not write {$out}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		return count( $entries );
	}

	/**
	 * A plugin's name, from the header of its main file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir      The plugin's folder, named for its slug.
	 * @param string $fallback What to use when there is no header.
	 *
	 * @return string
	 */
	public static function plugin_name( string $dir, string $fallback ): string {
		$dir  = rtrim( $dir, '/' );
		$main = $dir . '/' . basename( $dir ) . '.php';

		if ( is_file( $main ) && preg_match( '/^\s*\*\s*Plugin Name:\s*(.+)$/mi', (string) file_get_contents( $main ), $m ) ) {
			return trim( $m[1] );
		}

		return $fallback;
	}

	/**
	 * The `translators:` comments in a token list, by the line each ends on.
	 *
	 * @since 1.0.0
	 *
	 * @param array $tokens token_get_all() output.
	 *
	 * @return array<int, string>
	 */
	private static function translator_comments( array $tokens ): array {
		$comments = array();

		foreach ( $tokens as $t ) {
			if ( ! is_array( $t ) || ! in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) || ! preg_match( '/translators:/i', $t[1] ) ) {
				continue;
			}

			$text = trim( (string) preg_replace( array( '#^/\*+|\*+/$#', '#^\s*(//|\*)\s?#m' ), '', $t[1] ) );
			$text = (string) preg_replace( '/\s*\n\s*/', ' ', $text );
			$end  = $t[2] + substr_count( $t[1], "\n" );

			$comments[ $end ] = substr( $text, (int) stripos( $text, 'translators:' ) );
		}

		return $comments;
	}

	/**
	 * Add one call's string to the entries, when it is this domain's and
	 * every part of it is a plain literal.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array> $entries  The entries so far, by context and msgid.
	 * @param string               $domain   The text domain being collected.
	 * @param array<string, mixed> $parts    The call's `domain`, `msgid`, and `plural` and `msgctxt` where its function has them; null for one that is not a literal.
	 * @param string               $file     The file, relative to the plugin.
	 * @param int                  $line     The line of the call.
	 * @param array<int, string>   $comments The file's translator comments.
	 *
	 * @return void
	 */
	private static function add( array &$entries, string $domain, array $parts, string $file, int $line, array $comments ): void {
		if ( $domain !== $parts['domain'] ) {
			return;
		}

		unset( $parts['domain'] );

		// A variable or an expression: nothing to extract.
		if ( in_array( null, $parts, true ) || '' === $parts['msgid'] ) {
			return;
		}

		// In the order a .pot wants them, whatever order the arguments came in.
		$entry = array( 'msgid' => $parts['msgid'] );

		foreach ( array( 'plural', 'msgctxt' ) as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				$entry[ $part ] = $parts[ $part ];
			}
		}

		$key = ( $entry['msgctxt'] ?? '' ) . "\4" . $entry['msgid'];

		$entries[ $key ] ??= $entry + array(
			'refs'  => array(),
			'notes' => array(),
		);

		$entries[ $key ]['plural'] ??= $entry['plural'] ?? null;
		$entries[ $key ]['refs'][ $file . ':' . $line ] = true;

		foreach ( array( $line, $line - 1 ) as $at ) {
			if ( isset( $comments[ $at ] ) ) {
				$entries[ $key ]['notes'][ $comments[ $at ] ] = true;
				break;
			}
		}
	}

	/**
	 * The entries as a .pot.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, array> $entries The entries.
	 * @param string               $domain  The text domain.
	 * @param string               $name    The plugin's name.
	 *
	 * @return string
	 */
	private static function render( array $entries, string $domain, string $name ): string {
		$pot  = '# Copyright (C) ' . gmdate( 'Y' ) . " ArrayPress Limited\n";
		$pot .= '# This file is distributed under the same licence as the ' . $name . " plugin.\n";
		$pot .= "msgid \"\"\nmsgstr \"\"\n";
		$pot .= self::quote( 'Project-Id-Version: ' . $name . "\n" ) . "\n";
		$pot .= "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n";
		$pot .= "\"Language-Team: ArrayPress <support@arraypress.com>\\n\"\n";
		$pot .= self::quote( 'X-Domain: ' . $domain . "\n" ) . "\n";

		foreach ( $entries as $entry ) {
			$pot .= "\n";

			foreach ( array_keys( $entry['notes'] ) as $note ) {
				$pot .= '#. ' . $note . "\n";
			}

			foreach ( array_keys( $entry['refs'] ) as $ref ) {
				$pot .= '#: ' . $ref . "\n";
			}

			if ( isset( $entry['msgctxt'] ) ) {
				$pot .= 'msgctxt ' . self::quote( $entry['msgctxt'] ) . "\n";
			}

			$pot .= 'msgid ' . self::quote( $entry['msgid'] ) . "\n";

			if ( isset( $entry['plural'] ) ) {
				$pot .= 'msgid_plural ' . self::quote( $entry['plural'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n";
			} else {
				$pot .= "msgstr \"\"\n";
			}
		}

		return $pot;
	}

	/**
	 * A string as a PO quoted string.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value The string.
	 *
	 * @return string
	 */
	private static function quote( string $value ): string {
		return '"' . strtr(
			$value,
			array(
				'\\' => '\\\\',
				'"'  => '\\"',
				"\n" => '\\n',
				"\t" => '\\t',
				"\r" => '\\r',
			)
		) . '"';
	}
}
