<?php
/**
 * The translations a plugin ships.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\TextDomain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\TextDomain\Languages;
use SugarCommerce\Build\TextDomain\Po;

/**
 * Whole, safe to print, and compiled as WordPress reads them.
 */
final class LanguagesTest extends TestCase {

	use Workspace;

	/**
	 * A folder with a template of three strings, and German for them.
	 *
	 * @param array<string, string> $change What the German is, where it is not the good one.
	 * @param bool                  $build  Whether to compile it.
	 *
	 * @return string
	 */
	private function folder( array $change = array(), bool $build = true ): string {
		$german = $change + array(
			'head'  => 'Plural-Forms: nplurals=2; plural=(n != 1);\n',
			'hello' => '%2$s, hallo <a>%1$s</a> {shop}',
			'one'   => 'Eine Datei',
			'many'  => '%d Dateien',
			'save'  => 'Sichern',
		);

		$dir = $this->workspace(
			array(
				'shop.pot'      => "msgid \"\"\nmsgstr \"\"\n\nmsgid \"Hello <a>%1\$s</a>, %2\$s {shop}\"\nmsgstr \"\"\n\nmsgid \"One file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\nmsgctxt \"button\"\nmsgid \"Save\"\nmsgstr \"\"\n",
				'shop-de_DE.po' => "msgid \"\"\nmsgstr \"\"\n\"{$german['head']}\"\n\nmsgid \"Hello <a>%1\$s</a>, %2\$s {shop}\"\nmsgstr \"{$german['hello']}\"\n\nmsgid \"One file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"{$german['one']}\"\nmsgstr[1] \"{$german['many']}\"\n\nmsgctxt \"button\"\nmsgid \"Save\"\nmsgstr \"{$german['save']}\"\n",
			)
		);

		if ( $build ) {
			$this->assertSame( array( 'de_DE' ), Languages::build( 'shop', $dir ) );
		}

		return $dir;
	}

	public function test_a_whole_translation_is_well_and_is_what_wordpress_reads(): void {
		$dir = $this->folder();

		$this->assertSame( array(), Languages::problems( 'shop', $dir ) );
		$this->assertSame(
			array(
				'domain'       => 'shop',
				'language'     => 'de_DE',
				'plural-forms' => 'nplurals=2; plural=(n != 1);',
				'messages'     => array(
					'Hello <a>%1$s</a>, %2$s {shop}' => '%2$s, hallo <a>%1$s</a> {shop}',
					'One file'                       => "Eine Datei\0%d Dateien",
					"button\4Save"                   => 'Sichern',
				),
			),
			include $dir . '/shop-de_DE.l10n.php'
		);
	}

	/**
	 * What would break a page, or leave a gap on one.
	 *
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function faults(): array {
		return array(
			'left out'               => array( array( 'save' => '' ), 'de_DE: not translated: "Save"' ),
			'a placeholder lost'     => array( array( 'hello' => 'hallo <a>%1$s</a> {shop}' ), 'de_DE: its placeholders or tags differ' ),
			'a placeholder made up'  => array( array( 'save' => 'Sichern %s' ), 'de_DE: its placeholders or tags differ' ),
			'a merge tag translated' => array( array( 'hello' => '%2$s, hallo <a>%1$s</a> {laden}' ), 'de_DE: its placeholders or tags differ' ),
			'a tag not closed'       => array( array( 'hello' => '%2$s, hallo <a>%1$s {shop}' ), 'de_DE: its placeholders or tags differ' ),
			'the number left out'    => array( array( 'many' => 'Dateien' ), 'de_DE: its placeholders or tags differ' ),
			'a form left out'        => array( array( 'many' => '' ), 'de_DE: not translated: "One file"' ),
			'the wrong plurals'      => array( array( 'head' => 'Plural-Forms: nplurals=3; plural=0;\n' ), 'de_DE: 2 forms, not 3: "One file"' ),
			'no plurals'             => array( array( 'head' => 'Language: de\n' ), 'de_DE: no Plural-Forms header' ),
			'a space made up'        => array( array( 'save' => 'Sichern ' ), 'de_DE: a space at its start or end' ),
		);
	}

	/**
	 * @param array<string, string> $change What is wrong.
	 * @param string                $said   What is said.
	 */
	#[DataProvider( 'faults' )]
	public function test_what_would_break_a_page_is_found( array $change, string $said ): void {
		$this->assertStringContainsString( $said, implode( "\n", Languages::problems( 'shop', $this->folder( $change ) ) ) );
	}

