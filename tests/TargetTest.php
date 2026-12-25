<?php
/**
 * Where Strauss writes a plugin's prefixed packages.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Target;

/**
 * The folder is the plugin's own choice, and Strauss's default when it made none.
 */
final class TargetTest extends TestCase {

	use Workspace;

	public function test_the_plugins_choice_is_read(): void {
		$root = $this->workspace( array( 'composer.json' => '{"extra":{"strauss":{"target_directory":"libraries"}}}' ) );

		$this->assertSame( 'libraries', Target::of( $root ) );
		$this->assertSame( 'libraries', Target::of( $root . '/' ) );
	}

	public function test_slashes_around_the_choice_are_dropped(): void {
		$root = $this->workspace( array( 'composer.json' => '{"extra":{"strauss":{"target_directory":"/libraries/"}}}' ) );

		$this->assertSame( 'libraries', Target::of( $root ) );
	}

	public function test_no_choice_is_strausss_default(): void {
		foreach ( array( '{}', '{"extra":{"strauss":{}}}', '{"extra":{"strauss":{"target_directory":""}}}', '{"extra":{"strauss":{"target_directory":["x"]}}}', 'not json' ) as $json ) {
			$this->assertSame( 'vendor-prefixed', Target::of( $this->workspace( array( 'composer.json' => $json ) ) ), $json );
		}

		$this->assertSame( 'vendor-prefixed', Target::of( $this->workspace( array( 'readme.txt' => '' ) ) ), 'No composer.json at all.' );
	}

	public function test_clean_empties_a_built_target_and_nothing_else(): void {
		$root = $this->workspace(
			array(
				'libraries/autoload.php'                   => '<?php',
				'libraries/composer/autoload_real.php'     => '<?php',
				'libraries/sugarcommerce/support/src/Cast.php' => '<?php',
				'src/Plugin.php'                           => '<?php',
				'vendor/autoload.php'                      => '<?php',
			)
		);

		$this->assertSame( 3, Target::clean( $root, 'libraries' ) );
		$this->assertDirectoryExists( $root . '/libraries' );
		$this->assertSame( array(), array_values( array_diff( (array) scandir( $root . '/libraries' ), array( '.', '..' ) ) ) );
		$this->assertFileExists( $root . '/src/Plugin.php' );
		$this->assertFileExists( $root . '/vendor/autoload.php' );
	}

	public function test_clean_leaves_a_folder_strauss_has_not_built(): void {
		$root = $this->workspace( array( 'libraries/notes.txt' => 'mine' ) );

		$this->assertSame( 0, Target::clean( $root, 'libraries' ) );
		$this->assertSame( 0, Target::clean( $root, 'vendor-prefixed' ) );
		$this->assertFileExists( $root . '/libraries/notes.txt' );
	}

	public function test_clean_refuses_a_folder_that_is_the_plugins_own(): void {
		$root = $this->workspace( array(
			'src/autoload.php' => '<?php',
			'vendor/autoload.php' => '<?php',
		) );

		foreach ( array( '', '.', '/', 'src', 'src/deeper', 'vendor', '../elsewhere', 'libraries/../src' ) as $target ) {
			try {
				Target::clean( $root, $target );
				$this->fail( "'{$target}' was emptied." );
			} catch ( \RuntimeException $refused ) {
				$this->assertStringStartsWith( 'clean: refusing to empty', $refused->getMessage() );
			}
		}

		$this->assertFileExists( $root . '/src/autoload.php' );
		$this->assertFileExists( $root . '/vendor/autoload.php' );
	}

	public function test_the_namespaces_are_the_prefix_and_those_left_unprefixed(): void {
		$root = $this->workspace(
			array( 'composer.json' => '{"extra":{"strauss":{"namespace_prefix":"SugarCart\\\\Lib\\\\","exclude_from_prefix":{"namespaces":["SugarCommerce\\\\"]}}}}' )
		);

		$this->assertSame( array( 'SugarCart\\Lib\\', 'SugarCommerce\\' ), Target::namespaces( $root ) );
		$this->assertSame( array(), Target::namespaces( $this->workspace( array( 'composer.json' => '{}' ) ) ) );
		$this->assertSame( array(), Target::namespaces( $this->workspace( array( 'readme.txt' => '' ) ) ) );
	}

	public function test_the_runtime_is_the_installed_packages_less_development_ones(): void {
		$root = $this->workspace(
			array(
				'composer.json'                => '{"extra":{"strauss":{"exclude_from_copy":{"file_patterns":["^mine/a/src/Left/"]}}}}',
				'vendor/composer/installed.json' => json_encode(
					array(
						'packages'          => array(
							array(
								'name' => 'mine/a',
								'autoload' => array( 'psr-4' => array( 'Mine\\A\\' => 'src/' ) ),
							),
							array(
								'name' => 'mine/b',
								'autoload' => array(
									'psr-4' => array(
										'Mine\\B\\' => 'src/',
										'Mine\\Shared\\' => 'shared/',
									),
								),
							),
							array(
								'name' => 'mine/gone',
								'autoload' => array( 'psr-4' => array( 'Mine\\Gone\\' => 'src/' ) ),
							),
							array(
								'name' => 'phpunit/phpunit',
								'autoload' => array( 'classmap' => array( 'src/' ) ),
							),
						),
						'dev-package-names' => array( 'phpunit/phpunit' ),
					)
				),
				'vendor/mine/a/src/A.php'      => '<?php',
				'vendor/mine/b/src/B.php'      => '<?php',
				'vendor/phpunit/phpunit/x.php' => '<?php',
			)
		);

		$this->assertSame(
			array(
				'dirs'       => array( $root . '/vendor/mine/a', $root . '/vendor/mine/b' ),
				'namespaces' => array( 'Mine\\A\\', 'Mine\\B\\', 'Mine\\Shared\\' ),
				'skip'       => array( '^mine/a/src/Left/' ),
			),
			Target::runtime( $root )
		);
		$this->assertSame( array(), Target::runtime( $this->workspace( array( 'readme.txt' => '' ) ) )['dirs'] );
	}
}
