<?php
/**
 * The command line.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Console;

/**
 * What a build script sees: an exit code, and a line saying why.
 */
final class ConsoleTest extends TestCase {

	use Workspace;

	/**
	 * Run a command.
	 *
	 * @param list<string> $args The arguments.
	 * @param string       $root The plugin's folder.
	 *
	 * @return array{0: int, 1: string, 2: string} The exit code, and what was written to each stream.
	 */
	private function run_command( array $args, string $root = '/nowhere' ): array {
		$out = fopen( 'php://memory', 'w+' );
		$err = fopen( 'php://memory', 'w+' );

		$code = ( new Console( $out, $err ) )->run( $args, $root );

		rewind( $out );
		rewind( $err );

		return array( $code, (string) stream_get_contents( $out ), (string) stream_get_contents( $err ) );
	}

	/**
	 * A built plugin: one class the autoloader knows, and one it may not.
	 *
	 * @param list<string> $known The class names its autoloader resolves.
	 *
	 * @return string The plugin's folder.
	 */
	private function built( array $known ): string {
		return $this->workspace(
			array(
				'my-plugin.php'                    => "<?php\n/**\n * Plugin Name: My Plugin\n */\nrequire_once __DIR__ . '/vendor-prefixed/autoload.php';\n",
				'vendor-prefixed/autoload.php'     => '<?php return new class { public function findFile( string $name ) { return in_array( $name, ' . var_export( $known, true ) . ', true ) ? __FILE__ : false; } };',
				'vendor-prefixed/pkg/a/src/Signer.php' => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Signer {}\n",
				'vendor-prefixed/pkg/a/src/SIgned.php' => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Signed {}\n",
				'vendor-prefixed/pkg/a/src/Words.php'  => "<?php\nnamespace Mine\\Lib\\A;\n\nclass Words {\n\tpublic function say() {\n\t\treturn __( 'Theirs', 'sugarcommerce' );\n\t}\n}\n",
			),
			'my-plugin'
		);
	}

	public function test_an_unknown_command_explains_itself(): void {
		foreach ( array( array(), array( 'nonsense' ), array( 'textdomain' ), array( 'textdomain', 'rewrite', 'my-plugin' ), array( 'textdomain', 'check', '/no/such/folder' ) ) as $args ) {
			list( $code, $out, $err ) = $this->run_command( $args );

			$this->assertSame( 2, $code );
			$this->assertSame( '', $out );
			$this->assertStringStartsWith( 'usage: sugar-build textdomain rewrite <domain> <dir>', $err );
		}
	}

