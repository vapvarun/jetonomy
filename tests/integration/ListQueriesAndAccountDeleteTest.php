<?php
/**
 * Card 10634790883: lists do not cost queries per row, a search with extra ids keeps the FULLTEXT index, and "Delete my
 * account" runs as a job that continues where it stopped.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Integration;

use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\JoinRequest;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Privacy;
use Jetonomy\Queue;
use Jetonomy\Search\Fulltext_Search;

class ListQueriesAndAccountDeleteTest extends \WP_UnitTestCase {

	private int $category;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->category = (int) Category::create( array( 'name' => 'Lists', 'slug' => 'lists-' . uniqid() ) );
		$this->member   = self::factory()->user->create();
		foreach ( \Jetonomy\Permissions\Capabilities::all() as $cap ) {
			if ( 'jetonomy_manage_settings' !== $cap ) {
				get_user_by( 'id', $this->member )->add_cap( $cap );
			}
		}
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		Queue::set_clock( null );
		parent::tear_down();
	}

	private function space( array $args = array() ): int {
		$id = Space::create( array_merge( array( 'title' => 'S', 'slug' => 's-' . uniqid(), 'category_id' => $this->category, 'visibility' => 'public', 'author_id' => 1 ), $args ) );
		return (int) $id;
	}

	/** @return array{0:int,1:array} Queries used, items. */
	private function get( string $route, array $params ): array {
		global $wpdb;
		wp_cache_flush();
		wp_set_current_user( $this->member );
		$request = new \WP_REST_Request( 'GET', '/jetonomy/v1' . $route );
		$request->set_query_params( $params );
		$before   = $wpdb->num_queries;
		$response = rest_do_request( $request );
		$used     = $wpdb->num_queries - $before;
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return array( $used, $response->get_data()['data'] );
	}

	public function test_a_longer_drafts_page_costs_no_more_queries(): void {
		$space = $this->space();
		for ( $i = 0; $i < 40; $i++ ) {
			$this->assertIsInt( Post::create( array( 'space_id' => $space, 'author_id' => $this->member, 'title' => "Draft {$i}", 'slug' => "draft-{$i}-" . uniqid(), 'content' => '<p>x</p>', 'status' => 'draft' ) ) );
		}
		$this->get( '/posts/drafts', array( 'limit' => 5 ) );
		[ $few ]          = $this->get( '/posts/drafts', array( 'limit' => 5 ) );
		[ $many, $items ] = $this->get( '/posts/drafts', array( 'limit' => 40 ) );
		$this->assertCount( 40, $items );
		$this->assertLessThanOrEqual( $few + 6, $many, "5 drafts: {$few} queries, 40 drafts: {$many}" );
	}

	public function test_a_longer_spaces_page_costs_no_more_queries_and_knows_the_waiting_requests(): void {
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->space( array( 'join_policy' => 'approval' ) );
		}
		JoinRequest::create_request( $ids[3], $this->member );
		JoinRequest::create_request( $ids[4], self::factory()->user->create() );

		$this->get( '/spaces', array( 'limit' => 5 ) );
		[ $few ]          = $this->get( '/spaces', array( 'limit' => 5 ) );
		[ $many, $items ] = $this->get( '/spaces', array( 'limit' => 30 ) );
		$waiting          = array_column( array_filter( $items, static fn( $s ) => $s['viewer_join_pending'] ), 'id' );
		$this->assertSame( array( $ids[3] ), array_values( $waiting ), 'only the member\'s own request counts' );
		$this->assertLessThanOrEqual( $few + 6, $many, "5 spaces: {$few} queries, 30 spaces: {$many}" );
	}

	/**
	 * The test tables are temporary, so they have no FULLTEXT index and MATCH cannot run: this pins the query. On
	 * 200,000 topics "MATCH OR id IN" read half the table, this form reads only the found topics.
	 */
	public function test_extra_ids_are_asked_once_and_keep_the_full_text_index(): void {
		global $wpdb;
		$space = $this->space();
		$post  = fn( string $title, array $more = array() ): int => (int) Post::create( array_merge( array( 'space_id' => $space, 'author_id' => $this->member, 'title' => $title, 'slug' => sanitize_title( $title ) . uniqid(), 'content' => '<p>text</p>' ), $more ) );
		$hit   = $post( 'QA' );
		$extra = $post( 'Nothing alike' );
		$draft = $post( 'Hidden draft', array( 'status' => 'draft' ) );
		$post( 'Unrelated' );
		$asked = 0;
		add_filter(
			'jetonomy_search_extra_post_ids',
			static function () use ( &$asked, $extra, $hit, $draft ) {
				++$asked;
				return array( $extra, $hit, $draft );
			}
		);

		$short = ( new Fulltext_Search() )->query( array( 'q' => 'QA' ) );
		$this->assertEqualsCanonicalizing( array( $hit, $extra ), array_map( static fn( $p ) => (int) $p->id, $short['items'] ), 'the draft stays out' );
		$this->assertSame( 2, $short['total'] );
		$this->assertSame( 1, $asked, 'once per search' );

		$sent = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$sent ) {
				if ( str_contains( $sql, 'AGAINST' ) ) {
					$sent[] = $sql;
				}
				return $sql;
			}
		);
		$quiet = $wpdb->suppress_errors( true );
		( new Fulltext_Search() )->query( array( 'q' => 'zeppelin' ) );
		$wpdb->suppress_errors( $quiet );
		$this->assertCount( 2, $sent, 'the page and its total' );
		foreach ( $sent as $sql ) {
			$this->assertStringContainsString( ' UNION SELECT p.id FROM ', $sql );
			$this->assertDoesNotMatchRegularExpression( '/BOOLEAN MODE\) OR /', $sql );
		}
	}

	private function confirmed_request(): int {
		$filed = Privacy::request_account_deletion( get_user_by( 'id', $this->member ) );
		$this->assertSame( 'request-pending', $filed['status'] );
		do_action( 'user_request_action_confirmed', $filed['request_id'] );
		return $filed['request_id'];
	}

	public function test_confirming_queues_the_deletion_and_a_slice_continues_where_the_last_stopped(): void {
		$id = $this->confirmed_request();
		$this->assertTrue( Queue::is_queued( Privacy::FINISH_HOOK, array( $id, 0, 1 ) ) );
		$this->assertNotFalse( get_userdata( $this->member ), 'nothing is deleted in the page request' );
		$this->assertSame( 'request-confirmed', Privacy::request_account_deletion( get_user_by( 'id', $this->member ) )['status'] );

		$now   = 1000.0;
		$pages = array();
		Queue::set_clock( static function () use ( &$now ) {
			return $now;
		} );
		$slow = static function ( string $email, int $page ) use ( &$now, &$pages ): array {
			$pages[] = $page;
			$now    += 15; // Two pages fill a slice.
			return array( 'items_removed' => true, 'items_retained' => false, 'messages' => array(), 'done' => 5 === $page );
		};
		add_filter( 'wp_privacy_personal_data_erasers', static fn(): array => array( 'broken' => 'x', 'slow' => array( 'callback' => $slow ) ), 99 );

		$args = array( $id, 0, 1 );
		for ( $slice = 1; $slice <= 3; $slice++ ) {
			$this->assertNotFalse( get_userdata( $this->member ), "still there before slice {$slice}" );
			Queue::cancel( Privacy::FINISH_HOOK, $args );
			do_action_ref_array( Privacy::FINISH_HOOK, $args );
			$next = array_values( Queue::pending_args( Privacy::FINISH_HOOK ) );
			$args = $next[0] ?? array();
		}
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $pages, 'every page once' );
		$this->assertSame( array(), $args, 'nothing left to run' );
		$this->assertFalse( get_userdata( $this->member ) );
		$this->assertSame( 'request-completed', get_post_status( $id ) );
	}

	public function test_a_failing_eraser_is_logged_and_the_owner_can_finish(): void {
		$id = $this->confirmed_request();
		add_filter( 'wp_privacy_personal_data_erasers', static fn(): array => array( 'bad' => array( 'callback' => static fn() => throw new \RuntimeException( 'no table' ) ) ), 99 );
		$file = tempnam( sys_get_temp_dir(), 'jt' );
		$old  = ini_set( 'error_log', $file );
		do_action( Privacy::FINISH_HOOK, $id, 0, 1 );
		ini_set( 'error_log', (string) $old );
		$this->assertStringContainsString( 'no table', (string) file_get_contents( $file ) );
		$this->assertNotFalse( get_userdata( $this->member ) );
		$this->assertSame( 'request-confirmed', get_post_status( $id ) );
	}

	public function test_a_later_slice_that_lost_the_member_says_so_unless_the_request_is_done(): void {
		$id = $this->confirmed_request();
		wp_update_user( array( 'ID' => $this->member, 'user_email' => 'changed@example.org' ) );
		$file = tempnam( sys_get_temp_dir(), 'jt' );
		$old  = ini_set( 'error_log', $file );
		do_action( Privacy::FINISH_HOOK, $id, 1, 1 );
		$log = (string) file_get_contents( $file );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'request-completed' ) );
		do_action( Privacy::FINISH_HOOK, $id, 1, 1 );
		ini_set( 'error_log', (string) $old );
		$this->assertStringContainsString( "request {$id} is not finished", $log );
		$this->assertSame( $log, (string) file_get_contents( $file ), 'a finished request logs nothing' );
		$this->assertNotFalse( get_userdata( $this->member ) );
	}

	public function test_an_unconfirmed_or_owner_filed_request_never_runs(): void {
		$filed = Privacy::request_account_deletion( get_user_by( 'id', $this->member ) );
		do_action( Privacy::FINISH_HOOK, $filed['request_id'], 0, 1 );
		$this->assertNotFalse( get_userdata( $this->member ), 'not confirmed' );

		$other = self::factory()->user->create_and_get();
		$owner = wp_create_user_request( $other->user_email, 'remove_personal_data' );
		do_action( 'user_request_action_confirmed', $owner );
		$this->assertFalse( Queue::is_queued( Privacy::FINISH_HOOK, array( $owner, 0, 1 ) ) );
		do_action( Privacy::FINISH_HOOK, $owner, 0, 1 );
		$this->assertNotFalse( get_userdata( $other->ID ), 'filed by the owner' );
	}
}
