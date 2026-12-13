<?php
/**
 * A plugin's .pot.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\TextDomain;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\TextDomain\Pot;

/**
 * The template translators work from.
 */
final class PotTest extends TestCase {

	use Workspace;

	public function test_the_template_holds_the_domains_strings_and_only_those(): void {
		$dir = $this->workspace(
			array(
				'my-plugin.php' => "<?php\n/**\n * Plugin Name: My Plugin\n */\n",
				'src/Screen.php' => implode(
					"\n",
					array(
						'<?php',
						"echo __( 'Save', 'my-plugin' );",
						"echo __( 'Save', 'my-plugin' );",
						"echo _x( 'Save', 'button', 'my-plugin' );",
						'/* translators: %d: how many files */',
						"echo _n( '%d file', '%d files', \$n, 'my-plugin' );",
						"echo __( 'Say \"hi\"\tnow', 'my-plugin' );",
						"echo __( 'Theirs', 'other-plugin' );",
						"echo __( \$text, 'my-plugin' );",
						"echo __( '', 'my-plugin' );",
						"wp_set_script_translations( 'handle', 'my-plugin' );",
						'',
					)
				),
				'assets/app.js'  => "// translators: a file's name\nconst a = __( 'Delete %s', 'my-plugin' ), b = __( 'Theirs', 'other-plugin' );\n",
			),
			'my-plugin'
		);

		$out = $dir . '/languages/my-plugin.pot';
		mkdir( dirname( $out ) );

		$this->assertSame( 5, Pot::write( 'my-plugin', $dir, $out, Pot::plugin_name( $dir, 'my-plugin' ) ) );

		$expected = implode(
			"\n",
			array(
				'# Copyright (C) ' . gmdate( 'Y' ) . ' ArrayPress Limited',
				'# This file is distributed under the same licence as the My Plugin plugin.',
				'msgid ""',
				'msgstr ""',
				'"Project-Id-Version: My Plugin\n"',
				'"MIME-Version: 1.0\n"',
				'"Content-Type: text/plain; charset=UTF-8\n"',
				'"Content-Transfer-Encoding: 8bit\n"',
				'"Language-Team: ArrayPress <support@arraypress.com>\n"',
				'"X-Domain: my-plugin\n"',
				'',
				'#: src/Screen.php:2',
				'#: src/Screen.php:3',
				'msgid "Save"',
				'msgstr ""',
				'',
				'#: src/Screen.php:4',
				'msgctxt "button"',
				'msgid "Save"',
				'msgstr ""',
				'',
				'#. translators: %d: how many files',
				'#: src/Screen.php:6',
				'msgid "%d file"',
				'msgid_plural "%d files"',
				'msgstr[0] ""',
				'msgstr[1] ""',
				'',
				'#: src/Screen.php:7',
				'msgid "Say \"hi\"\tnow"',
				'msgstr ""',
				'',
				"#. translators: a file's name",
				'#: assets/app.js:2',
				'msgid "Delete %s"',
				'msgstr ""',
				'',
			)
		);

		$this->assertSame( $expected, file_get_contents( $out ) );
	}

	/**
	 * A plugin's first template goes into a languages/ folder nobody has
	 * made: it is made. And one that cannot be written is an error, never
	 * "written".
	 */
	public function test_the_folder_is_made_and_a_template_that_cannot_be_written_is_said(): void {
		$dir = $this->workspace(
			array(
				'my-plugin.php'  => "<?php\n/**\n * Plugin Name: My Plugin\n */\n",
				'src/Screen.php' => "<?php\necho __( 'Save', 'my-plugin' );\n",
			),
			'my-plugin'
		);
		$out = dirname( $dir ) . '/made/languages/my-plugin.pot';

		$this->assertDirectoryDoesNotExist( dirname( $out ) );
		$this->assertSame( 1, Pot::write( 'my-plugin', $dir, $out, 'My Plugin' ) );
		$this->assertStringContainsString( 'msgid "Save"', (string) file_get_contents( $out ) );

		// Where a file is in the way of the folder, nothing can be written.
		file_put_contents( dirname( $dir ) . '/blocked', '' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'could not make' );

		@Pot::write( 'my-plugin', $dir, dirname( $dir ) . '/blocked/languages/my-plugin.pot', 'My Plugin' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- mkdir()'s own warning, which the exception replaces.
	}

	public function test_the_name_falls_back_when_there_is_no_header(): void {
		$dir = $this->workspace( array( 'readme.txt' => 'No main file.' ), 'my-plugin' );

		$this->assertSame( 'my-plugin', Pot::plugin_name( $dir, 'my-plugin' ) );
		$this->assertSame( 'my-plugin', Pot::plugin_name( $dir . '/', 'my-plugin' ) );
	}
}
