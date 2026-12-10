<?php
/**
 * One shared level-URL helper: MemberPress (Free) resolves through it.
 *
 * @package Jetonomy\Tests
 */

namespace Jetonomy\Tests\Unit\Adapters;

use Jetonomy\Adapters\Adapter_Url;
use Jetonomy\Adapters\MemberPress_Adapter;
use WP_UnitTestCase;

class AdapterUrlTest extends WP_UnitTestCase {

	public function test_published_post_resolves_and_draft_does_not(): void {
		$live  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$this->assertSame( get_permalink( $live ), Adapter_Url::post_permalink( 'mepr_' . $live, 'mepr_' ) );
		$this->assertSame( '', Adapter_Url::post_permalink( 'mepr_' . $draft, 'mepr_' ) );
		$this->assertSame( '', Adapter_Url::post_permalink( 'other_' . $live, 'mepr_' ) );
	}

	/** @covers-existing */
	public function test_memberpress_adapter_uses_the_helper(): void {
		$live    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$adapter = new MemberPress_Adapter();

		$this->assertSame( get_permalink( $live ), $adapter->get_level_url( 'mepr_' . $live ) );
		$this->assertSame( '', $adapter->get_level_url( 'mepr_0' ) );
	}
}
