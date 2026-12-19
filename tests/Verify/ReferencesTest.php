<?php
/**
 * Whether the names code refers to are there.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\Verify;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\Verify\References;

/**
 * A class that moved, or a package left off the Strauss list, leaves code
 * naming something nothing declares.
 */
final class ReferencesTest extends TestCase {

	use Workspace;

	/**
	 * The names a piece of code refers to, without their lines.
	 *
	 * @param string $code PHP, opening tag included.
	 *
	 * @return list<string>
	 */
	private function names( string $code ): array {
		return array_map( static fn( array $found ): string => $found[0], References::names( $code ) );
	}

	public function test_imports_are_read_in_every_shape(): void {
		$code = <<<'PHP'
<?php
namespace Mine\Plugin;

use Mine\Lib\Text\Strings;
use Mine\Lib\Csv\Csv as Sheet, Mine\Lib\Support\Arr;
use Mine\Lib\Sanitize\{Cast, Input as Clean};
use function Mine\Lib\Helpers\format;
use const Mine\Lib\Helpers\LIMIT;
use Mine\Lib\Group\{Kept, function helper, const VALUE};
PHP;

		$this->assertSame(
			array(
				'Mine\\Lib\\Text\\Strings',
				'Mine\\Lib\\Csv\\Csv',
				'Mine\\Lib\\Support\\Arr',
				'Mine\\Lib\\Sanitize\\Cast',
				'Mine\\Lib\\Sanitize\\Input',
				'Mine\\Lib\\Group\\Kept',
			),
			$this->names( $code )
		);
	}

	public function test_names_resolve_as_php_resolves_them(): void {
		$code = <<<'PHP'
<?php
namespace Mine\Plugin;

use Mine\Lib\Support;
use Mine\Lib\Csv\Csv as Sheet;

final class Thing extends Base implements Shown, \Mine\Lib\Rules\Rule {
	use Helpers, \Mine\Lib\Traits\Kept;

	public function run( $x ) {
		Support\Arr::get( $x );
		\Mine\Lib\Text\Strings::truncate( 'a' );
		Sheet::cell( 'a' );
		new Row();
		new \Mine\Lib\Dates\Calendar();
		namespace\Local::make();
		if ( $x instanceof Model ) {}
		try {} catch ( Failed | \Mine\Lib\Errors\Broken $e ) {}
	}
}
PHP;

		$this->assertSame(
			array(
				'Mine\\Lib\\Support',
				'Mine\\Lib\\Csv\\Csv',
				'Mine\\Plugin\\Base',
				'Mine\\Plugin\\Shown',
				'Mine\\Lib\\Rules\\Rule',
				'Mine\\Plugin\\Helpers',
				'Mine\\Lib\\Traits\\Kept',
				'Mine\\Lib\\Support\\Arr',
				'Mine\\Lib\\Text\\Strings',
				'Mine\\Lib\\Csv\\Csv',
				'Mine\\Plugin\\Row',
				'Mine\\Lib\\Dates\\Calendar',
				'Mine\\Plugin\\Local',
				'Mine\\Plugin\\Model',
				'Mine\\Plugin\\Failed',
				'Mine\\Lib\\Errors\\Broken',
			),
			$this->names( $code )
		);
	}

	public function test_what_is_not_a_class_is_left_alone(): void {
		$code = <<<'PHP'
<?php
namespace Mine\Plugin;

// \Mine\Lib\Gone\InAComment is not code.
/** @see \Mine\Lib\Gone\InADocblock */
final class Thing {
	public const LIMIT = 3;

	public function use( int $id, string $typed ): bool {
		$label = 'Mine\Lib\Gone\InAString';
		$total = \Mine\Lib\Helpers\format( 3 );
		$limit = \Mine\Lib\Helpers\LIMIT;
		$kind  = $this->schema::class;
		$other = $this?->schema::class;
		$fn    = function () use ( $label ) { return $label; };
		self::LIMIT;
		static::make();
		parent::boot();
		$this->use( 1, 'a' );
		self::use( 1, 'a' );
		return strlen( $typed ) > 0;
	}
}
PHP;

		$this->assertSame( array(), $this->names( $code ) );
	}

