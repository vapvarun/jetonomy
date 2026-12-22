<?php
/**
 * The demo set is removed and re-seeded without touching the site's own people
 * or content unless the owner says yes, and seeding sends no email (card 10478663342).
 *
 * @package Jetonomy\Tests\ErrorPaths
 */

namespace Jetonomy\Tests\ErrorPaths;

use RuntimeException;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use Jetonomy\Admin\Ajax\Demo_Seeder;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use function Jetonomy\table;

class DemoOwnerContentTest extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		global $wp_rest_server;
		$this->server = $wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function remove( array $params ): \WP_REST_Response {
		wp_set_current_user( $this->admin );
		$req = new WP_REST_Request( 'DELETE', '/jetonomy/v1/admin/demo-data' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $this->server->dispatch( $req );
	}

	private function rows( string $t, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( $t ) . " WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed test SQL.
	}

	private function topic( int $space_id, int $author ): int {
		return (int) Post::create(
			array(
				'space_id'      => $space_id,
				'author_id'     => $author,
				'type'          => 'topic',
				'title'         => 'A real member topic',
				'content'       => '<p>Mine.</p>',
				'content_plain' => 'Mine.',
				'status'        => 'publish',
			)
		);
	}

	public function test_removal_asks_before_deleting_owner_content_in_demo_spaces_and_keeps_the_rest(): void {
		Demo_Seeder::import( $this->admin, true );
		$demo       = get_option( 'jetonomy_demo_data' );
		$demo_space = (int) $demo['spaces'][0];
		$member     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$own_space  = (int) Space::create( array( 'title' => 'Our own space', 'slug' => 'our-own-space', 'type' => 'forum', 'visibility' => 'public', 'author_id' => $this->admin ), $this->admin );
		$inside     = $this->topic( $demo_space, $member );
		$outside    = $this->topic( $own_space, $member );
		$reply      = (int) Reply::create( array( 'post_id' => (int) $demo['posts'][0], 'author_id' => $member, 'content' => '<p>Real reply.</p>', 'content_plain' => 'Real reply.', 'status' => 'publish' ) );

		$this->assertSame( 2, Demo_Seeder::owner_content_in_demo_spaces(), 'one topic and one reply inside demo spaces' );

		$res = $this->remove( array( 'confirm' => true ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'jetonomy_demo_owner_content', $res->get_data()['code'] ?? '' );
		$this->assertNotEmpty( get_option( 'jetonomy_demo_data' ), 'nothing removed without the yes' );
		$this->assertSame( 1, $this->rows( 'posts', "id = {$inside}" ) );

		$this->assertSame( 200, $this->remove( array( 'confirm' => true, 'force' => true ) )->get_status() );
		$this->assertSame( 0, $this->rows( 'posts', "id = {$inside}" ), 'the owner was told this one goes' );
		$this->assertSame( 0, $this->rows( 'replies', "id = {$reply}" ) );
		$this->assertSame( 1, $this->rows( 'posts', "id = {$outside}" ), 'content outside demo spaces stays' );
		$this->assertSame( 1, $this->rows( 'spaces', "id = {$own_space}" ) );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'id', $member ), 'a real member is never deleted' );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'id', $this->admin ) );
	}

	public function test_removal_without_owner_content_needs_no_second_yes(): void {
		Demo_Seeder::import( $this->admin, true );
		$this->assertSame( 0, Demo_Seeder::owner_content_in_demo_spaces() );
		$this->assertSame( 200, $this->remove( array( 'confirm' => true ) )->get_status() );
		$this->assertSame( 0, $this->rows( 'posts' ) );
	}

	/** @covers-existing Seeding was already idempotent; this pins it while the seeder changes. */
	public function test_seeding_twice_makes_no_duplicates(): void {
		Demo_Seeder::import( $this->admin, true );
		$first = array( $this->rows( 'spaces' ), $this->rows( 'posts' ), $this->rows( 'categories' ), count( get_users( array( 'meta_key' => 'jetonomy_demo_user' ) ) ) );
		Demo_Seeder::import( $this->admin, true );
		$again = array( $this->rows( 'spaces' ), $this->rows( 'posts' ), $this->rows( 'categories' ), count( get_users( array( 'meta_key' => 'jetonomy_demo_user' ) ) ) );
		$this->assertSame( $first, $again );
	}

	public function test_seeding_sends_no_email_and_the_mute_ends_even_when_the_seed_fails(): void {
		$sent = 0;
		$spy  = static function () use ( &$sent ) {
			++$sent; // Fires only for mail that really goes to the mailer.
		};
		add_action( 'phpmailer_init', $spy );

		// Another plugin emailing every new account, as BuddyNext's welcome email does.
		$welcome = static function ( $user_id ) {
			wp_mail( 'x@example.com', 'Welcome', 'Hi ' . $user_id );
		};
		add_action( 'user_register', $welcome );
		Demo_Seeder::import( $this->admin, true );
		remove_action( 'user_register', $welcome );
		$this->assertSame( 0, $sent, 'no email during a seed' );
		$this->assertTrue( (bool) apply_filters( 'jetonomy_send_instant_email', true, $this->admin, 'reply_to_post', 'reply_to_post' ), 'mute ends with the seed' );

		$boom = static function () {
			throw new RuntimeException( 'seed failed' );
		};
		add_filter( 'jetonomy_demo_seed_extra', $boom );
		try {
			Demo_Seeder::import( $this->admin, true );
			$this->fail( 'The seed did not fail.' );
		} catch ( RuntimeException $e ) {
			remove_filter( 'jetonomy_demo_seed_extra', $boom );
		}
		$this->assertTrue( (bool) apply_filters( 'jetonomy_send_instant_email', true, $this->admin, 'reply_to_post', 'reply_to_post' ), 'mute ends when the seed fails' );
		$this->assertNull( apply_filters( 'pre_wp_mail', null, array() ), 'other mail is not held after a failed seed' );
		wp_mail( 'x@example.com', 'After', 'A normal email after the seed.' );
		$this->assertSame( 1, $sent, 'a normal email goes out after the seed' );
		remove_action( 'phpmailer_init', $spy );
	}

	public function test_space_last_activity_is_the_newest_backdated_content(): void {
		Demo_Seeder::import( $this->admin, true );
		global $wpdb;
		$ids  = implode( ',', array_map( 'intval', get_option( 'jetonomy_demo_data' )['spaces'] ) );
		$p    = table( 'posts' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- int ids.
		$off = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . table( 'spaces' ) . " s WHERE s.id IN ({$ids}) AND s.last_activity_at <> (SELECT MAX(GREATEST(p.created_at, COALESCE(p.last_reply_at, p.created_at))) FROM {$p} p WHERE p.space_id = s.id AND p.status = 'publish')" );
		$this->assertSame( 0, $off, 'each space reads as active when its newest topic or reply was, not at seed time' );
	}

	public function test_mail_to_demo_members_is_never_sent_and_other_mail_is(): void {
		$this->assertTrue( Demo_Seeder::skip_demo_mail( null, array( 'to' => 'maya.demo@jetonomy.local' ) ) );
		$this->assertTrue( Demo_Seeder::skip_demo_mail( null, array( 'to' => array( 'Maya <maya.demo@jetonomy.local>', 'bob.demo@JETONOMY.local' ) ) ) );
		$this->assertNull( Demo_Seeder::skip_demo_mail( null, array( 'to' => 'maya.demo@jetonomy.local, owner@example.com' ) ), 'a real recipient keeps the mail' );
		$this->assertNull( Demo_Seeder::skip_demo_mail( null, array( 'to' => 'maya@jetonomy.local' ) ), 'only the demo pattern' );
		$this->assertFalse( Demo_Seeder::skip_demo_mail( false, array( 'to' => 'maya.demo@jetonomy.local' ) ), 'an earlier answer stands' );
	}

	public function test_an_owner_space_or_category_filed_under_a_demo_category_stays_uncategorized(): void {
		Demo_Seeder::import( $this->admin, true );
		$demo_cat = (int) get_option( 'jetonomy_demo_data' )['categories'][0];
		$space    = (int) Space::create( array( 'title' => 'Our own space', 'slug' => 'our-own-space', 'type' => 'forum', 'visibility' => 'public', 'author_id' => $this->admin, 'category_id' => $demo_cat ), $this->admin );
		$sub      = (int) \Jetonomy\Models\Category::create( array( 'name' => 'Our own group', 'slug' => 'our-own-group', 'parent_id' => $demo_cat ) );

		$this->assertTrue( Demo_Seeder::remove() );

		$this->assertSame( 0, $this->rows( 'categories', "id = {$demo_cat}" ), 'the demo category goes' );
		$this->assertSame( 1, $this->rows( 'spaces', "id = {$space} AND category_id = 0" ), 'the owner space stays, uncategorized' );
		$this->assertSame( 1, $this->rows( 'categories', "id = {$sub} AND parent_id = 0" ), 'the owner category stays, top level' );
		$this->assertSame( 0, $this->rows( 'spaces', 'category_id <> 0 AND category_id NOT IN (SELECT id FROM ' . table( 'categories' ) . ')' ), 'no space points at a deleted category' );
	}
}
