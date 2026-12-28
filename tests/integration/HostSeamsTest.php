<?php
/**
 * 2.2.0 P3 host seams: what Jetonomy announces, refuses and yields to a host such as BuddyNext.
 *
 * Every test here fails on the 2.1.0 code: the actions did not exist, the models ran no before-update filter, the
 * account delete ran in the request, the auth routes ignored the host, and the register route skipped the filter
 * `registration_errors`.
 *
 * @package Jetonomy\Tests\Integration
 */

namespace Jetonomy\Tests\Integration;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\AccessRule;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\Queue;

class HostSeamsTest extends WP_UnitTestCase {

	private int $cat;
	private int $space;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->cat    = Category::create( array( 'name' => 'Seams ' . uniqid() ) );
		$this->space  = Space::create(
			array(
				'title'       => 'Seams space',
				'category_id' => $this->cat,
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$this->author = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'jetonomy_host_owns' );
		remove_all_filters( 'registration_errors' );
		remove_all_filters( 'jetonomy_before_update_post' );
		remove_all_filters( 'jetonomy_before_update_reply' );
		parent::tear_down();
	}

	/** Collect every firing of an action as its argument list. */
	private function spy( string $action ): \ArrayObject {
		$log = new \ArrayObject();
		add_action(
			$action,
			static function () use ( $log ) {
				$log[] = func_get_args();
			},
			10,
			6
		);
		return $log;
	}

	/* ---------------------------------------------------------------- 1. space / access-rule actions */

	public function test_space_update_announces_only_a_changed_watched_column(): void {
		$log = $this->spy( 'jetonomy_space_updated' );

		Space::update( $this->space, array( 'visibility' => 'private' ) );
		$this->assertCount( 1, $log );
		$this->assertSame( $this->space, $log[0][0] );
		$this->assertSame(
			array(
				'visibility' => array(
					'from' => 'public',
					'to'   => 'private',
				),
			),
			array_intersect_key( $log[0][1], array( 'visibility' => 1 ) )
		);

		// The same values written back, and a column nobody watches, announce nothing.
		Space::update( $this->space, array( 'visibility' => 'private' ) );
		Space::update( $this->space, array( 'title' => 'Renamed' ) );
		$this->assertCount( 1, $log );

		Space::update( $this->space, array( 'status' => 'archived' ) );
		$this->assertCount( 2, $log );
		$this->assertArrayHasKey( 'status', $log[1][1] );
	}

	public function test_space_update_announces_a_move_under_a_new_parent(): void {
		$parent = Space::create(
			array(
				'title'       => 'Parent',
				'category_id' => $this->cat,
				'visibility'  => 'public',
				'type'        => 'forum',
			)
		);
		$log    = $this->spy( 'jetonomy_space_updated' );
		Space::update( $this->space, array( 'parent_id' => $parent ) );
		$this->assertCount( 1, $log );
		$this->assertSame( $parent, (int) $log[0][1]['parent_id']['to'] );
	}

	public function test_access_rule_writers_all_announce(): void {
		$log  = $this->spy( 'jetonomy_access_rule_changed' );
		$rule = AccessRule::create(
			array(
				'space_id'   => $this->space,
				'rule_type'  => 'role',
				'rule_value' => 'editor',
				'grants'     => 'read',
			)
		);
		AccessRule::update_grants( $rule, 'participate' );
		AccessRule::delete( $rule );

		$this->assertSame( array( 'created', 'updated', 'deleted' ), array_map( static fn( $a ) => $a[2], $log->getArrayCopy() ) );
		$this->assertSame( $this->space, $log[0][0] );
		$this->assertSame( $rule, $log[0][1] );
	}

	/* ---------------------------------------------------------------- 2. before-update filters, after-actions in the models */

	private function topic(): int {
		return Post::create(
			array(
				'space_id'  => $this->space,
				'author_id' => $this->author,
				'title'     => 'Original title',
				'content'   => 'Original body',
				'type'      => 'topic',
			)
		);
	}

