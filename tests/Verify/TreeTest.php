<?php
/**
 * Whether a built working tree can load.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\Verify;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\Verify\Tree;

/**
 * A class missing from the classmap is unloadable, and nothing says so.
 */
final class TreeTest extends TestCase {

	use Workspace;

	/**
	 * A loader that resolves the names it is given and no others.
	 *
	 * @param list<string> $known The names it resolves.
	 *
	 * @return object
	 */
	private function loader( array $known ): object {
		return new class( $known ) {

			/**
			 * @param list<string> $known The names it resolves.
			 */
			public function __construct( private array $known ) {
			}

			/**
			 * As Composer's ClassLoader answers.
			 *
			 * @param string $name A class name.
			 *
			 * @return string|false
			 */
			public function findFile( string $name ): string|false {
				return in_array( $name, $this->known, true ) ? '/somewhere.php' : false;
			}
		};
	}

	public function test_every_declared_type_is_found(): void {
		$dir = $this->workspace(
			array(
				'pkg/a/src/Thing.php'      => "<?php\nnamespace Mine\\Lib\\A;\n\nfinal class Thing {\n\tpublic function make() {\n\t\treturn new class {};\n\t}\n}\n",
				'pkg/a/src/Kinds.php'      => "<?php\nnamespace Mine\\Lib\\A;\n\ninterface Kind {}\nabstract class Base {}\ntrait Shared {}\nenum Size {}\nfinal readonly class Value {}\n",
				'pkg/a/src/global.php'     => "<?php\nclass Mine_Global {}\n\$name = Thing::class;\n",
				'pkg/a/README.md'          => 'class NotCode {}',
				'composer/ClassLoader.php' => "<?php\nnamespace Composer\\Autoload;\n\nclass ClassLoader {}\n",
				'pkg/a/tests/ThingTest.php' => "<?php\nnamespace Mine\\Lib\\A\\Tests;\n\nclass ThingTest {}\n",
			)
		);

		$tests = array();
		$types = Tree::types( $dir, $tests );

		ksort( $types );

		$this->assertSame(
			array( 'Mine\\Lib\\A\\Base', 'Mine\\Lib\\A\\Kind', 'Mine\\Lib\\A\\Shared', 'Mine\\Lib\\A\\Size', 'Mine\\Lib\\A\\Thing', 'Mine\\Lib\\A\\Value', 'Mine_Global' ),
			array_keys( $types )
		);
		$this->assertSame( array( $dir . '/pkg/a/tests/ThingTest.php' ), $tests );
	}

	public function test_a_type_the_loader_cannot_resolve_is_missing(): void {
		$vendor = $this->workspace(
			array(
				'pkg/a/src/Signer.php' => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Signer {}\n",
				'pkg/a/src/SIgned.php' => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Signed {}\n",
			),
			'vendor-prefixed'
		);

		$types   = Tree::types( $vendor );
		$missing = Tree::unresolved( $types, $this->loader( array( 'Mine\\Lib\\A\\Signer' ) ), $vendor );

		$this->assertSame( array( 'Mine\\Lib\\A\\Signed' => $vendor . '/pkg/a/src/SIgned.php' ), $missing );
		$this->assertCount( 2, $types, 'A type that should resolve stays counted.' );
	}

