<?php
/**
 * The bundled libraries' text domain.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\TextDomain;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Tests\Workspace;
use SugarCommerce\Build\TextDomain\Domains;

/**
 * A build gives the libraries' strings the plugin's domain, and nothing else changes.
 */
final class DomainsTest extends TestCase {

	use Workspace;

	public function test_only_the_domain_argument_changes(): void {
		$php = "<?php\n// The 'sugarcommerce' packages.\n\$slug = 'sugarcommerce';\necho __( 'sugarcommerce', 'sugarcommerce' );\necho esc_html_x( \"Save\", 'button', \"sugarcommerce\" );\necho __( 'Mine', 'my-plugin' );\nwp_set_script_translations( 'handle', 'sugarcommerce' );\n";
		$js  = "/* 'sugarcommerce' */\nconst slug = 'sugarcommerce';\nconst a = __( 'Upload', 'sugarcommerce' ), b = (0,r._x)(\"Save\",\"button\",\"sugarcommerce\");\n";
		$dir = $this->workspace(
			array(
				'lib/src/Thing.php' => $php,
				'lib/assets/app.js' => $js,
			)
		);

		$this->assertSame( 5, Domains::rewrite( 'my-plugin', $dir ) );

		$this->assertSame(
			"<?php\n// The 'sugarcommerce' packages.\n\$slug = 'sugarcommerce';\necho __( 'sugarcommerce', 'my-plugin' );\necho esc_html_x( \"Save\", 'button', 'my-plugin' );\necho __( 'Mine', 'my-plugin' );\nwp_set_script_translations( 'handle', 'my-plugin' );\n",
			file_get_contents( $dir . '/lib/src/Thing.php' )
		);

		$this->assertSame(
			"/* 'sugarcommerce' */\nconst slug = 'sugarcommerce';\nconst a = __( 'Upload', 'my-plugin' ), b = (0,r._x)(\"Save\",\"button\",\"my-plugin\");\n",
			file_get_contents( $dir . '/lib/assets/app.js' ),
			'A script keeps the quote each domain was written in.'
		);

		$this->assertSame( array(), Domains::leftovers( $dir ) );
		$this->assertSame( 0, Domains::rewrite( 'my-plugin', $dir ), 'A second pass finds nothing to do.' );
	}

	public function test_a_file_with_no_library_string_is_not_rewritten(): void {
		$dir  = $this->workspace( array( 'src/Mine.php' => "<?php\necho __( 'Mine', 'my-plugin' );\n" ) );
		$file = $dir . '/src/Mine.php';

		touch( $file, 1000000000 );
		clearstatcache();

		Domains::rewrite( 'my-plugin', $dir );
		clearstatcache();

		$this->assertSame( 1000000000, filemtime( $file ) );
	}

	public function test_what_is_left_is_named_by_file_and_line(): void {
		$dir = $this->workspace(
			array(
				'b/Two.php' => "<?php\n\n\necho __( 'A', 'sugarcommerce' );\n",
				'a/One.php' => "<?php\necho __( 'A', 'sugarcommerce' );\necho __( 'B', 'sugarcommerce' );\n",
				'a/app.js'  => "\n__( 'A', 'sugarcommerce' );\n",
			)
		);

		$this->assertSame( array( 'a/One.php:2', 'a/One.php:3', 'b/Two.php:4', 'a/app.js:2' ), Domains::leftovers( $dir ) );
		$this->assertSame( Domains::leftovers( $dir ), Domains::leftovers( $dir . '/' ), 'A trailing slash names the same folder.' );
	}

	public function test_folders_no_plugin_string_is_in_are_not_read(): void {
		$call = "<?php\necho __( 'A', 'sugarcommerce' );\n";
		$dir  = $this->workspace(
			array(
				'src/Kept.php'                 => $call,
				'vendor/pkg/Skipped.php'       => $call,
				'lib/tests/Skipped.php'        => $call,
				'node_modules/pkg/skipped.js'  => "__( 'A', 'sugarcommerce' );",
				'vendor-prefixed/freemius/sdk/Skipped.php' => $call,
				'vendor-prefixed/pkg/Kept.php' => $call,
				'src/notes.txt'                => "__( 'A', 'sugarcommerce' );",
			)
		);

		$this->assertSame( array( 'src/Kept.php:2', 'vendor-prefixed/pkg/Kept.php:2' ), Domains::leftovers( $dir ) );
	}
}