	public function test_before_update_post_can_refuse_an_edit_for_every_writer(): void {
		$id = $this->topic();
		add_filter(
			'jetonomy_before_update_post',
			static fn( $proceed, $post_id, $data ) => isset( $data['title'] ) ? new \WP_Error( 'host_says_no', 'Refused by the host.' ) : $proceed,
			10,
			3
		);

		$result = Post::update( $id, array( 'title' => 'Changed' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'host_says_no', $result->get_error_code() );
		$this->assertSame( 'Original title', Post::find( $id )->title );

		// Bookkeeping is never vetoed: a counter or timestamp write goes through.
		$this->assertTrue( Post::update( $id, array( 'reply_count' => 3 ) ) );
		$this->assertSame( 3, (int) Post::find( $id )->reply_count );
	}

	public function test_a_refused_edit_over_rest_answers_with_the_refusal(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		SpaceMember::add( $this->space, $this->author, 'member' );
		$id = $this->topic();
		add_filter( 'jetonomy_before_update_post', static fn() => new \WP_Error( 'host_says_no', 'Refused by the host.', array( 'status' => 422 ) ) );

		wp_set_current_user( $this->author );
		$request = new WP_REST_Request( 'PATCH', "/jetonomy/v1/posts/{$id}" );
		$request->set_body_params( array( 'title' => 'Sneaky edit' ) );
		$response = $wp_rest_server->dispatch( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'Original title', Post::find( $id )->title );
	}

	public function test_post_updated_fires_once_from_the_model_for_a_non_rest_writer(): void {
		$id  = $this->topic();
		$log = $this->spy( 'jetonomy_post_updated' );

		Post::update( $id, array( 'title' => 'Edited by CLI' ) );
		$this->assertCount( 1, $log );
		$this->assertSame( $id, $log[0][0] );
		$this->assertSame( $this->space, $log[0][1] );

		// A counter write is not an edit.
		Post::update( $id, array( 'reply_count' => 5 ) );
		$this->assertCount( 1, $log );
	}

	public function test_reply_before_update_filter_and_after_action(): void {
		$post  = $this->topic();
		$reply = Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $this->author,
				'content'   => 'First',
			)
		);
		$log   = $this->spy( 'jetonomy_reply_updated' );

		Reply::update( $reply, array( 'content' => 'Second' ) );
		$this->assertCount( 1, $log );
		$this->assertSame( $reply, $log[0][0] );
		$this->assertSame( $this->space, $log[0][1] );

