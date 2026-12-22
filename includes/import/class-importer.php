<?php
/**
 * Abstract base importer.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Import;

defined( 'ABSPATH' ) || exit;

use Jetonomy\Models\Attachment;
use Jetonomy\Models\Category;
use Jetonomy\Models\Import_Map;
use Jetonomy\Models\Space;
use Jetonomy\Models\Post;
use Jetonomy\Models\Reply;
use Jetonomy\Models\UserProfile;
use function Jetonomy\now;
use function Jetonomy\table;

abstract class Importer {

	public array $id_map    = array();
	protected array $errors = array();
	protected int $imported = 0;

	/**
	 * Topic and reply ids created since take_created() was last called.
	 *
	 * @var array{topic: int[], reply: int[]}
	 */
	protected array $created = array(
		'topic' => array(),
		'reply' => array(),
	);
	protected int $skipped  = 0;

	/**
	 * Source rows an earlier run already brought over, recognised and skipped.
	 *
	 * Kept apart from $skipped, which means "could not import": an owner
	 * re-running an import needs to read "40 already imported" as the
	 * guarantee it is, not as 40 failures.
	 *
	 * @var int
	 */
	protected int $already = 0;

	/**
	 * jt_import_map rows this run wrote for content an earlier run (or a release
	 * before the map existed) had already imported: recognised, not created.
	 *
	 * @var int
	 */
	protected int $adopted = 0;

	/**
	 * Replies an earlier release imported flat that this run re-threaded.
	 *
	 * @var int
	 */
	protected int $rethreaded = 0;

	/**
	 * Source rows left out because their parent was not imported, per type.
	 *
	 * A reply whose topic is pending, spam or trashed at the source is not
	 * imported, on purpose. Counted apart from failures so the owner can be
	 * told why ("52 replies ... their topic was not imported") instead of
	 * reading "nothing was skipped" beside a source count that does not add up.
	 *
	 * @var array<string,int> 'topic' | 'reply' => count.
	 */
	protected array $orphans = array();

	/**
	 * Placeholder id recorded in the id map during a dry run.
	 *
	 * A dry run creates nothing, so there is no real id to map - but the map is
	 * still how a child row checks that its parent was handled. Mapping 0 made
	 * every one of those checks fail: `! $mapped` cannot tell "parent was never
	 * imported" from "dry run, nothing was created", so a clean dry run reported
	 * an error per topic and per reply.
	 *
	 * Negative so it can never collide with a real auto-increment id, and truthy
	 * so the existing parent checks read correctly without touching each one.
	 * Only ever reaches the map: every create is already guarded by $dry_run.
	 */
	protected const DRY_RUN_ID = -1;

	protected bool $dry_run = false;

	/**
	 * Whether this importer actually honours a dry run.
	 *
	 * Import_Manager sets dry_run on whatever importer it is handed, but only
	 * bbPress guards its writes with it. Asgaros and wpforo contain no dry_run
	 * reference at all, so `--dry-run` there ran a REAL import - Asgaros calls
	 * Category::create() as the first statement of run(). An importer must
	 * opt in by overriding this, so the default can only ever fail safe.
	 *
	 * @return bool
	 */
	public function supports_dry_run(): bool {
		return false;
	}

	/**
	 * Enable or disable dry-run mode.
	 *
	 * In dry-run mode, no records are written to the database.
	 * Import counts are still incremented to simulate the result.
	 */
	public function set_dry_run( bool $dry_run ): void {
		$this->dry_run = $dry_run;
	}

	abstract public function get_source_name(): string;
	abstract public function is_source_available(): bool;
	abstract public function get_source_stats(): array;
	abstract public function run( array $options = array() ): array;

	/**
	 * Get the total count of records to import.
	 *
	 * Used to calculate progress percentage, so it must count every row the
	 * batches report as processed - the profiles phase included, or progress
	 * runs past 100%.
	 */
	abstract public function get_total_count(): int;

	/**
	 * Is the source forum plugin itself running?
	 *
	 * Deliberately separate from is_source_available(), which only asks
	 * whether there is data to import. Importers read the source tables
	 * directly, so an owner who deactivated (or deleted) the old forum can
	 * still import - often the only copy of that content left is in those
	 * tables. The screen says "plugin not active" instead of pretending the
	 * plugin is there, or hiding content the owner can still rescue.
	 *
	 * Third-party importers that do not override it are treated as active.
	 *
	 * @return bool
	 */
	public function is_source_active(): bool {
		return true;
	}

	/**
	 * Run a single batch of the import.
	 *
	 * @param string $phase   Current phase: 'forums', 'topics', 'replies', 'profiles', 'recount'.
	 * @param int    $offset     Where to start this batch.
	 * @param int    $batch_size How many records per batch.
	 * @return array{phase: string, offset: int, done: bool, processed: int}
	 */
	abstract public function run_batch( string $phase, int $offset, int $batch_size ): array;

	/**
	 * Wall-clock deadline for the current batch, or 0.0 when unbounded.
	 *
	 * @var float
	 */
	protected float $deadline = 0.0;

	/**
	 * Start this batch's time budget.
	 *
	 * Rows are cheap; their media is not. Registering one 4000x3000 forum photo costs
	 * ~0.9s, nearly all of it wp_generate_attachment_metadata() regenerating every
	 * thumbnail size. At the default 500-row batch that is minutes of CPU against a
	 * 30s max_execution_time, so an image-heavy forum times out — and a batch that
	 * dies half-way is worse than slow: the id map is only persisted when the batch
	 * completes, so resuming replays rows that were already written and DUPLICATES
	 * the customer's posts.
	 *
	 * So the batch stops itself at a row boundary before the request dies, persists
	 * what it did, and reports the exact number of rows consumed. The next call picks
	 * up from there. Slow imports get more batches, not lost or duplicated content.
	 */
	protected function start_budget(): void {
		/**
		 * Seconds a single import batch may spend before it stops at a row boundary.
		 *
		 * @param float $seconds Default 15.
		 */
		$seconds        = (float) apply_filters( 'jetonomy_import_batch_seconds', 15.0 );
		$this->deadline = microtime( true ) + max( 1.0, $seconds );
	}

	/**
	 * Has this batch used up its time budget?
	 */
	protected function budget_spent(): bool {
		return $this->deadline > 0.0 && microtime( true ) >= $this->deadline;
	}

	/**
	 * Save progress to wp_options for polling.
	 */
	public function save_progress( array $progress ): void {
		update_option( 'jetonomy_import_progress', $progress, false );
	}

	/**
	 * Get current import progress.
	 */
	public static function get_progress(): array {
		return get_option(
			'jetonomy_import_progress',
			array(
				'status'    => 'idle',
				'phase'     => '',
				'processed' => 0,
				'total'     => 0,
				'percent'   => 0,
				'message'   => '',
			)
		);
	}

	/**
	 * Clear stored import progress.
	 */
	public static function clear_progress(): void {
		delete_option( 'jetonomy_import_progress' );
	}

	/**
	 * Reset all transient state left by a previous run before a fresh import.
	 *
	 * The batch driver only cleared the id_map + processed counter on a
	 * COMPLETED run, so an import that was closed or timed out left them behind.
	 * The next run then inherited a stale id_map — whose generic 'forum'/'topic'
	 * keys are shared across ALL three sources, so a parent could resolve to the
	 * previous source's object — and a non-zero processed counter that skewed the
	 * progress %. The driver now calls this on a fresh/restart click (never on a
	 * resume or a mid-run board hand-off). Subclasses override to also drop their
	 * own source-specific resume options, calling parent::reset_run_state() first.
	 */
	public function reset_run_state(): void {
		// Delete the legacy id-map option (see load_mapped()) so a run aborted on an
		// older version leaves nothing behind.
		delete_option( 'jetonomy_import_id_map' );
		delete_option( 'jetonomy_import_total_processed' );
		delete_option( 'jetonomy_import_errors' );
		delete_option( 'jetonomy_import_tally' );
		$this->id_map = array();
	}

	/**
	 * Slug this importer records its rows under in jt_import_map.
	 *
	 * Every bundled importer overrides it. The default '' opts out, so a
	 * third-party importer registered through `jetonomy_importers` before the
	 * map existed keeps working exactly as it did.
	 *
	 * @return string
	 */
	protected function map_source(): string {
		return '';
	}

	/**
	 * Which of this batch's source rows did an earlier run already import?
	 *
	 * THE one "already imported?" check every importer uses, so a re-run adds
	 * only what is missing and never duplicates. One lookup per batch, not per
	 * row: jt_import_map first, then - for rows it does not know - the legacy
	 * fingerprint match for content imported before the map existed (see
	 * Import_Map::match_legacy()). Legacy matches are written back to the map,
	 * so each one is inferred once and exact from then on.
	 *
	 * @param string $type 'space', 'post' or 'reply'.
	 * @param array  $rows source_id => legacy fingerprint (see match_legacy()).
	 * @return array source_id => existing Jetonomy id. Rows not imported yet are absent.
	 */
	protected function find_imported( string $type, array $rows ): array {
		$source = $this->map_source();
		if ( '' === $source || ! $rows ) {
			return array();
		}

		$found  = Import_Map::find_many( $source, $type, array_keys( $rows ) );
		$legacy = Import_Map::match_legacy( $source, $type, array_diff_key( $rows, $found ) );

		if ( $legacy && ! $this->dry_run ) {
			Import_Map::record_many( $source, $type, $legacy );
			$this->adopted += count( $legacy );
		}

		return $found + $legacy;
	}

	/**
	 * Load this batch's parents from jt_import_map into the in-memory id map.
	 *
	 * Every batch runs in its own request, so the id map starts empty. It used
	 * to be carried between batches in one option that held EVERY mapping made
	 * so far - reloaded and rewritten per batch, so a 500k-reply forum wrote a
	 * ~10 MB option a thousand times. jt_import_map already records every row
	 * an import created, so a batch now asks it for just the parents its own
	 * rows point at: one indexed lookup of at most batch-size ids.
	 *
	 * Ids already in memory (created earlier in this request, or by run(),
	 * which keeps the whole import in one process) are not looked up again.
	 *
	 * @param string $key  id map type, e.g. 'forum', 'topic', 'reply'.
	 * @param string $type jt_import_map object_type: 'space', 'post', 'reply', 'category'.
	 * @param array  $ids  Local id map key => jt_import_map source id.
	 * @return void
	 */
	protected function load_mapped( string $key, string $type, array $ids ): void {
		$ids = array_diff_key( $ids, $this->id_map[ $key ] ?? array() );
		if ( ! $ids || '' === $this->map_source() ) {
			return;
		}

		$found = Import_Map::find_many( $this->map_source(), $type, array_values( $ids ) );
		foreach ( $ids as $local => $source_id ) {
			if ( isset( $found[ (string) $source_id ] ) ) {
				$this->id_map[ $key ][ $local ] = $found[ (string) $source_id ];
			}
		}
	}

	/**
	 * Count a row left out because its parent was not imported.
	 *
	 * @param string $type 'topic' or 'reply'.
	 * @return void
	 */
	protected function skip_orphan( string $type ): void {
		++$this->skipped;
		$this->orphans[ $type ] = ( $this->orphans[ $type ] ?? 0 ) + 1;
	}

	/**
	 * A slug that reads cleanly in the address bar.
	 *
	 * Source slugs are WordPress-style, so an emoji or symbol in a forum title
	 * arrives percent-encoded ("off-topic-cafe-%e2%98%95"). Letters, combining
	 * marks and digits of any script are kept (WordPress encodes those too, and
	 * browsers show them decoded); everything else is dropped. The marks (\p{M})
	 * matter: Indic vowel signs and viramas (हिंदी, বাংলা, தமிழ்) and decomposed
	 * Latin accents are marks, not letters, and dropping them broke every word
	 * into fragments. sanitize_title() -> remove_accents() then folds accented
	 * Latin, NFD included, to plain ASCII.
	 *
	 * Used for NEW rows only. Legacy recognition still matches the slug an
	 * earlier release wrote verbatim.
	 *
	 * @param string $slug Source slug or title.
	 * @return string Clean slug; '' when nothing sluggable is left.
	 */
	protected static function clean_slug( string $slug ): string {
		// Decomposed (NFD) Latin accents: remove_accents() folds them only when
		// PHP has intl, and without it they survived as percent-encoded marks
		// ("nai%cc%88ve"). Dropping a mark after a Latin letter gives the same
		// ASCII remove_accents() would; marks on other scripts are kept.
		$slug = (string) preg_replace( '/(\p{Latin})\p{Mn}+/u', '$1', urldecode( $slug ) );
		return sanitize_title( (string) preg_replace( '/[^\p{L}\p{M}\p{N}\-]+/u', '-', $slug ) );
	}

	/**
	 * A source title, name or description as plain text.
	 *
	 * Sources store these HTML-escaped (WordPress keeps a bbPress title as
	 * "Plugins &amp; themes"); Jetonomy stores plain text and escapes on output,
	 * so an entity left in place is shown literally. Decoded first, then
	 * stripped, so an escaped tag in the source never becomes live markup.
	 *
	 * @param string|null $text Source value.
	 */
	protected static function plain_text( ?string $text ): string {
		return wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); // decode-ok: wp_strip_all_tags() runs after the decode, so the result is plain text.
	}

	/**
	 * Record that a source row produced a Jetonomy row.
	 *
	 * @param string     $type      'space', 'post', 'reply'.
	 * @param int|string $source_id Source primary key.
	 * @param int        $object_id Jetonomy id just created.
	 * @return void
	 */
	protected function remember( string $type, $source_id, int $object_id ): void {
		if ( '' !== $this->map_source() && ! $this->dry_run ) {
			Import_Map::record( $this->map_source(), $type, $source_id, $object_id );
			if ( 'post' === $type || 'reply' === $type ) {
				$this->created[ 'post' === $type ? 'topic' : 'reply' ][] = $object_id;
			}
		}
	}

	/**
	 * Topics and replies this importer created since the last call, then forget them.
	 *
	 * Only rows created now: one an earlier run mapped is skipped before remember(), so a re-run
	 * returns nothing.
	 *
	 * @since 2.1.0
	 *
	 * @return array{topic: int[], reply: int[]}
	 */
	public function take_created(): array {
		$created       = $this->created;
		$this->created = array(
			'topic' => array(),
			'reply' => array(),
		);
		return $created;
	}

	/**
	 * The category this source's spaces are filed under, created only when needed.
	 *
	 * Resolution order: the category this importer recorded, then the one a pre-map
	 * import used, then a new one. Callers ask for it only when a forum actually has to be
	 * created, so a re-run that finds nothing new creates nothing (and no empty "Imported
	 * from ..." category is left behind).
	 *
	 * @param string $key         Map key for the category ('default', or a board key).
	 * @param string $slug_prefix Category slug, e.g. 'imported-bbpress' (suffixed -1, -2
	 *                            when taken). Pre-map imports appended a timestamp; the
	 *                            prefix is what recognises their categories and spaces
	 *                            (Import_Map::legacy_category(), match_legacy()).
	 * @param array  $args        Category::create() args (name, description, ...).
	 * @return int Category id.
	 */
	protected function import_category( string $key, string $slug_prefix, array $args ): int {
		if ( $this->dry_run ) {
			return self::DRY_RUN_ID;
		}

		$source = $this->map_source();
		$cat_id = '' === $source ? 0 : Import_Map::find( $source, 'category', $key );
		if ( $cat_id ) {
			return $cat_id;
		}

		$cat_id = Import_Map::legacy_category( $slug_prefix );
		if ( $cat_id ) {
			++$this->adopted;
		} else {
			$cat_id = (int) Category::create( array_merge( $args, array( 'slug' => $slug_prefix ) ) );
		}

		$this->remember( 'category', $key, $cat_id );

		return $cat_id;
	}

	/**
	 * Created vs already-there counts for this request, for the batch driver.
	 *
	 * @return array{imported:int, already:int, adopted:int, rethreaded:int, orphans:array<string,int>}
	 */
	public function get_tally(): array {
		return array(
			'imported'   => $this->imported,
			'already'    => $this->already,
			'adopted'    => $this->adopted,
			'rethreaded' => $this->rethreaded,
			'orphans'    => $this->orphans,
		);
	}

	/**
	 * Rows this source has in jt_import_map: THE number "already imported" means.
	 *
	 * The pre-run note, the completion result, the Last imported line and Past
	 * imports all count this, so they cannot disagree (they had: 2,313 / 2,314
	 * / 2,312 on one screen, because each counted source rows its own way).
	 *
	 * @return int 0 for an importer that keeps no map.
	 */
	public function mapped_count(): int {
		return '' === $this->map_source() ? 0 : Import_Map::count_for_source( $this->map_source() );
	}

	/**
	 * Restate a finished run's imported / already in jt_import_map rows.
	 *
	 * Already is the rows mapped before the run (what the pre-run note said)
	 * plus rows this run only recognised; imported is the rows it added. So the
	 * next pre-run note is exactly already + imported. Dry runs and importers
	 * without a map keep their own counts.
	 *
	 * @param array $tally  get_tally()/results() shape, possibly accumulated across batches.
	 * @param int   $before mapped_count() taken before the run's first batch.
	 * @return array The tally with imported and already restated.
	 */
	public function settle_tally( array $tally, int $before ): array {
		if ( '' === $this->map_source() || $this->dry_run ) {
			return $tally;
		}
		$adopted           = (int) ( $tally['adopted'] ?? 0 );
		$added             = max( 0, $this->mapped_count() - $before );
		$tally['imported'] = max( 0, $added - $adopted );
		$tally['already']  = $before + min( $adopted, $added );
		return $tally;
	}

	/**
	 * The owner-facing sentences for a tally: already imported, re-threaded,
	 * and left out because their parent was not imported.
	 *
	 * The one wording the Import screen, the Past imports record and
	 * `wp jetonomy import` all print, so they cannot tell the owner different
	 * stories about the same run.
	 *
	 * @param array $tally get_tally()/results() shape, possibly accumulated across batches.
	 * @return string[] Translated sentences; empty when there is nothing to say.
	 */
	public static function describe_tally( array $tally ): array {
		$lines   = array();
		$already = (int) ( $tally['already'] ?? 0 );
		$thread  = (int) ( $tally['rethreaded'] ?? 0 );
		$orphans = (array) ( $tally['orphans'] ?? array() );

		// A re-run that found everything already brought over says so first, instead of reading as "imported 0".
		if ( isset( $tally['imported'] ) && 0 === (int) $tally['imported'] && $already > 0 && 0 === $thread && ! array_filter( $orphans ) ) {
			$lines[] = __( 'Nothing new to import: everything from this source was already brought over.', 'jetonomy' );
		}
		if ( $already > 0 ) {
			/* translators: %s: number of items a previous import already brought over. */
			$lines[] = sprintf( _n( '%s item was already imported and was skipped.', '%s items were already imported and were skipped.', $already, 'jetonomy' ), number_format_i18n( $already ) );
		}
		if ( $thread > 0 ) {
			/* translators: %s: number of replies with their label, e.g. "3 replies". */
			$lines[] = sprintf( _n( '%s from an earlier import had its threading restored.', '%s from an earlier import had their threading restored.', $thread, 'jetonomy' ), \Jetonomy\count_label( (int) $thread, 'reply' ) );
		}

		$topics = (int) ( $orphans['topic'] ?? 0 );
		if ( $topics > 0 ) {
			/* translators: %s: number of topics left out. */
			$lines[] = sprintf( _n( '%s topic was not imported because its forum was not imported (for example, the forum is a draft or in the trash).', '%s topics were not imported because their forum was not imported (for example, the forum is a draft or in the trash).', $topics, 'jetonomy' ), number_format_i18n( $topics ) ); // jt-terms-ok: bbPress's own topics and forums in the source site, not imported content.
		}
		$replies = (int) ( $orphans['reply'] ?? 0 );
		if ( $replies > 0 ) {
			/* translators: %s: number of replies left out. */
			$lines[] = sprintf( _n( '%s reply was not imported because its topic was not imported (for example, the topic is pending, spam or in the trash).', '%s replies were not imported because their topic was not imported (for example, the topic is pending, spam or in the trash).', $replies, 'jetonomy' ), number_format_i18n( $replies ) ); // jt-terms-ok: bbPress's own replies and topics in the source site, not imported content.
		}

		return $lines;
	}

	/**
	 * Map an old ID to a new ID.
	 */
	protected function map_id( string $type, $old_id, int $new_id ): void {
		$this->id_map[ $type ][ $old_id ] = $new_id;
	}

	/**
	 * Plain-language notes about what an import will actually do.
	 *
	 * These notes tell an owner that closed topics and private forums are included, that
	 * a private forum's members get imported, or that this source has been imported
	 * before - all of which matters BEFORE committing to a one-way migration.
	 *
	 * Importers add their own notes to these; the base says only whether this
	 * source has been imported before.
	 *
	 * @return string[] Short sentences, already translated.
	 */
	public function get_import_notes(): array {
		$already = $this->mapped_count();
		if ( $already <= 0 ) {
			return array();
		}
		return array(
			sprintf(
				/* translators: %s: number of previously imported items. */
				_n( 'This source has been imported before (%s item). Running it again adds only what is missing and does not duplicate anything.', 'This source has been imported before (%s items). Running it again adds only what is missing and does not duplicate anything.', $already, 'jetonomy' ),
				number_format_i18n( $already )
			),
		);
	}

	protected function get_mapped_id( string $type, $old_id ): ?int {
		return $this->id_map[ $type ][ $old_id ] ?? null;
	}

	/**
	 * Order forum-like rows so every parent appears before its children.
	 *
	 * An importer creates one space per source forum and records old id -> new id
	 * as it goes, so a child can only resolve its parent's new space id if the
	 * parent was created first. Source order never guarantees that — bbPress
	 * forums are WP posts ordered by menu_order/ID, and a sub-forum routinely
	 * carries a LOWER post ID than its parent.
	 *
	 * Breadth-first from the roots. Anything orphaned (its parent id points at a
	 * row that isn't in the set) is appended so it still imports, flat, rather
	 * than being dropped — losing a customer's content is worse than losing its
	 * nesting. Cycles can never reach the queue, so they fall out as orphans too
	 * rather than spinning.
	 *
	 * Every source's forum rows are id + parent-id shaped, but the column names
	 * differ (bbPress: ID/post_parent, wpForo: forumid/parentid, Asgaros:
	 * id/parent_forum), so the keys are passed in. That difference is the only
	 * reason this ever got copied per importer — and copying it is why bbPress
	 * never received the fix wpForo got.
	 *
	 * @param object[] $rows       Source forum rows.
	 * @param string   $id_key     Property holding the row's own id.
	 * @param string   $parent_key Property holding the row's parent id (0 = root).
	 * @return object[] Same rows, parents first.
	 */
	protected function sort_rows_parents_first( array $rows, string $id_key, string $parent_key ): array {
		$indexed  = array();
		$children = array();

		foreach ( $rows as $row ) {
			$id                    = (int) $row->$id_key;
			$indexed[ $id ]        = $row;
			$parent                = (int) ( $row->$parent_key ?? 0 );
			$children[ $parent ][] = $id;
		}

		$ordered = array();
		$queue   = $children[0] ?? array();

		while ( ! empty( $queue ) ) {
			$id = array_shift( $queue );
			if ( ! isset( $indexed[ $id ] ) ) {
				continue;
			}
			$ordered[] = $indexed[ $id ];
			// Drop it from the pool so it can't be emitted twice and so whatever
			// remains at the end is exactly the orphan/cycle set.
			unset( $indexed[ $id ] );
			if ( ! empty( $children[ $id ] ) ) {
				array_splice( $queue, 0, 0, $children[ $id ] );
			}
		}

		foreach ( $indexed as $leftover ) {
			$ordered[] = $leftover;
		}

		return $ordered;
	}

	/**
	 * Ensure a user profile exists.
	 */
	protected function ensure_profile( int $user_id ): void {
		UserProfile::find_or_create( $user_id );
	}

	/**
	 * Log an error.
	 */
	protected function log_error( string $type, $id, string $message ): void {
		$this->errors[] = array(
			'type'    => $type,
			'id'      => $id,
			'message' => $message,
		);
	}

	/**
	 * Get import results.
	 */
	protected function results(): array {
		return array(
			'source'     => $this->get_source_name(),
			'imported'   => $this->imported,
			'skipped'    => $this->skipped,
			'already'    => $this->already,
			'adopted'    => $this->adopted,
			'rethreaded' => $this->rethreaded,
			'orphans'    => $this->orphans,
			'errors'     => $this->errors,
			'dry_run'    => $this->dry_run,
		);
	}

	/**
	 * Non-fatal errors logged during this batch — e.g. an attachment whose file
	 * could not be recovered from the old forum's uploads.
	 *
	 * The run_batch() call logs these into the per-request instance; the AJAX handler
	 * reads this AFTER each batch and accumulates them, so a skipped file is reported
	 * to the customer instead of vanishing behind a green "Import complete!".
	 *
	 * @return array<int,array{type:string,id:mixed,message:string}>
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Attachments
	//
	// Shared by every importer: forums store an attachment as markup inside the
	// post body, so migrating one means (1) recovering the file, (2) linking it
	// to the new post/reply, and (3) taking the source's markup back out of the
	// body — otherwise the reader sees the attachment twice, once as Jetonomy's
	// own attachment UI and once as the old forum's leftover HTML.
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Attachments are stored in FREE from 1.7.1 on, so an import always has
	 * somewhere to put them.
	 *
	 * Always true; kept only so a caller can still ask.
	 */
	protected function attachments_available(): bool {
		return true;
	}

	/**
	 * Resolve a URL from an old forum body to the file's path inside uploads/.
	 *
	 * The single place any importer turns a source URL into a path. A naive `strpos()`
	 * against `$uploads['baseurl']` is wrong against real forum markup:
	 *
	 *   - wpForo writes attachment hrefs PROTOCOL-RELATIVE (`//host/path`). Its
	 *     folder map builds a `url//` key with `preg_replace('#^https?:#i','',$url)`
	 *     (wpforo.php:499) and the attachment markup uses it (hooks.php:2432). A
	 *     prefix compare against `https://host/...` fails on every one of them.
	 *   - Bodies written before an http -> https move still carry `http://`.
	 *   - Bodies written before a domain change still carry the old host.
	 *
	 * All three are the same file sitting in this site's uploads dir, so we match on
	 * the PATH and ignore scheme/host entirely.
	 *
	 * Containment is enforced with realpath(): `uploads/wpforo/../../../wp-config.php`
	 * is a valid path under the prefix and file_exists() would say yes. Registering
	 * that as a media item would hand an attacker (any member who could type an <img>
	 * years ago) arbitrary file registration — and, once someone deletes it from the
	 * Media screen, arbitrary file DELETION, since wp_delete_attachment( $id, true )
	 * unlinks whatever _wp_attached_file points at.
	 *
	 * @param string $file_url URL as it appears in the source body.
	 * @return string Absolute path inside uploads/, or '' if it is not one.
	 */
	protected function resolve_upload_path( string $file_url ): string {
		if ( '' === $file_url ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		$url_path  = (string) wp_parse_url( $file_url, PHP_URL_PATH );
		$base_path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( '' === $url_path || '' === $base_path || 0 !== strpos( $url_path, $base_path . '/' ) ) {
			return '';
		}

		$relative  = rawurldecode( substr( $url_path, strlen( $base_path ) ) );
		$candidate = $uploads['basedir'] . $relative;

		$real = realpath( $candidate );
		$root = realpath( $uploads['basedir'] );
		if ( false === $real || false === $root || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
			return ''; // Missing, or escaping uploads/ via `../`.
		}

		return $real;
	}

	/**
	 * Public URL for a file we resolved inside uploads/.
	 */
	protected function upload_path_to_url( string $path ): string {
		$uploads = wp_get_upload_dir();
		$root    = realpath( $uploads['basedir'] );
		if ( false === $root || 0 !== strpos( $path, $root ) ) {
			return '';
		}

		return $uploads['baseurl'] . str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $root ) ) );
	}

	/**
	 * Resolve a source attachment to a WordPress media ID, importing it if needed.
	 *
	 * @param int    $known_media_id Media ID the source already recorded, or 0.
	 * @param string $file_url       Public URL of the file on the old forum.
	 * @param string $file_name      Original file name, for the media title.
	 * @return int WP attachment ID, or 0 if the file could not be recovered.
	 */
	protected function ensure_media_id( int $known_media_id, string $file_url, string $file_name = '' ): int {
		// The source already registered it in the media library — reuse it. Do NOT
		// re-import: that would duplicate every file on a re-run.
		if ( $known_media_id > 0 && 'attachment' === get_post_type( $known_media_id ) ) {
			return $known_media_id;
		}

		// The file already lives inside this site's uploads dir (the old forum put it
		// there), so there is nothing to download — we register what is on disk.
		$path = $this->resolve_upload_path( $file_url );
		if ( '' === $path ) {
			return 0;
		}

		$canonical_url = $this->upload_path_to_url( $path );
		if ( '' === $canonical_url ) {
			return 0;
		}

		// Already registered under a different code path? Don't create a second row.
		$existing = attachment_url_to_postid( $canonical_url );
		if ( $existing ) {
			return (int) $existing;
		}

		// Refuse anything WordPress would not accept as an upload. Falling back to
		// application/octet-stream would turn "WP rejects this file type" into "register it
		// anyway" and make a planted `../../../wp-config.php` reachable.
		$filetype = wp_check_filetype( basename( $path ), null );
		if ( empty( $filetype['type'] ) ) {
			$this->log_error( 'attachment', $file_url, __( 'Disallowed file type', 'jetonomy' ) );
			return 0;
		}

		// wp_generate_attachment_metadata() reaches into all three of these for
		// audio/video (wp_read_video_metadata() lives in media.php). wpForo's own
		// copy of this code requires all three; the live path only happens to work
		// because admin-ajax loads them.
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$attach_id = wp_insert_attachment(
			array(
				'guid'           => $canonical_url,
				'post_mime_type' => $filetype['type'],
				'post_title'     => $file_name ?: basename( $path ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$path
		);

		if ( ! $attach_id ) {
			return 0; // wp_insert_attachment() returns 0 on failure.
		}

		wp_update_attachment_metadata( $attach_id, wp_generate_attachment_metadata( $attach_id, $path ) );

		return (int) $attach_id;
	}

	/**
	 * Link a recovered media item to an imported post or reply.
	 *
	 * Attachments moved to free in 1.7.1, so this always links via the free
	 * Attachment model regardless of whether Pro is active (Pro only adds the
	 * upload UI + download URL on top of the same table). Returns false only when
	 * there is no media id to link.
	 *
	 * @param string $object_type   'post' or 'reply'.
	 * @param int    $object_id     Jetonomy post/reply id.
	 * @param int    $attachment_id WP media ID.
	 * @param int    $sort          Display order.
	 */
	protected function link_attachment( string $object_type, int $object_id, int $attachment_id, int $sort = 0 ): bool {
		if ( ! $attachment_id ) {
			return false;
		}

		// Idempotent (unique key on object_type+object_id+attachment_id), so a
		// resumed or re-run import cannot double-attach the customer's file.
		return Attachment::link( $object_type, $object_id, $attachment_id, $sort ) > 0;
	}

	/**
	 * Register every file a post body references out of the old forum's upload
	 * folder into the WP media library.
	 *
	 * Separate from the attachment box: this is the image someone pasted *into* the
	 * text. It survives the import untouched (wp_kses_post keeps <img> and <a>), so
	 * the post still renders and the migration looks clean — but the file is not a
	 * media-library item. It is invisible in Media, a media-only backup or host
	 * migration leaves it behind, and nothing tells the owner that deleting the old
	 * forum's upload folder will 404 every image in every migrated post.
	 *
	 * Registering it makes WordPress the owner of the file, which is the whole point
	 * of migrating. We do NOT move, copy, or REWRITE anything:
	 *
	 *   - The file is already inside uploads/, so copying it would double the disk
	 *     footprint of a forum whose attachments run to gigabytes.
	 *   - The body is not touched. An inline image comes across with the body for
	 *     free — wp_kses_post keeps <img> — and its URL is already correct, because
	 *     we import from the old forum's tables in the SAME database on the SAME
	 *     site. (A body carrying an old domain only happens if the site was moved,
	 *     and that is fixed by `wp search-replace`, which rewrites the source forum's
	 *     tables too — verified. If someone skipped that step, every URL on their
	 *     whole site is broken, not just the forum's, and papering over it here would
	 *     be the wrong place.)
	 *
	 * Not rewriting is a feature, not laziness: every attachment bug we have shipped
	 * came from mutating post content.
	 *
	 * Deliberately keyed on the source forum's own folder (e.g. `wpforo`) rather than
	 * all of uploads/: a body may also reference genuine media-library URLs, including
	 * WP-generated `-800x600` sizes, which must not be re-registered as new items.
	 *
	 * Schema-free by design — it reads URLs out of the body, so it covers files put
	 * there by an addon we do not have (wpForo's paid attachments addon) as well as
	 * ones we do.
	 *
	 * @param string $body        Post body HTML.
	 * @param string $path_prefix Folder under uploads/ owned by the source forum.
	 * @return int Files now tracked in the media library.
	 */
	protected function register_body_media( string $body, string $path_prefix ): int {
		$path_prefix = trim( $path_prefix, '/' );
		if ( '' === $body || '' === $path_prefix || false === strpos( $body, $path_prefix . '/' ) ) {
			return 0;
		}

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return 0;
		}

		$base_path = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( '' === $base_path ) {
			return 0;
		}
		// Only files under the source forum's own folder. Trailing slash matters:
		// without it `wpforo` would also swallow `wpforo-backup/`.
		$prefix = $base_path . '/' . $path_prefix . '/';

		if ( ! preg_match_all( '#(?:src|href)=[\'"]([^\'"]+)[\'"]#i', $body, $matches ) ) {
			return 0;
		}

		$registered = 0;
		$seen       = array();

		foreach ( array_unique( $matches[1] ) as $found ) {
			$raw_url = html_entity_decode( $found, ENT_QUOTES, 'UTF-8' ); // decode-ok: a URL matched against the uploads path; not printed.

			// Match on the path: the body may carry a protocol-relative URL (wpForo
			// writes those) or an http:// one on a site now on https.
			$url_path = (string) wp_parse_url( $raw_url, PHP_URL_PATH );
			if ( '' === $url_path || 0 !== strpos( $url_path, $prefix ) ) {
				continue;
			}

			if ( isset( $seen[ $url_path ] ) ) {
				continue;
			}
			$seen[ $url_path ] = true;

			if ( $this->ensure_media_id( 0, $raw_url ) ) {
				++$registered;
			}
		}

		return $registered;
	}
}
