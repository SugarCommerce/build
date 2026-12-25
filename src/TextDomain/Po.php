<?php
/**
 * A .po or .pot file, read and written.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

/**
 * Reads the strings of a translation file, and what each is in its
 * language, and writes them back as they were. Only what a plugin's files use: no obsolete (`#~`) entries, and
 * a `fuzzy` one is left out, as gettext leaves it out.
 *
 * @since 1.0.0
 */
final class Po {

	/**
	 * Read a file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file The .po or .pot.
	 *
	 * @return array{top: string, headers: array<string, string>, entries: array<string, array{notes: list<string>, msgid: string, plural: string|null, msgctxt: string|null, forms: list<string>}>} The first entry as it is written, the headers in it by their lower-case names, and the entries by context and msgid, joined as WordPress joins them.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public static function read( string $file ): array {
		$text = is_file( $file ) ? file_get_contents( $file ) : false;

		if ( false === $text ) {
			throw new \RuntimeException( "languages: could not read {$file}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
		}

		$top     = '';
		$headers = array();
		$entries = array();

		foreach ( (array) preg_split( '/\n\s*\n/', str_replace( "\r\n", "\n", $text ) ) as $block ) {
			$parts = self::parts( (string) $block );

			if ( null === $parts ) {
				continue;
			}

			if ( '' === $parts['msgid'] ) {
				$top     = trim( (string) $block );
				$headers = self::headers( $parts['forms'][0] ?? '' );
				continue;
			}

			$entries[ self::key( $parts['msgid'], $parts['msgctxt'] ) ] = $parts;
		}

		return array(
			'top'     => $top,
			'headers' => $headers,
			'entries' => $entries,
		);
	}

	/**
	 * A file, written.
	 *
	 * @since 1.0.0
	 *
	 * @param string       $top     The first entry, as read() gave it.
	 * @param array<array> $entries The entries, as read() gives them.
	 * @param int          $forms   How many forms a plural with none yet is given to fill in.
	 *
	 * @return string
	 */
	public static function render( string $top, array $entries, int $forms = 2 ): string {
		$text = $top . "\n";

		foreach ( $entries as $entry ) {
			$text .= "\n" . implode( '', array_map( static fn( string $note ): string => $note . "\n", $entry['notes'] ) );

			if ( null !== $entry['msgctxt'] ) {
				$text .= 'msgctxt ' . self::quote( $entry['msgctxt'] ) . "\n";
			}

			$text .= 'msgid ' . self::quote( $entry['msgid'] ) . "\n";

			if ( null === $entry['plural'] ) {
				$text .= 'msgstr ' . self::quote( $entry['forms'][0] ?? '' ) . "\n";
				continue;
			}

			$text .= 'msgid_plural ' . self::quote( $entry['plural'] ) . "\n";

			foreach ( array() !== $entry['forms'] ? $entry['forms'] : array_fill( 0, $forms, '' ) as $i => $form ) {
				$text .= "msgstr[{$i}] " . self::quote( $form ) . "\n";
			}
		}

		return $text;
	}

	/**
	 * What a string is kept under: its words, after its context if it has one.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $msgid   The words.
	 * @param string|null $msgctxt The context.
	 *
	 * @return string
	 */
	public static function key( string $msgid, ?string $msgctxt ): string {
		return null === $msgctxt ? $msgid : $msgctxt . "\4" . $msgid;
	}

	/**
	 * One entry of a file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $block Its lines.
	 *
	 * @return array{notes: list<string>, msgid: string, plural: string|null, msgctxt: string|null, forms: list<string>}|null Null for one with no string, or marked fuzzy.
	 */
	private static function parts( string $block ): ?array {
		$found = array();
		$notes = array();
		$part  = '';

		foreach ( explode( "\n", $block ) as $line ) {
			$line = trim( $line );

			if ( str_starts_with( $line, '#,' ) && str_contains( $line, 'fuzzy' ) ) {
				return null;
			}

			if ( str_starts_with( $line, '#' ) ) {
				$notes[] = $line;
			} elseif ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+"(.*)"$/', $line, $m ) ) {
				$part           = $m[1];
				$found[ $part ] = self::unquote( $m[2] );
			} elseif ( '' !== $part && preg_match( '/^"(.*)"$/', $line, $m ) ) {
				$found[ $part ] .= self::unquote( $m[1] );
			}
		}

		if ( ! isset( $found['msgid'] ) ) {
			return null;
		}

		$forms = array();

		foreach ( $found as $name => $value ) {
			if ( str_starts_with( $name, 'msgstr' ) ) {
				$forms[] = $value;
			}
		}

		return array(
			'notes'   => $notes,
			'msgid'   => $found['msgid'],
			'plural'  => $found['msgid_plural'] ?? null,
			'msgctxt' => $found['msgctxt'] ?? null,
			'forms'   => $forms,
		);
	}

	/**
	 * The headers, from the first entry's words.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text The words.
	 *
	 * @return array<string, string>
	 */
	private static function headers( string $text ): array {
		$headers = array();

		foreach ( explode( "\n", $text ) as $line ) {
			if ( str_contains( $line, ':' ) ) {
				[ $name, $value ] = explode( ':', $line, 2 );

				$headers[ strtolower( trim( $name ) ) ] = trim( $value );
			}
		}

		return $headers;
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
	public static function quote( string $value ): string {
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

	/**
	 * A quoted string's own characters.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value What is between the quotes.
	 *
	 * @return string
	 */
	private static function unquote( string $value ): string {
		return strtr(
			$value,
			array(
				'\\\\' => '\\',
				'\\"'  => '"',
				'\\n'  => "\n",
				'\\t'  => "\t",
				'\\r'  => "\r",
			)
		);
	}
}
