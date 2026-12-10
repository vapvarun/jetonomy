<?php
namespace Jetonomy\Tests\Unit\CLI\Journeys;

use WP_UnitTestCase;
use Jetonomy\CLI\Journey_Result;
use Jetonomy\CLI\Journeys\Space_Journey;
use Jetonomy\Models\Category;
use Jetonomy\Models\Space;
use Jetonomy\Models\SpaceMember;
use Jetonomy\DB\Schema;

/**
 * Exercises every Space_Journey method against the real model layer.
 *
 * Each test provisions a dedicated category under a unique slug suffix so
 * parallel runs inside the same WP test DB don't collide on UNIQUE slug
 * constraints. Journey methods are pure PHP with no WP-CLI coupling, so
 * these tests run through the standard WP_UnitTestCase bootstrap.
 */
class SpaceJourneyTest extends WP_UnitTestCase {

	private Space_Journey $journey;

	private int $category_id;

	private string $suffix;

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();

		$this->journey = new Space_Journey();
		$this->suffix  = uniqid( 'sj_', true );

		$this->category_id = (int) Category::create(
			array(
				'name' => 'SJ Test Category',
				'slug' => 'sj-' . $this->suffix,
			)
		);
	}

	public function test_create_succeeds_with_valid_input(): void {
		$result = $this->journey->create(
			array(
				'title'       => 'General',
				'slug'        => 'general-' . $this->suffix,
				'category_id' => $this->category_id,
				'type'        => 'forum',
				'visibility'  => 'public',
				'join_policy' => 'open',
			)
		);

		$this->assertInstanceOf( Journey_Result::class, $result );
		$this->assertTrue( $result->is_success(), implode( ',', $result->errors ) );
		$this->assertIsInt( $result->data['id'] );
		$this->assertGreaterThan( 0, $result->data['id'] );
		$this->assertSame( $this->category_id, $result->data['category_id'] );
		$this->assertSame( 'forum', $result->data['type'] );
		$this->assertSame( 'public', $result->data['visibility'] );
		$this->assertSame( 'open', $result->data['join_policy'] );
	}

	public function test_create_fails_when_required_fields_missing(): void {
		$result = $this->journey->create(
			array(
				'title' => 'General',
				// slug + category_id intentionally omitted.
			)
		);

		$this->assertFalse( $result->is_success() );
		$this->assertStringContainsString( 'Missing required fields', $result->first_error() );
		$this->assertStringContainsString( 'slug', $result->first_error() );
		$this->assertStringContainsString( 'category_id', $result->first_error() );
	}

	public function test_create_rejects_invalid_join_policy(): void {
		$result = $this->journey->create(
			array(
				'title'       => 'General',
				'slug'        => 'general-' . $this->suffix,
				'category_id' => $this->category_id,
				'join_policy' => 'not-a-policy',
			)
		);

		$this->assertFalse( $result->is_success() );
		$this->assertStringContainsString( 'join_policy', $result->first_error() );
	}

	public function test_type_validation_matches_the_schema_enum(): void {
		$chat = $this->journey->create(
			array(
				'title'       => 'Chat',
				'slug'        => 'chat-' . $this->suffix,
				'category_id' => $this->category_id,
				'type'        => 'chat',
			)
		);
		$this->assertFalse( $chat->is_success(), "'chat' is not in the type ENUM; MySQL would store ''" );
		$this->assertStringContainsString( 'type', $chat->first_error() );

		$feed = $this->journey->create(
			array(
				'title'       => 'Feed',
				'slug'        => 'feed-' . $this->suffix,
				'category_id' => $this->category_id,
				'type'        => 'feed',
			)
		);
		$this->assertTrue( $feed->is_success(), implode( ',', $feed->errors ) );
		$this->assertSame( 'feed', Space::find( (int) $feed->data['id'] )->type );

		$update = $this->journey->update( (int) $feed->data['id'], array( 'type' => 'chat' ) );
		$this->assertFalse( $update->is_success() );
		$this->assertSame( 'feed', Space::find( (int) $feed->data['id'] )->type );
	}

	public function test_create_rejects_invalid_visibility(): void {
		$result = $this->journey->create(
			array(
				'title'       => 'General',
				'slug'        => 'general-' . $this->suffix,
				'category_id' => $this->category_id,
				'visibility'  => 'semi-public',
			)
		);

		$this->assertFalse( $result->is_success() );
		$this->assertStringContainsString( 'visibility', $result->first_error() );
	}

	public function test_update_only_applies_whitelisted_fields(): void {
		$space_id = $this->make_space();

		$result = $this->journey->update(
			$space_id,
			array(
				'title'       => 'New title',
				'category_id' => 99999, // should be silently dropped (not in whitelist).
			)
		);

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( 'title' ), $result->data['updated'] );

		$space = Space::find( $space_id );
		$this->assertSame( 'New title', $space->title );
		$this->assertSame( $this->category_id, (int) $space->category_id );
	}

	/**
	 * Default delete TRANSFERS - it does not remove the row.
	 *
	 * This test previously asserted the row was gone, which was the old
	 * contract: delete() dropped the spaces row and orphaned every child row
	 * across the 21 declared relations. 1.9.3 made transfer the default because
	 * a space holds other members' topics and replies (Basecamp 10119343634),
	 * so the row surviving in an archived state IS the expected result now.
	 */
	public function test_delete_defaults_to_transfer_and_keeps_the_space(): void {
		$space_id = $this->make_space();

		/*
		 * Give the transfer somebody to transfer TO.
		 *
		 * Space::resolve_successor() looks for another space admin and then
		 * falls back to any other user with manage_options, EXCLUDING the
		 * current user. This fixture created neither, so whether the test
		 * passed depended on whether some other test happened to have left an
		 * administrator in the database - ambient state this test does not own.
		 * It was the suite's most frequent intermittent failure for exactly
		 * that reason, and it passed in isolation because the default admin was
		 * then not the current user.
		 *
		 * Naming the successor also makes the test assert something stronger:
		 * not merely that the transfer succeeded, but who it handed the space
		 * to.
		 */
		$heir = self::factory()->user->create( array( 'role' => 'administrator' ) );
		SpaceMember::add( $space_id, $heir, 'admin' );

		$result = $this->journey->delete( $space_id );

		$this->assertTrue( $result->is_success(), implode( ',', $result->errors ) );
		$this->assertSame( $space_id, $result->data['id'] );
		$this->assertSame( 'transfer', $result->data['mode'] );
		$this->assertSame( $heir, (int) $result->data['successor'], 'the space must go to the admin we named' );

		$space = Space::find( $space_id );
		$this->assertNotNull( $space, 'transfer must not delete the space' );
		$this->assertSame( 'archived', $space->status );
		$this->assertNotSame( 0, (int) $space->author_id, 'a transferred space must have an owner' );
	}

	public function test_delete_purge_removes_the_row(): void {
		$space_id = $this->make_space();

		$result = $this->journey->delete( $space_id, 'purge' );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'purge', $result->data['mode'] );
		$this->assertNull( Space::find( $space_id ) );
	}

	public function test_delete_rejects_an_unknown_mode(): void {
		$space_id = $this->make_space();

		$result = $this->journey->delete( $space_id, 'nuke' );

		$this->assertFalse( $result->is_success() );
		$this->assertNotNull( Space::find( $space_id ), 'a rejected mode must not touch the space' );
	}

	public function test_get_returns_row(): void {
		$space_id = $this->make_space();

		$result = $this->journey->get( $space_id );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( $space_id, (int) $result->data['id'] );
		$this->assertArrayHasKey( 'title', $result->data );
	}

	public function test_get_by_slug_returns_row(): void {
		$slug     = 'lookup-' . $this->suffix;
		$space_id = (int) Space::create(
			array(
				'category_id' => $this->category_id,
				'title'       => 'Lookup Space',
				'slug'        => $slug,
				'type'        => 'forum',
				'visibility'  => 'public',
				'join_policy' => 'open',
			)
		);

		// The model sanitizes the slug it stores; look it up by what was stored.
		$slug   = Space::find( $space_id )->slug;
		$result = $this->journey->get_by_slug( $slug );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( $space_id, (int) $result->data['id'] );
		$this->assertSame( $slug, $result->data['slug'] );
	}

	public function test_set_join_policy_persists(): void {
		$space_id = $this->make_space();

		$result = $this->journey->set_join_policy( $space_id, 'approval' );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'approval', $result->data['join_policy'] );

		$space = Space::find( $space_id );
		$this->assertSame( 'approval', $space->join_policy );
	}

	public function test_set_visibility_persists(): void {
		$space_id = $this->make_space();

		$result = $this->journey->set_visibility( $space_id, 'private' );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'private', $result->data['visibility'] );

		$space = Space::find( $space_id );
		$this->assertSame( 'private', $space->visibility );
	}

	public function test_set_settings_merges_not_replaces(): void {
		$space_id = $this->make_space();

		// Seed with initial settings.
		$first = $this->journey->set_settings(
			$space_id,
			array(
				'posts_per_page' => 10,
				'pinned_tag'     => 'welcome',
			)
		);
		$this->assertTrue( $first->is_success() );

		// Merge new key, keep existing ones.
		$second = $this->journey->set_settings( $space_id, array( 'sort' => 'latest' ) );
		$this->assertTrue( $second->is_success() );

		$merged = Space::get_settings( $space_id );
		$this->assertSame( 10, $merged['posts_per_page'] );
		$this->assertSame( 'welcome', $merged['pinned_tag'] );
		$this->assertSame( 'latest', $merged['sort'] );
	}

	public function test_list_by_category_returns_items_and_columns(): void {
		$this->make_space( 'alpha' );
		$this->make_space( 'beta' );

		$result = $this->journey->list_by_category( $this->category_id );

		$this->assertTrue( $result->is_success() );
		$this->assertArrayHasKey( 'items', $result->data );
		$this->assertArrayHasKey( 'columns', $result->data );
		$this->assertGreaterThanOrEqual( 2, count( $result->data['items'] ) );
		$this->assertContains( 'id', $result->data['columns'] );
		$this->assertContains( 'title', $result->data['columns'] );
		$this->assertContains( 'join_policy', $result->data['columns'] );
	}

	/**
	 * Create a space fixture with a unique slug.
	 *
	 * @param string $prefix Slug prefix so callers can create multiple per test.
	 */
	private function make_space( string $prefix = 'fix' ): int {
		return (int) Space::create(
			array(
				'category_id' => $this->category_id,
				'title'       => 'Fixture ' . $prefix . ' ' . $this->suffix,
				'slug'        => $prefix . '-' . uniqid( '', true ),
				'type'        => 'forum',
				'visibility'  => 'public',
				'join_policy' => 'open',
			)
		);
	}

	public function test_create_rejects_hidden_with_open_join_policy(): void {
		$result = $this->journey->create(
			array(
				'title'       => 'Hidden Open',
				'slug'        => 'hidden-open-' . $this->suffix,
				'category_id' => $this->category_id,
				'visibility'  => 'hidden',
				'join_policy' => 'open',
			)
		);
		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'invite', strtolower( implode( ' ', $result->errors ) ) );
	}

	public function test_create_accepts_hidden_with_invite_join_policy(): void {
		$result = $this->journey->create(
			array(
				'title'       => 'Hidden Invite',
				'slug'        => 'hidden-invite-' . $this->suffix,
				'category_id' => $this->category_id,
				'visibility'  => 'hidden',
				'join_policy' => 'invite',
			)
		);
		$this->assertTrue( $result->success );
	}

	public function test_update_rejects_flipping_visibility_to_hidden_with_open_policy(): void {
		$id     = $this->make_space( 'flip' ); // public + open
		$result = $this->journey->update( $id, array( 'visibility' => 'hidden' ) );
		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'invite', strtolower( implode( ' ', $result->errors ) ) );
	}

	public function test_update_accepts_flipping_visibility_to_hidden_after_invite(): void {
		$id = $this->make_space( 'flip2' );
		$ok = $this->journey->update( $id, array( 'join_policy' => 'invite' ) );
		$this->assertTrue( $ok->success );
		$result = $this->journey->update( $id, array( 'visibility' => 'hidden' ) );
		$this->assertTrue( $result->success );
	}

	public function test_set_join_policy_rejects_open_on_hidden_space(): void {
		$id = $this->make_space( 'sjp' );
		$this->journey->update( $id, array( 'join_policy' => 'invite' ) );
		$this->journey->update( $id, array( 'visibility' => 'hidden' ) );
		$result = $this->journey->set_join_policy( $id, 'open' );
		$this->assertFalse( $result->success );
	}

	public function test_set_visibility_rejects_hidden_on_open_space(): void {
		$id     = $this->make_space( 'sv' );
		$result = $this->journey->set_visibility( $id, 'hidden' );
		$this->assertFalse( $result->success );
	}

	public function test_a_space_change_refused_by_a_plugin_is_reported_as_failed_not_done(): void {
		$id     = (int) Space::create(
			array(
				'title'       => 'Refused',
				'slug'        => 'refused-' . $this->suffix,
				'category_id' => $this->category_id,
				'visibility'  => 'public',
			)
		);
		$refuse = static fn( $proceed ) => new \WP_Error( 'refused', 'This forum follows its Space.', array( 'status' => 409 ) );
		add_filter( 'jetonomy_before_update_space', $refuse );

		foreach ( array(
			'set_visibility'  => array( $id, 'private' ),
			'set_join_policy' => array( $id, 'approval' ),
			'update'          => array( $id, array( 'visibility' => 'private' ) ),
		) as $method => $args ) {
			$result = $this->journey->$method( ...$args );
			$this->assertFalse( $result->success, "$method reports the refusal, not success." );
		}
		$refused_rule = \Jetonomy\Models\AccessRule::enforce_gate_on_public_space( $id, 'membership' );
		remove_filter( 'jetonomy_before_update_space', $refuse );

		$this->assertFalse( $refused_rule, 'An access rule that cannot privatise the space does not claim it did.' );
		$this->assertSame( 'public', Space::find( $id )->visibility );
	}
}