	public function test_the_text_domain_is_checked_rewritten_and_written_out(): void {
		$root   = $this->built( array() );
		$vendor = $root . '/vendor-prefixed';

		list( $code, $out, $err ) = $this->run_command( array( 'textdomain', 'check', $vendor ) );

		$this->assertSame( 1, $code );
		$this->assertSame( '', $out );
		$this->assertSame( "textdomain: library text domains left:\n  pkg/a/src/Words.php:6\n", $err );

		$this->assertSame(
			array( 0, "textdomain: 1 library strings moved to 'my-plugin'\n", '' ),
			$this->run_command( array( 'textdomain', 'rewrite', 'my-plugin', $vendor ) )
		);

		$this->assertSame(
			array( 0, "textdomain: no library text domain left\n", '' ),
			$this->run_command( array( 'textdomain', 'check', $vendor ) )
		);

		$pot = $root . '/my-plugin.pot';

		$this->assertSame(
			array( 0, "textdomain: 1 strings written to {$pot}\n", '' ),
			$this->run_command( array( 'textdomain', 'pot', 'my-plugin', $root, $pot ) )
		);

		// A template that cannot be written is an error and a failing
		// command, never "written".
		file_put_contents( dirname( $root ) . '/blocked', '' );

		$blocked = dirname( $root ) . '/blocked/languages/my-plugin.pot';

		$this->assertSame(
			array( 1, '', 'textdomain: could not make ' . dirname( $blocked ) . "\n" ),
			@$this->run_command( array( 'textdomain', 'pot', 'my-plugin', $root, $blocked ) ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- mkdir()'s own warning, which the message replaces.
		);
		$this->assertStringContainsString( "\"Project-Id-Version: My Plugin\\n\"\n", (string) file_get_contents( $pot ) );
		$this->assertStringContainsString( "#: vendor-prefixed/pkg/a/src/Words.php:6\nmsgid \"Theirs\"\n", (string) file_get_contents( $pot ) );
	}

	public function test_a_tree_whose_types_all_resolve_passes(): void {
		$root = $this->built( array( 'Mine\\Lib\\A\\Signer', 'Mine\\Lib\\A\\Signed', 'Mine\\Lib\\A\\Words' ) );

		$this->assertSame(
			array( 0, "verify-build: OK — all 3 prefixed types resolve through the autoloader.\n", '' ),
			$this->run_command( array( 'verify' ), $root . '/' )
		);
	}

	public function test_a_type_the_classmap_skipped_fails_and_says_why(): void {
		$root = $this->built( array( 'Mine\\Lib\\A\\Signer', 'Mine\\Lib\\A\\Words' ) );

		list( $code, $out, $err ) = $this->run_command( array( 'verify' ), $root );

		$this->assertSame( 1, $code );
		$this->assertSame( '', $out );
		$this->assertSame(
			"verify-build: FAILED — 1 of 3 types are not autoloadable.\n\n"
			. "  Mine\\Lib\\A\\Signed\n    declared in: vendor-prefixed/pkg/a/src/SIgned.php\n"
			. "    cause: filename case does not match class name (expected Signed.php) — PSR-4 violation, skipped by the classmap generator\n\n",
			$err
		);
	}

	public function test_a_tree_that_was_never_built_fails(): void {
		$root = $this->workspace( array( 'my-plugin.php' => "<?php\n" ), 'my-plugin' );

		$this->assertSame(
			array( 1, '', "verify-build: vendor-prefixed/ not found — run `composer build` first.\n" ),
			$this->run_command( array( 'verify' ), $root )
		);
	}

	public function test_an_entry_file_requiring_what_is_missing_fails(): void {
		$root = $this->workspace(
			array(
				'my-plugin.php'                => "<?php\nrequire_once __DIR__ . '/src/class-gone.php';\n",
				'vendor-prefixed/autoload.php' => "<?php\n",
			),
			'my-plugin'
		);

		$this->assertSame(
			array( 1, '', "verify-build: FAILED — the plugin requires files the build does not contain.\n\n  my-plugin.php requires src/class-gone.php\n\nThis fatals on activation.\n" ),
			$this->run_command( array( 'verify' ), $root )
		);
	}

	public function test_a_zip_is_checked_instead_when_one_is_named(): void {
		$dist = $this->built( array() );

		list( $code, $out, $err ) = $this->run_command( array( 'verify', '--dist=' . $dist . '/' ) );

		$this->assertSame( 1, $code );
		$this->assertSame( '', $out );
		$this->assertSame( "verify-build: FAILED — the zip is not shippable.\n\n  a library text domain is left in vendor-prefixed/pkg/a/src/Words.php:6\n", $err );

		$this->run_command( array( 'textdomain', 'rewrite', 'my-plugin', $dist ) );

		$this->assertSame(
			array( 0, "verify-build: OK — the zip holds no development or hidden files, no library text domain (PHP or script) and no unprefixed SugarCommerce\\ name.\n", '' ),
			$this->run_command( array( 'verify', '--dist=' . $dist ) )
		);

		$this->assertSame(
			array( 1, '', "verify-build: {$dist}/src is not an unpacked plugin.\n" ),
			$this->run_command( array( 'verify', '--dist=' . $dist . '/src' ) )
		);
	}

	public function test_verify_looks_where_composer_json_says_strauss_wrote(): void {
		$root = $this->built( array( 'Mine\\Lib\\A\\Signer', 'Mine\\Lib\\A\\Signed', 'Mine\\Lib\\A\\Words' ) );

		rename( $root . '/vendor-prefixed', $root . '/libraries' );

		$this->assertSame(
			array( 1, '', "verify-build: vendor-prefixed/ not found — run `composer build` first.\n" ),
			$this->run_command( array( 'verify' ), $root ),
			'Without composer.json, Strauss\'s default.'
		);

		file_put_contents( $root . '/composer.json', '{"extra":{"strauss":{"target_directory":"libraries"}}}' );

		$this->assertSame(
			array( 1, '', "verify-build: FAILED — the plugin requires files the build does not contain.\n\n  my-plugin.php requires vendor-prefixed/autoload.php\n\nThis fatals on activation.\n" ),
			$this->run_command( array( 'verify' ), $root ),
			'A main file still requiring the old folder is the half-done rename this has to catch.'
		);

		file_put_contents( $root . '/my-plugin.php', "<?php\nrequire_once __DIR__ . '/libraries/autoload.php';\n" );

		$this->assertSame(
			array( 0, "verify-build: OK — all 3 prefixed types resolve through the autoloader.\n", '' ),
			$this->run_command( array( 'verify' ), $root )
		);
	}

	public function test_a_zip_is_checked_for_the_autoloader_the_plugin_builds(): void {
		$root = $this->workspace( array( 'composer.json' => '{"extra":{"strauss":{"target_directory":"libraries"}}}' ), 'my-plugin' );
		$dist = $this->workspace(
			array(
				'my-plugin.php'          => "<?php\n",
				'libraries/autoload.php' => "<?php\n",
			),
			'my-plugin'
		);

		$this->assertSame( 0, $this->run_command( array( 'verify', '--dist=' . $dist ), $root )[0] );

		$this->assertSame(
			array( 1, '', "verify-build: FAILED — the zip is not shippable.\n\n  vendor-prefixed/autoload.php is missing\n" ),
			$this->run_command( array( 'verify', '--dist=' . $dist, '--target=vendor-prefixed' ), $root ),
			'--target= says so outright, over composer.json.'
		);
	}

	public function test_verify_refuses_an_argument_it_does_not_know(): void {
		$this->assertSame( 2, $this->run_command( array( 'verify', '--dst=/tmp/x' ) )[0] );
	}

	public function test_a_zip_may_ship_a_development_name_it_says_it_ships(): void {
		$dist = $this->workspace(
			array(
				'my-plugin.php'                => "<?php\n",
				'vendor-prefixed/autoload.php' => "<?php\n",
				'build/blocks/card/index.js'   => '',
			),
			'my-plugin'
		);

		$this->assertSame(
			array( 1, '', "verify-build: FAILED — the zip is not shippable.\n\n  a development file shipped: build\n" ),
			$this->run_command( array( 'verify', '--dist=' . $dist ) )
		);
		$this->assertSame( 0, $this->run_command( array( 'verify', '--dist=' . $dist, '--ships=build' ) )[0] );
		$this->assertSame( 2, $this->run_command( array( 'verify', '--ships=build' ) )[0], 'Only a zip ships anything.' );
		$this->assertSame( 2, $this->run_command( array( 'verify', '--dist=' . $dist, '--ships=' ) )[0], 'An empty name is not one.' );
	}

	public function test_the_script_itself_runs_without_the_plugins_autoloader(): void {
		$root = $this->built( array( 'Mine\\Lib\\A\\Signer', 'Mine\\Lib\\A\\Signed', 'Mine\\Lib\\A\\Words' ) );
		$bin  = dirname( __DIR__ ) . '/bin/sugar-build';

		$this->assertTrue( is_executable( $bin ) );

		exec( 'cd ' . escapeshellarg( $root ) . ' && ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $bin ) . ' verify 2>&1', $lines, $code );

		$this->assertSame( 0, $code );
		$this->assertSame( array( 'verify-build: OK — all 3 prefixed types resolve through the autoloader.' ), $lines );
	}
}
