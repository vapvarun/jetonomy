<?php
/**
 * Language (2.2.0): AI prompts and adapter errors follow the SITE language, a translated phrase is capitalised
 * in any alphabet, and a Pro notification type (announcement) is rebuilt in the reader's language.
 *
 * Skipped automatically when Jetonomy Pro is not active.
 *
 * @package Jetonomy\Tests\Pro
 */
namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Models\Category;
use Jetonomy\Models\Post;
use Jetonomy\Models\Space;
use Jetonomy\Notifications\Message_Composer;

class LanguageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-usage-tracker.php';
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-ai-client.php';
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-moderator.php';
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-batch-reviewer.php';
	}

	private function prompt_of( string $class, array $ctor ): string {
		$ref = new \ReflectionClass( $class );
		$obj = $ref->newInstanceWithoutConstructor();
		foreach ( $ctor as $prop => $value ) {
			$p = $ref->getProperty( $prop );
			$p->setValue( $obj, $value );
		}
		$m = $ref->getMethod( 'build_system_prompt' );
		return (string) $m->invoke( $obj );
	}

	public function test_ai_prompts_ask_for_the_site_language(): void {
		add_filter( 'locale', static fn() => 'de_DE' );
		$moderator = $this->prompt_of( \Jetonomy_Pro\Extensions\Ai\Moderator::class, array( 'settings' => array() ) );
		$batch     = $this->prompt_of( \Jetonomy_Pro\Extensions\Ai\Batch_Reviewer::class, array( 'features' => array() ) );
		foreach ( array(
			'moderator'      => $moderator,
			'batch reviewer' => $batch,
		) as $who => $prompt ) {
			$this->assertStringContainsString( 'de_DE', $prompt, $who );
			$this->assertStringContainsString( 'keep JSON keys and fixed values', $prompt, $who );
		}
		remove_all_filters( 'locale' );
		$this->assertStringContainsString( 'en_US', \Jetonomy_Pro\ai_language_instruction() );
	}

	public function test_adapter_errors_are_translatable_in_the_site_language(): void {
		add_filter(
			'gettext',
			static fn( $t, $orig, $domain ) => 'jetonomy-pro' === $domain ? 'SITELANG ' . $t : $t,
			10,
			3
		);
		require_once JETONOMY_PRO_DIR . 'includes/adapters/class-anthropic-ai-adapter.php';
		try {
			( new \Jetonomy_Pro\Adapters\Anthropic_AI_Adapter( array() ) )->chat( array() );
			$this->fail( 'A provider with no key must refuse.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'SITELANG ', $e->getMessage() );
		}
	}

	public function test_a_translated_phrase_is_capitalised_in_any_alphabet(): void {
		$this->assertSame( 'Élite', \Jetonomy\upper_first( 'élite' ) );
		$this->assertSame( 'Über uns', \Jetonomy\upper_first( 'über uns' ) );
		// The notification-type label a translator started with a lowercase word.
		add_filter( 'gettext', static fn( $t, $orig ) => 'New activity where you follow' === $orig ? 'ärger, wo du folgst' : $t, 10, 2 );
		$types = \Jetonomy\Notifications\Community_Notification_Contract::filter_types( array() );
		$this->assertStringStartsWith( 'Ä', $types['new_post_in_sub']['label'] );
	}

	public function test_a_site_announcement_reads_in_the_readers_language_and_survives_a_deleted_topic(): void {
		Schema::create_tables();
		$space = Space::create(
			array(
				'title'       => 'Ann',
				'slug'        => 'ann-' . uniqid(),
				'category_id' => Category::create(
					array(
						'name' => 'A',
						'slug' => 'a-' . uniqid(),
					)
				),
				'visibility'  => 'public',
			)
		);
		$user  = self::factory()->user->create();
		$post  = (int) Post::create(
			array(
				'space_id'  => $space,
				'author_id' => $user,
				'title'     => 'Maintenance',
				'content'   => 'x',
				'status'    => 'publish',
			)
		);
		$row   = (object) array(
			'user_id'         => $user,
			'actor_id'        => 0,
			'actor_anonymous' => 0,
			'type'            => 'announcement',
			'object_type'     => 'post',
			'object_id'       => $post,
			'message'         => 'Announcement: Old title',
		);

		if ( ! has_filter( 'jetonomy_notification_message' ) ) {
			// The extension is not switched on in this stack: register its composer the way its boot does.
			require_once JETONOMY_PRO_DIR . 'includes/extensions/site-announcements/class-extension.php';
			$ext = ( new \ReflectionClass( \Jetonomy_Pro\Extensions\Site_Announcements\Extension::class ) )->newInstanceWithoutConstructor();
			add_filter( 'jetonomy_notification_message', array( $ext, 'compose_notification_message' ), 10, 2 );
		}
		add_filter( 'gettext', static fn( $t, $orig, $domain ) => 'jetonomy-pro' === $domain && 'Announcement: %s' === $orig ? 'Ankuendigung: %s' : $t, 10, 3 );
		$this->assertSame( 'Ankuendigung: Maintenance', Message_Composer::compose( clone $row ) );

		$gone            = clone $row;
		$gone->object_id = $post + 9999;
		$this->assertSame( 'Announcement: Old title', Message_Composer::compose( $gone ), 'a deleted topic keeps the stored sentence' );
	}
}