	public function test_a_braced_namespace_keeps_its_imports_to_itself(): void {
		$code = <<<'PHP'
<?php
namespace Mine\One {
	use Mine\Lib\A\Thing;
	Thing::make();
}
namespace Mine\Two {
	Thing::make();
}
PHP;

		$this->assertSame( array( 'Mine\\Lib\\A\\Thing', 'Mine\\Lib\\A\\Thing', 'Mine\\Two\\Thing' ), $this->names( $code ) );
	}

	public function test_lines_are_where_each_name_is_written(): void {
		$this->assertSame(
			array( array( 'Mine\\Lib\\A\\Thing', 3 ), array( 'Mine\\Lib\\B\\Other', 6 ) ),
			References::names( "<?php\nnamespace Mine\\Plugin;\nuse Mine\\Lib\\A\\Thing;\n\n\nnew \\Mine\\Lib\\B\\Other();\n" )
		);
	}

	public function test_only_names_under_the_roots_that_nothing_declares_are_missing(): void {
		$named = array(
			'/p/src/One.php' => array(
				array( 'Mine\\Lib\\Csv\\Csv', 4 ),
				array( 'Mine\\Lib\\Text\\Csv', 5 ),
				array( 'mine\\lib\\csv\\CSV', 6 ),
				array( 'Mine\\Lib\\Support', 7 ),
				array( 'Mine\\Plugin\\Own', 8 ),
				array( 'WP_Error', 9 ),
			),
			'/p/src/Two.php' => array( array( 'Mine\\Lib\\Text\\Csv', 12 ) ),
		);
		$declared = array(
			'Mine\\Lib\\Csv\\Csv'          => '/p/libraries/csv/src/Csv.php',
			'Mine\\Lib\\Support\\Arr'      => '/p/libraries/support/src/Arr.php',
			'Mine\\Lib\\Text\\Strings'     => '/p/libraries/text/src/Strings.php',
		);

		$this->assertSame(
			array( 'Mine\\Lib\\Text\\Csv' => array( '/p/src/One.php:5', '/p/src/Two.php:12' ) ),
			References::missing( $named, $declared, array( 'Mine\\Lib\\' ) )
		);
	}

	public function test_the_plugins_own_code_is_read_and_its_libraries_and_tests_are_not(): void {
		$root = $this->workspace(
			array(
				'my-plugin.php'             => "<?php\nnew \\Mine\\Lib\\A\\Main();\n",
				'src/Thing.php'             => "<?php\nnew \\Mine\\Lib\\A\\Src();\n",
				'src/libraries/Own.php'     => "<?php\nnew \\Mine\\Lib\\A\\Nested();\n",
				'functions/load.php'        => "<?php\nnew \\Mine\\Lib\\A\\Functions();\n",
				'libraries/a/src/Lib.php'   => "<?php\nnew \\Mine\\Lib\\A\\Library();\n",
				'vendor/a/src/Lib.php'      => "<?php\nnew \\Mine\\Lib\\A\\Vendor();\n",
				'tests/ThingTest.php'       => "<?php\nnew \\Mine\\Lib\\A\\Test();\n",
				'node_modules/x/build.php'  => "<?php\nnew \\Mine\\Lib\\A\\Node();\n",
				'.github/scripts/check.php' => "<?php\nnew \\Mine\\Lib\\A\\Hidden();\n",
			)
		);

		$found = array();

		foreach ( References::plugin( $root, 'libraries' ) as $names ) {
			foreach ( $names as [ $name ] ) {
				$found[] = $name;
			}
		}

		sort( $found );

		$this->assertSame( array( 'Mine\\Lib\\A\\Functions', 'Mine\\Lib\\A\\Main', 'Mine\\Lib\\A\\Nested', 'Mine\\Lib\\A\\Src' ), $found );
	}
}
