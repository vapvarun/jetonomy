<?php
/**
 * What Jetonomy Pro adds: use cases, then every feature with its benefit. Pro has every row.
 *
 * Pro rows come from Admin::pro_extensions(), checked against Pro's own list by Pro's QA run.
 *
 * @package Jetonomy\Integrations
 */

defined( 'ABSPATH' ) || exit;

$jt_ext  = \Jetonomy\Admin\Admin::pro_extensions();
$jt_rows = static function ( string ...$keys ) use ( &$jt_ext ): array {
	$rows = array();
	foreach ( $keys as $key ) {
		$rows[] = array( $jt_ext[ $key ]['name'], $jt_ext[ $key ]['desc'], false );
		unset( $jt_ext[ $key ] );
	}
	return $rows;
};

$jt_groups = array(
	array(
		__( 'Discussions', 'jetonomy' ),
		array_merge(
			array(
				/* translators: 1: plural space label. 2: plural topic label. 3: plural reply label (all lowercase). */
				array( sprintf( __( '%1$s, %2$s and %3$s with voting and accepted answers', 'jetonomy' ), \Jetonomy\space_label( true ), \Jetonomy\jetonomy_label( 'topic', true, true ), \Jetonomy\jetonomy_label( 'reply', true, true ) ), __( 'The best answer rises to the top.', 'jetonomy' ), true ),
				array( __( 'Search, notifications and subscriptions', 'jetonomy' ), __( 'Members find answers and hear about new ones.', 'jetonomy' ), true ), // jt-terms-ok: describes the plugin to the site owner.
			),
			$jt_rows( 'reactions', 'polls', 'attachments', 'custom-fields', 'anonymous-posting' )
		),
	),
	array( __( 'Messages and email', 'jetonomy' ), $jt_rows( 'private-messaging', 'email-digest', 'web-push', 'reply-by-email' ) ),
	array(
		__( 'Trust and safety', 'jetonomy' ),
		array_merge(
			array(
				array( __( 'Trust levels and reputation', 'jetonomy' ), __( 'Regular members earn more freedom over time.', 'jetonomy' ), true ), // jt-terms-ok: describes the plugin to the site owner.
				array( __( 'Moderation queue, flags and bans', 'jetonomy' ), __( 'Members report, and you decide.', 'jetonomy' ), true ), // jt-terms-ok: describes the plugin to the site owner.
			),
			$jt_rows( 'advanced-moderation', 'custom-badges', 'ai' )
		),
	),
	array(
		__( 'Growth and branding', 'jetonomy' ),
		array_merge(
			array( array( __( 'Importers and the REST API', 'jetonomy' ), __( 'Move in from another forum and connect your own tools.', 'jetonomy' ), true ) ),
			$jt_rows( 'analytics', 'site-announcements', 'seo-pro', 'webhooks', 'white-label' )
		),
	),
);

// An extension added later still shows, in the last group.
array_push( $jt_groups[3][1], ...$jt_rows( ...array_keys( $jt_ext ) ) );

return array(
	'pro'    => 'Jetonomy Pro',
	'intro'  => __( 'You have Jetonomy Free, a complete forum. Pro adds private messages, email digests, paid access, analytics and an AI assistant.', 'jetonomy' ),
	'docs'   => 'https://jetonomy.org/docs/',
	'uses'   => array(
		array( 'message', __( 'Keep conversations going', 'jetonomy' ), __( 'Members react, vote in polls, share files and carry on in private messages.', 'jetonomy' ) ), // jt-terms-ok: describes the plugin to the site owner.
		array( 'bell', __( 'Bring members back', 'jetonomy' ), __( 'Daily or weekly digests, browser notifications, and answers sent straight from an email.', 'jetonomy' ) ), // jt-terms-ok: describes the plugin to the site owner.
		array( 'money', __( 'Sell access', 'jetonomy' ), __( 'Open private areas to customers of WooCommerce, LearnDash, Tutor LMS and other course or membership plugins.', 'jetonomy' ) ),
		array( 'shield', __( 'Spend less time moderating', 'jetonomy' ), __( 'Your rules catch bad words, links and spam, so you only look at what is left.', 'jetonomy' ) ),
		array( 'sparkles', __( 'Answer faster with AI', 'jetonomy' ), __( 'Long threads get a summary, and members get a suggested answer, with the AI service you choose.', 'jetonomy' ) ), // jt-terms-ok: describes the plugin to the site owner.
		array( 'chart', __( 'See growth and make it yours', 'jetonomy' ), __( 'Follow activity and top members, and put your own name on every screen.', 'jetonomy' ) ), // jt-terms-ok: describes the plugin to the site owner.
	),
	'groups' => $jt_groups,
);
