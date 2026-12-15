<?php
/**
 * Loader\Trim: Composer's generated loader, fit to ship.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\Loader;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCommerce\Build\Loader\Trim;
use SugarCommerce\Build\Tests\Workspace;

/**
 * Class TrimTest
 */
final class TrimTest extends TestCase {

	use Workspace;

	/**
	 * A libraries folder as Composer writes it (cut down to what matters).
	 *
	 * @return string
	 */
	private function libraries(): string {
		return $this->workspace(
			array(
				'autoload.php'                    => "<?php\n\nif (PHP_VERSION_ID < 50600) {\n    echo 'old';\n}\n\nrequire_once __DIR__ . '/composer/autoload_real.php';\n\nreturn ComposerAutoloaderInitabc123::getLoader();\n",
				'composer/autoload_real.php'      => "<?php\n\nclass ComposerAutoloaderInitabc123\n{\n    public static function getLoader()\n    {\n        require __DIR__ . '/platform_check.php';\n        return 1;\n    }\n}\n",
				'composer/platform_check.php'     => "<?php\n\necho 'too old';\n",
				'composer/autoload_classmap.php'  => "<?php\n\nreturn array(\n    'Composer\\\\InstalledVersions' => \$vendorDir . '/composer/InstalledVersions.php',\n    'A\\\\B' => \$baseDir . '/a/B.php',\n);\n",
				'composer/autoload_static.php'    => "<?php\n\nnamespace Composer\\Autoload;\n\nclass ComposerStaticInitabc123\n{\n    public static \$classMap = array (\n        'Composer\\\\InstalledVersions' => __DIR__ . '/InstalledVersions.php',\n        'A\\\\B' => __DIR__ . '/..' . '/a/B.php',\n    );\n}\n",
				'composer/ClassLoader.php'        => "<?php\n\nnamespace Composer\\Autoload;\n\nclass ClassLoader {}\n",
				'composer/InstalledVersions.php'  => "<?php\n\nnamespace Composer;\n\nclass InstalledVersions {}\n",
				'composer/installed.php'          => "<?php return array();\n",
				'composer/autoload_psr4.php'      => "<?php\n\n// autoload_psr4.php\n\$vendorDir = dirname(__DIR__);\n\nreturn array();\n",
			),
			'libraries'
		);
	}

	public function test_trims_and_guards_the_loader(): void {
		$dir = $this->libraries();

		Trim::apply( $dir, 'My\\Plugin' );

		foreach ( array( 'InstalledVersions.php', 'installed.php', 'platform_check.php' ) as $gone ) {
			$this->assertFileDoesNotExist( $dir . '/composer/' . $gone );
		}

		$this->assertSame( Trim::autoload( 'ComposerAutoloaderInitabc123', 'My\\Plugin' ), file_get_contents( $dir . '/autoload.php' ) );
		$this->assertStringNotContainsString( 'InstalledVersions', (string) file_get_contents( $dir . '/composer/autoload_classmap.php' ) );
		$this->assertStringNotContainsString( 'InstalledVersions', (string) file_get_contents( $dir . '/composer/autoload_static.php' ) );
		$this->assertStringContainsString( "'A\\\\B'", (string) file_get_contents( $dir . '/composer/autoload_static.php' ) );
		$this->assertStringNotContainsString( 'platform_check', (string) file_get_contents( $dir . '/composer/autoload_real.php' ) );

		foreach ( array( 'composer/autoload_real.php', 'composer/autoload_classmap.php', 'composer/autoload_psr4.php' ) as $guarded ) {
			$this->assertStringStartsWith( "<?php\n\n" . Trim::GUARD . "\n\n", (string) file_get_contents( $dir . '/' . $guarded ), $guarded );
		}

		// Namespaced: nothing may come before the namespace line.
		foreach ( array( 'composer/autoload_static.php', 'composer/ClassLoader.php' ) as $namespaced ) {
			$this->assertStringNotContainsString( 'ABSPATH', (string) file_get_contents( $dir . '/' . $namespaced ), $namespaced );
		}
	}

	public function test_a_second_run_changes_nothing(): void {
		$dir = $this->libraries();

		Trim::apply( $dir, 'My\\Plugin' );
		$before = (string) file_get_contents( $dir . '/composer/autoload_real.php' );

		Trim::apply( $dir, 'My\\Plugin' );

		$this->assertSame( $before, file_get_contents( $dir . '/composer/autoload_real.php' ) );
		$this->assertSame( 1, substr_count( $before, 'ABSPATH' ) );
	}

	public function test_refuses_a_folder_without_a_composer_loader(): void {
		$this->expectException( RuntimeException::class );

		Trim::apply( $this->workspace( array( 'readme.txt' => 'x' ), 'libraries' ), 'My\\Plugin' );
	}
}
