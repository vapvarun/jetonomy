<?php
/**
 * Search relevance puts title matches first.
 *
 * The test DB has no FULLTEXT index (temporary tables), so MATCH cannot run
 * here; this pins the ranking the query asks MySQL for. The order itself was
 * checked against the seeded community: "Dark mode for the community on
 * phones" ranked last of 6 for "dark mode" on the MATCH score alone, and ranks
 * above the topics titled only "dark-mode" with the phrase boost.
 *
 * @package Jetonomy\Tests\Unit\Search
 */

namespace Jetonomy\Tests\Unit\Search;

use WP_UnitTestCase;
use Jetonomy\DB\Schema;
use Jetonomy\Search\Fulltext_Search;

class SearchRankingTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
	}

	public function test_relevance_ranks_the_title_phrase_then_title_words_then_the_score(): void {
		global $wpdb;
		$sql     = '';
		$capture = static function ( $query ) use ( &$sql ) {
			if ( false !== strpos( $query, 'AS match_score' ) ) {
				$sql = $query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		$suppress = $wpdb->suppress_errors( true );

		( new Fulltext_Search() )->query(
			array(
				'q'          => 'Dark mode',
				'with_total' => false,
			)
		);

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $capture );

		$this->assertStringContainsString( "(p.title LIKE '%Dark mode%') AS title_phrase", str_replace( $wpdb->placeholder_escape(), '%', $sql ) );
		$this->assertStringContainsString( 'ORDER BY title_phrase DESC, title_hits DESC, match_score DESC', $sql );
	}

	/** The similar-topics list keeps topics that share some of a long title's words; the search page still needs all. */
	public function test_match_any_asks_for_a_share_of_the_words_in_the_title(): void {
		global $wpdb;
		$title   = 'Why do my bees gather outside the hive on warm evenings?';
		$seen    = array();
		$capture = static function ( $query ) use ( &$seen ) {
			if ( false !== strpos( $query, 'AS match_score' ) ) {
				$seen[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		$suppress = $wpdb->suppress_errors( true );
		foreach ( array( 'any', 'all' ) as $match ) {
			$request = new \WP_REST_Request( 'GET', '/jetonomy/v1/search' );
			$request->set_param( 'q', $title );
			$request->set_param( 'match', $match );
			rest_do_request( $request );
		}
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $capture );

		$any = str_replace( $wpdb->placeholder_escape(), '%', $seen[0] );
		$this->assertStringContainsString( "AGAINST('bees* gather* outside* hive* warm* evenings*' IN BOOLEAN MODE)", $any );
		$this->assertStringContainsString( "(p.title LIKE '%evenings%')) >= 2 OR MATCH", $any, 'two of the six words in the title are enough, one is not' );
		$this->assertStringNotContainsString( '>= 2', $seen[1] );
		$this->assertStringNotContainsString( "'bees* gather*", $seen[1], 'the normal search still requires every word' );
	}

	/** The words searched for, as the boolean query and the highlighter both read them. */
	public function test_query_terms_drop_operators_and_short_words(): void {
		$this->assertSame( array( 'dark', 'mode' ), Fulltext_Search::query_terms( '+dark "mode" on' ) );
		$this->assertSame( '+dark* +mode*', Fulltext_Search::build_boolean_query( 'dark mode' ) );
		$this->assertSame( 'QA', Fulltext_Search::build_boolean_query( 'QA' ), 'nothing indexable: the raw query passes through' );
		// InnoDB never indexes its stopwords, so a required "+about*" matched nothing, even a topic's exact title.
		$this->assertSame( '+follow* +just* +spaces* +care*', Fulltext_Search::build_boolean_query( 'Can I follow just the spaces I care about?' ) );
		$this->assertFalse( Fulltext_Search::has_indexable_token( 'what about that' ), 'stopwords only: the LIKE path runs' );
	}
}
