---
title: "What's New in 2.2.0"
category: "whats-new"
order: 7
---

# What's New in 2.2.0

Follow a whole category, find categories in search, a New pill that works, and an option to erase a deleted member's topics and replies.

> **Note:** Jetonomy and Jetonomy Pro are released together. Jetonomy Pro 2.2.0 requires Jetonomy 2.2.0, so update both at the same time. Going back to 2.1.0 after upgrading is not supported.

## For your members

- **Follow a category.** One tap follows every space in the category, including spaces added later. Unfollowing the category stops them all.
- **Find categories in search.** Categories and sub-categories appear in their own group on the search page, shown as Parent > Child, and under the Categories filter.
- **The New pill.** A topic card shows New when someone else replied after your last visit. Opening the topic clears it.
- **Better on phones.** Buttons and menu rows share one tap size, long titles wrap, and the search box fits. The @mention list stays open while you scroll it.
- **Their own language.** Notifications and emails are written in the reader's language when they are read or sent.
- **Private replies.** An answer to a private reply stays private.

## For site owners

- **Erase a deleted member's writing.** Under **Settings > General > Deleted members**, tick **Also delete their topics and replies**. It is off by default, so topics and replies stay and show as [deleted]. When on, they are removed with the account, with the replies others wrote under a deleted topic, and **Tools > Erase Personal Data** does the same. Large accounts are erased in the background in slices.
- **Reset role capabilities.** The Permissions tab has Reset to defaults for the roles, and `wp jetonomy config reset-role-caps` does the same.
- **Public handles.** A member's public handle is their nicename, never their login. `wp jetonomy repair-handles` gives members whose handle was an email login a safe one.
- **Space slugs.** Every way of creating a space handles a taken or empty slug the same way, and renaming to another space's slug is refused.
- **Pages that cannot be broken by an address.** A negative or junk page number shows page 1 on every list.

## For developers

- **Veto an edit.** `jetonomy_before_update_post` and `jetonomy_before_update_reply` can refuse an edit, and the updated actions fire once per write.
- **Change hooks.** `jetonomy_space_updated`, `jetonomy_category_updated`, `jetonomy_access_rule_changed`, `jetonomy_restriction_issued` and `jetonomy_restriction_lifted` fire on real changes only.
- **Host plugins.** `jetonomy_host_owns()` lets a host take over sign-in routes, notification preferences and setup. `jetonomy_default_handle` filters a new member's handle.
- **Erase hook.** `jetonomy_erase_user_pass` lets an extension erase a bounded slice of a departing member's data.
- **REST.** `GET /search` accepts `type=category` and `type=all` adds a `categories` group. `GET /categories` takes `per_category`.

## What's new in Pro

- **Test connection.** The AI tab runs one tiny prompt through the live provider and says what answered.
- **Digest.** The email digest includes spaces from the categories a member follows.
- **Messages.** Message links use the member's public handle.
- **Polls.** The Polls table fits the screen, and polls, custom fields and attachments keep their values on a saved draft.
- **Erase.** Deleting an account also erases Pro's rows for that member.
