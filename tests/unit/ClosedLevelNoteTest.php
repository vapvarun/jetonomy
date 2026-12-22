<?php
namespace Jetonomy\Tests\Unit;

use WP_UnitTestCase;
use Jetonomy\Adapters\Adapter_Registry;
use Jetonomy\Adapters\Membership_Adapter;

/**
 * QA card 10627395345: a level that still exists but is closed on the provider's side (Learnomy Community off) gets
 * the adapter's own note on the space's rule, so the owner is not told to delete the one rule that lets people back.
 */
class ClosedLevelNoteTest extends WP_UnitTestCase {

	public function test_an_adapter_can_explain_a_closed_level(): void {
		Adapter_Registry::register_membership(
			'closed_probe',
			new class() implements Membership_Adapter {
				public function is_active(): bool { return true; } // phpcs:ignore
				public function get_user_levels( int $user_id ): array { return array(); } // phpcs:ignore
				public function user_has_level( int $user_id, string $level_id ): bool { return false; } // phpcs:ignore
				public function get_all_levels(): array { return array(); } // phpcs:ignore
				public function get_level_label( string $level_id ): string { return 'cp_1' === $level_id ? 'Course' : $level_id; } // phpcs:ignore
				public function register_hooks(): void {} // phpcs:ignore
				public function level_prefixes(): array { return array( 'cp_' => 'Course' ); } // phpcs:ignore
				public function level_available( string $level_id ): bool { return false; } // phpcs:ignore
				public function level_closed_note( string $level_id ): string { return 'cp_1' === $level_id ? 'Switched off.' : ''; } // phpcs:ignore
			}
		);

		$this->assertSame( 'Switched off.', Adapter_Registry::membership_level_closed_note( 'cp_1' ) );
		$this->assertSame( '', Adapter_Registry::membership_level_closed_note( 'cp_999' ), 'Gone, not closed: the delete advice stays.' );
		$this->assertSame( '', Adapter_Registry::membership_level_closed_note( 'nobody_owns_this_1' ) );
	}
}
