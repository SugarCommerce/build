<?php
/**
 * The translations a plugin ships.
 *
 * @package   SugarCommerce\Build
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\TextDomain;

/**
 * Checks a folder of `{domain}-{locale}.po` files against the `.pot` beside
 * them, and writes each as the `.l10n.php` WordPress reads.
 *
 * What it looks for is what breaks a page rather than what reads badly: a
 * string left out, a placeholder lost or made up (a `%s` too many is a
 * fatal), a tag not closed, and a language given the wrong number of
 * plurals.
 *
 * @since 1.0.0
 */
final class Languages {

	/**
	 * What is wrong with a folder's translations.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $dir    The folder.
	 *
	 * @return list<string> A line for each fault; empty when all is well.
	 * @throws \RuntimeException When a file cannot be read.
	 */
	public static function problems( string $domain, string $dir ): array {
		$wanted   = Po::read( self::template( $domain, $dir ) )['entries'];
		$problems = array();

		foreach ( self::files( $domain, $dir ) as $locale => $file ) {
			$po    = Po::read( $file );
			$forms = self::plurals( $po['headers']['plural-forms'] ?? '' );

			if ( 0 === $forms ) {
				$problems[] = "{$locale}: no Plural-Forms header";
			}

			foreach ( array_diff_key( $po['entries'], $wanted ) as $entry ) {
				$problems[] = "{$locale}: not in the template any more: \"{$entry['msgid']}\"";
			}

			foreach ( $wanted as $key => $entry ) {
				foreach ( self::faults( $entry, $po['entries'][ $key ]['forms'] ?? array(), null === $entry['plural'] ? 1 : $forms ) as $fault ) {
					$problems[] = "{$locale}: {$fault}: \"{$entry['msgid']}\"";
				}
			}

			if ( self::compiled( $domain, $locale, $po ) !== self::kept( self::target( $file ) ) ) {
				$problems[] = "{$locale}: " . basename( self::target( $file ) ) . ' is out of date';
			}
		}

		return $problems;
	}

