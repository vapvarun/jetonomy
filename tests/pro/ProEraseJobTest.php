<?php
/**
 * Pro's rows leave through Free's account-delete job (`jetonomy_erase_user_pass`), and Pro no longer hooks the
 * WordPress delete hooks itself. Also: the dependency notices in both main files are for administrators only.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;

class ProEraseJobTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		Schema::create_tables();
	}

	public function test_the_erase_job_removes_pro_rows_slice_by_slice(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$p    = $wpdb->prefix . 'jt_pro_';
		$user = self::factory()->user->create();

		$wpdb->insert(
			$p . 'badges',
			array(
				'name'       => 'B',
				'slug'       => 'erase-job-b',
				'tier'       => 'gold',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$wpdb->insert(
			$p . 'user_badges',
			array(
				'user_id'   => $user,
				'badge_id'  => $wpdb->insert_id,
				'earned_at' => '2026-10-01 10:00:00',
			)
		);
		$wpdb->insert(
			$p . 'push_subscriptions',
			array(
				'user_id'    => $user,
				'endpoint'   => 'https://push.example.org/job',
				'p256dh'     => 'k',
				'auth'       => 'a',
				'created_at' => '2026-10-01 10:00:00',
			)
		);

		wp_delete_user( $user );

		// Free queues the job; with no scheduler running in a test, the fallback or the cron entry carries it. Drive it directly.
		for ( $page = 1, $guard = 0; $guard < 50; $page++, $guard++ ) {
			do_action( \Jetonomy\Privacy::ERASE_HOOK, $user, get_current_blog_id(), $page );
		}

		foreach ( array( 'user_badges', 'push_subscriptions' ) as $table ) {
			$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}{$table} WHERE user_id = %d", $user ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->assertSame( 0, $left, "{$table} rows survived the member's account delete." );
		}
	}

	public function test_pro_no_longer_hooks_the_core_delete_actions_itself(): void {
		$this->assertNotFalse( has_filter( 'jetonomy_erase_user_pass' ), 'Pro joins Free through the extension filter.' );
		$source = (string) file_get_contents( dirname( JETONOMY_PRO_FILE ) . '/includes/class-privacy.php' );
		foreach ( array( 'delete_user', 'remove_user_from_blog', 'wpmu_delete_user' ) as $hook ) {
			$this->assertDoesNotMatchRegularExpression( "/add_action\\(\\s*'{$hook}'/", $source, "Pro must not hook {$hook}: Free owns the job." );
		}
	}

	public function test_dependency_notices_are_for_administrators_only(): void {
		$source = (string) file_get_contents( dirname( JETONOMY_PRO_FILE ) . '/jetonomy-pro.php' );
		$this->assertSame( substr_count( $source, "'admin_notices'," ), substr_count( $source, "current_user_can( 'activate_plugins' )" ) );
	}
}
