=== Jetonomy - Community Forums, Q&A & Discussions ===
Contributors: wbcomdesigns, vapvarun
Tags: forum, community, discussion, Q&A, bbpress alternative
Requires at least: 6.7
Tested up to: 7.1
Stable tag: 2.2.3
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The community platform WordPress deserves. Forums, Q&A, Ideas, and social discussions - all in one fast, beautiful plugin.

== Description ==

**Jetonomy turns your WordPress site into a thriving community.** Whether you want a support forum, a Stack Overflow-style Q&A, an ideas board, or just a place for members to chat - Jetonomy handles it all without duct-taping six different plugins together.

It's built from scratch with modern WordPress tech: custom database tables (not slow post types), the WordPress Interactivity API (no jQuery, no React bundle), and a permission system that actually makes sense. The result is a community platform that feels snappy and looks great on every theme you throw at it.

If you're still running bbPress, wpForo, or Asgaros, Jetonomy ships with one-click importers for all three. Your community, your posts, your members - all move over cleanly.

---

### Four Community Types, One Plugin

**Forum** - Classic threaded discussion. Great for support, general chat, announcements.

**Q&A** - Questions get answers. Answers get voted on. The best answer floats to the top. Perfect for knowledge bases and support communities.

**Ideas** - Members submit ideas, vote, and see a roadmap. Works like UserVoice but lives inside WordPress. Ship the features your community actually wants.

**Social Feed** - Lightweight, scrollable discussion. Great for news communities or team spaces that don't need the full forum structure.

---

### Built to Be Fast at Scale

Most forum plugins store content in `wp_posts` and `wp_postmeta`. That works for 500 posts. It gets painful at 50,000. Jetonomy uses 23 purpose-built MySQL tables with proper indexes, denormalized counters, and FULLTEXT search. Your community can grow to 100,000+ posts without a performance crisis.

Every list view is paginated with indexed `LIMIT`/`OFFSET` queries, and page totals come from dedicated `COUNT(*)` methods rather than by loading rows and counting them. Frequently accessed data is cached through the WordPress object cache, so Redis or Memcached are used automatically if you have them. Batch queries everywhere - no N+1 problems.

---

### A Permission System That Actually Works

Jetonomy has three layers of permissions that stack together cleanly:

1. **WordPress Capabilities** - Admins and editors get full access. Subscribers get participant access. You control the defaults.
2. **Space Roles** - Every space has its own owner, moderators, and members. A space owner can moderate their own space without being a site admin.
3. **Trust Levels (0–5)** - New users start at Level 0 (limited posting). As they participate, Jetonomy automatically promotes them to Level 1, 2, and 3 based on thresholds you configure. Levels 4 and 5 are granted manually.

The trust level system is your best spam defense. New accounts can post, but they can't spam the whole site with impunity. Regular contributors earn more abilities over time.

---

### Free Features

**Community Structure**
- Forum, Q&A, Ideas, and Social discussion types
- Categories and Spaces (sub-communities) with drag-drop ordering
- Sub-spaces for nesting communities within communities
- Join policies per space: open, request-to-join, or invite-only
- Invite links with configurable expiry dates

**Content & Editor**
- Rich text editor with bold, italic, lists, code blocks, and headings
- Drag-and-drop image upload directly into the editor
- Paste images from clipboard - they upload automatically
- @mention users with autocomplete and instant notifications
- Auto-embed YouTube, Twitter/X, Vimeo, and other oEmbed URLs
- Emoji picker for reactions in replies
- Code syntax highlighting via Prism.js (50+ languages)
- Quote-to-reply: select any text and click Reply to quote it
- Threaded replies up to 3 levels deep with collapsible threads

**Navigation & Search**
- Full-text search with instant search-as-you-type results
- Tag system with tag pages and space-level tag filters
- Keyboard shortcuts: `j`/`k` to navigate, `l` to upvote, `r` to reply, `/` to search
- Clean permalink structure: `/community/s/slug/t/post-slug/`

**Community & Reputation**
- User profiles with bio, avatar, reputation, badges, and activity history
- User hover cards when you hover over any avatar or name
- Reputation system with points for posts, replies, votes, and accepted answers
- Trust Levels 0–5 with admin-configurable thresholds
- Leaderboard ranking community members by reputation
- Badge system (trust level badges automatic; custom badges in Pro)

**Voting**
- Upvote and downvote on posts and replies
- Accepted answers on Q&A spaces
- Idea status board (planned, in progress, shipped, declined) for Ideas spaces

**Notifications**
- In-app notification bell with unread count
- Email notifications (immediate) for replies, mentions, join requests and moderation actions; votes, reactions and badges notify in the community by default, and the owner can turn their emails on
- Notification preferences per user

**Moderation**
- Flag system - members flag content, moderators review a queue
- Akismet spam detection on every post and reply
- IP address tracking for ban enforcement
- Ban and silence system: ban prevents login, silence prevents posting
- Moderator queue in wp-admin and at `/community/mod/`

**Memberships & Access Control**
- Gate spaces behind membership levels (MemberPress, Paid Memberships Pro)
- Space access rules tied to membership plans
- Works with any membership plugin via the adapter system

**Admin Tools**
- Setup wizard with two paths: start fresh or load realistic demo data
- One-click demo data cleanup
- Full content management from wp-admin (edit/delete any post or reply)
- Drag-drop category and space ordering
- Import from bbPress, wpForo, and Asgaros (batched with progress bar and resume)
- Trust level threshold configuration
- Email notification settings

**Performance**
- Object caching (auto-detects Redis/Memcached)
- Eager loading with batch queries - no N+1 database calls
- Paginated REST API endpoints, with totals so clients can show page counts
- Denormalized counters (reply_count, post_count, vote_score updated on write)
- FULLTEXT indexes for instant search

**Developer Tools**
- 89 REST routes (122 method-endpoints) at `/wp-json/jetonomy/v1/`
- 75 abilities registered with the WordPress Abilities API (WP 6.9+), 76 with FluentCommunity
- 319 action hooks and filters for customization (134 actions, 185 filters)
- WP-CLI commands for trust level management and imports
- Template overrides: drop files in `your-theme/jetonomy/` to override any view
- RTL stylesheet included
- Translation-ready with `.pot` file

**SEO**
- Canonical URLs on every community page
- Open Graph tags (title, description, image for spaces)
- JSON-LD schema markup via Schema.org
- XML sitemap providers for spaces and posts
- Clean, SEO-friendly permalink structure

**Accessibility**
- Full WCAG accessibility audit on all templates
- Semantic HTML throughout
- Keyboard navigation support

---

### Pro Features

Jetonomy Pro extends the free plugin with power-user and enterprise features:

* **AI Integration** - Language-model-powered spam detection, content moderation, reply suggestions, and thread summaries. Pluggable providers including OpenAI, Anthropic, custom endpoints, and self-hosted Ollama (privacy-first).
* **Private Messaging** - Direct messages between members
* **Emoji Reactions** - React to posts and replies with custom emoji sets
* **Polls** - Run polls inside posts and spaces
* **Custom Fields** - Add custom fields to user profiles and posts
* **Analytics Dashboard** - See what your community talks about most, top contributors, growth trends
* **Email Digests** - Weekly/daily community digest emails
* **Advanced Auto-Moderation** - Rule-based moderation (keyword filters, rate limits, user score gates)
* **WooCommerce, Restrict Content Pro, LearnDash, Tutor LMS adapters** - Gate spaces behind courses or purchases
* **SEO Pro** - Per-space meta titles, Open Graph images, schema controls, and sitemap rules
* **Reply by Email** - Members reply to notification emails and the reply posts automatically
* **Web Push Notifications** - Browser push for replies, mentions, and moderation events
* **Webhooks** - Send HTTP POSTs to external services on community events
* **White-label branding** - Remove Jetonomy branding, use your own logo
* **Custom badge builder** - Design badges and award them manually or automatically

