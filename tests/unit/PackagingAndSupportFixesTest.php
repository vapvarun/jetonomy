<?php
/**
 * 2.2.0 packaging and support fixes: the release zip compresses every entry, the plugin theme.json no longer
 * restyles the whole site, the share list is a PHP filter, the inline editors reuse the composer toolbar, and CLI
 * help states the minimum the command enforces.
 *
 * @package Jetonomy\Tests\Unit
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;

defined( 'ABSPATH' ) || exit;

class PackagingAndSupportFixesTest extends WP_UnitTestCase {

	/** Basecamp 10549179085: `zip -r` stores small files uncompressed and the store firewall blocks readable PHP. */
	public function test_release_scripts_deflate_every_entry_instead_of_calling_the_zip_tool(): void {
		foreach ( array( JETONOMY_DIR . 'bin/build-release.sh', dirname( JETONOMY_DIR ) . '/jetonomy-pro/bin/build-release.sh' ) as $script ) {
			if ( ! file_exists( $script ) ) {
				continue;
			}
			$src = (string) file_get_contents( $script );
			$this->assertStringNotContainsString( 'zip -rq', $src, $script );
			$this->assertStringContainsString( 'zipfile.ZIP_DEFLATED', $src, $script );
			$this->assertStringContainsString( "grep -a -c '<?php'", $src, 'the build fails when readable PHP is left in the zip' );
		}
	}

	/** Basecamp 10545069875: a plugin theme.json `styles` block is merged into global styles on every page of the site. */
	public function test_plugin_theme_json_does_not_restyle_the_site(): void {
		$json = json_decode( (string) file_get_contents( JETONOMY_DIR . 'theme.json' ), true );
		$this->assertIsArray( $json );
		$this->assertArrayNotHasKey( 'styles', $json, 'link colour and body font would hit every page' );
		$this->assertArrayHasKey( 'settings', $json, 'presets stay' );

		$styles = wp_get_global_stylesheet( array( 'styles' ) );
		$this->assertStringNotContainsString( 'a:where(:not(.wp-element-button)){color: inherit', $styles );
	}

	/** Basecamp 10586789079: Bluesky is in the list and owners change the list in PHP. */
	public function test_share_list_has_bluesky_and_is_filterable(): void {
		$ids = array_column( \Jetonomy\share_networks(), 'id' );
		$this->assertSame( array( 'x', 'facebook', 'linkedin', 'bluesky' ), $ids );

		$bsky = \Jetonomy\share_networks()[3];
		$this->assertSame( 'https://bsky.app/intent/compose?text={title}%20{url}', $bsky['url'] );

		$filter = static function ( array $networks ): array {
			$networks   = array_values( array_filter( $networks, static fn( $n ) => 'facebook' !== $n['id'] ) );
			$networks[] = array(
				'id'    => 'mastodon',
				'label' => 'Mastodon',
				'url'   => 'https://mastodon.social/share?text={title}%20{url}',
				'icon'  => '',
			);
			$networks[] = array(
				'id'    => 'bad',
				'label' => 'Plain http',
				'url'   => 'http://example.test/?u={url}',
				'icon'  => '',
			);
			$networks[] = array(
				'id'    => 'js',
				'label' => 'Script',
				'url'   => 'javascript:alert(1)',
				'icon'  => '',
			);
			$networks[] = 'not an entry';
			return $networks;
		};
		add_filter( 'jetonomy_share_networks', $filter );
		$ids = array_column( \Jetonomy\share_networks(), 'id' );
		remove_filter( 'jetonomy_share_networks', $filter );

		$this->assertSame( array( 'x', 'linkedin', 'bluesky', 'mastodon' ), $ids, 'removed, added; http, javascript: and malformed entries dropped' );
	}

	public function test_share_menu_reads_the_php_list_not_a_hardcoded_one(): void {
		$js = (string) file_get_contents( JETONOMY_DIR . 'assets/js/view.js' );
		$this->assertStringContainsString( 'state.shareNetworks', $js );
		$this->assertStringNotContainsString( 'twitter.com/intent/tweet', $js );
		$this->assertStringNotContainsString( 'sharer/sharer.php', $js );
	}

	/** Basecamp 10579991118: inline edit offers the composer's toolbar, from one markup. */
	public function test_inline_editors_clone_the_one_composer_toolbar(): void {
		$compose = (string) file_get_contents( JETONOMY_DIR . 'templates/partials/compose-fields.php' );
		$this->assertStringNotContainsString( 'class="jt-editor-bar"', $compose, 'the toolbar markup lives in one partial' );
		$this->assertStringContainsString( "partial( 'editor-toolbar' )", $compose );
		$this->assertFileExists( JETONOMY_DIR . 'templates/partials/editor-toolbar.php' );

		$js = (string) file_get_contents( JETONOMY_DIR . 'assets/js/view.js' );
		$this->assertSame( 2, substr_count( $js, 'append( jtWithEditorToolbar( editable )' ), 'topic edit and reply edit' );

		$composer = (string) file_get_contents( JETONOMY_DIR . 'assets/js/composer.js' );
		$this->assertStringContainsString( 'window.jetonomyBindEditor', $composer );
	}

	public function test_the_toolbar_template_is_printed_for_members_on_community_pages(): void {
		$loader = (string) file_get_contents( JETONOMY_DIR . 'includes/class-template-loader.php' );
		$this->assertStringContainsString( 'id="jt-editor-bar-template"', $loader );

		ob_start();
		\Jetonomy\Template_Loader::partial( 'editor-toolbar' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-cmd="bold"', $html );
		$this->assertStringContainsString( 'data-cmd="emoji"', $html );
	}

	/** Basecamp 10541992677: wherever int_arg() enforces a lower bound of 1 or more, the help says so. */
	public function test_cli_help_states_every_enforced_minimum(): void {
		$files   = array_merge(
			(array) glob( JETONOMY_DIR . 'includes/cli/commands/class-*-command.php' ),
			(array) glob( dirname( JETONOMY_DIR ) . '/jetonomy-pro/includes/cli/commands/class-*-command.php' )
		);
		$checked = 0;
		foreach ( $files as $file ) {
			$src = (string) file_get_contents( $file );
			preg_match_all( '#(/\*\*(?:(?!\*/).)*?\*/)\s*public function (\w+)\([^)]*\)[^{]*\{(.*?)(?=/\*\*(?:(?!\*/).)*?\*/\s*public function |\z)#s', $src, $methods, PREG_SET_ORDER );
			foreach ( $methods as $m ) {
				preg_match_all( '/int_arg\(\s*\$\w+\s*,\s*(?:\'([\w-]+)\'|(\d+))\s*,\s*(?:null|-?\d+)\s*,\s*([1-9]\d*)/', $m[3], $calls, PREG_SET_ORDER );
				foreach ( $calls as $c ) {
					++$checked;
					$name = '' !== $c[1] ? '--' . $c[1] : 'argument ' . ( (int) $c[2] + 1 );
					$this->assertMatchesRegularExpression( '/Whole number, \d+( or more| to \d+)\./', $m[1], basename( $file ) . '::' . $m[2] . ' enforces a minimum on ' . $name . ' but its help does not say so' );
				}
			}
		}
		// Free alone carries about 29 of these; Pro's commands add the rest when its repo sits beside this one.
		$this->assertGreaterThan( is_dir( dirname( JETONOMY_DIR ) . '/jetonomy-pro/includes/cli/commands' ) ? 50 : 20, $checked );
	}
}
