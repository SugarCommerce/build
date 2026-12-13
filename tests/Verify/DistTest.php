<?php
/**
 * What must not be in a plugin's zip.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\Verify;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\Verify\Dist;

/**
 * The copy a customer gets.
 */
final class DistTest extends TestCase {

	use Workspace;

	/**
	 * A shippable plugin's files.
	 *
	 * @return array<string, string>
	 */
	private function shippable(): array {
		return array(
			'my-plugin.php'                        => "<?php\n/**\n * Plugin Name: My Plugin\n */\n",
			'src/Plugin.php'                       => "<?php\nnamespace Mine;\n\nuse Mine\\Lib\\S3\\Address;\n\necho __( 'Mine', 'my-plugin' );\n",
			'vendor-prefixed/autoload.php'         => "<?php\n",
			'vendor-prefixed/sugarcommerce/s3/src/Address.php' => "<?php\nnamespace Mine\\Lib\\S3;\n\n// Was SugarCommerce\\S3\\Address before the build.\nfinal class Address {}\n",
		);
	}

	public function test_a_clean_zip_has_no_failures(): void {
		$dist = $this->workspace( $this->shippable(), 'my-plugin' );

		$this->assertTrue( Dist::is_plugin( $dist ) );
		$this->assertTrue( Dist::is_plugin( $dist . '/' ) );
		$this->assertSame( array(), Dist::failures( $dist ) );
	}

	public function test_a_folder_without_its_main_file_is_not_a_plugin(): void {
		$this->assertFalse( Dist::is_plugin( $this->workspace( $this->shippable(), 'another-name' ) ) );
	}

	public function test_a_development_file_is_a_failure(): void {
		$dist = $this->workspace(
			$this->shippable() + array(
				'composer.json'      => '{}',
				'tests/SomeTest.php' => "<?php\n",
				'CLAUDE.md'          => '# Notes',
			),
			'my-plugin'
		);

		$this->assertSame(
			array(
				'a development file shipped: tests',
				'a development file shipped: composer.json',
				'a development file shipped: CLAUDE.md',
			),
			Dist::failures( $dist )
		);
	}

	public function test_a_development_name_the_plugin_ships_on_purpose_is_not_a_failure(): void {
		$dist = $this->workspace(
			$this->shippable() + array(
				'build/blocks/card/block.json' => '{}',
				'tests/SomeTest.php'           => "<?php\n",
			),
			'my-plugin'
		);

		$this->assertSame(
			array( 'a development file shipped: build', 'a development file shipped: tests' ),
			Dist::failures( $dist ),
			'Unnamed, build/ is a development file.'
		);
		$this->assertSame(
			array( 'a development file shipped: tests' ),
			Dist::failures( $dist, 'vendor-prefixed', array( 'build/' ) ),
			'Named, it ships; nothing else is excused with it.'
		);
	}

	/**
	 * WordPress.org refuses a zip for one dotfile, and the one that got
	 * through was three folders down in a bundled library.
	 */
	public function test_a_hidden_file_anywhere_is_a_failure(): void {
		$dist = $this->workspace(
			$this->shippable() + array(
				'.editorconfig'              => "root = true\n",
				'.cache/deep/down/file.txt'  => 'x',
				'.cache/another.txt'         => 'x',
				'.cache/.inner'              => 'x',
				'assets/css/not.hidden.css'  => 'a{}',
				'vendor-prefixed/sugarcommerce/flyouts/test-results/.last-run.json' => '{}',
			),
			'my-plugin'
		);

		$this->assertSame(
			array(
				'.cache',
				'.editorconfig',
				'vendor-prefixed/sugarcommerce/flyouts/test-results/.last-run.json',
			),
			Dist::hidden( $dist ),
			'Each once, a folder for everything in it; a dot inside a name hides nothing.'
		);

		$this->assertSame(
			array(
				'a hidden file shipped: .cache',
				'a hidden file shipped: .editorconfig',
				'a hidden file shipped: vendor-prefixed/sugarcommerce/flyouts/test-results/.last-run.json',
			),
			Dist::failures( $dist )
		);

		$this->assertSame(
			array( 'a hidden file shipped: .cache', 'a hidden file shipped: vendor-prefixed/sugarcommerce/flyouts/test-results/.last-run.json' ),
			Dist::failures( $dist, 'vendor-prefixed', array( '.editorconfig' ) ),
			'One shipped on purpose is named, and excuses no other.'
		);
	}

