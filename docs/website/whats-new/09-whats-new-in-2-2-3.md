---
title: "What's New in 2.2.3"
category: "whats-new"
order: 8
---

# What's New in 2.2.3

Forums linked to BuddyPress groups follow their group more closely, large communities load faster, and replies by email keep all of their text.

> **Note:** Jetonomy 2.2.3 and Jetonomy Pro 2.2.3 are released together. Jetonomy Pro 2.2.3 needs Jetonomy 2.2.3 or later, so update both at the same time.

## For site owners

- **Group forums keep the group's privacy.** A forum created together with a private or hidden BuddyPress group, but left public by mistake, gets the group's privacy after this update. If you made such a forum public on purpose, set it to public again in the space's settings. See [BuddyPress](../integrations/13-buddypress.md).
- **Group roles.** When a group admin or moderator gets a lower role, the role in the linked space follows. A space admin you appointed separately keeps the role.
- **People who left stay out.** Updating from before 2.2.2 no longer adds people back to a group's space they joined and left in the last 90 days.
- **Faster lists.** Topic lists, drafts, the spaces list and space search ask the database per page instead of per row.
- **Account deletion.** When a member confirms "Delete my account", the deletion runs in the background. A member with thousands of posts can be deleted, and the log says why if it cannot finish.

## For developers

- **New action.** `jetonomy_prime_topics` fires once before a page of topics is prepared for the API, so an extension can load what it adds in one query. See [Hooks Reference](../developer-guide/02-hooks-reference.md).
- **REST.** Deleting an account can answer `request-confirmed`: the member confirmed it and the deletion is running.

## What's new in Pro

- **Reply by email.** A reply with a photo in the text posts all of its text. The quoted message and the line above it stay out, also from HTML mail and when the answer is below the quote.
- **Custom fields.** Topic lists load all custom field values at once.
- **Webhooks and customer tags.** People the BuddyPress update adds to a space do not trigger the "member joined" webhook or customer tags.
