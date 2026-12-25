<?php
/**
 * Demo content library: curated data arrays for the model-community seeder.
 *
 * Pure data, no side effects. The generator in {@see Demo_Seeder} consumes
 * these arrays to build the model community so the "what content" decisions
 * stay separate from the "how to insert it" mechanics.
 *
 * The demo is a general community (cooking, making, books, fitness, meetups)
 * that any site owner could show, written the way members actually talk. All
 * content is hand-curated. No lorem, no runtime generation.
 *
 * @package Jetonomy
 */

namespace Jetonomy\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

/**
 * Demo_Content: static curated data arrays for the model-community seeder.
 */
class Demo_Content {

	/**
	 * The category and space map.
	 *
	 * Each category is a row: name, slug, description, and an ordered list of
	 * spaces. Each space carries title, slug, type (forum|qa|ideas|feed), a
	 * Lucide icon name, visibility, join_policy, and a one-line description.
	 *
	 * All spaces are public/open except "Hosts and Volunteers" (private/approval).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function taxonomy(): array {
		return array(
			array(
				'name'        => 'Start Here',
				'slug'        => 'start-here',
				'description' => 'New around here? Say hello, get your bearings and find help.',
				'spaces'      => array(
					array(
						'title'       => 'Announcements',
						'slug'        => 'announcements',
						'type'        => 'feed',
						'icon'        => 'megaphone',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'News from your hosts: what is coming up and what has changed.',
					),
					array(
						'title'       => 'Introductions',
						'slug'        => 'introductions',
						'type'        => 'forum',
						'icon'        => 'hand',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Tell us who you are and what you love doing.',
					),
					array(
						'title'       => 'Community Guidelines',
						'slug'        => 'community-guidelines',
						'type'        => 'forum',
						'icon'        => 'shield',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'How we treat each other, in plain words.',
					),
					array(
						'title'       => 'Help and How-to',
						'slug'        => 'help',
						'type'        => 'qa',
						'icon'        => 'help-circle',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Ask about using the community, or anything you are stuck on.',
					),
				),
			),
			array(
				'name'        => 'Hobbies and Home',
				'slug'        => 'hobbies-and-home',
				'description' => 'The things we make, cook, grow and read.',
				'spaces'      => array(
					array(
						'title'       => 'Show and Tell',
						'slug'        => 'show-and-tell',
						'type'        => 'forum',
						'icon'        => 'image',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Finished it, or nearly? We want to see it.',
					),
					array(
						'title'       => 'In the Kitchen',
						'slug'        => 'in-the-kitchen',
						'type'        => 'forum',
						'icon'        => 'star',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Recipes, kitchen experiments and honest failures.',
					),
					array(
						'title'       => 'Garden and Home Projects',
						'slug'        => 'garden-and-home',
						'type'        => 'forum',
						'icon'        => 'home',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Beds, balconies, shelves and weekend repairs.',
					),
					array(
						'title'       => 'Reading Corner',
						'slug'        => 'reading-corner',
						'type'        => 'forum',
						'icon'        => 'book-open',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'What you are reading, loved or gave up on.',
					),
					array(
						'title'       => 'Recommendations',
						'slug'        => 'recommendations',
						'type'        => 'qa',
						'icon'        => 'bookmark',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Looking for a good one? Ask people who have tried it.',
					),
				),
			),
			array(
				'name'        => 'Get Together',
				'slug'        => 'get-together',
				'description' => 'Meetups, challenges, wins and ideas for what we do next.',
				'spaces'      => array(
					array(
						'title'       => 'Local Meetups',
						'slug'        => 'local-meetups',
						'type'        => 'forum',
						'icon'        => 'pin',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Coffee, walks and get-togethers near you.',
					),
					array(
						'title'       => 'Events and Challenges',
						'slug'        => 'events-and-challenges',
						'type'        => 'forum',
						'icon'        => 'flag',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Monthly challenges and things on the calendar.',
					),
					array(
						'title'       => 'Wins and Milestones',
						'slug'        => 'wins-and-milestones',
						'type'        => 'feed',
						'icon'        => 'award',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Big or small, share the good news.',
					),
					array(
						'title'       => 'Ideas and Suggestions',
						'slug'        => 'ideas-and-suggestions',
						'type'        => 'ideas',
						'icon'        => 'lightbulb',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Suggest something for the community and see where it lands on the roadmap.',
					),
				),
			),
			array(
				'name'        => 'The Lounge',
				'slug'        => 'the-lounge',
				'description' => 'Everything else, plus a back room for the people who help run things.',
				'spaces'      => array(
					array(
						'title'       => 'Off-topic',
						'slug'        => 'off-topic',
						'type'        => 'forum',
						'icon'        => 'message-circle',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Small talk, odd questions and daily life.',
					),
					array(
						'title'       => 'Health and Movement',
						'slug'        => 'health-and-movement',
						'type'        => 'forum',
						'icon'        => 'smile-plus',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Walking, stretching, lifting, sleeping and keeping at it.',
					),
					array(
						'title'       => 'Photography Walks',
						'slug'        => 'photography',
						'type'        => 'forum',
						'icon'        => 'eye',
						'visibility'  => 'public',
						'join_policy' => 'open',
						'description' => 'Share a shot, ask how it was done.',
					),
					array(
						'title'       => 'Hosts and Volunteers',
						'slug'        => 'hosts-and-volunteers',
						'type'        => 'forum',
						'icon'        => 'lock',
						'visibility'  => 'private',
						'join_policy' => 'approval',
						'description' => 'A private corner for the people who keep this place running.',
					),
				),
			),
		);
	}

	/**
	 * Demo user definitions (~20): 2 moderators + 17 members.
	 *
	 * The site administrator already exists and is added separately by the
	 * generator. Trust levels span 0-5 and reputation tracks loosely with the
	 * trust level so leaderboard / profile screenshots read realistically.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function users(): array {
		return array(
			// Moderators.
			array(
				'login'       => 'maya',
				'face'        => 'grace-okafor',
				'display'     => 'Maya Okafor',
				'email'       => 'maya.demo@jetonomy.local',
				'role'        => 'moderator',
				'trust_level' => 5,
				'reputation'  => 1840,
				'bio'         => 'Community host and weekend potter. Ask me about glazes, or just come say hello.',
			),
			array(
				'login'       => 'theo',
				'face'        => 'marcus-obrien',
				'display'     => 'Theo Lindqvist',
				'email'       => 'theo.demo@jetonomy.local',
				'role'        => 'moderator',
				'trust_level' => 5,
				'reputation'  => 1510,
				'bio'         => 'Community host. Bike mechanic by day, slow cook by night, happy to help you find your way around.',
			),
			// Members, trust levels spread 0-4.
			array(
				'login'       => 'alice',
				'face'        => 'chloe-martin',
				'display'     => 'Alice Martin',
				'email'       => 'alice.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 4,
				'reputation'  => 920,
				'bio'         => 'Event planner who collects other people\'s soup recipes.',
			),
			array(
				'login'       => 'bob',
				'face'        => 'diego-morales',
				'display'     => 'Bob Martinez',
				'email'       => 'bob.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 4,
				'reputation'  => 760,
				'bio'         => 'Electrician and amateur woodworker. My shelves are level, my cutting boards mostly.',
			),
			array(
				'login'       => 'priya',
				'face'        => 'priya-nair',
				'display'     => 'Priya Nair',
				'email'       => 'priya.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 3,
				'reputation'  => 540,
				'bio'         => 'Illustrator who sketches in cafes and keeps far too many notebooks.',
			),
			array(
				'login'       => 'david',
				'face'        => 'tom-becker',
				'display'     => 'David Becker',
				'email'       => 'david.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 3,
				'reputation'  => 480,
				'bio'         => 'Retired history teacher. These days I grow tomatoes and argue with slugs.',
			),
			array(
				'login'       => 'sofia',
				'face'        => 'lucia-moretti',
				'display'     => 'Sofia Romano',
				'email'       => 'sofia.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 3,
				'reputation'  => 410,
				'bio'         => 'Nurse on rotating shifts. I bake bread at strange hours.',
			),
			array(
				'login'       => 'jamal',
				'face'        => 'kwame-mensah',
				'display'     => 'Jamal Reed',
				'email'       => 'jamal.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 2,
				'reputation'  => 290,
				'bio'         => 'Bus driver, Sunday league coach and reluctant jogger.',
			),
			array(
				'login'       => 'lena',
				'face'        => 'sara-lindqvist',
				'display'     => 'Lena Fischer',
				'email'       => 'lena.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 2,
				'reputation'  => 245,
				'bio'         => 'Librarian who knits. Always has a book recommendation ready.',
			),
			array(
				'login'       => 'carlos',
				'face'        => 'alex-rivera',
				'display'     => 'Carlos Mendes',
				'email'       => 'carlos.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 2,
				'reputation'  => 210,
				'bio'         => 'Runs a small cafe. Interested in coffee, sourdough and good chairs.',
			),
			array(
				'login'       => 'aisha',
				'face'        => 'fatima-zahra',
				'display'     => 'Aisha Khan',
				'email'       => 'aisha.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 2,
				'reputation'  => 185,
				'bio'         => 'Photography student who is usually out at sunrise, camera in hand.',
			),
			array(
				'login'       => 'noah',
				'face'        => 'noah-kim',
				'display'     => 'Noah Bennett',
				'email'       => 'noah.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 1,
				'reputation'  => 120,
				'bio'         => 'Home brewer and newsletter writer. Learning to cook one pan at a time.',
			),
			array(
				'login'       => 'yuki',
				'face'        => 'yuki-tanaka',
				'display'     => 'Yuki Tanaka',
				'email'       => 'yuki.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 1,
				'reputation'  => 95,
				'bio'         => 'New to the city and new to gardening. I ask a lot of questions.',
			),
			array(
				'login'       => 'grace',
				'face'        => 'amina-diallo',
				'display'     => 'Grace Adeyemi',
				'email'       => 'grace.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 1,
				'reputation'  => 78,
				'bio'         => 'Volunteers at the food bank and organizes the street plant swap.',
			),
			array(
				'login'       => 'marco',
				'face'        => 'mateo-silva',
				'display'     => 'Marco Silva',
				'email'       => 'marco.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 1,
				'reputation'  => 62,
				'bio'         => 'Delivery rider, amateur baker and owner of a very opinionated cat.',
			),
			array(
				'login'       => 'elena',
				'face'        => 'emma-johansson',
				'display'     => 'Elena Petrova',
				'email'       => 'elena.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 1,
				'reputation'  => 54,
				'bio'         => 'Music teacher. Learning to sew so I can stop paying for hems.',
			),
			array(
				'login'       => 'omar',
				'face'        => 'omar-haddad',
				'display'     => 'Omar Haddad',
				'email'       => 'omar.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 0,
				'reputation'  => 22,
				'bio'         => 'Accountant who took up walking this year and now will not stop.',
			),
			array(
				'login'       => 'hana',
				'face'        => 'hannah-weber',
				'display'     => 'Hana Weber',
				'email'       => 'hana.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 0,
				'reputation'  => 14,
				'bio'         => 'Physiotherapist and balcony herb grower.',
			),
			array(
				'login'       => 'finn',
				'face'        => 'liam-walsh',
				'display'     => 'Finn O\'Brien',
				'email'       => 'finn.demo@jetonomy.local',
				'role'        => 'member',
				'trust_level' => 0,
				'reputation'  => 8,
				'bio'         => 'Long-time reader, first-time poster. I fix old radios.',
			),
		);
	}

	/**
	 * Curated topics per space, keyed by space slug.
	 *
	 * Each topic has a title, an HTML body and an author login that matches a
	 * {@see self::users()} login (or 'admin' for the site administrator).
	 *
	 * Optional keys:
	 * - replies: list of author/content rows that answer the topic, in
	 *   conversation order.
	 * - answer:  Q&A only, the author/content row the seeder marks accepted.
	 * - poll:    a question plus a list of 3 or 4 option strings.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function anchor_topics(): array {
		return array(
			'announcements'         => array(
				array(
					'author'  => 'admin',
					'title'   => 'Welcome, we are glad you are here',
					'content' => '<p>This is a place to share what you make, ask for a hand, and meet people who like doing things as much as you do.</p><p>Start with a hello in <strong>Introductions</strong>. Nobody expects a speech.</p>',
				),
				array(
					'author'  => 'maya',
					'title'   => 'Spring plant and seed swap is on the calendar',
					'content' => '<p>Second Saturday of April, ten until noon. Bring cuttings, spare seeds or just yourself.</p>',
				),
				array(
					'author'  => 'theo',
					'title'   => 'New space for photography walks',
					'content' => '<p>Enough of you kept sneaking photos into Off-topic, so now they have a home. Go and show us your puddle reflections.</p>',
				),
				array(
					'author'  => 'admin',
					'title'   => 'Quiet hours reminder for the holidays',
					'content' => '<p>Your hosts will be slower to reply over the last week of December. Be kind to each other and we will catch up in January.</p>',
				),
				array(
					'author'  => 'maya',
					'title'   => 'Say hello to our newest volunteers',
					'content' => '<p>Grace and Hana have offered to help welcome new members. If you see them around, give them a wave.</p>',
				),
				array(
					'author'  => 'theo',
					'title'   => 'This month\'s challenge: cook something from your shelves',
					'content' => '<p>No shopping trip allowed. Post your result in In the Kitchen, triumphs and disasters both welcome.</p>',
				),
			),
			'introductions'         => array(
				array(
					'author'  => 'admin',
					'title'   => 'Introduce yourself: what have you been doing lately?',
					'content' => '<p>Tell us your first name, roughly where you are, and one thing you have enjoyed this month.</p><p>Photos of pets are not required but will be warmly received.</p>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>I\'m Lena, a librarian. This month I finished a very long sock. The second sock is a rumor.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Omar here. I started walking at lunch in January and I\'m now the person who suggests walking to every meeting.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>Sofia, night shift nurse. I baked a focaccia at 4am and my neighbors have not complained yet.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>Yuki. Moved here in autumn and planted garlic in a bucket. I check it daily as if that helps.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>It does help, Yuki. Welcome all of you, this is exactly what the thread is for.</p>',
						),
						array(
							'author'  => 'finn',
							'content' => '<p>Finn. I repaired a 1960s radio and it now picks up the football, which was not my goal.</p>',
						),
					),
				),
				array(
					'author'  => 'yuki',
					'title'   => 'Hello from someone who is new to the city',
					'content' => '<p>I moved for work and know about three people. I\'m hoping to find a walking group or someone who knows where to buy decent compost.</p>',
					'replies' => array(
						array(
							'author'  => 'grace',
							'content' => '<p>Welcome! The plant swap is the friendliest way in. I\'ll save you a few seedlings.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>That is so kind. I will bring biscuits in return.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Our Sunday walk leaves from the fountain at ten. No pace requirement.</p>',
						),
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'Music teacher, terrible at hemming',
					'content' => '<p>Hi all, I teach piano and recorder. I bought a sewing machine in September and it is still looking at me from the corner.</p><p>Advice welcome.</p>',
				),
				array(
					'author'  => 'noah',
					'title'   => 'Hi, I brew things in my spare room',
					'content' => '<p>Ginger beer mostly. Two bottles have exploded, which I am told is a rite of passage.</p>',
					'replies' => array(
						array(
							'author'  => 'bob',
							'content' => '<p>Please keep them in a box with a lid. I speak from experience and a stained ceiling.</p>',
						),
						array(
							'author'  => 'noah',
							'content' => '<p>Box acquired. Thank you.</p>',
						),
					),
				),
				array(
					'author'  => 'finn',
					'title'   => 'Long-time reader, first post',
					'content' => '<p>I have been quietly enjoying everyone\'s projects for a while. I fix old radios and drink too much tea. That\'s me.</p>',
				),
				array(
					'author'  => 'hana',
					'title'   => 'Physio with a balcony full of herbs',
					'content' => '<p>Hello! I help people get their knees working again and at home I try to keep basil alive. One of these goes better than the other.</p>',
					'replies' => array(
						array(
							'author'  => 'david',
							'content' => '<p>Basil sulks below ten degrees. Bring it in at night and it will forgive you.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Could I ask a knee question in the movement space? Asking for my own knee.</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>Of course. General tips only, but happy to.</p>',
						),
					),
				),
				array(
					'author'  => 'marco',
					'title'   => 'Meet Pepper, and also me',
					'content' => '<p>I\'m Marco. I deliver by day and bake at weekends. Pepper supervises all baking and has opinions on rye.</p>',
				),
			),
			'community-guidelines'  => array(
				array(
					'author'  => 'admin',
					'title'   => 'Our guidelines, in brief',
					'content' => '<p>We keep it simple.</p><ul><li><strong>Be kind.</strong> Disagree with an idea, never put down a person.</li><li><strong>Be useful.</strong> If you can help, do. If you can\'t, a kind word still counts.</li><li><strong>Ask before sharing.</strong> Photos of other people need their yes.</li><li><strong>No hard selling.</strong> Sharing your work is lovely, repeating your shop link is not.</li></ul>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>Short enough that I actually read it. Thank you.</p>',
						),
						array(
							'author'  => 'carlos',
							'content' => '<p>On selling: is it all right to mention that my cafe is hosting the next meetup?</p>',
						),
						array(
							'author'  => 'admin',
							'content' => '<p>Yes, that is helpful information. Just keep the focus on the get-together.</p>',
						),
						array(
							'author'  => 'grace',
							'content' => '<p>The photo rule matters a lot at the food bank. Glad it\'s written down.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>Could we add that beginners\' questions are welcome? Some people need to hear it.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Consider it added in spirit: no question here is too basic.</p>',
						),
					),
				),
				array(
					'author'  => 'maya',
					'title'   => 'How to give feedback that people can use',
					'content' => '<p>Say what works first, then one thing you would try differently. If someone only wanted to show off, let them show off.</p>',
					'replies' => array(
						array(
							'author'  => 'priya',
							'content' => '<p>I like it when people say what they are unsure about. It tells me where to look.</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>Agreed. "Tell me about the joints" gets better answers than "thoughts?"</p>',
						),
					),
				),
				array(
					'author'  => 'theo',
					'title'   => 'What happens when you report a post',
					'content' => '<p>A report goes to the hosts only. We read the whole thread, then leave it, move it or remove it. The person who posted is not told who reported.</p>',
				),
				array(
					'author'  => 'maya',
					'title'   => 'Sharing advice about health, money and safety',
					'content' => '<p>Speak from your own experience and say so. For anything serious, point people towards someone qualified.</p>',
					'replies' => array(
						array(
							'author'  => 'hana',
							'content' => '<p>Thank you. "This helped me" is very different from "you should do this".</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>A good reminder before I recommend my shoes to everyone.</p>',
						),
					),
				),
				array(
					'author'  => 'theo',
					'title'   => 'When a discussion gets heated',
					'content' => '<p>Step away for an hour. It is nearly always worth it. If a thread needs a host, report it and we will look.</p>',
				),
				array(
					'author'  => 'admin',
					'title'   => 'Selling, swapping and giving away',
					'content' => '<p>Giving and swapping are welcome. Occasional sales between members are fine if you are upfront about price and condition.</p>',
				),
			),
			'help'                  => array(
				array(
					'author'  => 'yuki',
					'title'   => 'How do I change my profile picture?',
					'content' => '<p>I am still a grey circle and would like to be a person, or at least a turnip.</p>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>Vote for turnip.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Square photos work best, so crop a little generously around the face or vegetable.</p>',
						),
						array(
							'author'  => 'finn',
							'content' => '<p>I did mine on my phone and it took about a minute.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>Done. I am now a very proud turnip.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>A fine specimen.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'theo',
						'content' => '<p>Open your own profile and choose <strong>Edit Profile</strong>. Upload a photo there, crop it and save. If you skip it, your Gravatar is used instead.</p>',
					),
				),
				array(
					'author'  => 'omar',
					'title'   => 'Can I follow just the spaces I care about?',
					'content' => '<p>I love the walking posts but I do not need every sourdough update. No offence to the sourdough.</p>',
					'answer'  => array(
						'author'  => 'maya',
						'content' => '<p>Yes. Open a space and use the <strong>Follow</strong> button. Follow the ones you want updates from and leave the rest. You can still visit any public space whenever you like.</p>',
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'I am getting more notifications than I can read',
					'content' => '<p>A thread I replied to once has become very popular. How do I turn things down without missing replies to my own posts?</p>',
					'replies' => array(
						array(
							'author'  => 'marco',
							'content' => '<p>I turned off email and kept the on-site ones. Much calmer.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>That did it. My phone has stopped buzzing through lessons.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'theo',
						'content' => '<p>Open your <strong>Notification preferences</strong> and switch off the kinds you don\'t need, especially the email ones. You can also stop following the busy space or topic. Keep replies to your posts switched on.</p>',
					),
				),
				array(
					'author'  => 'grace',
					'title'   => 'Is there a way to fix a typo after posting?',
					'content' => '<p>I announced the plant swap for the wrong Saturday. Please tell me I can edit it.</p>',
					'answer'  => array(
						'author'  => 'sofia',
						'content' => '<p>Open your post and choose <strong>Edit</strong>, change the date and save. If people already replied, add a short note saying you corrected it so nobody is confused.</p>',
					),
				),
				array(
					'author'  => 'noah',
					'title'   => 'Where did that bread recipe I saved go?',
					'content' => '<p>I know I saved it. I do not know where saved things live.</p>',
					'answer'  => array(
						'author'  => 'lena',
						'content' => '<p>Saved posts are under <strong>Bookmarks</strong>. Use the bookmark button on any post and it will wait for you there.</p>',
					),
				),
				array(
					'author'  => 'hana',
					'title'   => 'What should I do about a post that looks like spam?',
					'content' => '<p>Someone is offering miracle weight loss tea. I do not want to reply and push it up.</p>',
					'replies' => array(
						array(
							'author'  => 'theo',
							'content' => '<p>Seen it and removed it. Thanks for not feeding it.</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>That was quick. Thank you.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'maya',
						'content' => '<p>Right call. Use <strong>Report</strong> on the post and say it is advertising. The hosts will see it and deal with it, no reply needed.</p>',
					),
				),
				array(
					'author'  => 'carlos',
					'title'   => 'Any tips for getting a coffee stain out of a linen tablecloth?',
					'content' => '<p>It is my grandmother\'s. I am pretending to be calm.</p>',
					'replies' => array(
						array(
							'author'  => 'sofia',
							'content' => '<p>Do not put it anywhere near hot water or an iron until the stain is gone.</p>',
						),
						array(
							'author'  => 'grace',
							'content' => '<p>And let it dry flat in daylight afterwards. Sun is surprisingly helpful on linen.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'david',
						'content' => '<p>Rinse from the back with cold water straight away, then work in a little mild washing liquid and leave it half an hour. Rinse again. For an old stain, soak overnight in cool water with an oxygen bleach, after testing a corner.</p>',
					),
				),
				array(
					'author'  => 'finn',
					'title'   => 'How do people keep a hobby going through a busy month?',
					'content' => '<p>I have not touched the soldering iron in weeks and it is bothering me.</p>',
				),
			),
			'show-and-tell'         => array(
				array(
					'author'  => 'bob',
					'title'   => 'Finally finished the walnut bookshelf',
					'content' => '<p>Eleven months, two changes of plan and one plank cut to the wrong length. It is up, it is level and it is holding actual books.</p><p>Ask me anything except how long I said it would take.</p>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>Holding actual books is the highest praise a shelf can get.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>How did you fix it to the wall? Mine is leaning thoughtfully.</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>Two hidden brackets into the studs. Please do fix yours before it decides for you.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>The grain on the second shelf is gorgeous. Did you oil it?</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>Three thin coats of hardwax oil, a day apart.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>I would like to commission one, in eleven months.</p>',
						),
					),
				),
				array(
					'author'  => 'lena',
					'title'   => 'A cardigan with only one mistake I can find',
					'content' => '<p>Moss green, wooden buttons. There is a rogue purl on the left sleeve and I have decided it is a signature.</p>',
					'replies' => array(
						array(
							'author'  => 'priya',
							'content' => '<p>Signature. Absolutely.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>How long does something like this take?</p>',
						),
						array(
							'author'  => 'lena',
							'content' => '<p>About six weeks of evenings, with breaks for library drama.</p>',
						),
					),
				),
				array(
					'author'  => 'finn',
					'title'   => 'The radio works again',
					'content' => '<p>A 1958 tabletop set that had not made a sound in decades. Two new capacitors, a lot of cleaning, and it hums like it is pleased with itself.</p>',
					'replies' => array(
						array(
							'author'  => 'bob',
							'content' => '<p>Lovely work. Old sets have such a warm sound.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>My dad had one like this. Thanks for bringing it back.</p>',
						),
					),
				),
				array(
					'author'  => 'priya',
					'title'   => 'Thirty days of five-minute sketches',
					'content' => '<p>Mostly cups, one very patient dog, and a bus stop. The dog is the best one and he knows it.</p>',
				),
				array(
					'author'  => 'maya',
					'title'   => 'First pots from the new glaze',
					'content' => '<p>The blue came out. The green came out brown. I am calling it autumn.</p>',
					'replies' => array(
						array(
							'author'  => 'aisha',
							'content' => '<p>Can I photograph the blue one some time? The light would love it.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Yes please, bring your camera on Saturday.</p>',
						),
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'I hemmed a pair of trousers',
					'content' => '<p>They are the same length as each other. I would like that noted.</p>',
				),
				array(
					'author'  => 'david',
					'title'   => 'Raised bed made from an old wardrobe',
					'content' => '<p>The sides of a wardrobe nobody wanted, lined and filled. Lettuces moved in last week.</p>',
				),
			),
			'in-the-kitchen'        => array(
				array(
					'author'  => 'carlos',
					'title'   => 'The sourdough finally rose',
					'content' => '<p>After five flat loaves I have one with holes in it. The change was boring: a warmer spot and more patience.</p><p>Post your flat ones too, it helps morale.</p>',
					'replies' => array(
						array(
							'author'  => 'sofia',
							'content' => '<p>Beautiful. What did you use as a warm spot?</p>',
						),
						array(
							'author'  => 'carlos',
							'content' => '<p>On a shelf above the coffee machine. Perks of the job.</p>',
						),
						array(
							'author'  => 'noah',
							'content' => '<p>I have been using the top of the fridge, which is apparently not warm at all.</p>',
						),
						array(
							'author'  => 'marco',
							'content' => '<p>Oven switched off with just the light on. Works every time.</p>',
						),
						array(
							'author'  => 'noah',
							'content' => '<p>Trying that tonight. Pepper may not supervise from here but the offer stands.</p>',
						),
					),
				),
				array(
					'author'  => 'sofia',
					'title'   => 'What I eat after a night shift',
					'content' => '<p>Rice, a soft egg, spring onion, a spoon of chili crisp. Ten minutes and then bed.</p>',
					'replies' => array(
						array(
							'author'  => 'hana',
							'content' => '<p>Stealing this for late clinic days.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>The soft egg is doing a lot of work and I respect it.</p>',
						),
					),
				),
				array(
					'author'  => 'marco',
					'title'   => 'Rye bread that did not survive',
					'content' => '<p>I present to you a brick. It could hold open a door. What went wrong is anyone\'s guess, though Pepper looked unsurprised.</p>',
					'replies' => array(
						array(
							'author'  => 'carlos',
							'content' => '<p>Rye likes a wetter dough than you would think, and it won\'t stretch like wheat.</p>',
						),
						array(
							'author'  => 'marco',
							'content' => '<p>So it was thirsty. Understood.</p>',
						),
					),
				),
				array(
					'author'  => 'grace',
					'title'   => 'Big pot lentil soup for twenty',
					'content' => '<p>This is what we make for volunteer evenings.</p><ul><li>One onion, carrot and celery stick per four people</li><li>A good handful of red lentils each</li><li>Cumin, a tin of tomatoes, lemon at the end</li></ul>',
				),
				array(
					'author'  => 'noah',
					'title'   => 'One-pan dinner that even I managed',
					'content' => '<p>Sausages, peppers, potatoes, hot oven, forty minutes. I felt like a chef.</p>',
				),
				array(
					'author'  => 'alice',
					'title'   => 'Share your family soup recipe',
					'content' => '<p>I collect them. Bonus points if the measurements are things like "the blue cup".</p>',
					'replies' => array(
						array(
							'author'  => 'yuki',
							'content' => '<p>Miso soup with whatever the market had. My mother measured by looking.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>Leek and potato. The secret is more leek than seems reasonable.</p>',
						),
						array(
							'author'  => 'alice',
							'content' => '<p>Both are going in the notebook.</p>',
						),
					),
				),
			),
			'garden-and-home'       => array(
				array(
					'author'  => 'david',
					'title'   => 'Tomatoes: what are you sowing this year?',
					'content' => '<p>I am sticking with two old favourites and one experiment. Last year\'s experiment was purple and tasted of very little.</p><p>Share your list and your regrets.</p>',
					'replies' => array(
						array(
							'author'  => 'yuki',
							'content' => '<p>I have a bucket and a windowsill. What would you try first?</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>A small cherry type. Forgiving, quick and you get to eat them sooner.</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>Tumbling ones work nicely on my balcony rail.</p>',
						),
						array(
							'author'  => 'grace',
							'content' => '<p>I\'ll have spare seedlings at the swap, so don\'t buy too many.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>One cherry plant from Grace. Plan made.</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>If you need a stake, I have far too many offcuts.</p>',
						),
					),
				),
				array(
					'author'  => 'yuki',
					'title'   => 'Is my garlic meant to look like this?',
					'content' => '<p>Green shoots, slightly yellow tips. I am worried and I love them.</p>',
					'replies' => array(
						array(
							'author'  => 'david',
							'content' => '<p>Perfectly normal after a cold spell. Don\'t overwater and they\'ll be fine.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>I have put the watering can down.</p>',
						),
					),
				),
				array(
					'author'  => 'bob',
					'title'   => 'Weekend job: silencing a squeaky stair',
					'content' => '<p>Talc in the gap for a quick fix, a screw from underneath for a proper one. Do the talc first, you may never need the screw.</p>',
				),
				array(
					'author'  => 'grace',
					'title'   => 'Street plant swap: what we learned last time',
					'content' => '<p>Label everything. Three people went home with mint believing it was something else, and mint does not forgive.</p>',
				),
				array(
					'author'  => 'hana',
					'title'   => 'Herbs that survive a windy balcony',
					'content' => '<p>Thyme and chives have shrugged off everything. Basil needs a corner and compliments.</p>',
					'replies' => array(
						array(
							'author'  => 'yuki',
							'content' => '<p>Do chives come back every year?</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>Mine have for three years. Cut them often.</p>',
						),
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'Painted the hallway, regret nothing',
					'content' => '<p>A warm yellow. It was meant to be subtle. It is not, and I like it.</p>',
				),
			),
			'reading-corner'        => array(
				array(
					'author'  => 'lena',
					'title'   => 'What is on your bedside table right now?',
					'content' => '<p>Mine is a slim novel about a lighthouse keeper and a very fat book about mushrooms. Guess which one I am actually reading.</p><p>All formats count, audiobooks included.</p>',
					'replies' => array(
						array(
							'author'  => 'david',
							'content' => '<p>A history of canals. It is better than it sounds, though not by everyone\'s standards.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>Audiobook on the commute home. A cosy mystery, because after a shift I need everyone to be fine.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>A graphic memoir. I keep stopping to look at how the panels work.</p>',
						),
						array(
							'author'  => 'finn',
							'content' => '<p>The manual for a radio from 1962. It has a plot, if you squint.</p>',
						),
						array(
							'author'  => 'lena',
							'content' => '<p>Finn, that counts. Mushroom book wins here, by the way.</p>',
						),
					),
				),
				array(
					'author'  => 'priya',
					'title'   => 'Do you finish books you are not enjoying?',
					'content' => '<p>I used to. Now I give it fifty pages and part as friends.</p>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>Fifty pages is generous. Life is short and the pile is tall.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>I finish them out of spite, and then complain.</p>',
						),
					),
				),
				array(
					'author'  => 'sofia',
					'title'   => 'Comfort reads for a hard week',
					'content' => '<p>Tell me the book you go back to. I need one where the biggest problem is a village fete.</p>',
					'replies' => array(
						array(
							'author'  => 'alice',
							'content' => '<p>Anything with a dinner party that goes slightly wrong.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>Slightly wrong is exactly the dose.</p>',
						),
					),
				),
				array(
					'author'  => 'omar',
					'title'   => 'I read my first whole novel in years',
					'content' => '<p>I listened to half while walking and read the rest. It counts. I have decided.</p>',
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Books for a nine-year-old who says reading is boring',
					'content' => '<p>Football related is a plus. Funny is essential.</p>',
				),
				array(
					'author'  => 'david',
					'title'   => 'A library habit worth keeping',
					'content' => '<p>Borrow two, one you want and one you would never pick. The second one surprises me about a third of the time.</p>',
				),
			),
			'recommendations'       => array(
				array(
					'author'  => 'yuki',
					'title'   => 'A good first pair of secateurs?',
					'content' => '<p>I have been using kitchen scissors. I am aware.</p>',
					'replies' => array(
						array(
							'author'  => 'david',
							'content' => '<p>Kitchen scissors everywhere just winced.</p>',
						),
						array(
							'author'  => 'grace',
							'content' => '<p>Try them in your hand before buying. The handles matter more than the name.</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>And get ones with a replaceable blade.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>So I should go to an actual shop. Noted.</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>Left-handed ones exist too, in case that\'s you.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'david',
						'content' => '<p>Get a mid-priced bypass pair, the kind where the blades pass each other like scissors. Wipe them after use and sharpen once a season. They will last years, which cheap anvil ones rarely do.</p>',
					),
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Running shoes for someone who hates running',
					'content' => '<p>I coach on Sundays and have started jogging so I can keep up with ten-year-olds.</p>',
					'replies' => array(
						array(
							'author'  => 'omar',
							'content' => '<p>Or walk fast. I will not be judged.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>The children will judge me, Omar. Run-walk it is.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'hana',
						'content' => '<p>Go to a running shop that lets you try them moving. Pick the pair that feels comfortable straight away, not the one that needs breaking in. Start with run-walk intervals so your shins stay friendly.</p>',
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'A beginner sewing book that is not scary',
					'content' => '<p>Preferably one with pictures and no assumption that I know what a facing is.</p>',
					'replies' => array(
						array(
							'author'  => 'priya',
							'content' => '<p>A tote bag was my first make too. Wonky, still in use.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>Wonky and in use is the goal.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'lena',
						'content' => '<p>Look for a beginners book that is project based, starting with a tote bag or cushion cover, with a picture for every step. Borrow two or three from the library before you buy one.</p>',
					),
				),
				array(
					'author'  => 'carlos',
					'title'   => 'Chairs that survive a busy cafe',
					'content' => '<p>Comfortable for an hour, easy to stack, not wobbly by spring.</p>',
					'replies' => array(
						array(
							'author'  => 'grace',
							'content' => '<p>As a regular, I volunteer to sit.</p>',
						),
						array(
							'author'  => 'carlos',
							'content' => '<p>Your service is noted, and paid in coffee.</p>',
						),
					),
					'answer'  => array(
						'author'  => 'bob',
						'content' => '<p>Solid wood with stretchers between the legs, or a simple steel frame. Skip glued joints with no bracing. Buy one, let your regulars sit in it for a week, then order.</p>',
					),
				),
				array(
					'author'  => 'aisha',
					'title'   => 'Where to get photos printed nicely?',
					'content' => '<p>I want a few of my sunrise shots on real paper for a gift.</p>',
				),
				array(
					'author'  => 'noah',
					'title'   => 'A podcast for long brewing sessions',
					'content' => '<p>Anything curious and calm. No shouting, please.</p>',
				),
				array(
					'author'  => 'finn',
					'title'   => 'Recommend me a soldering iron stand',
					'content' => '<p>Mine is a saucer. The saucer has had enough.</p>',
					'answer'  => array(
						'author'  => 'bob',
						'content' => '<p>A weighted stand with a brass wool cleaner. The weight stops the cable pulling it over, which is the part that actually matters.</p>',
					),
				),
			),
			'local-meetups'         => array(
				array(
					'author'  => 'grace',
					'title'   => 'Sunday coffee and walk, who is in?',
					'content' => '<p>Meet by the fountain at ten, gentle loop along the river, coffee at Carlos\'s cafe afterwards. Dogs, prams and slow walkers all welcome.</p><p>Reply so I know how many cups to warn him about.</p>',
					'replies' => array(
						array(
							'author'  => 'omar',
							'content' => '<p>In. I\'ll walk at the back and pretend it\'s on purpose.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>In, if someone can point out the fountain.</p>',
						),
						array(
							'author'  => 'grace',
							'content' => '<p>Big stone one by the station. I\'ll wear a green hat.</p>',
						),
						array(
							'author'  => 'carlos',
							'content' => '<p>I\'ll keep the long table free from eleven.</p>',
						),
						array(
							'author'  => 'aisha',
							'content' => '<p>Coming with a camera. Say if you\'d rather not be in photos.</p>',
						),
						array(
							'author'  => 'marco',
							'content' => '<p>Bringing rolls, the good kind this time.</p>',
						),
					),
				),
				array(
					'author'  => 'maya',
					'title'   => 'What time suits you for monthly get-togethers?',
					'content' => '<p>I\'d like to settle on a regular slot so people can plan.</p>',
					'replies' => array(
						array(
							'author'  => 'sofia',
							'content' => '<p>A daytime option now and then would help shift workers.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>Not Sunday mornings for me, that\'s football.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Noted. We may alternate.</p>',
						),
					),
					'poll'    => array(
						'question' => 'When should our monthly get-together be?',
						'options'  => array( 'Weekday evening', 'Saturday morning', 'Sunday afternoon', 'It should alternate' ),
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'Anyone near the north side for a craft evening?',
					'content' => '<p>Bring whatever you are stuck on. I\'ll have the kettle and a sewing machine I am afraid of.</p>',
					'replies' => array(
						array(
							'author'  => 'lena',
							'content' => '<p>I\'ll bring knitting and courage.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>Both badly needed.</p>',
						),
					),
				),
				array(
					'author'  => 'carlos',
					'title'   => 'Cafe table free on first Thursdays',
					'content' => '<p>From six. Come and sit, no agenda.</p>',
				),
				array(
					'author'  => 'yuki',
					'title'   => 'Looking for a gardening neighbour',
					'content' => '<p>I can carry heavy things in exchange for being told what I am doing wrong.</p>',
				),
				array(
					'author'  => 'bob',
					'title'   => 'Repair evening at the hall',
					'content' => '<p>Bring a lamp, a wobbly chair or a torn bag. We fix what we can and are honest about the rest.</p>',
					'replies' => array(
						array(
							'author'  => 'finn',
							'content' => '<p>I can take the radios and anything with a plug that deserves it.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>I\'ll learn zips from anyone who knows them.</p>',
						),
					),
				),
			),
			'events-and-challenges' => array(
				array(
					'author'  => 'maya',
					'title'   => 'Suggest next month\'s photo challenge',
					'content' => '<p>One theme, four weeks, any camera including the old phone in your drawer. Vote below or add your own.</p>',
					'replies' => array(
						array(
							'author'  => 'aisha',
							'content' => '<p>Reflections would be fun after all this rain.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>Doorways. I have been collecting them for years without meaning to.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Something I can do on a lunchtime walk, please.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>Hands at work could be lovely, with permission of course.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>All good ones. Whatever loses this time goes on the list.</p>',
						),
					),
					'poll'    => array(
						'question' => 'What should next month\'s photo challenge be?',
						'options'  => array( 'Reflections', 'Doorways', 'Hands at work', 'Something green' ),
					),
				),
				array(
					'author'  => 'theo',
					'title'   => 'Pantry challenge: show us what you made',
					'content' => '<p>Cupboard only. My entry is chickpeas, a sad lemon and optimism.</p>',
					'replies' => array(
						array(
							'author'  => 'sofia',
							'content' => '<p>Pasta with anchovies and the end of a bag of breadcrumbs. Very good actually.</p>',
						),
						array(
							'author'  => 'noah',
							'content' => '<p>I made pancakes and called it dinner.</p>',
						),
						array(
							'author'  => 'theo',
							'content' => '<p>Fully within the rules.</p>',
						),
					),
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Step challenge for people who don\'t like challenges',
					'content' => '<p>Pick your own number. Beat it or don\'t. We clap either way.</p>',
					'replies' => array(
						array(
							'author'  => 'omar',
							'content' => '<p>Six thousand and a smug face.</p>',
						),
						array(
							'author'  => 'hana',
							'content' => '<p>A sensible number. Build up slowly.</p>',
						),
					),
				),
				array(
					'author'  => 'grace',
					'title'   => 'Plant swap helpers wanted',
					'content' => '<p>Two people for tables and one for labels. Tea provided.</p>',
				),
				array(
					'author'  => 'lena',
					'title'   => 'Read a book from a place you have never been',
					'content' => '<p>Six weeks. Tell us where it took you.</p>',
				),
				array(
					'author'  => 'priya',
					'title'   => 'Sketch evening at the museum cafe',
					'content' => '<p>Last Wednesday of the month. Terrible drawings are the house style.</p>',
				),
			),
			'wins-and-milestones'   => array(
				array(
					'author'  => 'omar',
					'title'   => 'One hundred days of lunchtime walks',
					'content' => '<p>I did not miss a single one. My shoes would like a word.</p>',
				),
				array(
					'author'  => 'yuki',
					'title'   => 'I harvested my first garlic',
					'content' => '<p>Three small bulbs. I have never been prouder of anything so tiny.</p>',
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Our under-tens won their first match',
					'content' => '<p>Two to one. There were tears, mostly mine.</p>',
				),
				array(
					'author'  => 'elena',
					'title'   => 'A student played the whole piece through',
					'content' => '<p>No stopping, no sighing. We celebrated with a sticker.</p>',
				),
				array(
					'author'  => 'lena',
					'title'   => 'Both socks are finished',
					'content' => '<p>The rumor was true. There are two.</p>',
				),
				array(
					'author'  => 'sofia',
					'title'   => 'Passed my course!',
					'content' => '<p>Studied between night shifts for a year. I am going to sleep for a week.</p>',
				),
				array(
					'author'  => 'marco',
					'title'   => 'Sold out at the weekend bake stall',
					'content' => '<p>Every roll gone by eleven. Pepper takes full credit.</p>',
				),
			),
			'ideas-and-suggestions' => array(
				array(
					'author'  => 'maya',
					'title'   => 'A monthly photo challenge',
					'content' => '<p>One theme each month, share by the last Sunday, no judging. It gets people looking around. Which themes would you try?</p>',
					'replies' => array(
						array(
							'author'  => 'aisha',
							'content' => '<p>Yes. I can pick a few shots to talk through each month.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Please keep it phone friendly.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Phones very much included.</p>',
						),
					),
				),
				array(
					'author'  => 'lena',
					'title'   => 'A community book club',
					'content' => '<p>One book every six weeks, chosen by vote, with a thread for spoilers and another without.</p>',
					'replies' => array(
						array(
							'author'  => 'david',
							'content' => '<p>In, provided we sometimes read something with a map in it.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>Audiobooks count, yes?</p>',
						),
						array(
							'author'  => 'lena',
							'content' => '<p>Always.</p>',
						),
					),
					'poll'    => array(
						'question' => 'What should the book club read first?',
						'options'  => array( 'A mystery', 'A memoir', 'A classic', 'Something translated' ),
					),
				),
				array(
					'author'  => 'alice',
					'title'   => 'Pair newcomers with a buddy',
					'content' => '<p>A friendly member who says hello, points out a couple of spaces and answers the small questions for the first two weeks.</p>',
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Skill swap mentoring',
					'content' => '<p>An hour of what you know for an hour of what you don\'t. I can trade football drills for cooking help.</p>',
					'replies' => array(
						array(
							'author'  => 'noah',
							'content' => '<p>I\'ll trade you a ginger beer lesson.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>Deal, outdoors.</p>',
						),
					),
				),
				array(
					'author'  => 'carlos',
					'title'   => 'A recipe swap box at the cafe',
					'content' => '<p>Write a favorite on a card, take another home. We can post the best ones here.</p>',
				),
				array(
					'author'  => 'grace',
					'title'   => 'Neighbourhood meetups by area',
					'content' => '<p>One volunteer per area to suggest a date now and then, so nobody has to cross town.</p>',
				),
				array(
					'author'  => 'elena',
					'title'   => 'Lending shelf for tools and kit',
					'content' => '<p>Sewing machines, ladders, preserving pans. Borrow before you buy.</p>',
				),
			),
			'off-topic'             => array(
				array(
					'author'  => 'theo',
					'title'   => 'What small thing made your week better?',
					'content' => '<p>Mine: someone returned my bike pump after eight months, with a note.</p><p>Small is the point. Go.</p>',
					'replies' => array(
						array(
							'author'  => 'yuki',
							'content' => '<p>A neighbor waved first.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>A patient\'s grandson drew me as a superhero with a very large thermometer.</p>',
						),
						array(
							'author'  => 'marco',
							'content' => '<p>Pepper sat on me for an entire film.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>First frog in the pond.</p>',
						),
						array(
							'author'  => 'alice',
							'content' => '<p>Someone asked for my soup notebook. I have waited years.</p>',
						),
						array(
							'author'  => 'theo',
							'content' => '<p>This thread is now the best part of mine.</p>',
						),
					),
				),
				array(
					'author'  => 'marco',
					'title'   => 'Cats and bread dough: a warning',
					'content' => '<p>Cover the bowl. That is all. Do not ask.</p>',
					'replies' => array(
						array(
							'author'  => 'noah',
							'content' => '<p>I have so many questions.</p>',
						),
						array(
							'author'  => 'marco',
							'content' => '<p>There is a paw print in the focaccia.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>I\'d draw that.</p>',
						),
					),
				),
				array(
					'author'  => 'elena',
					'title'   => 'What song is stuck in your head?',
					'content' => '<p>Twelve children played the same three notes all afternoon. Please replace them.</p>',
				),
				array(
					'author'  => 'omar',
					'title'   => 'Is it normal to have a favourite bench?',
					'content' => '<p>Third one along the river. Good back support, excellent ducks.</p>',
					'replies' => array(
						array(
							'author'  => 'grace',
							'content' => '<p>Completely normal. Mine is by the library.</p>',
						),
						array(
							'author'  => 'lena',
							'content' => '<p>I will defend that bench against all comers.</p>',
						),
					),
				),
				array(
					'author'  => 'finn',
					'title'   => 'Tea drinkers, how many cups?',
					'content' => '<p>Asking for a friend who is me and is on number seven.</p>',
				),
				array(
					'author'  => 'alice',
					'title'   => 'Unpopular opinions, gentle ones only',
					'content' => '<p>I\'ll start: the best part of a party is the washing up chat.</p>',
				),
			),
			'health-and-movement'   => array(
				array(
					'author'  => 'omar',
					'title'   => 'From no walking to every day: what helped me',
					'content' => '<p>I started with ten minutes after lunch and refused to make it bigger for a month. Now it is forty and I miss it when it rains too hard.</p><p>What got you started?</p>',
					'replies' => array(
						array(
							'author'  => 'hana',
							'content' => '<p>Starting small is the whole trick. Well done.</p>',
						),
						array(
							'author'  => 'jamal',
							'content' => '<p>Football kids shamed me into it.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>I walk home the long way after shifts. It helps me sleep.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>A plant nursery on the route. Dangerous for my wallet.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Excellent motivation all round.</p>',
						),
					),
				),
				array(
					'author'  => 'hana',
					'title'   => 'Two-minute stretch for desk shoulders',
					'content' => '<p>Shoulders back and down, hold a doorframe, step through gently, breathe. Stop if it hurts.</p>',
					'replies' => array(
						array(
							'author'  => 'priya',
							'content' => '<p>Did it between sketches. My neck says thank you.</p>',
						),
						array(
							'author'  => 'elena',
							'content' => '<p>Good for piano shoulders too.</p>',
						),
					),
				),
				array(
					'author'  => 'sofia',
					'title'   => 'How do shift workers sleep in daylight?',
					'content' => '<p>Blackout curtains and earplugs get me part of the way. What else works for you?</p>',
					'replies' => array(
						array(
							'author'  => 'theo',
							'content' => '<p>Phone in another room. Boring but it worked.</p>',
						),
						array(
							'author'  => 'sofia',
							'content' => '<p>I knew someone would say it.</p>',
						),
					),
				),
				array(
					'author'  => 'jamal',
					'title'   => 'Week three of jogging',
					'content' => '<p>I ran to the corner and back without bargaining with myself. Progress.</p>',
				),
				array(
					'author'  => 'david',
					'title'   => 'Gardening counts as exercise, discuss',
					'content' => '<p>My knees vote yes.</p>',
				),
				array(
					'author'  => 'noah',
					'title'   => 'Swimming for the first time since school',
					'content' => '<p>Four lengths, long rest, one more. Felt brilliant.</p>',
				),
			),
			'photography'           => array(
				array(
					'author'  => 'aisha',
					'title'   => 'Sunrise at the old bridge',
					'content' => '<p>I got there at six, froze, and had about four good minutes. Worth it.</p><p>Post a recent shot and tell us one thing about how you took it.</p>',
					'replies' => array(
						array(
							'author'  => 'maya',
							'content' => '<p>The mist under the arch is lovely.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>How did you stop the sky going white?</p>',
						),
						array(
							'author'  => 'aisha',
							'content' => '<p>Tapped on the brightest part and dragged the exposure down a little.</p>',
						),
						array(
							'author'  => 'omar',
							'content' => '<p>Took a duck on my walk. It moved. I present a brown blur.</p>',
						),
						array(
							'author'  => 'aisha',
							'content' => '<p>A very energetic duck. Rest your arm on a rail next time.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>Saving this to paint from, if you don\'t mind.</p>',
						),
					),
				),
				array(
					'author'  => 'priya',
					'title'   => 'Phone photos in bad kitchen light',
					'content' => '<p>Turn off the ceiling lamp and move the plate to the window. My soup has never looked so good.</p>',
					'replies' => array(
						array(
							'author'  => 'carlos',
							'content' => '<p>Trying this for the cake counter tomorrow.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>Show us the cake.</p>',
						),
					),
				),
				array(
					'author'  => 'david',
					'title'   => 'Forty years of the same tree',
					'content' => '<p>I have photographed it most autumns. It has changed less than I have.</p>',
				),
				array(
					'author'  => 'yuki',
					'title'   => 'First attempt at a close-up',
					'content' => '<p>A raindrop on a garlic shoot. Naturally.</p>',
					'replies' => array(
						array(
							'author'  => 'aisha',
							'content' => '<p>Sharp right where it matters. Nice.</p>',
						),
						array(
							'author'  => 'yuki',
							'content' => '<p>I took sixty to get one.</p>',
						),
					),
				),
				array(
					'author'  => 'finn',
					'title'   => 'Old film camera from a jumble sale',
					'content' => '<p>The shutter still fires. No idea about the rest yet.</p>',
				),
				array(
					'author'  => 'aisha',
					'title'   => 'Asking before photographing people',
					'content' => '<p>A smile and a quick question, and I show them the picture. Most say yes, and a no is completely fine.</p>',
				),
			),
			'hosts-and-volunteers'  => array(
				array(
					'author'  => 'admin',
					'title'   => 'Who is welcoming new members this month?',
					'content' => '<p>A first reply within a day makes a big difference. Put your name down for a week if you can.</p><p>No script needed, just be yourself.</p>',
					'replies' => array(
						array(
							'author'  => 'alice',
							'content' => '<p>I\'ll take the first week.</p>',
						),
						array(
							'author'  => 'priya',
							'content' => '<p>Second week is mine.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>Third, and I promise not to lead with tomatoes.</p>',
						),
						array(
							'author'  => 'bob',
							'content' => '<p>Fourth week. I\'ll keep it brief.</p>',
						),
						array(
							'author'  => 'maya',
							'content' => '<p>Thank you all. I\'ll cover any gaps.</p>',
						),
					),
				),
				array(
					'author'  => 'maya',
					'title'   => 'Notes from the last volunteer catch-up',
					'content' => '<p>We agreed on a calmer events calendar, one highlight a week, and more daytime meetups.</p>',
					'replies' => array(
						array(
							'author'  => 'theo',
							'content' => '<p>I\'ll draft the calendar this weekend.</p>',
						),
						array(
							'author'  => 'alice',
							'content' => '<p>Send it over and I\'ll check for clashes.</p>',
						),
					),
				),
				array(
					'author'  => 'theo',
					'title'   => 'A gentle way to move a topic',
					'content' => '<p>Say why, say where it went, and thank them for posting. Nobody should feel told off for picking the wrong space.</p>',
				),
				array(
					'author'  => 'alice',
					'title'   => 'Budget for the spring swap',
					'content' => '<p>Tea, labels, two folding tables. Borrowing beats buying.</p>',
					'replies' => array(
						array(
							'author'  => 'bob',
							'content' => '<p>I have the tables.</p>',
						),
						array(
							'author'  => 'david',
							'content' => '<p>And I have more labels than sense.</p>',
						),
					),
				),
				array(
					'author'  => 'priya',
					'title'   => 'Poster for the get-together',
					'content' => '<p>Draft is done. Tell me if the duck is too much.</p>',
				),
				array(
					'author'  => 'maya',
					'title'   => 'Looking after ourselves too',
					'content' => '<p>If you need a week off, say so. No reasons required.</p>',
				),
			),
		);
	}

	/**
	 * Short generic replies that fit any thread, used to lengthen one.
	 *
	 * @return array<int, string>
	 */
	public static function reply_pool(): array {
		return array(
			'This made my morning.',
			'Saving this for the weekend.',
			'Thanks for sharing this.',
			'I needed to read this today.',
			'Count me interested.',
			'Love this.',
			'What a lovely thing to post.',
			'Following along to see what others say.',
			'I had not thought of it that way.',
			'Great idea.',
			'Well done, you.',
			'This is why I keep coming back here.',
			'Same here, so you are not alone.',
			'Please keep us posted.',
			'I might have to try this.',
			'That is really encouraging.',
			'Good luck, and tell us how it goes.',
			'Nicely put.',
			'I learned something just now.',
			'Yes, more of this please.',
			'You have inspired me to have a go.',
			'Passing this on to a friend.',
			'So glad you posted.',
			'That sounds like a good plan.',
			'Thank you, this helps a lot.',
			'I am smiling at this.',
			'Seconding everything above.',
			'Brilliant, truly.',
			'I was wondering the same thing.',
			'Cheering you on from here.',
			'What a nice thread.',
			'Adding this to my list.',
			'This community is the best.',
			'Looking forward to the update.',
		);
	}

