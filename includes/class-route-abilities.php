<?php
/**
 * Abilities that run a Jetonomy REST route: one table, one run step.
 *
 * Whatever an administrator can do in the admin screens, their AI tools can do when asked (owner,
 * 23 Dec 2026). Where a REST route already does the job, the ability sends that route the request,
 * so the route's own checks, hooks and notifications run (one door). Jetonomy Pro adds its rows
 * through the jetonomy_abilities_rest_table filter.
 *
 * @package Jetonomy
 * @since   2.2.3
 */

namespace Jetonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Route abilities.
 */
class Route_Abilities {

	/** Rows per page when the caller sends none (abilities standard, rule 21). */
	public const PER_PAGE = 10;

	/** Most rows one call returns. */
	public const MAX_PER_PAGE = 100;

	/** Long text in a list row is cut to about this many characters. */
	public const EXCERPT = 200;

	/**
	 * The table, built once at registration.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static $rows = null;

	/**
	 * Register every row as an ability. Runs on wp_abilities_api_init, after the other Jetonomy abilities.
	 */
	public static function register(): void {
		self::$rows = null;
		foreach ( self::rows() as $name => $row ) {
			wp_register_ability( $name, self::ability( (string) $name, $row ) );
		}
	}

	/**
	 * Why a row needs confirm: true beyond a delete. 'sends' reaches members or an outside address,
	 * 'member' changes what a member may do. Null when it needs none of its own.
	 *
	 * @param string $name Ability name.
	 */
	public static function confirm_reason( string $name ): ?string {
		$reason = self::rows()[ $name ]['confirm'] ?? null;
		return is_string( $reason ) ? $reason : null;
	}

	/**
	 * Whether a row's answer carries text members wrote.
	 *
	 * @param string $name Ability name.
	 */
	public static function member_text( string $name ): bool {
		return ! empty( self::rows()[ $name ]['member_text'] );
	}

	/**
	 * Whether a row reaches beyond the site (an outside address or an AI provider).
	 *
	 * @param string $name Ability name.
	 */
	public static function open_world( string $name ): bool {
		return ! empty( self::rows()[ $name ]['open_world'] );
	}

