<?php
/**
 * The one AI seam: core AI Client when a Connector can answer, the legacy adapter chain otherwise, and a plain status.
 *
 * core_state() / core_chat() are stubbed (no real Connector on the bench), so this proves routing and wording, not a
 * live provider call.
 *
 * @package Jetonomy\Tests\Pro
 */

namespace Jetonomy\Tests\Pro;

use WP_UnitTestCase;
use Jetonomy\Adapters\Adapter_Registry;
use Jetonomy_Pro\Extensions\Ai\AI_Client;
use Jetonomy_Pro\Extensions\Ai\Usage_Tracker;

class AiCoreSeamTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! defined( 'JETONOMY_PRO_VERSION' ) ) {
			$this->markTestSkipped( 'Jetonomy Pro is not active.' );
		}
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-usage-tracker.php';
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-ai-client.php';
		$this->reset_adapters();
	}

	public function tear_down(): void {
		$this->reset_adapters();
		parent::tear_down();
	}

	private function reset_adapters(): void {
		$p = new \ReflectionProperty( Adapter_Registry::class, 'ai' );
		$p->setValue( null, array() );
	}

	/** Client with a scripted core state and a recording core_chat(). */
	private function client( array $state, ?\Throwable $fail = null ): object {
		return new class( new Usage_Tracker( array() ), $state, $fail ) extends AI_Client {
			public array $core_calls = array();
			private array $forced;
			private ?\Throwable $fail;
			public function __construct( $tracker, array $state, ?\Throwable $fail ) {
				parent::__construct( array( 'fallback_chain' => array( 'ollama' ) ), $tracker );
				$this->forced = $state;
				$this->fail   = $fail;
			}
			protected function core_state(): array {
				return $this->forced;
			}
			protected function core_chat( array $messages, array $options = array() ): array {
				$this->core_calls[] = $messages;
				if ( $this->fail ) {
					throw $this->fail;
				}
				return array(
					'content'  => '{"ok":true}',
					'usage'    => array(
						'prompt_tokens'     => 3,
						'completion_tokens' => 2,
						'total_tokens'      => 5,
					),
					'model'    => 'm1',
					'provider' => 'connector-x',
				);
			}
		};
	}

	private function legacy_adapter(): void {
		Adapter_Registry::register_ai(
			'ollama',
			new class() implements \Jetonomy\Adapters\AI_Adapter {
				public function is_active(): bool {
					return true; }
				public function get_id(): string {
					return 'ollama'; }
				public function get_name(): string {
					return 'Ollama'; }
				public function chat( array $messages, array $options = array() ): array {
					return array(
						'content' => 'legacy',
						'usage'   => array(),
						'model'   => 'l',
					);
				}
				public function embed( string $text, array $options = array() ): array {
					return array(); }
				public function get_models(): array {
					return array(); }
				public function test(): array {
					return array( 'ok' => true ); }
			}
		);
	}

	public function test_core_client_is_used_when_a_connector_can_answer(): void {
		$this->legacy_adapter();
		$c   = $this->client(
			array(
				'usable' => true,
				'reason' => 'ok',
			)
		);
		$res = $c->chat(
			'summary',
			array(
				array(
					'role'    => 'user',
					'content' => 'hi',
				),
			)
		);

		$this->assertCount( 1, $c->core_calls, 'The prompt goes through the core seam.' );
		$this->assertSame( 'connector-x', $res['provider'] );
		$this->assertTrue( $c->is_available() );
		$this->assertSame( 'core', $c->status()['path'] );
	}

	public function test_legacy_adapter_runs_unchanged_when_core_is_not_usable(): void {
		$this->legacy_adapter();
		$c   = $this->client(
			array(
				'usable' => false,
				'reason' => 'no_connector',
			)
		);
		$res = $c->chat(
			'summary',
			array(
				array(
					'role'    => 'user',
					'content' => 'hi',
				),
			)
		);

		$this->assertSame( array(), $c->core_calls );
		$this->assertSame( 'legacy', $res['content'] );
		$status = $c->status();
		$this->assertSame( 'legacy', $status['path'] );
		$this->assertStringContainsString( 'Settings > Connectors', $status['message'] );
		$this->assertStringContainsString( 'never deleted', $status['message'] );
	}

	public function test_a_core_failure_falls_through_to_the_legacy_chain(): void {
		$this->legacy_adapter();
		$c   = $this->client(
			array(
				'usable' => true,
				'reason' => 'ok',
			),
			new \RuntimeException( 'rate limited' )
		);
		$res = $c->chat(
			'summary',
			array(
				array(
					'role'    => 'user',
					'content' => 'hi',
				),
			),
			array(),
			array()
		);

		$this->assertSame( 'legacy', $res['content'], 'Keys already saved keep working when the Connector errors.' );
	}

	public function test_status_says_plainly_when_nothing_can_answer(): void {
		$c = $this->client(
			array(
				'usable' => false,
				'reason' => 'unsupported_wp',
			)
		);
		$this->assertFalse( $c->is_available() );
		$s = $c->status();
		$this->assertSame( 'none', $s['path'] );
		$this->assertStringContainsString( 'below 7.0', $s['message'] );
		$this->assertStringContainsString( 'Settings > Connectors', $s['message'] );
	}

	public function test_real_core_state_reports_ai_disabled_via_core_filter(): void {
		if ( ! function_exists( 'wp_supports_ai' ) ) {
			$this->markTestSkipped( 'WordPress below 7.0.' );
		}
		add_filter( 'wp_supports_ai', '__return_false' );
		$c = new AI_Client( array(), new Usage_Tracker( array() ) );
		$this->assertSame( 'ai_disabled', $c->status()['reason'] );
		$this->assertFalse( $c->status()['core_usable'] );
	}

	/** The admin "Test connection" route answers ok with provider and model from the live path, and says why when it cannot. */
	public function test_test_connection_route_reports_the_live_path(): void {
		require_once JETONOMY_PRO_DIR . 'includes/extensions/ai/class-extension.php';
		$ext = ( new \ReflectionClass( \Jetonomy_Pro\Extensions\Ai\Extension::class ) )->newInstanceWithoutConstructor();
		$set = static function ( $client ) use ( $ext ): void {
			$p = new \ReflectionProperty( \Jetonomy_Pro\Extensions\Ai\Extension::class, 'client' );
			$p->setValue( $ext, $client );
		};

		$set( $this->client( array( 'usable' => true, 'reason' => 'ok' ) ) );
		$ok = $ext->rest_test_connection()->get_data();
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 'connector-x', $ok['provider'] );
		$this->assertSame( 'm1', $ok['model'] );

		$set( $this->client( array( 'usable' => false, 'reason' => 'no_connector' ) ) );
		$no = $ext->rest_test_connection()->get_data();
		$this->assertFalse( $no['ok'] );
		$this->assertNotSame( '', $no['message'] );
	}
}