	public function test_a_repository_s_own_folders_are_named_once_as_what_they_are(): void {
		$dist = $this->workspace( $this->shippable() + array( '.github/workflows/ci.yml' => 'on: push' ), 'my-plugin' );

		$this->assertSame( array( 'a development file shipped: .github' ), Dist::failures( $dist ) );
	}

	public function test_a_missing_autoloader_is_a_failure(): void {
		$files = $this->shippable();
		unset( $files['vendor-prefixed/autoload.php'] );

		$this->assertSame( array( 'vendor-prefixed/autoload.php is missing' ), Dist::failures( $this->workspace( $files, 'my-plugin' ) ) );
	}

	public function test_a_library_text_domain_left_is_a_failure(): void {
		$dist = $this->workspace(
			$this->shippable() + array(
				'vendor-prefixed/sugarcommerce/s3/src/Words.php' => "<?php\nnamespace Mine\\Lib\\S3;\n\necho __( 'Theirs', 'sugarcommerce' );\n",
				'vendor-prefixed/sugarcommerce/s3/assets/app.js' => "__( 'Theirs', 'sugarcommerce' );",
			),
			'my-plugin'
		);

		$this->assertSame(
			array(
				'a library text domain is left in vendor-prefixed/sugarcommerce/s3/src/Words.php:4',
				'a library text domain is left in vendor-prefixed/sugarcommerce/s3/assets/app.js:1',
			),
			Dist::failures( $dist )
		);
	}

	public function test_a_name_strauss_did_not_rename_is_a_failure(): void {
		$dist = $this->workspace(
			$this->shippable() + array(
				'src/Import.php'   => "<?php\nnamespace Mine;\n\nuse SugarCommerce\\Money\\Amount;\n",
				'src/Inline.php'   => "<?php\nnamespace Mine;\n\n\$a = new \\SugarCommerce\\Money\\Amount();\n",
				'src/Quoted.php'   => "<?php\nnamespace Mine;\n\n\$a = 'SugarCommerce\\\\Money\\\\Amount';\n\$b = \"SugarCommerce\\\\Money\\\\{\$c}\";\n\$d = '\\\\SugarCommerce\\\\Money';\n",
				'src/Harmless.php' => "<?php\nnamespace Mine;\n\n// SugarCommerce\\Money\\Amount in a comment.\n\$a = 'NotSugarCommerce\\\\Money';\n\$b = 'Mine\\\\Lib\\\\SugarCommerce\\\\Money';\n\$c = new \\Mine\\Lib\\SugarCommerce\\Money();\n",
				'vendor-prefixed/freemius/sdk/start.php' => "<?php\n\$a = 'SugarCommerce\\\\Anything';\n",
			),
			'my-plugin'
		);

		$this->assertSame(
			array(
				'an unprefixed SugarCommerce\\ name is left in src/Import.php:4 SugarCommerce\\Money\\Amount',
				'an unprefixed SugarCommerce\\ name is left in src/Inline.php:4 \\SugarCommerce\\Money\\Amount',
				"an unprefixed SugarCommerce\\ name is left in src/Quoted.php:4 'SugarCommerce\\\\Money\\\\Amount'",
				'an unprefixed SugarCommerce\\ name is left in src/Quoted.php:5 SugarCommerce\\\\Money\\\\',
				"an unprefixed SugarCommerce\\ name is left in src/Quoted.php:6 '\\\\SugarCommerce\\\\Money'",
			),
			Dist::failures( $dist )
		);
	}
}
