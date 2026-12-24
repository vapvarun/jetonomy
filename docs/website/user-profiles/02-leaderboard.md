# Leaderboard

The leaderboard turns quality participation into something visible and worth competing for. Your top contributors are recognized publicly, which encourages every member to engage more thoughtfully.

## What You Will Learn

- How to find the leaderboard page
- What information is displayed for each member
- How the top 3 medal positions work
- How to add the leaderboard sidebar widget
- Why public recognition improves community quality

## The Leaderboard Page

The community leaderboard is available at `/community/leaderboard/`. Any member - and guests, if your community is public - can view it. No login is required.

![Leaderboard page](../images/leaderboard.webp)

Members are ranked by total reputation score, highest first. Members tied on the same score are listed newest account first, in the leaderboard, the Top Members widget and the API. Only members with a reputation above zero are ranked: a new member starts at 0 and appears on the board, the Top Members widget and the "Your rank" badge once they earn their first point. Members whose score has dropped to zero or below are left off too. The total shown next to "Your rank" counts the same ranked members. The all-time leaderboard updates in real time as reputation changes - there is no daily cache delay between earning reputation and appearing in the rankings.

### How Reputation Is Earned

Reputation is what drives a member's position on the board. Members earn it through quality participation - upvotes on their topics and replies, and having an answer accepted on a question. Downvotes and moderator removals subtract from it. The exact point values are defaults you can adjust under **Jetonomy → Settings**, so you can tune what your community rewards. See [Voting & Reputation](../discussions/03-voting.md) for the full list of actions and their default point values.

## Time Period Filter

The leaderboard page has a row of period pills at the top that choose the time the board covers:

| Pill | What it shows |
|------|---------------|
| All time | Every member, ranked by total reputation (the default) |
| This month | Members ranked by the points they earned in the last 30 days |
| This week | Members ranked by the points they earned in the last 7 days |

On the month and week boards the Rep number is the points earned in that time, not the member's total. A member who earned nothing in the period is not listed. These two boards can be up to five minutes behind.

Period points are counted from the activity log. If you keep activity log entries for fewer than 30 days, **This month** only covers the days the log still holds.

## What Each Row Shows

Every row on the leaderboard displays:

| Column | Description |
|--------|-------------|
| Rank | Position number (1, 2, 3...) |
| Avatar | Member's initials avatar - their first two initials, not the uploaded photo, so the board stays fast (no online status dot on the leaderboard) |
| Name | Display name, linked to their profile page |
| Reputation | Total reputation score |
| Posts | Total published topic count |

Clicking a member's name goes directly to their profile page.

## Top 3 Medal Positions

The first three positions on the leaderboard display a medal icon next to the rank number:

| Position | Medal |
|----------|-------|
| 1st place | Gold medal |
| 2nd place | Silver medal |
| 3rd place | Bronze medal |

Medal icons draw the eye immediately when someone opens the leaderboard page. Being in the top 3 is a genuine achievement that members notice and compete for.

## The Leaderboard Sidebar Widget

Add the **Jetonomy: Leaderboard** widget to any sidebar from **Appearance → Widgets**. The widget shows the top 5 members by reputation, listing each member's name and reputation score - a compact preview of the leaderboard without requiring members to visit the full page. (Its default heading text is "Top Members".)

Configuration options:

| Option | Default | Description |
|--------|---------|-------------|
| Title | Top Members | Widget heading text |
| Count | 5 | Number of members to show (max 20) |

The widget reads the same ranked list as the leaderboard page, so it shows the same members in the same order (members with a reputation above zero).

## Why the Leaderboard Improves Community Quality

Recognition is a powerful motivator. When members see their name on the leaderboard, they are more likely to write detailed answers, respond helpfully to new members, and keep coming back. Members who are close to moving up a rank are especially motivated - the leaderboard creates natural competition without requiring badges, gamification plugins, or manual awards.

> **Tip:** Reference the leaderboard in your community welcome message or newsletter. "See who our top contributors are this month" gives members a reason to engage and something to aspire to.

## What's Next?

Learn how the online status green dot works - when it shows, where it appears, and how Jetonomy tracks it efficiently.

[Online Status →](03-online-status.md)