	/**
	 * Write every language's `.l10n.php`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $dir    The folder.
	 *
	 * @return list<string> The languages written.
	 * @throws \RuntimeException When a file cannot be read or written.
	 */
	public static function build( string $domain, string $dir ): array {
		$files = self::files( $domain, $dir );

		foreach ( $files as $locale => $file ) {
			$out = self::target( $file );

			if ( false === file_put_contents( $out, self::compiled( $domain, $locale, Po::read( $file ) ) ) ) {
				throw new \RuntimeException( "languages: could not write {$out}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
			}
		}

		return array_keys( $files );
	}

	/**
	 * Put strings in the template and in every language at once, or take
	 * them out, and write the languages again.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $domain  The text domain.
	 * @param string      $dir     The folder.
	 * @param array<mixed> $strings Each a `msgid`, with `msgid_plural`, `msgctxt` and `notes` (comment lines, `#. …` or `#: …`) where it has them, and `in`: what it is by locale, a string or a list of forms. One already there keeps what is not given. With `remove` true it goes from every file.
	 *
	 * @return int How many were put in, changed or taken out.
	 * @throws \RuntimeException When a file cannot be read or written, or a string is no string.
	 */
	public static function put( string $domain, string $dir, array $strings ): int {
		$files = array( '' => self::template( $domain, $dir ) ) + self::files( $domain, $dir );

		foreach ( $files as $locale => $file ) {
			$po      = Po::read( $file );
			$entries = $po['entries'];

			foreach ( $strings as $string ) {
				if ( ! is_array( $string ) || ! is_string( $string['msgid'] ?? null ) || '' === $string['msgid'] ) {
					throw new \RuntimeException( 'languages: a string needs its msgid' );
				}

				$key = Po::key( $string['msgid'], $string['msgctxt'] ?? null );

				if ( ! empty( $string['remove'] ) ) {
					unset( $entries[ $key ] );
					continue;
				}

				$given = '' === $locale ? array() : (array) ( $string['in'][ $locale ] ?? array() );
				$old   = $entries[ $key ] ?? array();

				$entries[ $key ] = array(
					'notes'   => array_values( $string['notes'] ?? $old['notes'] ?? array() ),
					'msgid'   => $string['msgid'],
					'plural'  => $string['msgid_plural'] ?? $old['plural'] ?? null,
					'msgctxt' => $string['msgctxt'] ?? null,
					'forms'   => array() !== $given ? array_values( $given ) : ( $old['forms'] ?? array() ),
				);
			}

			$forms = '' === $locale ? 2 : self::plurals( $po['headers']['plural-forms'] ?? '' );

			if ( false === file_put_contents( $file, Po::render( $po['top'], $entries, $forms ) ) ) {
				throw new \RuntimeException( "languages: could not write {$file}" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A command-line tool's message, never a page's.
			}
		}

		self::build( $domain, $dir );

		return count( $strings );
	}

	/**
	 * The template the translations are of.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $dir    The folder.
	 *
	 * @return string
	 */
	public static function template( string $domain, string $dir ): string {
		return rtrim( $dir, '/' ) . "/{$domain}.pot";
	}

	/**
	 * The folder's translations.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $dir    The folder.
	 *
	 * @return array<string, string> The files, by locale.
	 */
	public static function files( string $domain, string $dir ): array {
		$files = array();

		foreach ( (array) glob( rtrim( $dir, '/' ) . "/{$domain}-*.po" ) as $file ) {
			$files[ substr( basename( (string) $file, '.po' ), strlen( $domain ) + 1 ) ] = (string) $file;
		}

		return $files;
	}

	/**
	 * What is wrong with one string's translation.
	 *
	 * @since 1.0.0
	 *
	 * @param array{msgid: string, plural: string|null, msgctxt: string|null, forms: list<string>} $entry  The string.
	 * @param list<string>                                                                         $forms  What it is in the language.
	 * @param int                                                                                  $expect How many forms it needs.
	 *
	 * @return list<string>
	 */
	private static function faults( array $entry, array $forms, int $expect ): array {
		if ( array() === $forms || in_array( '', $forms, true ) ) {
			return array( 'not translated' );
		}

		if ( count( $forms ) !== $expect ) {
			return array( count( $forms ) . " forms, not {$expect}" );
		}

		$faults = array();
		$one    = self::pieces( $entry['msgid'] );
		$many   = self::pieces( $entry['plural'] ?? $entry['msgid'] );

		foreach ( $forms as $i => $form ) {
			$has = self::pieces( $form );

			// "One file" may leave the number out where English does; no
			// other form may, which more than one number can come to.
			if ( $has !== $many && ( 0 !== $i || $has !== $one ) ) {
				$faults[] = 'its placeholders or tags differ';
				break;
			}
		}

		if ( trim( $entry['msgid'] ) === $entry['msgid'] && trim( $forms[0] ) !== $forms[0] ) {
			$faults[] = 'a space at its start or end';
		}

		return $faults;
	}

	/**
	 * What a translation has to keep of a string: its placeholders, numbered
	 * as printf() would, its {tags} and its HTML tags' names.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text The string.
	 *
	 * @return list<string> In order, so that two can be compared.
	 */
	private static function pieces( string $text ): array {
		$pieces = array();
		$next   = 0;

		preg_match_all( '/%(?:%|(?:(\d+)\$)?([+-]?(?:0|\'.)?\d*(?:\.\d+)?[a-zA-Z]))|\{[a-z_]+\}|<\/?[a-z][a-z0-9]*/i', $text, $found, PREG_SET_ORDER );

		foreach ( $found as $m ) {
			if ( ! isset( $m[2] ) ) {
				$pieces[] = strtolower( $m[0] );
				continue;
			}

			$pieces[] = '%' . ( '' !== $m[1] ? $m[1] : (string) ++$next ) . '$' . $m[2];
		}

		sort( $pieces );

		return $pieces;
	}

	/**
	 * How many plural forms a header says there are.
	 *
	 * @since 1.0.0
	 *
	 * @param string $header The Plural-Forms header.
	 *
	 * @return int Nought when it does not say.
	 */
	private static function plurals( string $header ): int {
		return preg_match( '/nplurals\s*=\s*(\d+)/', $header, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * A language as WordPress reads it: its forms joined by a null, and only
	 * the strings that have one.
	 *
	 * @since 1.0.0
	 *
	 * @param string $domain The text domain.
	 * @param string $locale The locale.
	 * @param array  $po     Po::read()'s answer.
	 *
	 * @return string
	 */
	private static function compiled( string $domain, string $locale, array $po ): string {
		$lines = '';

		foreach ( $po['entries'] as $key => $entry ) {
			if ( array() !== $entry['forms'] && ! in_array( '', $entry['forms'], true ) ) {
				$lines .= "\t\t" . var_export( (string) $key, true ) . ' => ' . var_export( implode( "\0", $entry['forms'] ), true ) . ",\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The file being written.
			}
		}

		return "<?php\n"
			. "// {$locale}, from {$domain}-{$locale}.po: change that, then run `sugar-build languages build`.\n"
			. "return [\n"
			. "\t'domain'       => '{$domain}',\n"
			. "\t'language'     => '{$locale}',\n"
			. "\t'plural-forms' => " . var_export( $po['headers']['plural-forms'] ?? '', true ) . ",\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The file being written.
			. "\t'messages'     => [\n{$lines}\t],\n];\n";
	}

	/**
	 * Where a language's `.l10n.php` goes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file Its .po.
	 *
	 * @return string
	 */
	private static function target( string $file ): string {
		return substr( $file, 0, -3 ) . '.l10n.php';
	}

	/**
	 * What a file holds now.
	 *
	 * @since 1.0.0
	 *
	 * @param string $file The file.
	 *
	 * @return string Empty for one that is not there.
	 */
	private static function kept( string $file ): string {
		return is_file( $file ) ? (string) file_get_contents( $file ) : '';
	}
}
