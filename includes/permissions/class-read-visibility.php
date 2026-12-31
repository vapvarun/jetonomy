<?php
/**
 * The SQL form of "may the current viewer read this private topic or reply", shared by every list and search.
 *
 * The PHP twins are Permission_Engine::can_read_post() and can_read_reply(). Lists, counts and the built-in search
 * add these fragments to their WHERE, so one promise holds everywhere: a private topic or reply is only found by
 * someone who may read it. (Until 2.2.2 they lived on Fulltext_Search, which only made sense for that one engine.)
 *
 * @package Jetonomy
 */

namespace Jetonomy\Permissions;

defined( 'ABSPATH' ) || exit;

final class Read_Visibility {

	/**
	 * Private-topic guard: a private topic is found only by its author and by space staff. A topic of a member waiting
	 * for their account to be deleted is found by nobody but them and site admins, replies under it included.
	 *
	 * @param int|null $space_id Space context, or null for a global list.
	 * @param string   $alias    Posts table alias (e.g. 'p'); '' if unaliased.
	 * @return array{0:string,1:array} [ where fragment, params ]; an empty fragment when the viewer may read them all.
	 */
	public static function post_clause( ?int $space_id, string $alias = '' ): array {
		$col       = '' !== $alias ? $alias . '.' : '';
		$viewer_id = get_current_user_id();
		$paused    = \Jetonomy\Privacy::hidden_sql( "{$col}author_id", $viewer_id );

		if ( $space_id && Permission_Engine::is_space_privileged( $viewer_id, $space_id ) ) {
			return array( $paused, array() );
		}
		$and = '' !== $paused ? " AND {$paused}" : '';
		if ( $viewer_id > 0 ) {
			return array( "({$col}is_private = 0 OR {$col}author_id = %d){$and}", array( $viewer_id ) );
		}
		return array( "{$col}is_private = 0{$and}", array() );
	}

	/**
	 * Private-reply guard: found only by its author, the topic author, space staff and site admins. Expects aliases
	 * r (replies) and p (posts).
	 *
	 * @param int|null $space_id Space context, or null for a global list.
	 * @return array{0:string,1:array} [ where fragment, params ]; an empty fragment when the viewer may read them all.
	 */
	public static function reply_clause( ?int $space_id ): array {
		$viewer_id = get_current_user_id();
		if ( user_can( $viewer_id, 'manage_options' )
			|| ( $space_id && Permission_Engine::is_space_privileged( $viewer_id, $space_id ) ) ) {
			return array( '', array() );
		}
		if ( $viewer_id > 0 ) {
			return array( '(r.is_private = 0 OR r.author_id = %d OR p.author_id = %d)', array( $viewer_id, $viewer_id ) );
		}
		return array( 'r.is_private = 0', array() );
	}
}
