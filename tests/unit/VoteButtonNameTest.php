<?php
/**
 * P4: a toggle's accessible name never changes with its state (aria-pressed carries it).
 *
 * @package Jetonomy
 */

namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;

class VoteButtonNameTest extends WP_UnitTestCase {

	public function test_vote_attrs_name_is_the_same_active_or_not(): void {
		$this->assertSame( jetonomy_vote_attrs( 'up', true ), jetonomy_vote_attrs( 'up', false ) );
		$this->assertStringNotContainsString( 'Remove', jetonomy_vote_attrs( 'down', true ) );
	}
}
