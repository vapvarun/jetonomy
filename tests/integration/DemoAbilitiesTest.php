<?php
/**
 * get-demo-state, seed-demo and remove-demo, on this suite's own database only.
 *
 * One seed, then: no network request was made, a second run adds nothing, removal refuses while
 * the owner has posted in a sample space, and removal brings every count back with the owner's
 * own space untouched.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use WP_UnitTestCase;

class DemoAbilitiesTest extends WP_UnitTestCase {

	private function ability( string $name ): \WP_Ability {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		return wp_get_ability( $name );
	}

	/** @return array<string, int> */
	private function counts(): array {
		global $wpdb;
		return array(
			'users'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'spaces' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_spaces" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'cats'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_categories" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			'posts'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}jt_posts" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	public function test_seed_offline_once_then_remove_restores_every_count(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		delete_option( 'jetonomy_demo_data' );
		$this->assertFalse( $this->ability( 'jetonomy/get-demo-state' )->execute()['active'] );

		$own_space = Space::create(
			array(
				'title'      => 'Our Book Club',
				'author_id'  => $admin,
				'visibility' => 'public',
			)
		);
		$before = $this->counts();

		$this->assertSame( 'jetonomy_demo_real_content', $this->ability( 'jetonomy/seed-demo' )->execute()->get_error_code(), 'refuses beside owner content without force' );
		$this->assertTrue( $this->ability( 'jetonomy/seed-demo' )->execute( array( 'dry_run' => true, 'force' => true ) )['dry_run'] );
		$this->assertSame( $before, $this->counts(), 'a dry run adds nothing' );

		$installer = $this->ability( 'jetonomy/seed-demo' )->execute(
			array(
				'dry_run'    => true,
				'force'      => true,
				'kinds'      => array( 'topics' => 10 ),
				'profile'    => array( 'business' => 'garden club' ),
				'people'     => array( $admin ),
				'start_date' => '2026-12-01',
				'step'       => null,
			)
		);
		$this->assertNotWPError( $installer, 'the Demo Installer\'s contract call is accepted' );
		$this->assertNull( $installer['next_step'], 'one step' );
		$this->assertStringContainsString( 'kinds, profile, people, start_date', implode( ' ', $installer['notes'] ) );

		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'offline', 'No network in this test.' );
			}
		);
		$seeded = $this->ability( 'jetonomy/seed-demo' )->execute( array( 'force' => true ) );
		$this->assertSame( 0, $requests, 'seeding makes no network request' );
		$this->assertGreaterThan( 0, $seeded['counts']->spaces );
		$this->assertCount( $seeded['counts']->spaces, $seeded['created']->spaces );
		$after_seed = $this->counts();

		$again = $this->ability( 'jetonomy/seed-demo' )->execute( array( 'force' => true ) );
		$this->assertSame( $after_seed, $this->counts(), 'a second run adds nothing' );
		$this->assertNotEmpty( $again['notes'] );

		// The owner posts inside a sample space: removal must refuse and keep everything.
		$demo_space = (int) $seeded['created']->spaces[0];
		$owner_post = Post::create(
			array(
				'space_id'  => $demo_space,
				'author_id' => $admin,
				'title'     => 'Our first meetup notes',
				'content'   => 'Thanks to everyone who came along on Saturday.',
			)
		);
		$this->assertGreaterThan( 0, (int) $owner_post );
		$refused = $this->ability( 'jetonomy/remove-demo' )->execute( array( 'confirm' => true ) );
		$this->assertSame( 'jetonomy_demo_owner_content', $refused->get_error_code() );
		$this->assertNotNull( Post::find( (int) $owner_post ), 'the owner post stays' );

		Post::delete( (int) $owner_post );
		$this->assertWPError( $this->ability( 'jetonomy/remove-demo' )->execute(), 'no confirm, no removal' );
		$removed = $this->ability( 'jetonomy/remove-demo' )->execute( array( 'confirm' => true ) );
		$this->assertTrue( $removed['removed'] );
		$this->assertFalse( $removed['state']['active'] );

		$now = $this->counts();
		$this->assertSame( $before['users'], $now['users'] );
		$this->assertSame( $before['spaces'], $now['spaces'] );
		$this->assertSame( $before['cats'], $now['cats'] );
		$this->assertSame( $before['posts'], $now['posts'] );
		$this->assertNotNull( Space::find( (int) $own_space ), 'the owner space stays' );

		$this->assertFalse( $this->ability( 'jetonomy/remove-demo' )->execute( array( 'confirm' => true ) )['removed'], 'a second removal changes nothing' );
	}
}