	/**
	 * The table: ability name => row.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function rows(): array {
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		$id    = static fn( string $what ): array => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'required'    => true,
			/* translators: %s: what the id names. */
			'description' => sprintf( __( 'Id of the %s.', 'jetonomy' ), $what ),
		);
		$text  = static fn( string $about ): array => array(
			'type'        => 'string',
			'description' => $about,
		);
		$admin = static fn( string $page, array $args = array() ): string => add_query_arg( array( 'page' => $page ) + $args, admin_url( 'admin.php' ) );

		$category_props = array(
			'name'        => $text( __( 'Category name.', 'jetonomy' ) ),
			'slug'        => $text( __( 'Address part. Made from the name when left out.', 'jetonomy' ) ),
			'description' => $text( __( 'Description.', 'jetonomy' ) ),
			'parent_id'   => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'Parent category id, or 0 for none.', 'jetonomy' ),
			),
			'visibility'  => array(
				'type'        => 'string',
				'enum'        => array( 'public', 'private', 'hidden' ),
				'description' => __( 'Who sees the category.', 'jetonomy' ),
			),
			'sort_order'  => array(
				'type'        => 'integer',
				'description' => __( 'Position in the list, lowest first.', 'jetonomy' ),
			),
		);
		$category_row   = array(
			'id'          => array( 'type' => 'integer' ),
			'name'        => array( 'type' => 'string' ),
			'slug'        => array( 'type' => 'string' ),
			'description' => array( 'type' => array( 'string', 'null' ) ),
			'parent_id'   => array( 'type' => array( 'integer', 'null' ) ),
			'visibility'  => array( 'type' => 'string' ),
			'sort_order'  => array( 'type' => 'integer' ),
			'space_count' => array( 'type' => 'integer' ),
			'created_at'  => array( 'type' => array( 'string', 'null' ) ),
		);
		$space_role     = array(
			'type'        => 'string',
			'enum'        => array( 'viewer', 'member', 'moderator', 'admin' ),
			'description' => __( 'Role in the space.', 'jetonomy' ),
		);

		$rows = array(
			// Categories.
			'jetonomy/list-categories'       => array(
				'label'       => __( 'List Categories', 'jetonomy' ),
				'description' => __( 'The categories spaces are grouped in, in their order, with how many spaces each holds.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/categories',
				'list'        => array(
					'item'     => $category_row,
					'paging'   => 'local',
					'excerpt'  => array( 'description' ),
					'more_url' => $admin( 'jetonomy-categories' ),
				),
			),
			'jetonomy/get-category'          => array(
				'label'       => __( 'Get Category', 'jetonomy' ),
				'description' => __( 'One category with its spaces.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/categories/{id}',
				'props'       => array( 'id' => $id( __( 'category', 'jetonomy' ) ) ),
			),
			'jetonomy/create-category'       => array(
				'label'       => __( 'Create Category', 'jetonomy' ),
				'description' => __( 'Add a category, as Jetonomy > Categories does.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/categories',
				'props'       => array( 'name' => array( 'required' => true ) + $category_props['name'] ) + $category_props,
			),
			'jetonomy/update-category'       => array(
				'label'       => __( 'Update Category', 'jetonomy' ),
				'description' => __( 'Change a category. Fields left out stay as they are; the answer gives the previous values.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/categories/{id}',
				'read_route'  => '/jetonomy/v1/categories/{id}',
				'props'       => array( 'id' => $id( __( 'category', 'jetonomy' ) ) ) + $category_props,
				'confirm'     => 'member',
			),
			'jetonomy/delete-category'       => array(
				'label'       => __( 'Delete Category', 'jetonomy' ),
				'description' => __( 'Delete a category, as Jetonomy > Categories does. Its spaces are kept.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/categories/{id}',
				'props'       => array( 'id' => $id( __( 'category', 'jetonomy' ) ) ),
				'destructive' => true,
			),

			// Spaces.
			'jetonomy/update-space'          => array(
				'label'       => __( 'Update Space', 'jetonomy' ),
				'description' => __( 'Change a space: title, description, category, type, visibility, join policy or icon. Fields left out stay as they are; the answer gives the previous values.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/spaces/{id}',
				'read_route'  => '/jetonomy/v1/spaces/{id}',
				'props'       => array(
					'id'          => $id( __( 'space', 'jetonomy' ) ),
					'title'       => $text( __( 'Space title.', 'jetonomy' ) ),
					'slug'        => $text( __( 'Address part.', 'jetonomy' ) ),
					'description' => $text( __( 'Description.', 'jetonomy' ) ),
					'category_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Category id.', 'jetonomy' ),
					),
					'type'        => array(
						'type'        => 'string',
						'enum'        => array( 'forum', 'qa', 'ideas', 'feed' ),
						'description' => __( 'Space type.', 'jetonomy' ),
					),
					'visibility'  => array(
						'type'        => 'string',
						'enum'        => array( 'public', 'private', 'hidden' ),
						'description' => __( 'Who sees the space.', 'jetonomy' ),
					),
					'join_policy' => array(
						'type'        => 'string',
						'enum'        => array( 'open', 'approval', 'invite' ),
						'description' => __( 'How members join.', 'jetonomy' ),
					),
					'icon'        => $text( __( 'Icon name.', 'jetonomy' ) ),
				),
				'confirm'     => 'member',
			),
			'jetonomy/delete-space'          => array(
				'label'       => __( 'Delete Space', 'jetonomy' ),
				'description' => __( 'Delete a space. mode transfer moves its topics to another space first, as the screen asks; purge deletes them with it.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/spaces/{id}',
				'props'       => array(
					'id'   => $id( __( 'space', 'jetonomy' ) ),
					'mode' => array(
						'type'        => 'string',
						'enum'        => array( 'transfer', 'purge' ),
						'description' => __( 'What happens to its topics.', 'jetonomy' ),
					),
				),
				'destructive' => true,
			),

			// Space members.
			'jetonomy/add-space-member'      => array(
				'label'       => __( 'Add Space Member', 'jetonomy' ),
				'description' => __( 'Add a member to a space.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/spaces/{id}/members',
				'props'       => array(
					'id'      => $id( __( 'space', 'jetonomy' ) ),
					'user_id' => $id( __( 'member', 'jetonomy' ) ),
				),
				'confirm'     => 'member',
			),
			'jetonomy/set-space-member-role' => array(
				'label'       => __( 'Set Space Member Role', 'jetonomy' ),
				'description' => __( 'Change a member\'s role in a space: viewer, member, moderator or admin.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/spaces/{id}/members/{user_id}',
				'props'       => array(
					'id'      => $id( __( 'space', 'jetonomy' ) ),
					'user_id' => $id( __( 'member', 'jetonomy' ) ),
					'role'    => array( 'required' => true ) + $space_role,
				),
				'confirm'     => 'member',
			),
			'jetonomy/remove-space-member'   => array(
				'label'       => __( 'Remove Space Member', 'jetonomy' ),
				'description' => __( 'Remove a member from a space. Their topics and replies stay.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/spaces/{id}/members/{user_id}',
				'props'       => array(
					'id'      => $id( __( 'space', 'jetonomy' ) ),
					'user_id' => $id( __( 'member', 'jetonomy' ) ),
				),
				'destructive' => true,
			),

			// Access rules.
			'jetonomy/list-access-rules'     => array(
				'label'       => __( 'List Access Rules', 'jetonomy' ),
				'description' => __( 'Who may read or take part in a space beyond its members: by role, capability, trust level or signed-in state.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/spaces/{id}/access-rules',
				'props'       => array( 'id' => $id( __( 'space', 'jetonomy' ) ) ),
				'list'        => array(
					'item'     => array(
						'id'         => array( 'type' => array( 'integer', 'string' ) ),
						'rule_type'  => array( 'type' => 'string' ),
						'rule_value' => array( 'type' => array( 'string', 'null' ) ),
						'grants'     => array( 'type' => 'string' ),
						'priority'   => array( 'type' => array( 'integer', 'string' ) ),
					),
					'paging'   => 'local',
					'more_url' => $admin( 'jetonomy-spaces' ),
				),
			),
			'jetonomy/add-access-rule'       => array(
				'label'       => __( 'Add Access Rule', 'jetonomy' ),
				'description' => __( 'Let a role, capability, trust level or every signed-in visitor read or take part in a space. On a public space a rule only restricts once the space is private, so the space is made private, as the screen does; the answer says so in made_private.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/spaces/{id}/access-rules',
				'props'       => array(
					'id'         => $id( __( 'space', 'jetonomy' ) ),
					'rule_type'  => array(
						'type'        => 'string',
						'enum'        => array( 'membership', 'role', 'capability', 'trust_level', 'logged_in', 'everyone' ),
						'required'    => true,
						'description' => __( 'What the rule matches.', 'jetonomy' ),
					),
					'rule_value' => $text( __( 'The role, capability or trust level it matches; empty for logged_in and everyone.', 'jetonomy' ) ),
					'grants'     => array(
						'type'        => 'string',
						'enum'        => array( 'read', 'participate', 'full' ),
						'description' => __( 'What it allows.', 'jetonomy' ),
					),
					'priority'   => array(
						'type'        => 'integer',
						'description' => __( 'Order among the space\'s rules.', 'jetonomy' ),
					),
				),
				'confirm'     => 'member',
			),
			'jetonomy/update-access-rule'    => array(
				'label'       => __( 'Update Access Rule', 'jetonomy' ),
				'description' => __( 'Change what an access rule allows.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/access-rules/{rule_id}',
				'props'       => array(
					'rule_id' => $id( __( 'access rule', 'jetonomy' ) ),
					'grants'  => array(
						'type'        => 'string',
						'enum'        => array( 'read', 'participate', 'full' ),
						'required'    => true,
						'description' => __( 'What it allows.', 'jetonomy' ),
					),
				),
				'confirm'     => 'member',
			),
			'jetonomy/delete-access-rule'    => array(
				'label'       => __( 'Delete Access Rule', 'jetonomy' ),
				'description' => __( 'Delete an access rule. Members it let in may lose access.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/access-rules/{rule_id}',
				'props'       => array( 'rule_id' => $id( __( 'access rule', 'jetonomy' ) ) ),
				'destructive' => true,
			),

			// Join requests and invites.
			'jetonomy/list-join-requests'    => array(
				'label'       => __( 'List Join Requests', 'jetonomy' ),
				'description' => __( 'Members waiting to join a space that needs approval, oldest first.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/spaces/{id}/join-requests',
				'props'       => array( 'id' => $id( __( 'space', 'jetonomy' ) ) ),
				'list'        => array(
					'item'     => array(
						'id'           => array( 'type' => array( 'integer', 'string' ) ),
						'user_id'      => array( 'type' => array( 'integer', 'string' ) ),
						'display_name' => array( 'type' => array( 'string', 'null' ) ),
						'profile_url'  => array( 'type' => array( 'string', 'null' ) ),
						'message'      => array( 'type' => array( 'string', 'null' ) ),
						'created_at'   => array( 'type' => array( 'string', 'null' ) ),
					),
					'paging'   => 'offset',
					'more_url' => $admin( 'jetonomy-spaces' ),
				),
				'member_text' => true,
			),
			'jetonomy/approve-join-request'  => array(
				'label'       => __( 'Approve Join Request', 'jetonomy' ),
				'description' => __( 'Let a member into the space they asked to join. They are told.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/spaces/{id}/join-requests/{request_id}/approve',
				'props'       => array(
					'id'         => $id( __( 'space', 'jetonomy' ) ),
					'request_id' => $id( __( 'join request', 'jetonomy' ) ),
				),
				'confirm'     => 'sends',
			),
			'jetonomy/deny-join-request'     => array(
				'label'       => __( 'Deny Join Request', 'jetonomy' ),
				'description' => __( 'Turn down a request to join a space. The member is told.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/spaces/{id}/join-requests/{request_id}/deny',
				'props'       => array(
					'id'         => $id( __( 'space', 'jetonomy' ) ),
					'request_id' => $id( __( 'join request', 'jetonomy' ) ),
				),
				'confirm'     => 'sends',
			),
			'jetonomy/list-invites'          => array(
				'label'       => __( 'List Invite Links', 'jetonomy' ),
				'description' => __( 'The invite links made for a space, with their uses and end date.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/spaces/{id}/invites',
				'props'       => array( 'id' => $id( __( 'space', 'jetonomy' ) ) ),
				'list'        => array(
					'item'     => array(
						'id'         => array( 'type' => array( 'integer', 'string' ) ),
						'invite_url' => array( 'type' => array( 'string', 'null' ) ),
						'max_uses'   => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'use_count'  => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'expires_at' => array( 'type' => array( 'string', 'null' ) ),
						'is_valid'   => array( 'type' => 'boolean' ),
					),
					'paging'   => 'offset',
					'more_url' => $admin( 'jetonomy-spaces' ),
				),
			),
			'jetonomy/create-invite'         => array(
				'label'       => __( 'Create Invite Link', 'jetonomy' ),
				'description' => __( 'Make an invite link for a space. Anyone with the link can join while it lasts.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/spaces/{id}/invite',
				'props'       => array(
					'id'         => $id( __( 'space', 'jetonomy' ) ),
					'max_uses'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'How many people may use it; 0 for no limit.', 'jetonomy' ),
					),
					'expires_at' => array( 'pattern' => '^$|^\\d{4}-\\d{2}-\\d{2}( \\d{2}:\\d{2}:\\d{2})?$' ) + $text( __( 'When it stops working, in the site\'s time zone, as Y-m-d H:i:s or Y-m-d (the end of that day); empty for never. A past time is refused.', 'jetonomy' ) ),
				),
				'confirm'     => 'member',
			),
			'jetonomy/revoke-invite'         => array(
				'label'       => __( 'Revoke Invite Link', 'jetonomy' ),
				'description' => __( 'Stop an invite link working. Members who joined with it stay.', 'jetonomy' ),
				'category'    => 'jetonomy-spaces',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/spaces/{id}/invites/{invite_id}',
				'props'       => array(
					'id'        => $id( __( 'space', 'jetonomy' ) ),
					'invite_id' => $id( __( 'invite link', 'jetonomy' ) ),
				),
				'destructive' => true,
			),

			// Editing content as an administrator.
			'jetonomy/update-post'           => array(
				'label'       => __( 'Update Topic', 'jetonomy' ),
				'description' => __( 'Edit a topic as an administrator: title, content, private mark, prefix, or publish a draft. Fields left out stay as they are; the answer gives the previous values. The edit is kept in its revisions.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/posts/{id}',
				'read_route'  => '/jetonomy/v1/posts/{id}',
				'props'       => array(
					'id'         => $id( __( 'topic', 'jetonomy' ) ),
					'title'      => $text( __( 'Title.', 'jetonomy' ) ),
					'content'    => $text( __( 'Content, as HTML.', 'jetonomy' ) ),
					'is_private' => array(
						'type'        => 'boolean',
						'description' => __( 'Only the author and moderators see it.', 'jetonomy' ),
					),
					'prefix'     => $text( __( 'Title prefix.', 'jetonomy' ) ),
					'status'     => array(
						'type'        => 'string',
						'enum'        => array( 'publish' ),
						'description' => __( 'publish puts a draft live.', 'jetonomy' ),
					),
				),
				'confirm'     => 'member',
				'member_text' => true,
			),
			'jetonomy/update-reply'          => array(
				'label'       => __( 'Update Reply', 'jetonomy' ),
				'description' => __( 'Edit a reply as an administrator. The answer gives the previous content. The edit is kept in its revisions.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/replies/{id}',
				'read_route'  => '/jetonomy/v1/replies/{id}',
				'props'       => array(
					'id'      => $id( __( 'reply', 'jetonomy' ) ),
					'content' => array( 'required' => true ) + $text( __( 'Content, as HTML.', 'jetonomy' ) ),
				),
				'confirm'     => 'member',
				'member_text' => true,
			),

			// Moderation.
			'jetonomy/resolve-flag'          => array(
				'label'       => __( 'Resolve Report', 'jetonomy' ),
				'description' => __( 'Close a member\'s report. valid agrees with it: a reported topic or reply moves to trash and the reporters gain reputation. dismissed closes it and leaves the content as it is.', 'jetonomy' ),
				'category'    => 'jetonomy-moderation',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/moderation/flags/{id}/resolve',
				'props'       => array(
					'id'     => $id( __( 'report', 'jetonomy' ) ),
					'status' => array(
						'type'        => 'string',
						'enum'        => array( 'valid', 'dismissed' ),
						'required'    => true,
						'description' => __( 'How it is closed.', 'jetonomy' ),
					),
				),
				'destructive' => true,
			),
			'jetonomy/list-bans'             => array(
				'label'       => __( 'List Bans', 'jetonomy' ),
				'description' => __( 'Members and addresses that are banned or silenced, site-wide or in one space.', 'jetonomy' ),
				'category'    => 'jetonomy-moderation',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/moderation/ban',
				'props'       => array(
					'type'     => array(
						'type'        => 'string',
						'enum'        => array( 'global_ban', 'space_ban', 'silence', 'ip_ban' ),
						'description' => __( 'Only this kind.', 'jetonomy' ),
					),
					'user_id'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Only this member.', 'jetonomy' ),
					),
					'space_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Only this space.', 'jetonomy' ),
					),
				),
				'list'        => array(
					'item'     => array(
						'id'         => array( 'type' => array( 'integer', 'string' ) ),
						'user_id'    => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'type'       => array( 'type' => 'string' ),
						'space_id'   => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'reason'     => array( 'type' => array( 'string', 'null' ) ),
						'expires_at' => array( 'type' => array( 'string', 'null' ) ),
						'created_at' => array( 'type' => array( 'string', 'null' ) ),
					),
					'paging'   => 'offset',
					'more_url' => $admin( 'jetonomy-moderation', array( 'tab' => 'banned' ) ),
				),
			),
			'jetonomy/ban-member'            => array(
				'label'       => __( 'Ban Member', 'jetonomy' ),
				'description' => __( 'Ban or silence a member site-wide or in one space, or ban an IP address, until expires_at or for good. Nothing they wrote is deleted.', 'jetonomy' ),
				'category'    => 'jetonomy-moderation',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/moderation/ban',
				'props'       => array(
					'type'       => array(
						'type'        => 'string',
						'enum'        => array( 'global_ban', 'space_ban', 'silence', 'ip_ban' ),
						'required'    => true,
						'description' => __( 'Kind of ban.', 'jetonomy' ),
					),
					'user_id'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The member; not for ip_ban.', 'jetonomy' ),
					),
					'ip'         => $text( __( 'The address, for ip_ban.', 'jetonomy' ) ),
					'space_id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The space, for space_ban.', 'jetonomy' ),
					),
					'reason'     => $text( __( 'Why, kept with the ban.', 'jetonomy' ) ),
					'expires_at' => array( 'pattern' => '^$|^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$' ) + $text( __( 'When it ends, as Y-m-d H:i:s in UTC; empty for never.', 'jetonomy' ) ),
				),
				'confirm'     => 'member',
				'future_utc'  => array( 'expires_at' ),
			),
			'jetonomy/unban-member'          => array(
				'label'       => __( 'Lift Ban', 'jetonomy' ),
				'description' => __( 'Lift a ban or silence, by its id from list-bans.', 'jetonomy' ),
				'category'    => 'jetonomy-moderation',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/moderation/ban/{id}',
				'props'       => array( 'id' => $id( __( 'ban', 'jetonomy' ) ) ),
				'idempotent'  => true,
				'confirm'     => 'member',
			),
			'jetonomy/set-trust-level'       => array(
				'label'       => __( 'Set Trust Level', 'jetonomy' ),
				'description' => __( 'Set the trust level of one or more members, as Jetonomy > Users does. Higher levels unlock more actions.', 'jetonomy' ),
				'category'    => 'jetonomy-users',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/admin/users/trust-level',
				'props'       => array(
					'user_ids' => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'minItems'    => 1,
						'required'    => true,
						'description' => __( 'Member ids.', 'jetonomy' ),
					),
					'level'    => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 5,
						'required'    => true,
						'description' => __( 'Trust level, 0 to 5.', 'jetonomy' ),
					),
				),
				'idempotent'  => true,
				'confirm'     => 'member',
			),

			// Tags.
			'jetonomy/list-tags'             => array(
				'label'       => __( 'List Tags', 'jetonomy' ),
				'description' => __( 'Topic tags with how many topics carry each, most used first. A tag on no topic is not listed; the Tags screen at more_url shows every tag.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'GET',
				'route'       => '/jetonomy/v1/tags',
				'props'       => array(
					'sort' => array(
						'type'        => 'string',
						'enum'        => array( 'popular', 'alphabetical' ),
						'description' => __( 'Order.', 'jetonomy' ),
					),
				),
				'list'        => array(
					'item'     => array(
						'id'         => array( 'type' => 'integer' ),
						'name'       => array( 'type' => 'string' ),
						'slug'       => array( 'type' => 'string' ),
						'post_count' => array( 'type' => 'integer' ),
					),
					'paging'   => 'offset',
					'more_url' => $admin( 'jetonomy-tags' ),
				),
			),
			'jetonomy/create-tag'            => array(
				'label'       => __( 'Create Tag', 'jetonomy' ),
				'description' => __( 'Add a topic tag.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/tags',
				'props'       => array(
					'name' => array( 'required' => true ) + $text( __( 'Tag name.', 'jetonomy' ) ),
					'slug' => $text( __( 'Address part. Made from the name when left out.', 'jetonomy' ) ),
				),
			),
			'jetonomy/update-tag'            => array(
				'label'       => __( 'Rename Tag', 'jetonomy' ),
				'description' => __( 'Rename a tag or change its address. Its topics keep it.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'PATCH',
				'route'       => '/jetonomy/v1/tags/{id}',
				'props'       => array(
					'id'   => $id( __( 'tag', 'jetonomy' ) ),
					'name' => $text( __( 'Tag name.', 'jetonomy' ) ),
					'slug' => $text( __( 'Address part.', 'jetonomy' ) ),
				),
			),
			'jetonomy/delete-tag'            => array(
				'label'       => __( 'Delete Tag', 'jetonomy' ),
				'description' => __( 'Delete a tag. It is taken off its topics; the topics stay.', 'jetonomy' ),
				'category'    => 'jetonomy-content',
				'method'      => 'DELETE',
				'route'       => '/jetonomy/v1/tags/{id}',
				'props'       => array( 'id' => $id( __( 'tag', 'jetonomy' ) ) ),
				'destructive' => true,
			),

			// Maintenance.
			'jetonomy/recount'               => array(
				'label'       => __( 'Recount Statistics', 'jetonomy' ),
				'description' => __( 'Count topics, replies, votes and member totals again from the content, as Tools > Recount does.', 'jetonomy' ),
				'category'    => 'jetonomy-admin',
				'method'      => 'POST',
				'route'       => '/jetonomy/v1/admin/recount',
				'props'       => array(
					'type' => array(
						'type'        => 'string',
						'enum'        => array( 'all', 'posts', 'spaces', 'votes', 'users' ),
						'description' => __( 'What to count. Default all.', 'jetonomy' ),
					),
				),
				'idempotent'  => true,
			),
		);

		/**
		 * Filters the abilities that run a Jetonomy REST route.
		 *
		 * Each row: label, description, category, method, route (each {name} is filled from that input),
		 * props, and optional read_route (an edit answers the previous values), destructive, idempotent,
		 * confirm ('sends' or 'member'), open_world, member_text, future_utc (fields that must be empty or a future UTC time), output (answer schema) and list (item, paging
		 * 'offset', 'page', 'local' or 'fixed' with size, excerpt, more_url).
		 *
		 * @since 2.2.3
		 *
		 * @param array<string, array<string, mixed>> $rows Ability name => row.
		 */
		self::$rows = (array) apply_filters( 'jetonomy_abilities_rest_table', $rows );
		return self::$rows;
	}

	/**
	 * An ability's arguments from its row.
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $row  Row.
	 * @return array<string, mixed>
	 */
	private static function ability( string $name, array $row ): array {
		$method = strtoupper( (string) $row['method'] );
		$props  = (array) ( $row['props'] ?? array() );
		$list   = (array) ( $row['list'] ?? array() );
		if ( $list ) {
			$props['per_page'] = array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => self::MAX_PER_PAGE,
				/* translators: 1: default rows, 2: most rows. */
				'description' => sprintf( __( 'Rows to return. Default %1$d, at most %2$d.', 'jetonomy' ), self::PER_PAGE, self::MAX_PER_PAGE ),
			);
			$props['page']     = array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'Page, from 1.', 'jetonomy' ),
			);
		}
		$schema = array(
			'type'       => 'object',
			'properties' => $props,
		);
		if ( ! $props ) {
			unset( $schema['properties'] );
		}
		$readonly = 'GET' === $method;

		return array(
			'label'               => (string) $row['label'],
			'description'         => (string) $row['description'],
			'category'            => (string) ( $row['category'] ?? 'jetonomy-admin' ),
			'input_schema'        => $schema,
			'output_schema'       => self::output_schema( $row ),
			'execute_callback'    => static fn( $input = array() ) => self::run( $row, (array) $input ),
			'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => ! empty( $row['destructive'] ),
					'idempotent'  => $readonly || ! empty( $row['idempotent'] ) || in_array( $method, array( 'PATCH', 'PUT', 'DELETE' ), true ),
				),
				'show_in_rest' => true,
			),
		);
	}

	/**
	 * The answer schema: a short list, an edit with its previous values, or the route's own answer.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function output_schema( array $row ): array {
		if ( ! empty( $row['list'] ) ) {
			return array(
				'type'       => 'object',
				'properties' => array(
					'items'    => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => (array) $row['list']['item'],
						),
					),
					'total'    => array( 'type' => 'integer' ),
					'has_more' => array( 'type' => 'boolean' ),
					'more_url' => array(
						'type'        => 'string',
						'description' => __( 'The admin screen with the whole list. It may show a little more where it lacks one of the filters sent here.', 'jetonomy' ),
					),
				),
			);
		}
		if ( ! empty( $row['read_route'] ) ) {
			return array(
				'type'       => 'object',
				'properties' => array(
					'previous' => array(
						'type'        => 'object',
						'description' => __( 'The values sent, as they were before.', 'jetonomy' ),
					),
					'item'     => array( 'type' => array( 'object', 'array' ) ),
				),
			);
		}
		return (array) ( $row['output'] ?? array( 'type' => array( 'object', 'array', 'boolean', 'null' ) ) );
	}

	/**
	 * Send the row's route the request, as the current administrator.
	 *
	 * @param array<string, mixed> $row   Row.
	 * @param array<string, mixed> $input Ability input.
	 * @return mixed
	 */
	private static function run( array $row, array $input ) {
		unset( $input['confirm'] );
		foreach ( (array) ( $row['future_utc'] ?? array() ) as $field ) {
			if ( ! self::future_utc( (string) ( $input[ $field ] ?? '' ) ) ) {
				return new \WP_Error(
					'jetonomy_invalid_expiry',
					/* translators: %s: input field name. */
					sprintf( __( '%s must be a time in the future, as Y-m-d H:i:s in UTC, or empty for never.', 'jetonomy' ), $field ),
					array( 'status' => 400 )
				);
			}
		}
		$route = (string) $row['route'];
		if ( preg_match_all( '/\{([a-z_]+)\}/', $route, $names ) ) {
			foreach ( $names[1] as $key ) {
				$route = str_replace( '{' . $key . '}', (string) absint( $input[ $key ] ?? 0 ), $route );
				unset( $input[ $key ] );
			}
		}

		$list = (array) ( $row['list'] ?? array() );
		if ( $list ) {
			return self::run_list( $list, $route, $input );
		}

		$previous = null;
		if ( ! empty( $row['read_route'] ) ) {
			$before = self::dispatch( 'GET', $route, array() );
			if ( is_wp_error( $before ) ) {
				return $before;
			}
			$previous = (object) array_intersect_key( self::record( $before['data'] ), $input );
		}

		$result = self::dispatch( strtoupper( (string) $row['method'] ), $route, $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$data = $result['data'];
		if ( null !== $previous ) {
			return array(
				'previous' => $previous,
				'item'     => is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : $data,
			);
		}
		return $data;
	}

	/**
	 * A list, short: 10 rows by default, each cut to the item schema, with total, has_more and the screen.
	 *
	 * @param array<string, mixed> $list  The row's list spec.
	 * @param string               $route Route, ids filled.
	 * @param array<string, mixed> $input Filters and paging.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function run_list( array $list, string $route, array $input ) {
		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) ( $input['per_page'] ?? self::PER_PAGE ) ) );
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		unset( $input['per_page'], $input['page'] );

		$paging = (string) ( $list['paging'] ?? 'local' );
		if ( 'fixed' === $paging ) {
			return self::run_fixed_pages( $list, $route, $input, $per_page, $page );
		}
		if ( 'offset' === $paging ) {
			$input['limit']  = $per_page;
			$input['offset'] = ( $page - 1 ) * $per_page;
		} elseif ( 'page' === $paging ) {
			$input['per_page'] = $per_page;
			$input['page']     = $page;
		}

		$result = self::dispatch( 'GET', $route, $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$data  = $result['data'];
		$rows  = self::rows_of( $data );
		$total = (int) ( $data['meta']['total'] ?? $result['headers']['X-WP-Total'] ?? count( $rows ) );
		if ( 'local' === $paging ) {
			$total = count( $rows );
			$rows  = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );
		}

		$items = self::cut( $list, $rows );
		return self::answer(
			$list,
			array(
				'items'    => $items,
				'total'    => $total,
				'has_more' => ( $page - 1 ) * $per_page + count( $items ) < $total,
			)
		);
	}

	/**
	 * A route with its own fixed page size and a has_next flag, no total: read the pages that hold the window asked for.
	 *
	 * @param array<string, mixed> $list     The row's list spec, with size (the route's page size).
	 * @param string               $route    Route.
	 * @param array<string, mixed> $input    Filters.
	 * @param int                  $per_page Rows asked for.
	 * @param int                  $page     Page asked for.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function run_fixed_pages( array $list, string $route, array $input, int $per_page, int $page ) {
		$size  = max( 1, (int) ( $list['size'] ?? 20 ) );
		$start = ( $page - 1 ) * $per_page;
		$from  = intdiv( $start, $size ) + 1;
		$skip  = $start - ( $from - 1 ) * $size;
		$need  = $skip + $per_page + 1; // One past the window says whether there is more.
		$rows  = array();
		$have  = 0;
		$next  = true;
		for ( $at = $from; $next && $have < $need; $at++ ) {
			$result = self::dispatch( 'GET', $route, array( 'page' => $at ) + $input );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$rows = array_merge( $rows, self::rows_of( $result['data'] ) );
			$have = count( $rows );
			$next = ! empty( $result['data']['has_next'] );
		}
		$window = array_slice( $rows, $skip, $per_page );
		return self::answer(
			$list,
			array(
				'items'    => self::cut( $list, $window ),
				'has_more' => count( $rows ) > $skip + $per_page || $next,
			)
		);
	}

	/**
	 * List rows cut to the item schema, long text cut to an excerpt.
	 *
	 * @param array<string, mixed> $list The row's list spec.
	 * @param array<int, mixed>    $rows Rows.
	 * @return array<int, object>
	 */
	private static function cut( array $list, array $rows ): array {
		$keys    = array_flip( array_keys( (array) $list['item'] ) );
		$excerpt = (array) ( $list['excerpt'] ?? array() );
		$items   = array();
		foreach ( $rows as $one ) {
			$one = array_intersect_key( (array) $one, $keys );
			foreach ( $excerpt as $field ) {
				if ( isset( $one[ $field ] ) && is_string( $one[ $field ] ) ) {
					$one[ $field ] = wp_html_excerpt( wp_strip_all_tags( $one[ $field ] ), self::EXCERPT, '…' );
				}
			}
			$items[] = (object) $one;
		}
		return $items;
	}

	/**
	 * A list answer with the admin screen's address, where there is one.
	 *
	 * @param array<string, mixed> $list   The row's list spec.
	 * @param array<string, mixed> $answer Items, total, has_more.
	 * @return array<string, mixed>
	 */
	private static function answer( array $list, array $answer ): array {
		if ( ! empty( $list['more_url'] ) ) {
			$answer['more_url'] = (string) $list['more_url'];
		}
		return $answer;
	}

	/**
	 * Empty, or a real future time written exactly as Y-m-d H:i:s in UTC. The ban route stores the text as sent.
	 *
	 * @param string $value Input.
	 */
	private static function future_utc( string $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		$at = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return $at && $at->format( 'Y-m-d H:i:s' ) === $value && $at->getTimestamp() > time();
	}

	/**
	 * One record from a route answer, whether it is bare or wrapped in { data: {...} }.
	 *
	 * @param mixed $data Route answer.
	 * @return array<string, mixed>
	 */
	private static function record( $data ): array {
		$data = (array) $data;
		return isset( $data['data'] ) && is_array( $data['data'] ) && ! array_is_list( $data['data'] ) ? $data['data'] : $data;
	}

	/**
	 * The rows of a list answer, whichever shape the route sends: { data: [] }, { rows: [] }, { pins: [] } or [].
	 *
	 * @param mixed $data Route answer.
	 * @return array<int, mixed>
	 */
	private static function rows_of( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}
		if ( array_is_list( $data ) ) {
			return $data;
		}
		foreach ( array( 'data', 'rows', 'pins', 'items' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && array_is_list( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}
		return array();
	}

	/**
	 * One internal REST request: a query for GET, a JSON body otherwise, as the apps send it.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 * @return array{data: mixed, headers: array<string, mixed>}|\WP_Error
	 */
	private static function dispatch( string $method, string $route, array $params ) {
		$request = new \WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		return array(
			'data'    => $response->get_data(),
			'headers' => $response->get_headers(),
		);
	}
}