	public function test_one_not_compiled_since_it_changed_is_said(): void {
		$dir = $this->folder( array(), false );

		$this->assertSame( array( 'de_DE: shop-de_DE.l10n.php is out of date' ), Languages::problems( 'shop', $dir ) );
	}

	public function test_a_string_the_template_dropped_is_said(): void {
		$dir = $this->folder();

		file_put_contents( $dir . '/shop.pot', str_replace( 'msgid "Save"', 'msgid "Keep"', (string) file_get_contents( $dir . '/shop.pot' ) ) );

		$this->assertSame(
			array(
				'de_DE: not in the template any more: "Save"',
				'de_DE: not translated: "Keep"',
			),
			Languages::problems( 'shop', $dir )
		);
	}

	public function test_strings_go_into_every_file_at_once(): void {
		$dir = $this->folder();

		file_put_contents( $dir . '/shop-ja.po', "msgid \"\"\nmsgstr \"\"\n\"Plural-Forms: nplurals=1; plural=0;\\n\"\n" );

		$count = Languages::put(
			'shop',
			$dir,
			array(
				array(
					'msgid'        => '%d left',
					'msgid_plural' => '%d are "left"',
					'notes'        => array( '#. translators: %d: how many.', '#: src/Stock.php' ),
					'in'           => array(
						'de_DE' => array( 'Noch %d', 'Noch „%d“' ),
						'ja'    => '残り%d点',
					),
				),
				array(
					'msgid'   => 'Save',
					'msgctxt' => 'button',
					'in'      => array( 'ja' => '保存' ),
				),
				array(
					'msgid'  => 'One file',
					'remove' => true,
				),
			)
		);

		$this->assertSame( 3, $count );
		$this->assertStringEndsWith( "msgctxt \"button\"\nmsgid \"Save\"\nmsgstr \"\"\n\n#. translators: %d: how many.\n#: src/Stock.php\nmsgid \"%d left\"\nmsgid_plural \"%d are \\\"left\\\"\"\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n", (string) file_get_contents( $dir . '/shop.pot' ) );
		$this->assertSame(
			array(
				'Hello <a>%1$s</a>, %2$s {shop}' => '%2$s, hallo <a>%1$s</a> {shop}',
				"button\4Save"                   => 'Sichern',
				'%d left'                        => "Noch %d\0Noch „%d“",
			),
			( include $dir . '/shop-de_DE.l10n.php' )['messages'],
			'What was there is kept, but for what was taken out.'
		);
		$this->assertSame(
			array(
				'%d left'      => '残り%d点',
				"button\4Save" => '保存',
			),
			( include $dir . '/shop-ja.l10n.php' )['messages']
		);
		$this->assertSame( array( 'ja: not translated: "Hello <a>%1$s</a>, %2$s {shop}"' ), Languages::problems( 'shop', $dir ) );
	}

	public function test_a_file_is_read_over_several_lines_without_its_fuzzy_strings(): void {
		$dir = $this->workspace( array( 'a.po' => "msgid \"\"\nmsgstr \"\"\n\"Language: de\\n\"\n\nmsgid \"\"\n\"Say \\\"hi\\\"\\n\"\n\"now\"\nmsgstr \"\"\n\"Sag \"\n\"hallo\"\n\n#, fuzzy\nmsgid \"Old\"\nmsgstr \"Alt\"\n" ) );
		$po  = Po::read( $dir . '/a.po' );

		$this->assertSame( 'de', $po['headers']['language'] );
		$this->assertSame( array( "Say \"hi\"\nnow" ), array_keys( $po['entries'] ) );
		$this->assertSame( array( 'Sag hallo' ), $po['entries']["Say \"hi\"\nnow"]['forms'] );
	}
}