[Learn more about Jetonomy Pro →](https://wbcomdesigns.com/downloads/jetonomy-pro/)

---

### Works With Your Theme

Jetonomy reads your active theme's `theme.json` and automatically inherits fonts, colors, and spacing. No fighting with CSS specificity. No ugly white box inside your beautiful theme. The community looks like it belongs there.

Templates are fully overridable: create a `jetonomy/` folder in your theme directory and drop in any view or partial file to customize the markup.

---

== Installation ==

1. Upload the `jetonomy` folder to `/wp-content/plugins/`
2. Activate the plugin through the **Plugins** menu in WordPress
3. Click **Set Up Community** in the admin notice, or go to **Jetonomy → Dashboard** to launch the setup wizard

That's it. Your community lives at `/community/` (you can change the base slug in Settings).

== Screenshots ==

1. Community homepage with categories and spaces
2. Space view with topic listing and voting
3. Single post view with threaded replies
4. Q&A mode with accepted answer highlighted
5. Ideas board with roadmap view
6. Admin dashboard with statistics
7. Setup wizard - choose custom setup or demo data
8. Moderation queue with pending posts and flags

== Frequently Asked Questions ==

= Does Jetonomy replace bbPress? =

Yes. Jetonomy is a complete replacement for bbPress, built with modern WordPress architecture. It includes a one-click bbPress importer that migrates your forums, topics, replies, and user data. Your SEO is protected with 301 redirects from old bbPress URLs.

= Does it work with my theme? =

Jetonomy inherits your theme's fonts, colors, and spacing automatically using CSS custom properties and `theme.json`. The community looks native to your site, not bolted on. You can also override any template file by placing it in `your-theme/jetonomy/`.

= Will it handle my large community? =

Jetonomy was designed with scale in mind. It uses custom MySQL tables (not `wp_posts`), proper indexes, denormalized counters, and FULLTEXT search indexes. Redis and Memcached are auto-detected and used when available. List queries are paginated and read their totals from dedicated `COUNT(*)` queries.

= Can I gate spaces behind paid memberships? =

Yes. Jetonomy has built-in adapters for MemberPress and Paid Memberships Pro. You can restrict any space to specific membership plans. Additional adapters for WooCommerce, Restrict Content Pro, and LearnDash are available in Pro.

= What are Trust Levels and why do they matter? =

Trust Levels are Jetonomy's built-in spam defense and community health system. New users start at Level 0 with basic posting access. As they participate (create posts, receive replies, earn reputation), Jetonomy automatically promotes them. Levels 0–3 are earned automatically based on thresholds you configure. Levels 4 and 5 (Leader and Moderator) are granted manually by admins.

The result: new spammers can't immediately flood your community, and your most trusted members earn expanded abilities over time.

= Does it have full-text search? =

Yes. Jetonomy uses MySQL's native FULLTEXT indexes for fast, relevant search results. Typing in the search bar shows instant results as you type. The search system is built on a swappable adapter pattern - developers can write custom adapters for services like Meilisearch, Elasticsearch, or Algolia without touching the plugin core.

= Can my community members moderate their own spaces? =

Yes. Every space has its own owner and can have multiple moderators. Space moderators can manage content in their space without any wp-admin access. Site admins see a global moderation queue at `/community/mod/`.

= How do I import from bbPress, wpForo, or Asgaros? =

Go to **Jetonomy → Import** in your WordPress admin. Jetonomy detects which forum plugins are installed and shows the available importers. Imports run in batches with a progress bar - you can close the browser and the import continues. If the import stops, you can resume it exactly where it left off.

= Can I create a Q&A community like Stack Overflow? =

Yes. Create a space and set its type to Q&A. Questions get posted as normal topics. Any logged-in member can post answers (replies). The original poster can mark one answer as accepted, which pins it to the top. All answers are voteable, so the community surfaces the best ones.

= Does it support right-to-left languages? =

Yes. Jetonomy includes a dedicated RTL stylesheet that loads automatically when WordPress is using a right-to-left locale. The layout, text alignment, and interactive elements all adjust correctly.

= What keyboard shortcuts does it support? =

In any post listing: `j` moves focus down, `k` moves up, `l` upvotes the focused post, `r` opens a reply, and `/` focuses the search bar. These shortcuts work exactly like you'd expect from a modern web app.

= How do invite links work? =

Space owners and moderators can generate invite links from the space's members page. Each link has a configurable expiry date. When someone visits the link, they're immediately added to the space as a member. Great for onboarding new team members or running private communities.

= Can I customize the email notifications? =

Jetonomy sends email using WordPress's built-in `wp_mail()` function, so any SMTP plugin you're using will handle delivery. Users can configure their notification preferences (which events send emails) from their profile page.

= Can developers extend Jetonomy? =

Absolutely. Jetonomy has 89 REST routes / 122 method-endpoints (148 routes across the pair with Pro), 61 WordPress Abilities (WP 6.9+), 319 action hooks and filters, WP-CLI commands, and full template override support. The adapter pattern makes it straightforward to integrate external services. See the [Hooks Reference](https://jetonomy.org/docs/) for the full list.

= Does it support WordPress Multisite? =

Each site in a Multisite network gets its own independent community. Network activation works. Tables are created per-site with the standard table prefix. There is no cross-site feed functionality in the free version.

== Changelog ==

= 2.2.3 - January 2027 =

Topic counts match what each visitor can see, clearer notification settings, and level names in the mobile app.

* New      - AI assistants can read your community totals: spaces, topics, replies, topics today, open reports and members, for administrators only.
* New      - Delete my account asks for the account password, or emails a confirmation link to members who don't know it, then waits 7 days. Meanwhile the account is paused and hidden, and Cancel deletion, in the app, on Edit Profile or from the emailed link, restores it.
* New      - Members can delete their account from their Edit Profile page on the website, not only in the app; after confirming, the page opens on the date and Cancel.
* New      - Cancelling an account deletion, from any place, emails the member to say so, with a link to change the password if it wasn't them.
* New      - Abuse contact email setting on the General tab: the mobile app shows it as Report abuse, and hides the row while it is empty.
* Fix      - Page padding set to None or Comfortable changes only the edge of the page; the login box keeps its own inner space.
* Fix      - Page padding set to None lines the forum up with the header on themes that have their own page edge, such as Reign. It used to touch the edges of a phone.
* Fix      - The mobile app shows your Site Title until you set a Community Title, instead of the word "Community" the settings page used to fill in.
* Fix      - The mobile app's password sign-in no longer skips two-factor authentication: administrators, editors and members with a second factor are sent to the website, no website session is left behind, blank or rewritten logins are refused, and repeated wrong passwords lock the login.
* Fix      - The mobile app shows its password form only when the app is on and the site is on https, and the site's own sign-in no longer gives a member with two-factor authentication a session on the password alone.
* Security - A request authenticated by an app password never sends website login cookies.
* Fix      - Erase Personal Data pressed while a member's own deletion waits no longer deletes their data early, and the deletion still completes on its date.
* Fix      - A member who deletes their own account through another plugin, such as BuddyNext, now loses their topics and replies too, instead of keeping them as "Deleted account".
* Compat   - Members who have no password need the latest app to use "I don't know my password"; until they update, they can delete their account from Edit Profile on the website.
* Improve  - In the editor, the Forum Feed, Trending Topics, Space List, Leaderboard and Navigation blocks show the real block instead of a grey box.
* Improve  - Account deletion runs in small background steps and removes everything the member posted, so even a very active member is deleted without timing out.
* Improve  - When anyone deletes a user (the Users screen, WP-CLI or another plugin), Jetonomy clears that member's forum data in small background steps.
* Improve  - Saved topics in the mobile app can show the author and the Resolved mark.
* Improve  - Replies by the author of a topic carry the word "Author" instead of "OP".
* Improve  - Notification settings use plain wording that speaks to the member, such as "Replies to your topics".
* Improve  - The mobile app shows the level name beside each member on the leaderboard.
* Improve  - Forum Feed block: author photos and a mark on answered topics can be switched on.
* Improve  - Space List block: choose 1 to 4 columns. Leaderboard block: a header with your own title.
* Improve  - Adding or editing a space says what each type, visibility, join policy and status means, with the same words in wp-admin and on the site.
* Fix      - Search on a phone: all six result filters can be reached; the row scrolls sideways.
* Fix      - Dropdowns on community pages show their arrow again, so they no longer look like text boxes.
* Fix      - Screen readers name the Bio field on Edit Profile and the search field on the Search page.
* Fix      - With BuddyNext active, a forum member's online dot follows BuddyNext's choice of who can see online status, so on a followers-only community only their followers see it.
* Fix      - The limit on delete account requests counts each member, so members on one office or mobile network no longer block each other.
* Fix      - The mobile app in a web browser can post, reply and re-read lists on a site without BuddyNext; the site now allows its request headers across origins.
* Fix      - A space's topic count leaves out private topics the visitor cannot read, on every page, block and in the API.
* Fix      - Clicks from the forum home, search, leaderboard, category and profile pages open the next page in place; they reloaded the whole page.
* Fix      - After the browser's Back or Forward button the menu marks the page you see, and the next click opens in place.
* Fix      - My Profile is marked in the menu on your own profile only, not on every member's.
* Fix      - The topic and reply numbers on profiles and the leaderboard count only what the visitor can read. Private and anonymous topics no longer show in them.
* Fix      - Forum Feed block: the same space above it as other blocks, and straight lines between topics. Leaderboard rows sit centered between their lines.
* Fix      - Dark mode: main buttons are deep with white text; on Reign they were pale with dark text.
* Fix      - With BuddyNext active, forums use the community's color when it differs from the theme's.
* Fix      - When a login ends while a forum page is open, the next click on Notifications or another members-only page opens the login page instead of a broken one.
* Fix      - While an account waits for deletion, its replies say "This content is not available" and name nobody, on the page, in the API and in search engine data.
* Fix      - Notifications that say "Someone" voted or reacted show a neutral picture, on the page and in the app.
* Fix      - Deleting a member also deletes the notifications that carry their name.
* Fix      - While an account waits for deletion the member gets no notifications or emails, and their topics are left out of reply search, other members' Replies tabs and a space's topic count.
* Fix      - An account deletion continues after Jetonomy was switched off for any length of time.
* Fix      - Cancel deletion in the email opens its own page with one button, so it works with BuddyNext too.
* Fix      - The Delete Users screen says when a member's topics and replies are deleted too, and Deletion pending filters only the users table.
* Fix      - On communities in Arabic, Hindi, Russian and other non-Latin languages, tag links, RSS links, header search results, API links and the address given to search engines open the right page instead of Page not found.
* Fix      - Search can be filtered by a tag with a non-Latin name, and a tag page's browser title shows the tag's name.
* Fix      - Right-to-left: code in topics and replies starts at the left on BuddyX.
* Fix      - Space List block: the same space below it as the other blocks.
* Fix      - The Show more icons button in wp-admin has the same look as the buttons beside it.
* Fix      - The mobile app shows the site's name as typed when it has "&" or an apostrophe.
* Security - Anonymous topics and replies keep their author private in one more place.
* Security - Community uploads are left out of WordPress's own attachment pages, embeds and media lists for everyone who may not edit the file. Editors and administrators still see them.
* Security - Blocking a member no longer changes how anonymous topics, replies and their notifications look.
* Security - The route that renews a page's REST key answers the site's own pages only.
* Security - The license library no longer stores the license holder's name and email, and removes them where an older version stored them.
* Dev      - `GET /bookmarks` sends each saved topic in the same shape as the other topic lists, with `bookmarked_at`.
* Dev      - `post_count` on a space, and `post_count` and `reply_count` on a member, are in the REST API the numbers the current user can read.
* Dev      - `GET /leaderboards` sends `trust_level_name` and `trust_level_label` (the name on your site) for each member.
* Dev      - `GET /account/delete`, `POST /account/delete` and `POST /account/delete/cancel`; `/app/config` sends `account_deletion`. Filters `jetonomy_account_delete_wait`, `jetonomy_account_delete_batch` and `jetonomy_account_delete_gap`.
* Dev      - The `jetonomy_delete_account_network_wide` filter is removed: on multisite a member who deletes their own account leaves this site only.
* Fix      - Multisite: a member removed from a site and added back keeps their topics when the clean-up had not run yet.
* Fix      - On sites that run on SQLite (WordPress Studio, Playground), the forum home lists its spaces, and deleting a member removes their uploads too.
* Dev      - New filter `jetonomy_trust_level_unlocks` adds lines to what a level unlocks in Settings > Permissions.
* Compat   - Released together with Jetonomy Pro 2.2.3. Install both updates together.

= 2.2.2 - December 2026 =

A demo community any site can show, category covers with a Cards layout, mature spaces, forums that close with a private community and follow their BuddyPress group, and faster lists on large communities.

* New      - Mark a space as Mature in its settings; the mobile app hides it until a member chooses to see mature content.
* New      - Categories and sub-categories take a cover image, shown on the category page banner.
* New      - A Cards layout for sub-categories: each shows its cover and space count and opens its spaces in place. Compact stays the default.
* New      - Site admins and their AI assistant can describe the community, change settings, finish setup and add or remove the sample content through WordPress abilities, with a preview and a confirm step before risky changes; abilities are now for admins only.
* New      - Admins' AI assistants can now run the admin screens' everyday jobs through abilities: categories, spaces, members, access rules, join requests, invites, bans, trust levels, tags, edits to topics and replies, ordering, bulk changes, email templates and tests, link repair and the BuddyPress and FluentCommunity settings, plus Pro's badges, moderation rules, custom fields, webhooks, site announcements, attachment files, AI, digest, space SEO and polls.
* Improve  - Topic lists, drafts, the spaces list and space search load faster on large communities.
* Improve  - A confirmed account deletion runs in the background, so a member with thousands of posts can be deleted. The log says why if it cannot finish.
* Improve  - The demo is a general community written like real members: introductions, help questions with answers, show and tell, ideas, meetups and off-topic, with no template titles.
* Improve  - Each demo space shows as last active when its newest topic or reply was, and the two demo hosts moderate every space.
* Improve  - Topics in the REST API carry their tags and their page link, so the mobile app shows tags and can share a topic.
* Improve  - A single topic in the REST API says whether the current member may reply, so the mobile app shows the reply field only to members who can use it.
* Improve  - The moderation queue says why a post is held when its space reviews new posts or a moderation rule held it, not only after AI review.
* Improve  - Labels you rename translate correctly in languages with gendered nouns: no sentence puts "this", "new", "my" or "all" right before your label.
* Improve  - A site made private by another plugin, such as BuddyNext's private community or a membership plugin, closes the forums too: pages, search, feeds, blocks and the API. With BuddyNext, needs 1.3.5.
* Improve  - Bulk and permanent deletes through abilities first say how many items they change and need a confirm, and get-settings explains each setting of a section.
* Improve  - Ability lists answer 10 rows by default and at most 100, with the total, whether there are more and a link to the admin screen; edits answer the values they replaced.
* Improve  - The site admin's AI tools are offered every ability, reports and private messages included; sending a private message or adding a webhook needs a confirm step.
* Improve  - The Activity Log finds a member by username or email instead of a user number.
* Improve  - The community menu shows its labels on phones when BuddyNext supplies the bottom bar.
* Improve  - Topics, replies and messages of a removed account show Deleted account everywhere.
* Improve  - Filters say what they show (Spaces: all, Categories: all), and the dashboard counts Members, the people in the community.
* Improve  - Search finds words inside replies, in their own Replies group, and opens the topic at that reply.
* Improve  - The Add-ons page lists the plugins on your site, what you can add, our themes and the Wbcom Collection, and installs a free plugin, the Wbcom Assistant included, in one click.
* Improve  - A new Free vs Pro page shows what each edition does for you, and offers Activate when Pro is installed but not active.
* Improve  - Every settings screen has the same clear layout, with larger fields and buttons and a menu that fits a phone.
* Fix      - A forum created with a BuddyPress group follows the group through every step of its creation.
* Fix      - When a group admin or moderator gets a lower role, the role in the linked space follows. A space admin you appointed separately keeps the role.
* Fix      - A forum created together with a private or hidden BuddyPress group, but left public by mistake, follows the group's privacy again after this update. If you made such a forum public on purpose, set it to public again in the space's settings.
* Fix      - The app can now show your first name, last name and nickname, so you can switch back to an earlier display name.
* Fix      - Importing the demo sends no email, from Jetonomy or any other plugin, and mail to demo members is never sent later.
* Fix      - Removing the demo asks first when your own topics or replies are inside a demo space, on the Dashboard, in WP-CLI and over REST.
* Fix      - Members without a profile picture show their initials again, not the Gravatar placeholder.
* Fix      - A moderator appointed on a space's Members tab keeps the role even when an access rule let them in.
* Fix      - A reported reply waiting in the moderation queue shows how many open reports it has.
* Fix      - A topic created through the REST API or an ability always takes its space's post type, so it is never stored with a blank or wrong type.
* Fix      - On MariaDB and MySQL before 8.0.17, the database check no longer rebuilds two invite-link columns on every run.
* Fix      - On WordPress 6.7 and 6.8, the database check no longer rebuilds 24 status and type columns on every run.
* Fix      - A moderator of a single space who opens the Awaiting approval link lands on that tab, not on an empty Flags tab.
* Fix      - On phones, the + in the bottom bar stays visible while you are writing a new topic.
* Fix      - Searching a topic's exact title finds it even when the title has words like "about" or "what", or ends with a question mark.
* Fix      - Two topics with the same title posted at the same moment get their own web addresses.
* Fix      - With the app not enabled, the connect-app page says so instead of offering a Connect button that fails.
* Fix      - Adding an Everyone or Logged In rule to a private space now asks with what the rule really allows, such as read only.
* Fix      - A member a private community holds back sees a clear no-access page instead of the login page, and cannot join, post or moderate.
* Fix      - On a private community, forum blocks, shortcodes and widgets show nothing to visitors.
* Fix      - Anonymous topics and replies earn their author no points.
* Fix      - The email confirmation link always opens a page with a clear message, never raw code.
* Fix      - On phones, MediaVerse's chat button no longer covers the last tab of the bottom bar.
* Fix      - Changing one notification type's defaults through the REST API, WP-CLI or an ability keeps the other types as they were, and a Facebook App ID with letters is refused instead of saved empty.
* Fix      - A member waiting for approval sees that reason in the sign-in box once the password is right, not "Incorrect username or password".
* Fix      - A bio with "<" or a backslash comes back exactly as typed, in the app and on the website, and nothing typed in it can run as code.
* Fix      - The update-settings ability refuses the whole change when one value is wrong, so a mistyped role, layout or address no longer empties a list or saves beside a good value.
* Fix      - A bad sender email or HTML in Custom CSS keeps the saved value and says why, on the settings screen and through the API, instead of saving it empty or stripped.
* Fix      - Abilities answer 404 for a missing member, space or topic, titles come back as typed, and the setup preview says it will mark setup finished.
* Fix      - The list-notifications ability with unread only finds unread notifications behind a page of read ones, instead of returning none.
* Fix      - An incomplete community address, such as /community/s/, opens the community home instead of an unrelated page.
* Fix      - On phones, the floating Reply button and WPMediaVerse's chat button no longer cover each other.
* Fix      - An invite link no longer says you joined, or uses up one of its uses, when another plugin's member rules kept you out. It says why.
* Fix      - Members whose name has an "&" can save their profile again.
* Fix      - Reserved names are matched as they read on screen.
* Fix      - Similar topics stay listed while a member types a longer title, instead of vanishing when one word does not match.
* Fix      - The This week and This month leaderboards rank members by the points they earned in that time, not by their total.
* Fix      - The old address of a merged topic opens the topic it was merged into, instead of a page not found.
* Fix      - A pinned topic no longer says it needs an answer in a Q&A space list.
* Fix      - On phones, the Accept button shows its word, and the similar topics tick box says Search everywhere.
* Fix      - The sample community has a picture for every member, its votes, joins and reports carry believable dates, and its preview says how much it adds.
* Security - Stricter permission checks for spaces linked to BuddyPress groups.
* Security - The moderation queue API no longer sends the username, profile link or id of an anonymous author to staff who may not reveal them.
* Security - Signing up or confirming an email no longer signs in an account that is waiting for approval or is banned.
* Security - A moderator the private community holds back no longer reads the moderation queue or the members list through the REST API.
* Dev      - New action jetonomy_prime_topics: extensions load what they add per topic for a whole page in one query.
* Dev      - Deleting an account over the REST API can answer request-confirmed: the member confirmed it and the deletion is running.
* Dev      - DELETE /admin/demo-data answers 409 jetonomy_demo_owner_content until it gets force=true; wp jetonomy demo-cleanup asks, and --yes answers.
* Dev      - The jetonomy_demo_seed_extra filter receives poll_topics, the topics whose demo content asks for a poll.
* Dev      - The compose-topic block and shortcode no longer take a types attribute; the space decides the post type.
* Dev      - Category objects in the REST API carry cover_image, and create and update accept it with the same checks as a space cover.
* Dev      - Moderation_Service::hold_because() lets a content rule say why it held a post; the reason shows through the jetonomy_held_item_notes reader.
* Dev      - Jetonomy reads jetonomy_require_login_for_content and jetonomy_content_can_access, so another plugin can close the forums or hold back a member.
* Dev      - POST /auth/register answers signed_in, which is false when a sign-in check holds the new account.
* Dev      - The moderate-content ability is replaced by approve-content, which needs no confirm, and remove-content (trash or spam), which needs confirm.
* Dev      - New jetonomy_ability_settings_groups filter lets settings kept in their own option join get-settings and update-settings, saved all or nothing.
* Compat   - Released together with Jetonomy Pro 2.2.2. Install both updates together.

= 2.2.0 - December 2026 =

Follow a whole category, find categories in search, a New pill that works, and an option to erase a deleted member's topics and replies.

* New      - Follow a category once and get every space in it, including spaces added later.
* New      - Categories and sub-categories are found by name in search, shown as Parent > Child.
* New      - The New pill on topic cards shows when someone else replied after your last visit.
* New      - Settings > General > Deleted accounts: also delete a deleted member's topics and replies, off by default; the personal-data eraser follows the same choice.
* New      - Reset to defaults for the role capabilities, on the Permissions tab and as wp jetonomy config reset-role-caps.
* New      - wp jetonomy repair-handles gives members whose public handle was an email login a safe one.
* Improve  - A member's public handle is their nicename, never their login, on the leaderboard, blocked list, message links and author search.
* Improve  - Notifications and emails are written in the reader's language when they are read or sent.
* Improve  - Deleting an account erases the member's community data in the background, in slices, so a large account does not hold a request.
* Improve  - Every way of creating a space handles a taken or empty slug the same way, and renaming to another space's slug is refused.
* Improve  - An answer to a private reply stays private.
* Improve  - Phones: one tap size for buttons and menu rows, wrapped role matrix cells, centred button labels, long titles that wrap, and a search placeholder that fits.
* Improve  - The Activity Log and settings tables fit the screen, and the setup wizard keeps the URL icon beside the URL.
* Fix      - A negative or junk page number shows page 1 on every admin and member list.
* Fix      - The @mention list stays open while you scroll it.
* Fix      - Invite, member picker, login and mobile search fields keep their border on themes such as BuddyX.
* Fix      - Saving a topic's search text no longer counts as an edit, so it cannot fire the updated action twice or be vetoed.
* Fix      - Follow all spaces says every space, and an unknown space answers not found in abilities.
* Fix      - Vote and bookmark buttons keep one accessible name; the pressed state is announced separately.
* Dev      - New jetonomy_before_update_post and jetonomy_before_update_reply filters can veto an edit; the updated actions fire once per write.
* Dev      - New jetonomy_space_updated, jetonomy_category_updated, jetonomy_access_rule_changed, jetonomy_restriction_issued and jetonomy_restriction_lifted actions fire on real changes only.
* Dev      - jetonomy_host_owns() lets a host plugin take over sign-in routes, notification preferences and setup; jetonomy_default_handle filters a new member's handle.
* Dev      - jetonomy_erase_user_pass lets an extension erase a bounded slice of a departing member's data; GET /categories takes per_category; /search takes type=category.
* Compat   - Aligned with Jetonomy Pro 2.2.0. Install both updates together.

= 2.1.0 - November 2026 =

Space cards with Follow, a sidebar you arrange, a phone bottom bar, and a contrast and accessibility pass over every control. API clients: a missing space now answers with one error code, jetonomy_space_not_found.

* New      - Space cards on the home, category and search pages show a cover strip and a Follow button beside the space title.
* New      - Choose which community sidebar widgets show, and in what order, under Settings > Appearance.
* New      - Select all and Clear all for each role in the Permissions capability matrix.
* New      - Space moderators can ban members of their own space when the new setting is on (off by default), and space admins can lift those bans.
* New      - A bottom bar on phones: Home, Spaces, New, Alerts and Me for members, and Home, Search and Sign in for guests.
* New      - Members can hide their online status, so other members see no online dot or last-seen time.
* New      - The moderation queue shows why each item is held.
* New      - Site announcement emails have a default template you can see and a working Preview.
* New      - wp jetonomy trust-evaluate --dry-run reports how many members would be promoted and changes nothing.
* Improve  - Every control edge, focus ring and label meets WCAG AA contrast in light and dark mode, with any accent colour and on any host theme.
* Improve  - Text in a light accent colour is darker so it stays readable, and buttons on the BuddyX coral accent get a black label.
* Improve  - Controls and labels no longer fade out with transparency, so muted and disabled text stays readable.
* Improve  - The sidebar search field and the block theme Search button have a visible outline.
* Improve  - Every confirm dialog is named for screen readers, and each Members page action names the member it acts on.
* Improve  - Tag chips, Follow buttons, sidebar links, menu rows and the role matrix boxes are at least 44px to tap on phones.
* Improve  - More menus stay attached to their button on phones and when neither screen edge fits.
* Improve  - Emails go out in the recipient's language, and role, visibility and report-reason labels are translated everywhere.
* Improve  - Times such as "5 minutes ago" are one translatable phrase, and a date in the future shows nothing.
* Improve  - Members tied on reputation on the leaderboard are listed newest first.
* Improve  - Trust levels check every threshold shown on the settings screen, count replies, and never demote a member automatically.
* Improve  - Start a topic finds open spaces past archived ones and can filter past the first eight.
* Improve  - The membership level and PMPro access-rule pickers search the server, work with the keyboard and say when the search fails.
* Improve  - Scheduled work that was promised before deactivation, such as scheduled posts, is kept and runs after you activate Jetonomy again.
* Improve  - Jetonomy bundles Action Scheduler 4.0.0, retries a failed publish at most three times, trims its own finished job history, and does no scheduler work on ordinary page views.
* Improve  - Load Sample Data asks first when the community already has content of its own, and can no longer be re-run by a stray request.
* Improve  - A private community is left out of the sitemap and robots.txt.
* Improve  - On PHP older than 8.1 Jetonomy pauses with an admin notice instead of breaking the site, and a missing mbstring, ctype or dom extension never causes a fatal error.
* Improve  - Reign in a folder named "reign" and child themes of Reign and BuddyX get their dark mode and colours.
* Improve  - Uninstall always clears Jetonomy's scheduled work, transients, cache and rewrite rules; with data removal on it also deletes the tables, options, capabilities, member meta and the licence update cache.
* Improve  - A licence brings Pro updates only, and the Jetonomy row on the Plugins screen no longer shows a Manage License link.
* Improve  - An import re-run that finds nothing new says so instead of "0 records imported".
* Fix      - A rate limit of 0 now means that limit is off; sites that stored 0 were blocking every new member on that action and now have no cap on it.
* Fix      - An empty number field on the settings screen saves the default instead of 0, and an out-of-range number saves the nearest allowed value with a notice saying so, reputation points included.
* Fix      - The verification reminder defaults to 24 hours on a site that never saved it, and the "translation loaded too early" notice on the first load after an upgrade is gone.
* Fix      - A settings save that is refused says so instead of "Saved", two saves close together keep each other's changes, and the text "false" no longer turns a setting on.
* Fix      - A very large page number in an address no longer breaks community pages, admin lists or the media library.
* Fix      - No restriction or other row is stored for a space that does not exist.
* Fix      - The moderation pages answer 403 to a member who cannot moderate, on every theme.
* Fix      - Voting or reporting twice at the same moment counts once, with one reputation change and one notice, and the arrows show the vote you really have.
* Fix      - Unfollowing your own topic stops its reply notices.
* Fix      - Follow buttons ignore repeat clicks while a request is running.
* Fix      - The report dialog closes on a duplicate report and keeps focus inside when a submit fails.
* Fix      - Inline Code works with nothing selected.
* Fix      - Admin inline edit refuses an empty title or body and shows the result.
* Fix      - Register on the login card follows a registration plugin that redirects wp-login.php.
* Fix      - With BuddyNext active, staff see a hidden member's online dot on Jetonomy pages, as they do on BuddyNext's own.
* Fix      - A Jetonomy table dropped after an update is re-created within a day.
* Fix      - Asking to join an approval space twice at the same moment tells the space admins once, and blocking someone twice announces the block once.
* Fix      - A blank accent colour no longer makes emails white on white or leaves the app without an accent; the default accent is used.
* Fix      - The wp jetonomy flags --model=false, --force=false, --dry-run=false and --report=false are read as false; --model=false no longer starts the full reset.
* Fix      - The Me menu in the phone bottom bar scrolls on a short screen instead of running off the top.
* Fix      - Space RSS feed dates are in UTC, so feeds are correct on sites outside UTC.
* Fix      - A change to a space that a plugin refuses is reported as refused by the CLI and the access rule, not as done.
* Fix      - Import history shows the finish time in your site timezone. An entry saved before 2.1.0 can show hours off, by your site's UTC offset, until that source is imported again; existing entries are not rewritten.
* Dev      - Every REST response for a missing space now uses the error code jetonomy_space_not_found (was jetonomy_not_found or space_not_found); update any client that matched the old codes.
* Dev      - New jetonomy_loaded action fires once when Jetonomy has finished booting, with the main plugin object.
* Dev      - New jetonomy_held_item_notes filter and jetonomy_space_members_purged action.
* Dev      - New jetonomy_before_update_space filter lets a plugin that owns a space's visibility, join policy or status refuse a change from any entry point.
* Dev      - Times Jetonomy shows go through display_timezone() and date_label(), and report days through day_bounds_utc() and display_time_sql(); the jetonomy_display_timezone filter shows each member their own timezone.
* Dev      - \Jetonomy\Queue is the one scheduler for Jetonomy and Jetonomy Pro, and recurring jobs register through the jetonomy_recurring_jobs filter.
* Dev      - Settings are written through \Jetonomy\Settings, so the settings form, the REST settings route and wp jetonomy config set share one sanitizer.
* Dev      - WP-CLI refuses bad numbers and flags, and every whole-number argument states its minimum.
* Dev      - The repository's bin folder has a control contrast crawler and the seeders it uses; they are not in the plugin zip.
* Compat   - Aligned with Jetonomy Pro 2.1.0. Install both updates together.
* Compat   - Going back to 2.0.7 after upgrading is not supported.

= 2.0.7 - November 2026 =

Clearer access rules and membership gates, safer address fields, Divi Theme Builder support and redone translations.

* New      - Change an access rule's grant in place from the rules list or the REST API.
* New      - The space header tells a member which course or plan gives them access.
* New      - Divi Theme Builder global headers and footers, with their styles, show on community pages.
* New      - Members suspended or blocked in BuddyNext are read-only or blocked in the forum too, through the new jetonomy_user_is_silenced and jetonomy_blocked_user_ids filters.
* Improve  - The Access Rules form starts on who the rule lets in, asks before opening a private space to everyone, and keeps the help below the form.
* Improve  - Access rules grant Read or Participate; the old Full level never gave more than Participate, so saved Full rules become Participate on upgrade.
* Improve  - The membership gate has one sentence for every paid plan, a button for each way in, and says a space is not open to join when nothing it includes can still be had.
* Improve  - A rule on a deleted course, product or membership plan is flagged "no longer available" in the admin and never shows its raw id to visitors.
* Improve  - The Access Rules picker searches the server, so courses and plans past the first 500 can be chosen.
* Improve  - The ban dialog explains what Global Ban and Silence do.
* Improve  - Edit Profile links jump to each section and wrap on phones.
* Improve  - Admin text meets WCAG AA contrast on every Jetonomy screen.
* Improve  - All 10 translations redone with consistent wording, checked to 99%+ in every language.
* Improve  - German and Luxembourgish keep the capital letter on product labels mid-sentence; the jetonomy_label_lowercase filter decides for other languages.
* Improve  - Menus open and move with the keyboard: arrow keys, Home and End, and Escape returns focus to the button.
* Improve  - Screen readers hear the current breadcrumb, the editor toolbar buttons and which item each moderation action acts on.
* Improve  - The community menu keeps every label on one line and switches to icons when the theme's column is narrow.
* Improve  - Space pages open with a compact header, and members get one Joined menu (Leave asks first) with a separate Follow bell.
* Improve  - On phones the topic starts sooner, a Reply button stays in reach, composer toolbars keep to one row and tab strips show the active tab.
* Improve  - Screen readers hear vote scores, headings run in order, and composer errors are tied to their field and take focus.
* Improve  - Vote buttons are at least 40px on phones, and text in the theme's accent colour meets WCAG AA contrast.
* Improve  - Private, invite-only and not-found pages have a heading, a way back and the next step, and guests log in without leaving the community.
* Improve  - The leaderboard keeps names readable on phones, gold, silver and bronze differ, and every member count uses one definition.
* Improve  - Admin lists fit their cards, Users sort by reputation, joined and last seen, space members page, and the Activity Log shows names instead of ids.
* Improve  - Every destructive admin action asks first and names what it removes.
* Improve  - After "Give members access" on the Permissions tab, a notice explains that the role now gets access through its spaces with nothing ticked.
* Improve  - The text size buttons tell screen readers which size is on, and the Hide replies button is easier to tap on phones.
* Improve  - Pages with many authors run fewer database queries when checking for Gravatar images.
* Improve  - An Everyone or Logged In access rule that changes nothing on a Public space says so when saved and on the Access Rules tab, and names Who Can Post and Who Can Reply as the way to make signed-in visitors read-only.
* Fix      - Address fields (terms, privacy, support, logos, share image, space cover, avatar) refuse a value that is not an address by name and keep the saved one.
* Fix      - Terms, privacy and support links, the app logo, the email logo and the default share image saved as a site path like /terms are no longer sent to the mobile app, emails or social shares, which cannot open them.
* Fix      - Leaving a space now uses the red confirm button with Cancel focused, and the message says how to get back in: rejoin any time, request again, or wait for a new invitation.
* Fix      - Permissions: "Give members the same access as the Subscriber role" now copies the Subscriber boxes into that role, the table shows what a custom role really holds, and ticking one more box never takes access away.
* Fix      - A member whose role cannot use the join route is no longer shown a Join button that fails.
* Fix      - Report follows the Report content permission: a role that cannot report sees no Report button, and a custom role allowed to report can.
* Fix      - Permissions: a role without the WordPress read capability can only be given Read, and its members are never shown New Topic, Reply or Join buttons that the request would refuse.
* Fix      - After dismissing a flag, approving a request or any other change, moving to another community page or pressing Back shows the updated page instead of an older copy.
* Fix      - Gate messages on spaces sold with a course, group or plan read correctly in German and other languages whose nouns take an article: "Included with ...", "You get access as soon as you join", "Ask a site administrator to add you". Edit Profile now says "People you have blocked".
* Fix      - Community addresses typed in another case, such as /COMMUNITY/, redirect to the lower-case address instead of a 404.
* Fix      - Removing a vote takes back the reputation and notification it gave.
* Fix      - The activity log no longer records a removed vote as a vote.
* Fix      - When two access rules match, the most generous one wins, and exact duplicate rules are refused.
* Fix      - Accept and Unaccept answer buttons show only where they work: in Q&A spaces, for the topic author or a moderator, never for a silenced or banned member or on a closed topic, on the web and in the app.
* Fix      - Space feeds drop control characters pasted from Word or a PDF, so feed readers accept them.
* Fix      - Silenced and banned members cannot start a space, including BuddyPress group forums.
* Fix      - Ban, silence and lift show the server's reason when they fail.
* Fix      - Every not-found page links back to the community.
* Fix      - The sitemap refreshes when a space is created or a topic is published.
* Fix      - Importers fold accented letters and keep wpForo category slugs unique.
* Fix      - An empty Divi header menu no longer prints a warning on community pages.
* Fix      - Long member names wrap on profiles and member lists instead of widening the page on phones.
* Fix      - A malformed invite link says "Invalid invite link." instead of showing the theme's 404 page.
* Fix      - A reply's vote score always matches its votes, even after fast repeated clicks.
* Fix      - The space topics REST endpoint honours per_page.
* Fix      - The notice after adding an access rule shows in full in every language.
* Fix      - Members a rule admits to a private space see that space's notifications, as they already see its follows and bookmarks.
* Fix      - A member's profile no longer lists their replies under a deleted topic.
* Fix      - The access rule grant picker keeps its arrow inside the box.
* Fix      - Changing a member's role, banning, silencing, lifting a restriction, denying a join request, revoking an invite link and leaving a space always ask first, on every page.
* Fix      - After a flag is resolved, the next flag in the moderation queue keeps working buttons.
* Fix      - Removing a reported post asks first, and the next report card's buttons work without a reload.
* Fix      - Moderation cards wrap long links and show right-to-left text in its own direction.
* Fix      - On right-to-left sites, empty search, topic title and editor fields start on the right side, then follow the language you type.
* Fix      - A topic title over 255 characters is refused with a clear message instead of an error.
* Fix      - A space whose plans were all deleted offers no button to a checkout that no longer exists.
* Fix      - Removing the demo community no longer deletes a real member whose username matches a demo name, or rewrites their bio.
* Fix      - On phones, the theme footer is no longer hidden behind the community tab bar.
* Fix      - Right-to-left sites load the right-to-left stylesheets, so the notification panel opens on the correct side.
* Fix      - Back, next and reply arrows point the right way on right-to-left sites, and breadcrumb labels follow their own text direction.
* Fix      - A Read access rule lets members report content, while posting, replying and voting stay closed.
* Fix      - A topic's score on space and feed cards updates as you vote.
* Fix      - Reactivating Jetonomy re-arms the publisher for scheduled topics.
* Fix      - A topic or reply with no text, only empty formatting, is refused on create and edit.
* Fix      - Deleting Jetonomy with its data also removes its scheduled background jobs.
* Fix      - A Divi Theme Builder header or footer on community pages now gets Divi's base module styles, so a Menu module shows as a menu bar instead of a long list.
* Fix      - The sidebar sign-in card and the Login block send Register to your site's own registration page when a registration plugin or the register_url filter sets one, instead of a separate inline form.
* Security - A signed-out visitor on a private community gets no answer from any action, including Pro polls, reactions and attachment downloads.
* Security - Space cover and avatar addresses that start with javascript: or data: are refused instead of clearing the image.
* Security - Guests never see a private space's name on its members or roadmap page.
* Security - Erasing a member's personal data also removes them as the uploader of their attachments.
* Security - An anonymous topic or reply edited by its author no longer reveals the author's user id through the REST API.
* Dev      - The list-posts and list-replies abilities describe the after parameter as the offset it is.
* Compat   - Aligned with Jetonomy Pro 2.0.7. Install both updates together.
* Compat   - BuddyNext suspensions and blocks carry into the forum with BuddyNext 1.2.8 or later.

= 2.0.6 - October 2026 =

Updates and licence checks now use a dedicated update server, plus fixes for space feeds, member lookups and dates.

* Improve  - Plugin updates and licence checks go to updates.wbcomdesigns.com, and fall back to wbcomdesigns.com on their own if it cannot be reached.
* Improve  - The free licence activation and integration installs use the same update server and fallback.
* Fix      - Space RSS feeds are valid XML again when a topic excerpt is shortened, so Mailchimp and other feed readers import them.
* Fix      - Members whose username is an email address or contains a space can be found for messages and profile cards.
* Fix      - Join dates on profiles and space member lists show in the site timezone.
* Fix      - A settings address for a tab that is not available, such as one from a turned-off extension, now says so instead of showing an empty page.
* Dev      - Updated the bundled licensing library; when several plugins bundle it, the newest copy runs.
* Dev      - The test suite never contacts the live store.
* Compat   - Aligned with Jetonomy Pro 2.0.6. Install both updates together.

= 2.0.5 - October 2026 =

Safer updates: each update package is now checked against its release signature before it installs.

* Fix      - "View details" for a Jetonomy update no longer fails when the update server cannot be reached.
* Security - Jetonomy and Jetonomy Pro now check the release signature of each update package before WordPress installs it (reporting only in this release; updates install as before).
* Dev      - Updated the bundled licensing library. When several plugins bundle it, the newest copy now runs, and its assets load on sites where the plugins folder is a symlink.
* Compat   - Aligned with Jetonomy Pro 2.0.5. Install both updates together.

= 2.0.4 - October 2026 =

Blocking now stops direct contact, importers resume cleanly, and a round of access, moderation and accessibility fixes.

* New      - A Community Sidebar widget area under Appearance > Widgets adds your own widgets or blocks to the sidebar on every community page.
* New      - Staff can add a member to a space through the REST API, with the same rules as the Add member control.
* New      - A Support URL setting next to the Terms and Privacy URLs shows a support link in the mobile app and is hidden when empty.
* Improve  - Blocking a member now stops them replying to you or voting on your posts, and moderators are exempt.
* Improve  - Moderation tabs stay in place after you resolve a flag, and the Pending queue can be filtered by Pending or Spam.
* Improve  - The community pulse numbers refresh when topics and replies are added, trashed or restored.
* Improve  - The Members tab of a space pages through long lists and has a search box.
* Improve  - The space header keeps actions, stats and Join or Follow on one row that wraps cleanly, and the description keeps its own row.
* Improve  - A guest opening a private space sees a generic private-space prompt with no name or description unless guest teasers are on.
* Improve  - The Report dialog keeps keyboard focus inside, closes with Escape from anywhere, and returns focus to the Report button.
* Improve  - Email digest choices appear as rows of the notification settings table.
* Improve  - Wording follows your Topic label and names the Moderate capability as it appears in the role editor.
* Fix      - wpForo import stats and total progress now count every board, not only the default one.
* Fix      - bbPress import batches stop at the time limit and report the rows they handled, so the next batch resumes at the right place.
* Fix      - Re-importing bbPress gives members of already imported private and hidden forums their access, and skips members banned from the space.
* Fix      - Deleting a space moves its child spaces up instead of leaving them orphaned.
* Fix      - My Subscriptions no longer lists trashed or spam topics, and bookmarks and follows hide spaces and topics you can no longer read.
* Fix      - Members admitted to a space by an access rule now see it in their follows and bookmarks.
* Fix      - The REST page parameter and the revisions list now return the page you ask for, and the latest edit shows in the revision comparison.
* Fix      - The notification bell and unread ticks update after you read or bulk mark notifications, and the bulk bar closes afterwards.
* Fix      - A second active ban or silence of the same type and scope is refused, and lifting one clears older duplicates.
* Fix      - A silenced member can no longer moderate, and silence now covers merging topics, splitting replies and editing or deleting replies.
* Fix      - Quote is hidden on private replies, and removing a vote also removes its grouped notification.
* Fix      - The toast notice is announced by screen readers, and Escape closes the share menu.
* Fix      - The sitemap refreshes when spaces change, and the Banned users row actions, attachment badge and pasted images work again.
* Fix      - Divi 5 pages show the community header with full styling.
* Fix      - The emoji picker fits its container on touch screens.
* Fix      - Join respects the Join spaces capability, and the Silence and Ban IP actions show only on members without a restriction.
* Fix      - Resetting notification defaults from WP-CLI restores every notification type, including roadmap idea updates, reactions and report reviews.
* Security - Private communities refuse guests on every read ability, matching the website and REST API.
* Security - Link previews and web push connect only to the address that was checked, and link previews are rate limited.
* Security - Replies posted through the Abilities API follow the same rate limits and rules as the website.
* Security - A member banned from a private space no longer sees its topics in search, followed topics or bookmarks.
* Security - The Fluent Community profile shows followed topics only to their owner.
* Security - A crafted compose-topic shortcode can no longer inject script into the page.
* Security - Formula-leading cells in the activity log CSV export are neutralised.
* Dev      - GET /users/me returns display_name_choices, and PATCH /users/me no longer writes raw settings.
* Dev      - Model::count keeps only identifier characters in column names, and the extensions option is cast to an array so a corrupt value cannot fatal.
* Dev      - Real Mobile Safari checks cover upload, image tap and unfollow.

= 2.0.3 - October 2026 =

Block a member from their profile, keep your community when you delete the plugin, and a broad round of privacy, moderation and notification fixes.

* New      - Members can report or block someone from the ⋯ menu on their profile, which hides that member's topics and replies and stops their messages without telling them.
* New      - Edit Profile lists every member you have blocked, 20 a page, with an Unblock button for each.
* New      - Deleting Jetonomy now keeps your community unless an administrator ticks "Remove all community data when Jetonomy is deleted" under Settings > General > Data.
* New      - A Recount counters button under Dashboard > Quick Actions rebuilds topic, reply, member and vote counts from your content.
* New      - Jetonomy can be installed with Composer as wbcomdesigns/jetonomy.
* New      - The author of a scheduled topic, or staff, can move or cancel the schedule from a Change time form on the topic page.
* New      - Reports on the same item merge into one moderation card with the reporter count and reasons, and one decision resolves them all.
* Improve  - Reading a notification updates every unread badge on the page straight away, and the bell count refreshes when you return to the tab.
* Improve  - A silenced or banned member who tries to post, vote, report or upload is told why, on the space, new-topic and topic pages as well.
* Improve  - Notifications and emails now name the actor and the space, and the staff report email's Review in Mod Queue button opens the moderation queue.
* Improve  - Settings > Email lists every placeholder, with Preview and Send test using realistic sample values, and a blank template field sends the default shown there.
* Improve  - Search ranks an exact title phrase first, highlights matched words, and shows the true match count in the header.
* Improve  - Space cards show your own role (Member, Moderator or Admin) instead of the join policy.
* Improve  - Spaces and Content in wp-admin can be searched and sorted, and the Users list names the space of a space ban.
* Improve  - Invite links, join requests and the admin invite list load in pages, so long lists no longer drop rows.
* Improve  - Load More skips topics already shown, reports a failed fetch, and moves focus to the first new row.
* Improve  - Join request approvals show the same confirmation on the website as in wp-admin.
* Improve  - Reply polling on an open topic stops when the topic is deleted or access is lost, and backs off after errors.
* Improve  - Post Topic and Post Reply stay above the fixed tab bar on phones, and dropdowns open above it.
* Improve  - Links in posts use the accent colour with an underline, mentions read correctly in right-to-left text, and member-written text follows its own direction.
* Fix      - A reply that @mentions someone who would also be notified as the topic author or a follower sends them one notice and one email.
* Fix      - Unfollowing a space or topic removes that follow, not your most recent one.
* Fix      - A second moderator's Close or Pin no longer undoes the first, because the buttons now set the state they showed.
* Fix      - Editing a topic or reply from an out-of-date tab is refused instead of overwriting newer changes.
* Fix      - A topic link inside a private space shows the same "not found" page as a missing topic, and the private space page names the space for visitors.
* Fix      - A space on a boxed theme such as Reign no longer squeezes its description beside the stats and buttons.
* Fix      - Clearing the Community Base URL field and saving keeps your community at its current address instead of breaking every community link.
* Fix      - Deleting a space removes its topics, replies and related data, and a database failure keeps the space instead of half deleting it.
* Fix      - Topics in an archived or locked space no longer offer reply, quote or log in to reply, and Reply and Quote no longer show where you cannot reply.
* Fix      - Members banned site-wide no longer appear on the leaderboard, and an empty week or month says so when All time has members.
* Fix      - Trashing or deleting the accepted reply clears the accepted answer, and restoring it sets it back.
* Fix      - Moderators no longer see Ban, Silence or Lift on rows they are not allowed to act on, and reports already handled by someone else say so.
* Fix      - Self-votes are refused everywhere and the vote control explains why.
* Fix      - Trashing or restoring a topic now moves its repliers' reply counts, and the home welcome counts refresh after a recount or import.
* Fix      - Import counts agree across the import note, the result, Past imports and the command line.
* Fix      - The home welcome shows only Log in when registration is off, and the topic and reply composers have accessible names for screen readers.
* Fix      - Saving a profile with a refused display name no longer saves half the profile.
* Fix      - Resend confirmation on the Login block replaces the error and reports a cooldown instead of a false "on its way".
* Fix      - The mention picker shows initials when a member has no avatar, and the next word no longer loses the mention link.
* Fix      - Settings shows the white-label brand name, and the access rule Trust Level hint now says 1 to 5.
* Fix      - Deleting the plugin with data removal ticked also clears its scheduled jobs, licence check and widget settings.
* Fix      - The report dialog stays open with your reason and details when sending fails, and says the request did not reach the server.
* Fix      - Deleting notifications updates the All, Unread and type counts on the page straight away.
* Fix      - An invite page left open too long says it expired and offers Join again instead of silently doing nothing.
* Fix      - The category in a topic's breadcrumb links to the category page.
* Fix      - A failed Approve in the moderation queue says the request did not reach the server instead of blaming another moderator.
* Fix      - Moderation report cards say who reported the item, and Trash and Approvals open on the tab that holds items.
* Fix      - Editing a reply in wp-admin shows its plain-text preview right away instead of raw HTML.
* Fix      - Categories created by an import get a readable address instead of a number.
* Security - Topics, replies and spaces you cannot see now answer exactly like missing ones on every write route, reply read and live update, so their existence is not revealed.
* Security - A topic in a hidden space no longer shows its title in the browser tab, and hidden spaces, private spaces and categories you cannot see hide their names in titles and headers.
* Security - Bookmarking, following or voting on a topic you cannot read no longer reveals whether it is held for review or exists.
* Security - Followers, mentions and notification emails reach only people who can still read the topic, so a hidden or left private space delivers no topic titles.
* Security - Lifting a restriction now needs the authority that issued it, IP bans are lifted only by administrators, and IP bans refuse loopback and reserved addresses.
* Security - A member's silence or ban is visible only to staff and that member, and last-seen times show exact values only to the member and staff.
* Security - Space access now ends when its access rule is deleted or narrowed, and only site administrators can manage access rules.
* Security - Imported titles are stored as plain text, so escaped markup in a source title never becomes live.
* Dev      - Close and pin routes accept closed and pinned values to set an exact state, GET /subscriptions filters by object, and GET /link-preview returns an empty preview for URLs it will not fetch.
* Dev      - New filter jetonomy_send_instant_email and new action jetonomy_profile_notification_fields, and the jetonomy_allow_self_upvote filter is removed.
* Dev      - List routes accept per_page as well as limit, and deleting notifications returns the fresh tab counts.
* Compat   - Aligned with Jetonomy Pro 2.0.3. Install both updates together.

= 2.0.2 - October 2026 =

Permissions that follow the Permissions screen, private spaces and private replies that stay private, terminology on every screen, safer space hand-overs and merges, and a round of security and reputation fixes.

* New      - Owners can rename every trust level under Settings > Permissions, and members now see the level name on profiles, hover cards and badges, with level 5 called Veteran.
* New      - A new setting lists private spaces to logged-out visitors as locked previews that explain how to request access, off by default.
* New      - The leaderboard shortcode, widget and block can show this week's or this month's top members, and show each member's avatar.
* New      - The Login block on its own page tells a signed-in member who they are signed in as, with links to the community, their profile and log out.
* New      - Space pages link to their moderation queue, with a count, for space admins and site moderators.
* New      - A switched-off feature such as Messages shows a "page not available" page inside the community instead of a blank page.
* New      - Closed topics now show a "Closed" badge next to Pinned and Private in topic lists, and feed cards gain the same badges.
* New      - Topics and replies show "edited 2 hours ago" to everyone when the edit came more than a minute after posting, with the exact time on hover.
* New      - The reply composer quotes the first line of the reply being answered and links back to it, and a nested reply shows "in reply to" its parent at every depth.
* New      - Owners can now unarchive a space they handed over, and the archived banner names the new owner; the former owner stays on as a space moderator.
* New      - Admins see an error notice on every admin screen when Plain permalinks are active, linking to Settings > Permalinks, because community URLs cannot work with Plain permalinks.
* New      - Members can withdraw a join request they are still waiting on.
* New      - Reporting a topic, reply or member asks for a reason (spam, offensive, off-topic, harassment, other) and optional details.
* New      - Site staff can ban an IP address from Jetonomy > Users, and lift it with the other restrictions.
* Improve  - Renamed terms for spaces, topics, replies, members and categories now apply on every wp-admin screen, in notification preferences, empty states and messages, and read correctly with any word you choose.
* Improve  - Private spaces always take join requests or invites, existing private spaces set to Open now take requests, and members see a pending state after asking to join.
* Improve  - Every space card shows a Private badge and how to join, and the request form sits inside the private space notice with a clear Request to join button.
* Improve  - The community home shows the first six spaces of each category with a View all link, so large communities stay easy to scan.
* Improve  - Topic and reply menus follow the Permissions screen, so a role you allow to edit, delete, pin, close or move sees those actions and a role you do not allow does not.
* Improve  - Site moderators can moderate in every space they can read without joining it first.
* Improve  - The Manage community users, Manage badges and Manage extensions permissions now open their screens and API for staff you delegate them to.
* Improve  - The member bio is the WordPress Biographical Info field, so wp-admin and the community profile always match, and existing bios are copied over on update.
* Improve  - Vote buttons show clearly when your vote is active, say "Remove your upvote" there, and confirm every topic and reply vote as added or removed.
* Improve  - Members who reach their daily vote limit can still take back a vote.
* Improve  - wp-admin and the community use one neutral "Lift restriction" button and dialog for bans and silences.
* Improve  - The idea bonus is awarded once when an idea first reaches the roadmap and taken back if it leaves, and a moderator moving content to Trash counts as removal, the same as Spam.
* Improve  - Popular tags, tag pages and tag search count and list only topics the visitor can read.
* Improve  - The Trust Levels table lists exactly what each level changes, including the CAPTCHA skip at level 2.
* Improve  - Settings > Who can create spaces is the single control for creating spaces, and existing choices carry over.
* Improve  - Access rule and join request buttons line up in one row in wp-admin and wrap neatly on phones.
* Improve  - Only a space's owner or a site administrator can demote or remove the owner, so a co-admin can no longer lock an owner out of their own space.
* Improve  - Site moderators skip the spam check like other staff.
* Improve  - The notifications page names join requests, their answers, reactions and reviewed reports.
* Improve  - Merging topics now moves votes, subscribers and bookmarks to the target and keeps the duplicate's opening post as a reply "Merged from <title>" with its attachments.
* Improve  - Every Settings sidebar row, including the Pro extension tabs, now has an icon and lines up with the others.
* Improve  - All community pages use the Community Title setting in the nav label, browser tab title, breadcrumbs, admin bar and home heading.
* Improve  - Every space tab (Discussions, Members, Roadmap) shows the same space header with cover, description, counts and the Join, Follow and Leave buttons.
* Improve  - The space form keeps visibility and join policy consistent, so choosing Hidden switches join to Invite only, with a note explaining why.
* Improve  - The roadmap status picker is labelled "Roadmap status", shows "Not set" until a stage is chosen, and highlights the chosen stage with its colour dot.
* Improve  - A deep-linked reply highlights briefly and then fades instead of staying highlighted.
* Improve  - The Move topic dialog reads "Choose a space..." once spaces load, instead of staying on "Loading spaces...".
* Improve  - Every user-facing string is now translatable, counts use each language's real plural forms (including "Show N replies" and "N new replies"), and the language files are updated.
* Improve  - Member names in notifications, moderation lists, profile structured data, the leaderboard and members shortcodes, the user panel block and profile titles now follow the Name display setting.
* Improve  - Popular lists (space lists, tag pages, the global feed, shortcodes and search) break vote ties by reply count, so a young community no longer reads like Newest.
* Improve  - Creating a space from the front end follows it for its creator.
* Improve  - On BuddyX and BuddyX Pro, community pages are wrapped like the theme's own pages, so a short page keeps the footer in the right place; the `jetonomy_theme_content_hooks` filter adjusts this.
* Improve  - Setup wizard, Compose Topic block help, Integrations cards and the admin footer now describe what each feature actually does; the Learnomy card says course-gated spaces need Jetonomy Pro.
* Improve  - The account panel highlights the page you are on and announces it to screen readers.
* Improve  - With BuddyNext active, community pages show its notification bell only, since it already carries forum notifications.
* Improve  - Opening an invite link shows a Join button; joining happens when the member clicks it, so link previews can never add anyone.
* Improve  - Invite links set to expire on a date now work until the end of that day in your site's timezone, and an unreadable or past date is refused.
* Improve  - Archived and locked spaces show Follow instead of Join, and accept no new members by any route.
* Improve  - Private and invite-only pages name the space and show its description.
* Improve  - Members are emailed when their join request is approved or declined, and can turn this off in their preferences.
* Improve  - Settings > Emails lists every email the community sends, including reactions, report reviews, join answers and the account confirmation email.
* Improve  - The Activity Log reads like the Dashboard: titles, plain reputation changes and no raw codes.
* Improve  - Flags in a space's own moderation queue show the topic and the flagged text.
* Improve  - Admin screens follow your Terminology everywhere, and White Label brand names replace Jetonomy in admin headings.
* Improve  - The Permissions role table scrolls with its first column fixed, and trust level names, revisions and the Activity Log retention setting are clearer.
* Improve  - An empty space invites a first post, and a topic with no replies invites a first reply, only to visitors who can post there.
* Fix      - Members whose display name is a reserved word, such as admin, can save their profile again.
* Fix      - Refused actions such as reaching the pin limit show their message even when the community navigation is hidden.
* Fix      - Members who cannot vote see why, in topic lists as well as on the topic page, instead of a vote button that does nothing.
* Fix      - Dismissing a report on a reply now restores the author's reputation, as it already did for topics.
* Fix      - The More options menu no longer opens empty for a role that can only moderate.
* Fix      - Messages no longer return a 404 on Windows servers.
* Fix      - The personal data export includes the member bio again.
* Fix      - Community pages outside a space no longer write a database notice to the debug log.
* Fix      - On block themes, community pages now load the header and footer styles, so the site title, menu and buttons look like the rest of the theme.
* Fix      - With The SEO Framework active, community pages no longer show "Untitled - Site" or a second set of social tags.
* Fix      - Saving Settings > Permissions no longer cuts off roles without defaults (Customer, Student and similar); a notice with a one-click button restores access for roles already saved empty.
* Fix      - The Upload media permission now fully controls uploads, so unticking it stops a role, and the image buttons and avatar and cover upload controls hide for members who cannot upload.
* Fix      - The Permissions tab lists only the trust level abilities that are actually enforced.
* Fix      - Imported demo badges no longer show "(none)" and are now awarded.
* Fix      - The last admin of a space can no longer be removed or demoted from wp-admin, the front end or the API, while membership expiry, group leave and automation removals still always apply.
* Fix      - Users > Ban no longer offers a Space Ban that banned nothing, and stored space bans that never applied are cleaned up on update.
* Fix      - Deleting a space no longer orphans its topics and replies after a database error; the purge stops with the space intact and retries.
* Fix      - Deleting a space with more than 500 topics locks it at once and finishes in the background, and the screen says so.
* Fix      - A reply can no longer be created under a parent that is missing, trashed, spam or in another topic.
* Fix      - Merging topics keeps a single accepted answer, and splitting a thread moves the whole reply subtree and un-accepts a moved answer properly.
* Fix      - Topic counts stay correct when a topic is moved between spaces, when a thread is split, and when a draft or trashed topic is moved.
* Fix      - Merging a topic no longer joins the donor's author to the target space.
* Fix      - Handing a space over now picks a valid heir, ignoring banned members and the current owner, and falls back to reassigning the author if a privacy hand-over fails.
* Fix      - Account deletion and privacy erase no longer blank a space's owner when nobody can inherit it, so it is retried.
* Fix      - Composer paste and drop of images follow the image button, so no upload is attempted when uploads are off.
* Fix      - Space memberships can no longer be created for a space that no longer exists.
* Fix      - The Delete permanently button in the danger zone is red again.
* Fix      - Delete permanently now explains an empty or wrong confirmation name, whether you click the button or press Enter.
* Fix      - The Dashboard's Review flags link opens the Flags tab.
* Fix      - Logged-out visitors see Log in to reply as a button on topic pages.
* Fix      - Saved times on the Bookmarks tab are no longer cut off.
* Fix      - Approving a join request no longer tells the member they are in when the join did not happen, and a decided request cannot be decided again.
* Fix      - Two people joining or using the last invite at the same moment no longer double-count members or exceed the invite's limit.
* Fix      - Deleting a topic no longer makes a quiet space look recently active, and archived spaces are no longer counted in their category.
* Fix      - The Spaces admin screen and its actions now need the same Manage spaces permission.
* Fix      - Join request and invite lists are paginated, and approve or deny failures now show a message.
* Fix      - Deleting a space also clears its import records, so re-running an importer cannot attach content to a deleted space.
* Fix      - Archived and locked spaces no longer offer a composer that the server then refuses.
* Fix      - A space's moderation queue button opens the tab its count is about.
* Fix      - The edited Mention email subject and body are now used.
* Fix      - Taking back a vote no longer leaves "0 people voted" in the bell.
* Fix      - Removing the last bookmark shows the empty state straight away.
* Fix      - Re-importing demo data no longer awards the site admin the same badge again.
* Fix      - After removing a reported topic, opening the Trash tab shows it straight away instead of an empty list.
* Fix      - The email telling a member a moderator removed or approved their content names it with your Terminology and links to the community, not to a mod queue they cannot open.
* Fix      - Next and Previous on member lists, tag pages, notifications and moderation queues no longer end on a 404 on sites that rewrite paged links.
* Fix      - Profile links work for members whose username is an email address or contains spaces or other special characters, and older profile links still open.
* Fix      - The email telling a member their join request was answered is headed "Your join request was answered".
* Fix      - The "View all spaces" link on the community home has room above it instead of touching the space cards.
* Fix      - A space hand-over that fails part-way is undone, so the proposed owner is not left as a space admin.
* Security - Site moderators can no longer edit, trash, approve or resolve reports on content in private spaces they cannot read, and their moderation queues, report lists and counts leave those spaces out.
* Security - Members can no longer report content they cannot see, which also stops reports being used to learn which private topics exist.
* Security - A member's display name can no longer run script in wp-admin's member search or Users screen.
* Security - Files posted in the community are no longer listed to visitors through the WordPress media API.
* Security - The live updates API no longer shows members activity from private spaces, joins or moderation actions.
* Security - Staff with delegated user management can no longer raise their own trust level, each other's, or an administrator's or moderator's.
* Security - Sitemaps never list private spaces or their topics, including when private spaces are shown to visitors.
* Security - Setting a new profile picture or space cover through the REST API now needs the upload permission, as the forms already did.
* Security - Restoring removed content or declining an idea only gives back reputation that was actually taken.
* Security - A private reply's full text was returned by the replies API to anyone, including logged-out visitors; it is now hidden like on the thread.
* Security - Private replies no longer show their first words on profile Replies tabs (community and BuddyPress), which now read "Private reply".
* Security - Private replies are now excluded from reply search and counts, Q&A structured data, the accepted-answer callout, reply attachments, @mention notices, subscriber notifications and split-to-topic.
* Security - Hidden spaces no longer confirm they exist or name their admins through the privileged-members API; private spaces still show who runs them.
* Security - The tag page's structured data and BuddyNext hashtag "Related discussions" no longer expose titles of private topics, topics in private spaces or unpublished topics, or the names of anonymous authors.
* Security - Anonymous authors now stay anonymous in wp-admin lists, oEmbed cards, the Activity Log, Dashboard activity, Revisions and approval cards; only an admin's logged Reveal author shows the name.
* Security - A space owner can no longer reverse a lock or archive that a site admin set; owners can undo only their own hand-over, and only while they still hold the space admin role and are not banned.
* Security - Only the owner or a site admin can hand a space over.
* Security - Merging a private topic is refused, so Private no longer turns public through a merge, and an unapproved opening post is never published by a merge.
* Security - Splitting a thread that contains private replies is refused, and a split topic is named only when it sits in a public space.
* Security - Replies could notify an author about a reply in a topic they may not read when a parent from another topic was used; that is no longer possible.
* Security - The Abilities "mark notifications read" tool only touches the caller's own notifications.
* Security - Members banned from a space can no longer join it through a join, a request, an invite or an approval.
* Security - Breadcrumbs, category space counts and tag lists no longer reveal hidden categories, private spaces or tags used only in private topics.
* Security - Access rules need a value that can work, so a trust level rule with no level can no longer admit every member.
* Security - Space admins can no longer edit a space a site admin archived or locked; unarchiving still works where allowed.
* Security - Topics in hidden spaces now answer exactly like missing ones, so a guessed link no longer confirms they exist.
* Security - The REST API no longer returns members' usernames (an email address on some sites) to visitors; the author_login, actor_login and mention-suggest login fields now carry the public handle.
* Security - A profile page's meta description shows the member's public handle instead of their username, which on some sites is an email address.
* Security - A join request denied or withdrawn while it was being approved no longer grants membership.
* Security - Joining a linked BuddyPress or FluentCommunity group no longer adds anyone to an archived or locked space, or to a space that bans them.
* Dev      - New filter jetonomy_space_preview_limit sets how many spaces a category previews, and REST user responses add trust_level_label.
* Dev      - A pre-commit check now fails on hardcoded space, topic, reply, member or category nouns in translatable text.
* Dev      - Error codes returned by the REST API and Abilities are now prefixed `jetonomy_` (for example `jetonomy_not_found`, `jetonomy_invalid_url`, `jetonomy_user_silenced`).
* Dev      - The `jetonomy_post_card_after_badges` hook now fires for feed cards as well as topic rows.
* Dev      - The `jetonomy_space_transferred` hook now fires once, only on a successful hand-over, with the real previous owner.
* Dev      - The `jetonomy_theme_content_hooks` filter sets the theme hooks community pages are wrapped in.
* Dev      - Every public hook now has a documented description and `@since` version, and the hooks reference is regenerated.
* Dev      - REST: POST /invite/{token} accepts an invite (it was GET); the invites and join-requests lists take limit and offset; space responses include url; invite responses include expires_label.
* Dev      - New DELETE /spaces/{id}/join-requests/mine, POST /moderation/ban accepts type ip_ban with ip, space responses keep their url, and new hooks jetonomy_join_request_withdrawn, jetonomy_member_message_url (Message button link from another messenger) and jetonomy_brand_name.

= 2.0.1 - October 2026 =

Safer forum imports, a complete trash workflow for moderators, faster pages on large communities, pluggable search, and fixes for URLs, page caching, notifications, and leaderboards.

* New      - The Dashboard can import the demo community again after it was skipped during setup or removed, and the REST API can check, import, and remove it.
* New      - Each sub-category on the community home and its parent's page has a button that shows its spaces right there, without leaving the page.
* New      - A search plugin such as Meilisearch or Elasticsearch can now power the search page, the REST API, and the app, and is kept up to date as topics and replies change.
* Improve  - Re-running an import skips everything already imported and adds only new content, and the Import screen reports how many items were already imported.
* Improve  - A site that imported from bbPress on an earlier version can re-run the import to bring in the private, hidden, and BuddyPress group forums the old importer skipped, without duplicating anything.
* Improve  - Logged-out community pages can now be stored by page caches such as LiteSpeed Cache and WP Rocket.
* Improve  - Moderators can restore or permanently delete trashed topics and replies from the moderation queue, the topic page, and wp-admin, and the Content screen no longer lists trashed topics under All.
* Improve  - The Import screen explains replies that were not imported because their topic was pending, spam, or trashed, instead of saying nothing was skipped.
* Improve  - Forum data from a deactivated or uninstalled bbPress, wpForo, or Asgaros is shown as ready to import instead of as an active plugin.
* Improve  - bbPress category forums import as Jetonomy categories instead of empty spaces, and large BuddyPress groups are added in batches so big imports do not time out.
* Improve  - Imports of very large forums no longer slow down as they grow.
* Improve  - Changing a space so it no longer takes join requests now settles pending requests: members join if the space opened, and are told no if it became invite-only.
* Improve  - Notifications no longer lead to banned members or to posts and replies that were removed.
* Improve  - The remaining English-only text in admin screens, keyboard shortcuts, and the composer can now be translated.
* Improve  - Scheduled topics publish at their scheduled time instead of up to an hour late, and scheduling confirms the time instead of saying the draft was saved.
* Improve  - The reply and topic editors gain a Code block button, and no longer claim Markdown support the editor does not have.
* Improve  - Sub-categories appear on the community home and category pages as links that show how many spaces each holds, and every space picker lists them indented under their parent.
* Improve  - Space and sub-category pages show a linked breadcrumb back through the category and its parent category.
* Improve  - The community home shows each category's description under its name, separates categories with a divider, and uses the category colour as an accent.
* Improve  - Every place that names topics follows a renamed Topic label, including empty states, profile tabs, drafts, search filters, the leaderboard, moderation screens, and notification emails.
* Improve  - A held topic or reply that a moderator approves, or marks as not spam, now notifies subscribers and mentioned members, reaches activity feeds such as BuddyNext, and credits the author's reputation, the same as content posted directly.
* Improve  - Notifications to spaces and topics with many followers go out in batches in the background, so every follower is notified on large communities.
* Improve  - New database indexes keep trending topics, follower notifications, leaderboards, and the old-notification cleanup fast on large communities.
* Improve  - Tag, drafts, and search pages load their topics with a fixed number of queries however many topics they list.
* Improve  - Searches for very short words match topic titles only, so they stay fast on large communities.
* Improve  - Community pages load the smaller minified stylesheets and scripts.
* Improve  - A visitor opening a space invite without an account is offered Create free account, and returns to the invite after signing up.
* Fix      - Importing the demo community no longer runs out of memory on sites running Query Monitor, and an import that stops part way can still be removed.
* Fix      - wpForo and Asgaros re-imports no longer miss topics posted to an already-imported forum, and Asgaros no longer reports database errors on a re-run.
* Fix      - bbPress imports keep sticky topics and threaded replies, and re-running the import restores threading on replies an earlier version imported flat.
* Fix      - Imported BuddyPress group forums are linked to their group, and the group's members get access to the space.
* Fix      - After changing the community base URL, a real page at the old URL is no longer redirected to the community.
* Fix      - Changing the community base URL from the default now redirects old links instead of leaving them broken.
* Fix      - The Spaces list in wp-admin shows the current community base URL instead of always showing /community/.
* Fix      - The reply editor toolbar wraps on narrow screens instead of cutting off its last buttons.
* Fix      - Permanently deleting a topic now removes its replies, votes, bookmarks, tags, subscriptions, and notifications instead of leaving them behind.
* Fix      - My Subscriptions shows how you are actually notified, so it no longer says Web + Email when email is off.
* Fix      - Leaderboards and the Top Members widget rank only members who have earned reputation.
* Fix      - Topic views are counted by the browser after the page loads, so topic pages set no cookie, page caches can store them, and cached visits still count.
* Fix      - Imported forum names with emoji get clean URLs, and the import progress bar no longer passes 100%.
* Fix      - The Full Width and Hide sidebar layout options no longer stretch the theme header or hide footer widgets on Reign, BuddyX, and BuddyX Pro.
* Fix      - Denying or approving the same member's join request a second time now works.
* Fix      - Accepting an answer again no longer awards the reputation twice.
* Fix      - The keyboard shortcut help Close button is readable in dark mode, and the profile hover card uses your renamed topic label.
* Fix      - Deleting a member no longer archives their spaces when the site admin is already a space admin there.
* Fix      - Wide tables in topics and replies scroll sideways on phones instead of breaking every word, and the Post Topic button fits on small screens.
* Fix      - A trashed topic no longer offers its author Delete or Edit, deleting it again returns an error instead of a false success, and delete confirmations focus Cancel.
* Fix      - Scheduling rejects past dates, a missing time, and a duplicate submit.
* Fix      - Accepting an answer twice at the same moment, such as a double tap, awards the reputation once.
* Fix      - Creating or editing a space with an unknown type is refused on every screen and in the REST API instead of storing an empty type.
* Fix      - Imported forums and topics titled in Hindi, Bengali, Tamil, and other scripts with vowel signs keep readable addresses.
* Fix      - wpForo imports bring over likes from current wpForo versions, in batches that survive large boards and never duplicate on a re-run.
* Fix      - Spaces filed in a sub-category no longer disappear from the community home and the navigation block.
* Fix      - Deleting a category is refused while it still has sub-categories or active spaces, in the REST API as well as wp-admin, instead of leaving them unreachable.
* Fix      - Categories nest two levels deep on every screen, in the REST API, and in imports, and deeper, orphaned, or looping categories from earlier versions are moved under their top-level category on update.
* Fix      - The composer button keeps the space type's wording after you choose Publish now, and a failed draft save no longer relabels it as posting.
* Fix      - Settings no longer claims Regular members can create spaces, and the White Label upgrade note describes what Pro White Label actually changes.
* Fix      - Category management in wp-admin checks the Manage categories capability, the same as the REST API.
* Fix      - Topics and replies waiting for approval no longer send mention notifications, push, or email, or award reputation, before a moderator approves them.
* Fix      - Spaces that require approval now hold every new topic and reply, including drafts and scheduled topics when they publish, replies sent by email, and content created through the Abilities API.
* Fix      - Approve, Not Spam, and Trash in the wp-admin content screens now resolve open reports and notify members the same way the moderation queue does.
* Fix      - Approving a topic or reply that was already live and then held no longer notifies everyone a second time.
* Fix      - Topics created through the Abilities API no longer count twice on the author's profile.
* Fix      - Purging a space now clears its notifications from a connected community bell, such as BuddyNext, for the space and every topic and reply in it.
* Fix      - Adding a category with a name that is already used now works instead of failing, and changing a slug to one that is taken explains why.
* Fix      - The category Color setting is offered only for top-level categories, where the colour is shown.
* Fix      - Removing demo data also removes its notifications, bookmarks, and subscriptions, and no longer fails when run outside wp-admin.
* Fix      - The search page and the REST API return the same results for the same search, and the search page no longer offers Load More on its last page.
* Fix      - The Roadmap page has a main content landmark for screen readers, and My Subscriptions shows its breadcrumb.
* Fix      - The edited time of topics and replies is stored in UTC, so apps no longer show it shifted by the site's time zone.
* Fix      - Topic and reply edits made in wp-admin now reach webhooks and other integrations, the same as edits made on the site.
* Fix      - Running the setup wizard again with a category or space name that already exists now works.
* Fix      - The pending flag count in the moderation queue goes down as each flag is resolved, without a reload.
* Fix      - The recent topics, top spaces and space leaders shortcodes keep a stable order when items tie, so the same topic no longer drops in and out of the list.
* Security - Quoting a topic or reply can no longer run script hidden in the quoted text.
* Security - Anonymous topics and replies no longer reveal their author in page metadata, structured data, or the Recent and Trending widgets.
* Dev      - New POST /posts/{id}/view REST route counts a topic view, and GET /posts/{id} no longer counts one, so apps call the new route when they show a topic.
* Dev      - wp jetonomy reply unaccept is new, reply accept marks the reply itself, space create accepts the feed type, and space delete --mode=purge --yes skips the prompt as documented.
* Dev      - GET /categories includes spaces on sub-category nodes, and its tree is two levels deep.
* Dev      - The free plugin no longer registers an Ollama AI provider or runs a hidden AI spam check. AI features are part of Jetonomy Pro.
* Dev      - The message notification type is part of the community notification contract, and the jetonomy_check_content filter now runs on every create and publish path.
* Dev      - New jetonomy_breadcrumb_placement filter renders the breadcrumb inside the main content area on every community page.
* Dev      - New Search_Query_Adapter interface and jetonomy_search_adapter filter, and the jetonomy_search_query_args filter's return value is now used.
* Dev      - New jetonomy_community_notification_read action and Notification::mark_read_for_object() let a host community mark one member's notifications as read.
* Dev      - New GET, POST and DELETE /admin/demo-data REST route; the jetonomy_cleanup_sample_data AJAX action is removed.

= 2.0.0 - September 2026 =

Data-integrity release: counters, visibility, and settings that said "saved" now actually behave as documented, plus import and media-safety fixes.

* Improve  - Action buttons, vote and bookmark toggles, admin icon alignment, and list-table headers are now consistent across every surface, not just the ones originally reported.
* Improve  - BuddyPress surfaces use the design-token layer and support dark mode.
* Fix      - Category and space visibility is now enforced on every read path (search, listings, REST), not just stored as a setting. A space inside a hidden category could still surface through search or a filtered listing.
* Fix      - The media cleanup sweep no longer deletes images that are still in use.
* Fix      - Several settings that appeared to save (reputation overrides, the verification email's accent color, and others) now actually apply.
* Fix      - Reply, space, and leaderboard counters are recounted automatically in the background after upgrading, repairing drift accumulated before these write-path fixes, then stay accurate going forward.
* Fix      - bbPress, wpForo, and Asgaros importers keep the source's moderation state, recover closed topics and private forums, and identify their own rows by source key instead of slug so re-running an import doesn't create duplicates.
* Fix      - Sub-forum hierarchy is visible again: a parent space lists its children and a child names its parent.
* Fix      - Scheduled posts show correctly in wp-admin, and Approve no longer publishes a post early.
* Fix      - Leaderboard ranks by reputation instead of array position, and ties are ordered consistently.
* Fix      - Quoting a reply now attributes the quote to its author; the citation was left blank.
* Fix      - The Access Rules builder now explains who a membership-adapter rule (WP Fusion, WooCommerce, etc.) catches, matching the built-in rule types.
* Fix      - The site no longer goes down if the bundled Action Scheduler library is missing from an install; background jobs fall back to WP-Cron instead.
* Compat   - Aligned with Jetonomy Pro 2.0.0. Install both updates together.

= 1.9.7 - September 2026 =

Fixes a closed topic refusing a moderator's reply, community pages ignoring maintenance mode, notification email sending from the wrong address, and link previews that never loaded.

* Fix      - Moderators can reply to a closed topic again. The page offered them a reply box and then refused the reply, so the only way to add a moderator note was to reopen the topic first. The topic stays closed after they reply.
* Fix      - Community pages now respect maintenance mode and membership restrictions. A community page could stay reachable while the rest of the site was closed, and on sites using the community as the homepage that included the homepage itself.
* Fix      - Notification email now sends from the address configured in Settings > Email even when another active plugin sets a sender for the whole site. Mail was going out as the WordPress admin address instead, which hurts deliverability.
* Fix      - The tags API can now page past the first 100 tags. It reported a total it could not reach, so a site with a large tag list, common after a forum import, could not read the rest.
* Fix      - Link previews now load. The preview request resolved the linked site's address in a way that ignores the server's own DNS settings and cannot time out, so on many hosts the request never returned and no preview ever appeared. It now resolves through the system, in milliseconds.
* Fix      - Quoting a reply in the app no longer inserts "&amp;" where the author wrote "&", and no longer welds the end of one paragraph onto the start of the next.
* Fix      - Feed excerpts, notification text, search snippets and derived headlines share that same corrected plain-text copy, so all of them stop showing raw entities and run-together paragraphs.
* Fix      - Searching for a phrase that spans a paragraph break now matches, because the stored search copy keeps the break.
* Security - The link-preview fetch now connects only to an address the internal-address guard has checked, closing a gap where the connection could use an unchecked IPv6 address for the same host.
* Dev      - Added the jetonomy_breadcrumb_html filter so the breadcrumb trail can be restyled, replaced or hidden from one place instead of overriding eighteen templates.
* Dev      - Added wp jetonomy content scan-plain and wp jetonomy content backfill-plain to re-derive the stored plain-text copy for content written before this release. Resumable, non-destructive, and owner-triggered rather than run automatically on update.
* Compat   - Aligned with Jetonomy Pro 1.9.7. Install both updates together.

= 1.9.6 - September 2026 =

Fixes the move-topic dialog, which showed only the first 20 spaces with no way to reach the rest. The remaining changes are internal and make the release gates catch what they previously missed.

* Fix      - Moving a topic now lists every space you can move into, instead of stopping at the first 20. On sites with more than 20 spaces, common after a bbPress import where each forum becomes a space, the rest were silently missing from the dialog and could not be chosen.
* Fix      - The move dialog now lists only spaces you are allowed to move topics into, instead of offering targets the move would then refuse.
* Dev      - Regression guards are now proven to fail when their bug returns. Three guards shipped in 1.9.5 that stayed green against the exact defect they were written for, so a bug could look tested when nothing checked it.
* Dev      - Added npm run check:guards, which reintroduces each known bug and requires the matching guard to go red.
* Dev      - Test runs no longer count skipped checks as passes. A site where fixtures could not be created previously reported a fully green suite while asserting almost nothing.
* Dev      - Added checks that the community sitemap serves XML rather than only returning a 200, and that its handler claims the URL ahead of any SEO plugin.
* Dev      - Continuous integration can now serve URLs that carry a file extension, so sitemap and feed routes are actually exercised instead of silently skipped.
* Compat   - Aligned with Jetonomy Pro 1.9.6. Install both updates together.

= 1.9.5 - September 2026 =

Hotfix for a fatal on the Categories admin page in 1.9.4, a sitemap that silently 404ed on any site with an SEO plugin, and Pro routes that vanished when both plugins were updated together. Update straight away.

* Improve  - The jetonomy_space_members shortcode now accepts a space slug, not only a numeric ID that no admin screen ever displayed.
* Improve  - Misconfigured shortcodes now explain what to change instead of rendering nothing. The message is shown only to users who can edit posts, so visitors see no change.
* Fix      - The Categories admin page no longer fails with a fatal error. A backslash-escaped format specifier made sprintf() throw on every 1.9.4 site, whether or not any categories existed.
* Fix      - The community sitemap no longer returns 404 on sites running Yoast SEO, Rank Math or All in One SEO. Those plugins claim a broad sitemap URL that took precedence over ours, so spaces and posts were missing from search engines.
* Fix      - Updating Jetonomy and Jetonomy Pro together no longer drops every Pro route. Private Messaging and other Pro pages silently returned a redirect until permalinks were re-saved, with no error anywhere.
* Fix      - A shortcode given an ID that does not exist now says so instead of showing an empty result, so a typo is no longer indistinguishable from an empty space.
* Fix      - The post compose form no longer renders for a space that does not exist, which allowed a topic to be aimed at nothing.
* Fix      - Attachment records are no longer orphaned when a post or reply is deleted outside the REST API, which left rows pointing at content that no longer exists.
* Fix      - Updating only custom fields on a post through the REST API now works. It previously returned "No fields provided for update" and discarded the value.
* Fix      - Renamed Topic, Reply and Member labels now apply to the remaining interface messages, including the moderator confirmation dialogs that still used the built-in words.
* Dev      - Added a format-string check to the build so an invalid sprintf specifier fails CI instead of reaching a page. Run it with npm run check:format-strings.
* Dev      - The release battery now exercises an activate, deactivate and reactivate cycle and asserts that no rewrite rule disappears across it.
* Compat   - Aligned with Jetonomy Pro 1.9.5. Install both updates together.

= 1.9.4 - August 2026 =

Owners can rename the built-in terms and paying members now land on the space roster, alongside member-facing fixes and security hardening.

* New      - Owners can now rename Topic, Reply, Member and Category throughout the community, the same way Space could already be renamed. Set the labels under Settings, or override per site with the jetonomy_label filter.
* New      - Paying members are now added to the roster of every space their plan grants, so they appear in the Members list and count toward members-only posting. Row provenance means a lapsed plan only ever removes rows it added, never someone who joined the space directly.
* New      - Members can be identified by display name, @handle, or both, chosen under Settings > General > Member Names. Display names are not unique in WordPress; the handle always is.
* New      - Space admins can now delete or archive-and-transfer their own space from the frontend, not only from wp-admin.
* New      - Tags can now be created, renamed and deleted through the REST API, so tag management works from the app and from integrations instead of only inside wp-admin.
* New      - Space access rules can now be listed, created and deleted through the REST API, so membership gating can be configured from the app or an integration rather than only in wp-admin.
* Improve  - Members who share a display name are now told apart by their unique @handle wherever names appear.
* Improve  - The community home now tells members where posting happens instead of reading as a dead end. Reword or hide the hint with the jetonomy_home_member_hint filter.
* Improve  - Space directory cards now name the space owner.
* Improve  - A member who hits a posting rate limit now sees how many they can post and roughly when they can post again, instead of "try again later."
* Improve  - The moderation Flags queue now shows what was reported and links to it. Previously it showed only an internal id, so a moderator had to go find the content before deciding.
* Improve  - Community home and category pages now page through spaces instead of rendering every one of them, so a large directory stays fast. Set the page size with the jetonomy_spaces_per_page filter.
* Improve  - Faster threaded replies on busy topics, and a faster ban check on every anonymous submission.
* Fix      - The Settings link in notifications now scrolls to the notification preferences section instead of jumping to the top of the page, including after in-app navigation.
* Fix      - Jetonomy's own profile links (edit profile, notification settings, badges, digest) now stay on the community profile even when member profiles are pointed at another profile plugin.
* Fix      - Notifications that have no actor now read as whole sentences instead of "Someone earned a badge" and similar broken phrasing.
* Fix      - Icon-only action buttons on posts and replies now meet the 44px touch-target size on phones.
* Fix      - New topics created directly through the model or the agent interface now always take their space's type, so they no longer get the wrong type and search-engine markup after creation.
* Fix      - Sites upgrading from 1.9.2 never received the 1.9.3 content fix that matches a topic's type to the space holding it, so Q&A spaces could still publish the wrong search-engine markup. The fix now applies on upgrade.
* Fix      - The space edit form in wp-admin now has the Display order field it was missing, and the moderation queue no longer runs a separate query per row.
* Fix      - Posts held for approval now appear in the frontend moderation queue.
* Fix      - Two moderators resolving the same report at the same time no longer overwrite each other. The second now sees the report as already handled instead of silently replacing who resolved it.
* Fix      - The Role Capability Mapping table on Settings > Permissions was unreadable on phones, with role names clipped to their last few letters.
* Fix      - An expanded admin table row no longer overlaps its own cells between 482px and 782px wide.
* Fix      - Custom text for the "idea roadmap status changed" email is now saved. It was silently discarded on every save.
* Fix      - The dashboard no longer tells you to run the setup wizard when your community already has spaces and posts, which affected every site whose content arrived by import or migration.
* Fix      - Renaming Spaces in Settings now also renames it in the admin menu, instead of the menu contradicting the page.
* Fix      - Listing spaces by category through the AI-agent interface is now limited like every other listing, instead of loading the whole category.
* Security - A private reply could be read from a topic's cache by another viewer, including a logged-out visitor, because the cached thread was not keyed per viewer. Threads are now cached per viewer, so one member's permissions never decide what another sees.
* Security - The activity log is no longer readable through the AI-agent interface by members who cannot open it in wp-admin. It now requires the same permission on both.
* Security - A moderator can no longer restrict an administrator or another moderator. The moderation screen enforced this only through the REST API, so the screen's own save path let an editor lock the site owner out of their account.
* Security - Joining a space through the WordPress Abilities API now honours the space's join setting. Hidden and invite-only spaces could be joined directly, which exposed every topic inside them.
* Security - Replies arriving by email are now subject to the same rules as replies posted on the site. A banned member could still reply by email, and emailed replies could land on closed topics and in archived spaces.
* Dev      - REST user and author payloads now publish can_ban, can_block_author and any active restriction, so app clients do not offer an action that will fail.
* Dev      - Corrected the plugin manifest version and provenance stamps, which had lagged two releases behind the shipping version.
* Dev      - Consolidated the QA gate so the expected `wp jetonomy qa-actions` total is stated in one place instead of four conflicting ones.
* Dev      - Fixed the QA smoke config, which pointed at a site path that does not exist.
* Dev      - Corrected table, model, controller and template counts in the contributor documentation.
* Dev      - Removed dead documentation links and a reference to a plans directory that was never part of this project.

= 1.9.3 - August 2026 =

Removing a space keeps its content by default, members pick a display name instead of typing one, and @mentions reach members whose account was imported.

* New      - Removing a space now offers Archive or Delete permanently as separate actions, and archiving keeps every topic, reply and vote.
* New      - Permanently deleting a space asks you to type the space name first, so an irreversible action cannot be triggered by a single click.
* New      - Setting to let space admins permanently delete their own space from the community pages, off by default. In the admin area, permanent deletion follows the Manage all spaces capability.
* New      - Edit Profile collects a first name, last name and nickname, and members choose which combination to display publicly.
* New      - Spaces can be dragged into a deliberate order within a category, instead of always sorting alphabetically.
* Improve  - Permanently deleting a large space now runs in the background in batches, so it no longer times out.
* Improve  - The Revisions and Activity admin screens now collapse correctly on a phone instead of squeezing a column to a single letter per line.
* Improve  - Member post and reply counts are corrected automatically when a space is permanently deleted.
* Fix      - @mentions now resolve on a member's handle, so members whose account was imported or created from an email address are notified instead of silently missed.
* Fix      - Deleting a space left its topics, replies and member records behind in the database; both removal actions now handle a space's contents properly, and earlier damage is cleaned up automatically.
* Fix      - Deleting the account of a member who owned a space no longer leaves that space with nobody able to manage it.
* Fix      - Dragging to reorder categories on page two no longer scrambles the order of page one.
* Fix      - A Q&A or Ideas space converted from another type now produces the right search-engine markup for its posts.
* Fix      - Trust level names are now the same on the Users screen, the promotion email and the Permissions tab.
* Fix      - The bbPress and wpForo importers no longer offer a dry run they cannot honour, and the bbPress dry run no longer reports an error for every topic and reply.
* Fix      - The report control on a post now stays visible after a page refresh.
* Fix      - Invite link rows sit on one line again, and the duplicate trust level pill is gone from the profile header.
* Fix      - The Archive and Delete permanently dialogs in the admin area opened as a blank grey panel with no readable message, no visible input and no usable buttons; every Jetonomy admin screen now loads the shared style layer those dialogs depend on.
* Fix      - Dialog buttons on a phone are now full height, so the last tap before an irreversible delete is not the smallest target on the screen.
* Fix      - Permanently deleting a space reported success and removed nothing on sites where background jobs do not run; the space and its content are now deleted straight away, with only very large spaces continuing in the background.
* Fix      - The Deleting spaces setting could not be switched on. It was never saved, so the feature behind it stayed off however many times it was ticked.
* Security - Members can no longer publish under a reserved name such as Administrator, Support or your site's name, or take another member's exact name.
* Dev      - DELETE /spaces/{id} accepts mode=transfer (default) or mode=purge, and POST/PATCH /spaces accept sort_order.
* Dev      - wp jetonomy space delete accepts --mode=transfer|purge and prompts before destroying content.
* Dev      - New filters jetonomy_user_display_name, jetonomy_user_handle, jetonomy_display_name_choices and jetonomy_reserved_display_names control how members are named and identified.
* Dev      - New filter jetonomy_schema lets an extension adjust a page's primary schema.org entity instead of emitting a competing one.
* Dev      - New actions jetonomy_space_transferred and jetonomy_space_purged fire when a space changes hands or is destroyed.
* Dev      - Vote and flag state for the current viewer is published on the API, so clients stop inferring it.
* Compat   - Aligned with Jetonomy Pro 1.9.3. Install both updates together.

= 1.9.2 - August 2026 =

Read-only members stop being shown controls the server then refuses, and a member can leave a space from the same place they joined it.

* New      - A member can leave a space from the front end, the same place they joined it, instead of only being able to join.
* Fix      - A member admitted to a space by a read-only access rule was shown Vote controls, a New Topic button, the empty-space call to action and a reply box, then refused by the server on use. Each control now appears only when the member is actually allowed to use it, so a read-only member sees the content without the dead buttons.
* Fix      - A single topic in a private space now opens for a member admitted by an access rule, matching what the server allows.
* Fix      - Tag, space and author listings open again when there is no search text, instead of returning nothing.
* Dev      - Member and leaderboard payloads carry author_last_seen_at so a client can show the online dot under an avatar.
* Dev      - New AccessRule::spaces_with_level_prefix() lists every space gated on a membership-level rule, so an integration can show the spaces a member can reach by access rather than only those they have formally joined.
* Dev      - New Space::unique_slug() is the one rule for space-slug uniqueness, shared by every path that creates a space.
* Compat   - Aligned with Jetonomy Pro 1.9.2. Install both updates together.

= 1.9.1 - August 2026 =

A speed release for busy communities, and members whose role comes from another plugin can finally take part.

* Improve  - Busy communities do far less database work per page. Topic lists, sidebars, notification counts, the category tree, feeds and leaderboards are cached, and the hottest screens fetch their data in batches instead of one query per row.
* Improve  - A long topic loads only the replies on the page you are reading rather than the whole thread, so a 500-reply topic opens as quickly as a short one.
* Improve  - A space roadmap loads each column on its own instead of every idea at once.
* Improve  - New database indexes speed up topic lists, member search and access rules on large sites.
* Improve  - A member whose WordPress role comes from another plugin, such as an LMS student or a membership tier, can now take part in a space they have been added to or admitted to by a rule. Before this they could open the space and do nothing in it.
* Improve  - The Access Rules screen says who each rule type catches, gives each value box its own example instead of one generic hint, and groups membership levels under what they are.
* Improve  - Rules no longer imply they restrict people. The screen states plainly that a rule lets people in, and only visibility and join policy hold anyone back.
* Fix      - Someone admitted to a space by an access rule rather than by joining could be let in by the browser and refused by the API for the same space.
* Fix      - Space and topic counts could drift after merging topics or moving content between spaces.
* Fix      - A partly installed licence library no longer white-screens the site. The plugin loads and reports the problem instead.
* Fix      - The sidebar no longer writes a PHP warning to the error log on every page outside a space, including the community home, search, leaderboard, notifications and member profiles.
* Security - Member suggestions could be searched by email address, so a member could confirm whether an address had an account. Suggestions now match on username and display name only.
* Dev      - One serializer produces post and space payloads for every endpoint, so a feed, a search result and a single read return the same shape.
* Dev      - New GET /replies/{id}. List endpoints share one pagination contract, and post and reply payloads carry author_last_seen_at.
* Dev      - Membership adapters may return optional kind and note keys from get_all_levels() to group and describe their levels in the Access Rules picker. Adapters that do not return them are unaffected.
* Compat   - Aligned with Jetonomy Pro 1.9.1. Install both updates together.

= 1.9.0 - August 2026 =

Sell access to a space with a membership plan, and be told which plan opens it. Closes a permissions issue where an access rule could grant more than it said.

* New      - Gate a space on a membership plan, and people holding that plan get in automatically. Access starts when the plan becomes active and ends when it lapses, with nothing to sync by hand.
* New      - A visitor who cannot enter a paid space is told which plan includes it and given a link to buy it, instead of a generic "this space is private".
* New      - Connect the mobile app to your account: approve the connection once in the browser and the app gets its own access key for that account, visible and revocable any time from your profile.
* New      - Keyboard shortcuts l (upvote the focused post) and r (reply to it), which the FAQ has always documented.
* Improve  - The buy link on a gated space works with Paid Memberships Pro, MemberPress, WooCommerce Memberships, Restrict Content Pro, LearnDash, Tutor LMS, LifterLMS, Sensei, MasterStudy and Learnomy, sending people to the right plan or course. Levels that are granted rather than sold, such as a WordPress role or a CRM tag, state the requirement without a link.
* Improve  - The Access Rules screen explains what each access level unlocks, and reads your rule back in plain English as you build it.
* Improve  - An access rule now uses a single Access level rather than two settings that could contradict each other, and defaults to Participate.
* Improve  - Warn on the Access Rules screen when a rule cannot restrict anything, because the space is public or anyone can join it.
* Improve  - Admin screens are usable down to 320px, and touch targets meet 44px on phones and tablets.
* Improve  - Dropdown menus in wp-admin match the rest of the interface instead of using the operating system's own styling, where the browser supports it.
* Improve  - Every message the plugin shows can be translated, including sign-in, sign-up and password-reset feedback, and admin list statuses.
* Fix      - Search-as-you-type returns results again, and clicking one opens that topic.
* Fix      - Pressing Enter on a keyboard-focused row opens it.
* Fix      - The emoji picker can be opened from the composer toolbar.
* Fix      - Paragraph spacing is kept on topics and replies written in the composer.
* Fix      - The Conversations screen explains that messaging is dormant when another plugin handles direct messages, instead of showing a permissions error.
* Fix      - Closing the email preview with Escape returns focus to the button that opened it.
* Fix      - Activity Log and Revisions rows identify themselves on a phone rather than showing only a date or a type.
* Fix      - Roadmap columns no longer use the same colour for Planned and In Progress.
* Fix      - The "Read the full guide" link on the Users screen resolves.
* Fix      - Filled buttons rendered black text on ordinary brand colours, so New Topic, New Post and Join read wrong on a plain blue. The auto-contrast threshold moved to 0.7, and white now stays on every normal brand blue, green, purple and red.
* Fix      - Actions in a space header could not share a row with the owner's Edit space button, so each one dropped onto a line of its own. The header is a wrapping row now, centred on mobile.
* Security - An access rule could grant more than it advertised: a rule set to "Read" could record people as space admins, and running Sync Members then gave them moderation powers, including deleting other people's posts. The role a rule assigns is now capped by what the rule allows, and a membership rule can never make somebody a moderator. Rules already saved on your site are covered; no action is needed.
* Dev      - New filters: jetonomy_compose_label (the create verb per space type) and jetonomy_membership_upgrade_url (where a plan is bought). Membership adapters may implement get_level_url() to link a plan directly.
* Dev      - New filters for app connection: jetonomy_app_connect_schemes (which app URL schemes may receive a credential) and jetonomy_app_connect_bridge (which plugin owns the connect screen when several are installed). Add a scheme only for an app you ship, never a wildcard.
* Dev      - New AccessRule::spaces_for_level() answers which spaces a membership level opens, replacing thirteen hand-written copies of the same query living inside individual adapters.
* Dev      - New AccessRule::member_spaces_for_level_prefix() lists the gated spaces one member can reach, for products that want to surface them in their own account area.
* Dev      - New space_permalink() builds a space URL, so an integration in another plugin stops composing the path by hand.
* Dev      - New index rule_lookup (rule_type, rule_value) on jt_access_rules, because both lookups above were full table scans and now run on page views rather than only during provisioning. Schema milestone 1.9.1 covers sites already on 1.9.0; fresh installs get the index from CREATE TABLE.
* Compat   - Removed a finfo_close() call that PHP 8.4 deprecates, so upload checks no longer emit a notice on 8.4.

= 1.8.0 - July 2026 =

Forum imports bring attachments and hierarchy across, attachments work with or without Pro, moderation and search read the same on the app and the web, and cached data is never served stale after a change.

* New      - Import attachments and media from wpForo, bbPress, and Asgaros, not just the posts and replies.
* New      - Block another member, and report while blocking, from the mobile app and the REST API.
* New      - Delete your own account from the app (DELETE /users/me).
* New      - Generate and revoke space invite links from the front end, so an invite-only space can be run without wp-admin.
* Improve  - Attachments are shown and served by the free plugin, so a site without Pro keeps displaying its files instead of hiding them.
* Improve  - An import that cannot recover a file now lists which files were skipped instead of reporting a silent success.
* Improve  - Object cache is invalidated the moment you change a space, profile, or membership, so counts and visibility are never a few minutes stale.
* Improve  - The subscriptions API returns the title and link of what you are subscribed to, and no longer lists content that has been deleted.
* Improve  - Moderation queue items and flags name the author and reporter, honour the status filter, and page correctly on both the site-wide and per-space screens.
* Improve  - Hidden spaces can be chosen from the front-end space forms and stay hidden when you save.
* Improve  - Opening the notification bell and building the moderation queue no longer run extra queries per row.
* Fix      - Every Jetonomy page sets its own title and canonical again, instead of inheriting an unrelated page's SEO tags when another SEO plugin is active.
* Fix      - A topic's SEO title uses the title you set rather than its slug, and the title-format settings take effect.
* Fix      - Profile links in the navigation and in @mentions respect the jetonomy_profile_url filter.
* Fix      - Saving a hidden space from the front end no longer silently republishes it as public.
* Fix      - The mobile app and the website agree on which spaces exist for a given member.
* Fix      - The accent colour you pick in Appearance is applied instead of being discarded.
* Fix      - The "Create free account" and login buttons stay readable on every theme, including light brand colours.
* Fix      - The login card follows dark mode instead of rendering white on a dark page.
* Fix      - A reply notification takes you to that reply on the right page, instead of the top of the topic.
* Fix      - A blocked member's posts and replies are hidden everywhere, including the browser tab title, without dropping the innocent replies nested beneath them.
* Fix      - A deleted topic is no longer served to people who should not see it.
* Fix      - wpForo and bbPress imports keep the forum hierarchy, count progress correctly, and run in batches instead of one request that times out on large forums.
* Fix      - Migrated inline images and attachments are registered into the media library, so deleting the old forum's uploads folder can no longer break them.
* Fix      - One-click email unsubscribe links save the change; they reported success but the preference never persisted.
* Fix      - "Small" buttons render at their intended size, and the moderation Approve control renders as a button.
* Fix      - A custom accent colour stays readable on every accent-backed surface (buttons, the follow pill, level tags, avatar initials, and the new-replies banner); a light accent no longer leaves white text invisible, in every browser.
* Security - A moderator could globally ban the site administrator; banning an admin or a fellow moderator is now refused.
* Security - AI moderation logs are removed when a member is deleted or their data erased.
* Dev      - Post and reply REST payloads carry an attachments array (id, url, thumbnail, mime, name, size, type) whether or not Pro is active.
* Dev      - New WP-CLI commands "wp jetonomy privacy scan" and "wp jetonomy privacy purge-orphans" clear personal data left by accounts deleted before 1.7.1.

= 1.7.0 - July 2026 =

Foundations for two new Pro features - Anonymous Posting and File Attachments - plus avatar fallbacks, app parity, correct notification deep-links, and fuller translation coverage.

* New      - Members with no uploaded avatar now get a generated initials avatar instead of a blank placeholder, on the web and in any REST client.
* New      - User records returned by the REST API now include an avatar_display field, so a native app renders the same avatar the site does.
* Fix      - The profile-header avatar now uses the same resolver as every other avatar, so a member's initials fallback no longer disappears on their own profile.
* Fix      - BuddyPress activity-reply notifications now open the forum topic being replied to, instead of the activity feed.
* Fix      - Badge notifications now deep-link to the badges section of the recipient's profile, instead of the top of the profile.
* Fix      - Post and reply body text now share one alignment across every content type, so a reply no longer sits offset from the post it answers.
* Fix      - Vertical spacing above and below the post hashtag row is now balanced, instead of crowding the tags against the post body.
* Fix      - Compose toolbar labels, block-editor scripts, the threaded-reply toggle, and the remaining front-end script strings are now translatable.
* Security - Member media uploads are now validated against an explicit file-type allow-list with a content check, replacing behaviour where the accepted types depended on the member's role.
* Fix      - Composer and form inputs now show a single focus ring instead of a doubled outline.
* Dev      - Added the author-display resolver, the is_anonymous columns, and the upload allow-list and max-size filters that power Pro Anonymous Posting and File Attachments.
* Compat   - Aligned with Jetonomy Pro 1.7.0. Install both updates together.

Older releases (1.6.0 and earlier) are in changelog.txt, alongside this file.
WordPress.org reads the most recent entries from here; the full history stays
in the plugin so nothing is lost.