		add_filter(
			'jetonomy_before_update_reply',
			static fn( $proceed, $id, $data ) => isset( $data['content'] ) ? new \WP_Error( 'host_says_no', 'No.' ) : $proceed,
			10,
			3
		);
		$this->assertWPError( Reply::update( $reply, array( 'content' => 'Third' ) ) );
		$this->assertCount( 1, $log );
		$this->assertSame( 'Second', Reply::find( $reply )->content );
	}

	public function test_a_re_index_inside_an_edit_is_not_a_second_edit(): void {
		// Pro Custom Fields rewrites content_plain from a post_updated listener. That derived write must neither run the
		// veto filter nor announce a second edit.
		$id     = $this->topic();
		$log    = $this->spy( 'jetonomy_post_updated' );
		$vetoes = new \ArrayObject();
		add_filter(
			'jetonomy_before_update_post',
			static function ( $proceed, $post_id, $data ) use ( $vetoes ) {
				$vetoes[] = array_keys( $data );
				return $proceed;
			},
			10,
			3
		);
		$ran = false; // One shot: on the old code the derived write re-announced itself without end.
		add_action(
			'jetonomy_post_updated',
			static function ( $post_id ) use ( &$ran ) {
				if ( $ran ) {
					return;
				}
				$ran = true;
				Post::update( (int) $post_id, array( 'content_plain' => 'Derived search text' ) );
			}
		);

		Post::update( $id, array( 'title' => 'Real edit' ) );

		$this->assertCount( 1, $log, 'one edit, one announcement' );
		$this->assertCount( 1, $vetoes, 'the veto filter saw the edit once, not the re-index' );
		$this->assertSame( 'Derived search text', Post::find( $id )->content_plain );
		remove_all_actions( 'jetonomy_post_updated' );
	}

	/** @covers-existing */
	public function test_a_derived_reply_write_is_not_an_edit(): void {
		$post  = $this->topic();
		$reply = Reply::create(
			array(
				'post_id'   => $post,
				'author_id' => $this->author,
				'content'   => 'First',
			)
		);
		$log   = $this->spy( 'jetonomy_reply_updated' );
		add_filter( 'jetonomy_before_update_reply', static fn() => new \WP_Error( 'host_says_no', 'No.' ) );

		$this->assertTrue( Reply::update( $reply, array( 'content_plain' => 'Derived' ) ) );
		$this->assertCount( 0, $log );
	}

	/* ---------------------------------------------------------------- 3. delete-user cursor job */

	public function test_account_delete_queues_a_job_and_erases_in_slices_including_extension_rows(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$leaver = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		SpaceMember::add( $this->space, $leaver, 'member' );
		$topics = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$topics[] = Post::create(
				array(
					'space_id'  => $this->space,
					'author_id' => $leaver,
					'title'     => "Leaver topic {$i}",
					'content'   => 'x',
					'type'      => 'topic',
				)
			);
		}
		$subs = \Jetonomy\table( 'bookmarks' );
		for ( $i = 0; $i < 3; $i++ ) {
			$wpdb->insert(
				$subs,
				array(
					'user_id'    => $leaver,
					'post_id'    => $topics[ $i ],
					'created_at' => \Jetonomy\now(),
				)
			);
		}

		// One row per table per slice, so the member needs several slices; an extension adds its own rows.
		add_filter( 'jetonomy_account_delete_batch', static fn() => 1 );
		$extension_rows = 2;
		add_filter(
			'jetonomy_erase_user_pass',
			static function ( $work ) use ( &$extension_rows ) {
				if ( $extension_rows > 0 ) {
					--$extension_rows;
					return (int) $work + 1;
				}
				return $work;
			}
		);
		$erased = $this->spy( 'jetonomy_user_erased' );

		wp_delete_user( $leaver );

		// The request queued the job and left the member's rows for it.
		$args = array( $leaver, get_current_blog_id() );
		$this->assertTrue( Queue::is_queued( \Jetonomy\Privacy::ERASE_HOOK, $args ), 'the delete queued an erase job keyed on the user' );
		$this->assertSame( 3, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$subs} WHERE user_id = %d", $leaver ) ) );
		$this->assertCount( 0, $erased );

		// Run the job the way the scheduler does: each run queues the next slice until a slice touches nothing.
		$privacy = new \Jetonomy\Privacy();
		$runs    = 0;
		do {
			$privacy->run_erase_job( $leaver, get_current_blog_id(), ++$runs );
		} while ( 0 === count( $erased ) && $runs < 50 );

		$this->assertGreaterThan( 3, $runs, 'a member with several rows is erased over several short runs' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$subs} WHERE user_id = %d", $leaver ) ) );
		$this->assertSame( 0, $extension_rows, 'the extension slice ran until it had nothing left' );
		$this->assertCount( 1, $erased );
		// Authored content stays, as "Deleted account".
		$this->assertSame( 0, (int) Post::find( $topics[0] )->author_id );
	}

	public function test_a_site_removal_queues_the_erase_for_that_site_only(): void {
		global $wpdb;
		$leaver = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$wpdb->insert( \Jetonomy\table( 'bookmarks' ), array( 'user_id' => $leaver, 'post_id' => 1, 'created_at' => \Jetonomy\now() ) ); // Something to clear.
		do_action( 'remove_user_from_blog', $leaver, get_current_blog_id(), 0 );
		do_action( 'wpmu_delete_user', $leaver );

		// Core fires remove_user_from_blog per site AND wpmu_delete_user once: one job for this site, not two.
		$this->assertTrue( Queue::is_queued( \Jetonomy\Privacy::ERASE_HOOK, array( $leaver, get_current_blog_id() ) ) );
		$this->assertSame( 1, $this->count_pending_erase_jobs( $leaver ) );
	}

	private function count_pending_erase_jobs( int $user_id ): int {
		$n = 0;
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( (array) ( $events[ \Jetonomy\Privacy::ERASE_HOOK ] ?? array() ) as $event ) {
				if ( (int) $event['args'][0] === $user_id ) {
					++$n;
				}
			}
		}
		if ( function_exists( 'as_get_scheduled_actions' ) && Queue::has_as() ) {
			$n += count(
				as_get_scheduled_actions(
					array(
						'hook'     => \Jetonomy\Privacy::ERASE_HOOK,
						'status'   => \ActionScheduler_Store::STATUS_PENDING,
						'per_page' => 200,
						'args'     => array( $user_id, get_current_blog_id() ),
					),
					'ids'
				)
			);
		}
		return $n;
	}

	/* ---------------------------------------------------------------- 4. auth host seam */

	private function routes(): array {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		return array_keys( $wp_rest_server->get_routes() );
	}

	/** @covers-existing */
	public function test_auth_routes_register_when_no_host_owns_auth(): void {
		$routes = $this->routes();
		foreach ( array( 'login', 'register', 'lost-password', 'verify-email', 'resend-verification' ) as $leaf ) {
			$this->assertContains( "/jetonomy/v1/auth/{$leaf}", $routes, "{$leaf} stays for standalone and native-app sign-in" );
		}
	}

	public function test_auth_routes_yield_when_the_host_owns_auth(): void {
		add_filter( 'jetonomy_host_owns', static fn( $owns, $surface ) => 'auth' === $surface ? true : $owns, 10, 2 );
		$routes = $this->routes();
		foreach ( array( 'login', 'register', 'lost-password', 'verify-email', 'resend-verification' ) as $leaf ) {
			$this->assertNotContains( "/jetonomy/v1/auth/{$leaf}", $routes );
		}
		// The session routes are not sign-in, and stay.
		$this->assertContains( '/jetonomy/v1/auth/nonce', $routes );
	}

	public function test_login_block_links_to_the_host_when_it_owns_auth(): void {
		wp_set_current_user( 0 );
		add_filter( 'jetonomy_host_owns', static fn( $owns, $surface ) => 'auth' === $surface ? true : $owns, 10, 2 );
		$html = \Jetonomy\Blocks::render_login( array( 'context' => 'sidebar' ) );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'wp-login.php', $html );

		remove_all_filters( 'jetonomy_host_owns' );
		$this->assertStringContainsString( '<form', \Jetonomy\Blocks::render_login( array( 'context' => 'sidebar' ) ) );
	}

	public function test_register_honours_registration_errors(): void {
		update_option( 'users_can_register', 1 );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		add_filter(
			'registration_errors',
			static function ( $errors, $login, $email ) {
				if ( str_ends_with( $email, '@blocked.example' ) ) {
					$errors->add( 'blocked_domain', 'That domain is not allowed.' );
				}
				return $errors;
			},
			10,
			3
		);

		$request = new WP_REST_Request( 'POST', '/jetonomy/v1/auth/register' );
		$request->set_body_params(
			array(
				'username' => 'seamsnewbie',
				'email'    => 'newbie@blocked.example',
				'password' => 'a-long-enough-password',
			)
		);
		$response = $wp_rest_server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'jetonomy_registration_refused', $response->get_data()['code'] );
		$this->assertFalse( username_exists( 'seamsnewbie' ), 'no account was created' );
	}

	/* ---------------------------------------------------------------- 5. links */

	public function test_my_topics_is_a_profile_action_a_host_can_remap(): void {
		$default = \Jetonomy\get_profile_action_url( 'my-topics', $this->author );
		$this->assertStringEndsWith( '/posts/', $default );

		add_filter(
			'jetonomy_profile_action_url',
			static fn( $url, $action ) => 'my-topics' === $action ? 'https://host.example/my-discussions/' : $url,
			10,
			2
		);
		$this->assertSame( 'https://host.example/my-discussions/', \Jetonomy\get_profile_action_url( 'my-topics', $this->author ) );
	}

	public function test_header_and_activity_links_follow_the_profile_filters(): void {
		add_filter(
			'jetonomy_profile_action_url',
			static fn( $url, $action ) => in_array( $action, array( 'my-topics', 'edit' ), true ) ? 'https://host.example/' . $action . '/' : $url,
			10,
			2
		);
		add_filter( 'jetonomy_profile_url', static fn() => 'https://host.example/member/' );

		wp_set_current_user( $this->author );
		$GLOBALS['jt_route'] = 'home';
		ob_start();
		\Jetonomy\Template_Loader::partial( 'header', array() );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'https://host.example/my-topics/', $html );
		$this->assertStringContainsString( 'https://host.example/edit/', $html );

		$table = new \Jetonomy\Admin\Activity_List_Table();
		$out   = $table->column_snippet(
			(object) array(
				'action'   => 'anonymous_author_revealed',
				'metadata' => wp_json_encode( array( 'real_author' => $this->author ) ),
			)
		);
		$this->assertStringContainsString( 'https://host.example/member/', $out );
	}

	public function test_avatar_display_url_honours_core_avatar_filters(): void {
		add_filter(
			'pre_get_avatar_data',
			static function ( $args ) {
				$args['url']          = 'https://cdn.host.example/me.png';
				$args['found_avatar'] = true;
				return $args;
			}
		);
		$this->assertSame( 'https://cdn.host.example/me.png', \Jetonomy\Avatar::display_url( $this->author, 64 ) );
		remove_all_filters( 'pre_get_avatar_data' );

	}

	// Core sets found_avatar for every user with an email, so a member with no picture must still get initials.
	public function test_member_without_a_picture_gets_initials_not_the_mystery_person(): void {
		$this->assertTrue( (bool) get_avatar_data( $this->author )['found_avatar'], 'core marks every user with an email as found' );
		$this->assertSame( '', \Jetonomy\Avatar::display_url( $this->author, 64 ), 'no hosted Gravatar known: the caller draws initials' );

		// The Managed by card reads its rows from list_privileged().
		$space = \Jetonomy\Models\Space::create( array( 'category_id' => 1, 'title' => 'Managed ' . uniqid(), 'slug' => 'managed-' . uniqid() ) );
		\Jetonomy\Models\SpaceMember::add( (int) $space, $this->author, 'moderator' );
		$rows = \Jetonomy\Models\SpaceMember::list_privileged( (int) $space );
		$this->assertSame( '', $rows[0]->avatar_url, 'the Managed by card draws initials too' );
	}

	/* ---------------------------------------------------------------- 6. notices, preferences, wizard, activation */

	public function test_host_surfaces_default_to_jetonomy_and_a_host_can_take_each(): void {
		foreach ( array( 'auth', 'notification_prefs', 'digest_prefs', 'setup' ) as $surface ) {
			$this->assertFalse( \Jetonomy\host_owns( $surface ) );
		}
		add_filter( 'jetonomy_host_owns', static fn( $owns, $surface ) => 'notification_prefs' === $surface ? true : $owns, 10, 2 );
		$this->assertTrue( \Jetonomy\host_owns( 'notification_prefs' ) );
		$this->assertFalse( \Jetonomy\host_owns( 'digest_prefs' ), 'the digest stays Jetonomy\'s until the host says it carries it' );
	}

	public function test_activation_redirect_stops_when_the_host_runs_setup(): void {
		set_current_screen( 'dashboard' );
		delete_option( 'jetonomy_setup_complete' );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( 'redirect:' . $location );
			}
		);
		$loader = \Jetonomy\Jetonomy::instance();

		// Without a host the one-shot sends the admin to the wizard.
		set_transient( 'jetonomy_activation_redirect', 1, 60 );
		try {
			$loader->maybe_redirect_to_setup();
			$this->fail( 'the admin should have been redirected to the wizard' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'jetonomy-setup', $e->getMessage() );
		}

		// With a host that runs onboarding, nothing redirects and the one-shot is spent.
		set_transient( 'jetonomy_activation_redirect', 1, 60 );
		add_filter( 'jetonomy_host_owns', static fn( $owns, $surface ) => 'setup' === $surface ? true : $owns, 10, 2 );
		$loader->maybe_redirect_to_setup();
		$this->assertFalse( get_transient( 'jetonomy_activation_redirect' ) );
	}

	public function test_setup_wizard_steps_come_from_the_filter(): void {
		// The view prints wp_head(); a header script an earlier test left queued would name a dependency this page never registers.
		wp_dequeue_script( 'jetonomy-header' );
		wp_deregister_script( 'jetonomy-header' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$render = static function (): string {
			ob_start();
			include JETONOMY_DIR . 'includes/admin/views/setup-wizard.php';
			return (string) ob_get_clean();
		};

		$all = $render();
		$this->assertStringContainsString( 'id="jt-step-1"', $all );
		$this->assertStringContainsString( 'id="jt-step-2"', $all );

		add_filter( 'jetonomy_setup_steps', static fn( $steps ) => array_values( array_diff( $steps, array( 'basics' ) ) ) );
		$no_basics = $render();
		$this->assertStringNotContainsString( 'id="jt-step-1"', $no_basics );
		$this->assertStringNotContainsString( 'id="jt-base-slug"', $no_basics, 'a host that owns the slug removes the slug field' );
		$this->assertStringContainsString( 'id="jt-step-2"', $no_basics );
		remove_all_filters( 'jetonomy_setup_steps' );

		add_filter( 'jetonomy_setup_steps', static fn( $steps ) => array_values( array_diff( $steps, array( 'space' ) ) ) );
		$no_space = $render();
		$this->assertStringContainsString( 'id="jt-step-1"', $no_space );
		$this->assertStringNotContainsString( 'id="jt-step-2"', $no_space );
		remove_all_filters( 'jetonomy_setup_steps' );
	}

	public function test_setup_save_without_space_names_creates_no_space(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$before   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'spaces' ) );
		$_POST    = array(
			'nonce'     => wp_create_nonce( 'jetonomy_setup' ),
			'base_slug' => 'hosted-community',
		);
		$_REQUEST = $_POST;
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static fn() => static function () {
				throw new \RuntimeException( 'ajax-done' );
			}
		);
		ob_start();
		try {
			( new \Jetonomy\Admin\Ajax\Setup_Handler() )->ajax_setup_save();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		ob_end_clean();
		$this->assertSame( $before, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . \Jetonomy\table( 'spaces' ) ), 'the wizard invented no space the host never asked for' );
		$this->assertSame( 'hosted-community', get_option( 'jetonomy_settings' )['base_slug'] );
	}

	public function test_admin_notices_in_the_main_files_need_the_capability_to_act(): void {
		$root = dirname( __DIR__, 2 );
		$pro  = dirname( $root ) . '/jetonomy-pro/jetonomy-pro.php';
		foreach ( array_filter( array( $root . '/jetonomy.php', $pro ), 'file_exists' ) as $file ) {
			$source = (string) file_get_contents( $file );
			// Every notice closure body must check the capability before it prints.
			preg_match_all( "/'admin_notices',\\s*(?:static\\s+)?function\\s*\\(\\)\\s*\\{(.{0,260})/s", $source, $m );
			$this->assertNotEmpty( $m[1], basename( $file ) . ' registers admin notices' );
			foreach ( $m[1] as $body ) {
				$this->assertStringContainsString( "current_user_can( 'activate_plugins' )", $body, basename( $file ) . ' notice must check the capability first' );
			}
		}
	}
}