	public function test_a_file_its_own_package_requires_is_not_missing(): void {
		$vendor = $this->workspace(
			array(
				'pkg/a/src/Export.php'       => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Export {\n\tpublic function load() {\n\t\trequire_once __DIR__ . '/Processor.php';\n\t\trequire_once( __DIR__ . \"/Batch/Runner.php\" );\n\t}\n}\n",
				'pkg/a/src/Processor.php'    => "<?php\nclass Mine_Processor {}\n",
				'pkg/a/src/Batch/Runner.php' => "<?php\nclass Mine_Runner {}\n",
				'pkg/a/src/Orphan.php'       => "<?php\nclass Mine_Orphan {}\n",
				'pkg/b/src/Processor.php'    => "<?php\nclass Other_Processor {}\n",
			),
			'vendor-prefixed'
		);

		$types   = Tree::types( $vendor );
		$missing = Tree::unresolved( $types, $this->loader( array( 'Mine\\Lib\\A\\Export' ) ), $vendor );

		ksort( $missing );

		$this->assertSame(
			array( 'Mine_Orphan', 'Other_Processor' ),
			array_keys( $missing ),
			'Required beside it or in a folder below; never a file of the same name in another package.'
		);
		$this->assertArrayNotHasKey( 'Mine_Processor', $types );
		$this->assertArrayNotHasKey( 'Mine_Runner', $types );
	}

	public function test_an_entry_file_requiring_what_is_not_there(): void {
		$root = $this->workspace(
			array(
				'my-plugin.php'       => "<?php\nrequire_once __DIR__ . '/vendor-prefixed/autoload.php';\nrequire __DIR__ . '/src/class-plugin.php';\nrequire_once __DIR__ . '/src/class-gone.php';\n",
				'uninstall.php'       => "<?php\n// Nothing required.\n",
				'src/class-plugin.php' => "<?php\n",
				'src/inner.php'       => "<?php\nrequire __DIR__ . '/not-checked.php';\n",
			),
			'my-plugin'
		);

		$this->assertSame(
			array(
				'my-plugin.php requires vendor-prefixed/autoload.php',
				'my-plugin.php requires src/class-gone.php',
			),
			Tree::missing_requires( $root )
		);
	}

	public function test_a_path_built_on_the_plugins_folder_constant_counts(): void {
		$root = $this->workspace(
			array(
				'my-plugin.php'          => "<?php\ndefine( 'MY_DIR', plugin_dir_path( __FILE__ ) );\ndefine( 'MY_URL', plugin_dir_url( __FILE__ ) );\nrequire_once MY_DIR . 'src/Autoloader.php';\n\$files = array(\n\tMY_DIR . 'libraries/scheduler/scheduler.php',\n\tMY_DIR . 'vendor/scheduler/scheduler.php',\n);\nwp_enqueue_style( 'x', MY_URL . 'assets/gone.css' );\n",
				'src/Autoloader.php'     => "<?php\n",
			),
			'my-plugin'
		);

		$this->assertSame(
			array( 'my-plugin.php requires libraries/scheduler/scheduler.php' ),
			Tree::missing_requires( $root ),
			'The development fallback under vendor/ and a URL constant are not asked for.'
		);
	}

	public function test_packages_shipping_tests_are_named_once(): void {
		$this->assertSame(
			array( 'sugarcommerce/s3', 'sugarcommerce/edd' ),
			Tree::packages_shipping_tests(
				array(
					'/site/plugin/libraries/sugarcommerce/s3/tests/ATest.php',
					'/site/plugin/libraries/sugarcommerce/s3/tests/BTest.php',
					'/site/plugin/libraries/sugarcommerce/edd/tests/CTest.php',
				),
				'/site/plugin/libraries/'
			)
		);
	}

	public function test_a_package_is_named_from_the_target_not_from_a_folder_inside_it(): void {
		$this->assertSame(
			array( 'sugarcommerce/s3' ),
			Tree::packages_shipping_tests(
				array( '/site/libraries/my-plugin/libraries/sugarcommerce/s3/tests/ATest.php' ),
				'/site/libraries/my-plugin/libraries'
			),
			'The site folder being called libraries too changes nothing.'
		);
	}

	public function test_a_package_that_loads_its_own_classes_is_not_expected_to_resolve(): void {
		$vendor = $this->workspace(
			array(
				'composer/installed.json'                 => (string) json_encode(
					array(
						'packages' => array(
							array(
								'name' => 'woo/scheduler',
								'autoload' => null,
							),
							array(
								'name' => 'freemius/wordpress-sdk',
								'autoload' => array( 'files' => array( 'start.php' ) ),
							),
							array(
								'name' => 'mine/a',
								'autoload' => array( 'psr-4' => array( 'Mine\\Lib\\A\\' => 'src/' ) ),
							),
						),
					)
				),
				'woo/scheduler/classes/ActionScheduler.php' => "<?php\nclass ActionScheduler {}\n",
				'freemius/wordpress-sdk/includes/class-freemius.php' => "<?php\nclass Freemius {}\n",
				'mine/a/src/Lost.php'                     => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Lost {}\n",
			),
			'vendor-prefixed'
		);

		$this->assertSame( array( $vendor . '/woo/scheduler', $vendor . '/freemius/wordpress-sdk' ), Tree::self_loading( $vendor ) );

		$types = Tree::types( $vendor );

		$this->assertSame( array( 'Mine\\Lib\\A\\Lost' ), array_keys( Tree::unresolved( $types, $this->loader( array() ), $vendor ) ), 'A PSR-4 package that does not resolve is still missing.' );
		$this->assertSame( array( 'Mine\\Lib\\A\\Lost' ), array_keys( $types ) );
	}

	public function test_a_type_sharing_a_file_with_one_that_resolves_loads_with_it(): void {
		$vendor = $this->workspace(
			array(
				'pay/lib/Reason.php' => "<?php\nnamespace Mine\\Lib\\Pay;\n\nclass ReasonRequest {}\n\nclass Reason {}\n",
				'pay/lib/Alone.php'  => "<?php\nnamespace Mine\\Lib\\Pay;\n\nclass Alone {}\n\nclass Lonely {}\n",
			),
			'vendor-prefixed'
		);

		$types     = Tree::types( $vendor );
		$reachable = array();
		$missing   = Tree::unresolved( $types, $this->loader( array( 'Mine\\Lib\\Pay\\Reason' ) ), $vendor, $reachable );

		ksort( $missing );

		$this->assertSame( array( 'Mine\\Lib\\Pay\\ReasonRequest' ), array_keys( $reachable ) );
		$this->assertSame( array( 'Mine\\Lib\\Pay\\Alone', 'Mine\\Lib\\Pay\\Lonely' ), array_keys( $missing ), 'Two that do not resolve do not vouch for each other.' );
	}

	public function test_a_package_strauss_was_told_to_copy_and_did_not_is_named(): void {
		$root = $this->workspace(
			array(
				'composer.json'                => '{"extra":{"strauss":{"packages":["mine/a","woo/scheduler"]}}}',
				'libraries/mine/a/src/Thing.php' => "<?php\n",
			),
			'my-plugin'
		);

		$this->assertSame( array( 'woo/scheduler' ), Tree::absent_packages( $root, $root . '/libraries' ) );
		$this->assertSame( array(), Tree::absent_packages( $root . '/nowhere', $root . '/libraries' ) );
	}
}