	/**
	 * Which demo tags fit each space, by space slug. Topics are tagged only from
	 * their own space's list, so a cooking question is never tagged "books".
	 *
	 * @return array<string, string[]>
	 */
	public static function space_tags(): array {
		return array(
			'introductions'         => array( 'introductions', 'beginner' ),
			'help'                  => array( 'beginner', 'advice' ),
			'show-and-tell'         => array( 'crafts', 'diy', 'photography' ),
			'in-the-kitchen'        => array( 'recipes', 'beginner' ),
			'garden-and-home'       => array( 'gardening', 'diy' ),
			'reading-corner'        => array( 'books' ),
			'recommendations'       => array( 'advice', 'books' ),
			'local-meetups'         => array( 'events' ),
			'events-and-challenges' => array( 'events', 'photography' ),
			'ideas-and-suggestions' => array( 'feedback' ),
			'health-and-movement'   => array( 'fitness', 'advice' ),
			'photography'           => array( 'photography', 'beginner' ),
			'wins-and-milestones'   => array( 'wins' ),
		);
	}

	/**
	 * Tag names attached to the demo topics.
	 *
	 * @return array<int, string>
	 */
	public static function tags(): array {
		return array(
			'introductions',
			'beginner',
			'recipes',
			'photography',
			'books',
			'gardening',
			'diy',
			'fitness',
			'events',
			'advice',
			'wins',
			'feedback',
			'crafts',
		);
	}
}
