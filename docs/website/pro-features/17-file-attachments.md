# File Attachments

Let members attach images, PDFs, and documents to topics and replies, with server-rendered preview cards and a lazy-loaded inline PDF viewer.

> **PRO** - Attaching new files (the composer), the lightbox, the inline PDF viewer, and file type/size limits require [Jetonomy Pro](https://wbcomdesigns.com/downloads/jetonomy-pro/). As of 1.8.0, viewing attachments that already exist on a post does not - the free Jetonomy plugin displays them on its own, and keeps displaying them even if Pro is later deactivated.

## What You Will Learn

- What the free plugin shows on its own, and what Pro adds on top
- How to enable File Attachments
- How to configure allowed file types, max file size, and max files per post
- What members see for images, PDFs, and documents
- How attachments are validated, cleaned up, and cascade-deleted
- How to use the REST API to attach, detach, download, and batch-read attachments

## Why File Attachments Matter

A screenshot, log file, or spec document often explains a problem faster than a paragraph of text. File Attachments lets members back up their posts and replies with real files, directly in the thread, instead of pasting external links that rot over time.

## Free vs. Pro

The free Jetonomy plugin already renders any attachment that lands on a post or reply - through an import, the mobile app, or the REST API - even with Pro off. Enabling this Pro extension adds the ability to attach *new* files plus a richer display:

| | Free | With File Attachments (Pro) |
|---|---|---|
| Display existing attachments | Yes | Yes |
| Images | Inline thumbnail | Inline thumbnail + click-to-enlarge lightbox |
| PDFs / documents | Download chip (name, size, type) | Download chip, plus a first-page preview and inline viewer for PDFs |
| Attach a new file from the composer | No | Yes |
| Configurable allowed types, max size, max count | - | Yes |

## Enabling File Attachments

1. Go to **Jetonomy → Extensions**, find **File Attachments**, and switch its toggle on.
2. The composer gains an **Attach files** control - a full **Attach files** button on the new-topic form, and a compact paperclip icon in the reply toolbar.

## Configuring Allowed Types, Size, and Count

Go to **Jetonomy → Settings → Attachments** to control:

| Setting | Default | Description |
|---------|---------|--------------|
| Allowed file types | jpg, jpeg, png, gif, webp, pdf, docx, xlsx, pptx, odt, txt, csv | Grouped as Images and Documents; toggle each type independently |
| Max file size | 10 MB | Per file |
| Max files per post/reply | 5 | Enforced on both the composer and the REST endpoint |

**SVG is never available**, because it can carry executable scripts. Every upload is re-validated against this allow-list on the server - the file extension and the actual file content must both match an allowed type - so the settings are a real security boundary, not just a UI restriction.

## Managing Uploaded Files

**Jetonomy > Settings > Attachments** starts with an **Uploaded files** list: every file attached to a topic or reply, newest first, 20 to a page. Each row shows the file, its type and size, who uploaded it, the topic or reply it is attached to (with its space, marked when the space is private or hidden), and the date. Search by file name, or filter by space and file type; the filters stay in place when you delete a file.

**Delete** removes the file from its topic or reply. A file Jetonomy uploaded is also deleted from the media library once nothing else is attached to it; a file attached in several places stays until the last attachment goes, and a file that came from the media library or another plugin is only detached, never deleted. Deleting cannot be undone. The same list and delete are available over REST (`GET /attachments/files`, `DELETE /attachments/files/{id}`, admins only).

## What Members See

Attached files render as cards under the post or reply. The base card - image thumbnail or a download chip with file name, size, and type - is rendered by the free plugin. With File Attachments enabled, Pro upgrades the card:

- **Images** show an inline thumbnail; with Pro, click it to enlarge in a lightbox.
- **PDFs** show a download chip by default; with Pro, the card instead shows a first-page preview with `filename · pages · size` and an **Open viewer** button that opens the file inline, with page navigation and zoom, or in a new tab. The thumbnail needs your host's Imagick and Ghostscript support - if unavailable, the card falls back to the document icon and the file still opens and downloads normally.
- **Documents** (DOCX, XLSX, PPTX, ODT, TXT, CSV) show the same download chip with the file type and size, with or without Pro.

The cards are server-rendered on every page load, so they show correctly even with JavaScript disabled. The PDF viewer library itself is only downloaded the first time a member opens a PDF - never on a normal page load - so it does not slow down browsing.

## Files in Private Spaces

Members only see attachment cards on topics and replies they are allowed to read, and community uploads are left out of the WordPress media API (`/wp/v2/media`) and of WordPress's own attachment pages for anyone who may not edit that file (administrators and editors can), so visitors cannot browse a list of files.

With Pro, files in a private or hidden space, and (since 2.2.3) files on a private topic or a private reply in any space, are served only through Jetonomy's download link, which checks that the viewer may read the topic. Pro adds a small `.htaccess` file to that file's own folder under `wp-content/uploads/jetonomy/`, so its direct address stops working on Apache and LiteSpeed servers. It does this in the background when the extension is switched on, when Pro is reactivated or updated, and whenever a space is saved as private or hidden; saving a space as public removes it again. Files in public spaces keep their normal, cacheable addresses.

**Files picked from the Media Library are not locked.** A file that already lived in your Media Library (outside `wp-content/uploads/jetonomy/`) and was attached from there keeps its usual address, because other pages on your site may use it too. The card still only shows to people who can read the topic, but anyone who has the file's direct address can open it. For files that must stay private, upload them from the topic composer instead of picking them from the Media Library. If a private file was already picked from the Media Library: find it in **Jetonomy > Settings > Attachments > Uploaded files** (filter by the space), **Delete** that row to detach it, ask the author to upload the file again from the composer, then delete the original under **Media > Library** once no other page uses it, so its old address stops working.

On **nginx**, `.htaccess` files are ignored. Ask your host to add a rule that blocks direct requests for folders that hold Jetonomy's marker file, for example:

```nginx
location ~ ^/wp-content/uploads/jetonomy/([0-9a-f]+)/ {
    if (-f $document_root/wp-content/uploads/jetonomy/$1/.htaccess) { return 403; }
}
```

nginx uses the first regular-expression `location` that matches, so put this block above any `location ~* \.(jpg|png|pdf)$` rule that serves static files, or that rule answers first and the private file is served. Check it from a logged-out browser or with `curl -I` on a private file's direct address (the one under `wp-content/uploads/jetonomy/`): it must answer 403, while the download link shown to a member who may read the topic keeps working. Apache and LiteSpeed need nothing extra.

Without that rule, a private file is still protected by its long random folder name, as before. Jetonomy cannot add the rule for you: it lives in your server configuration, which a plugin does not write.

Locking runs in batches in the background, so on a large site it can take a few minutes after an update. To lock every existing private-space file at once yourself, run `wp jetonomy-pro attachments lock-private` (add `--dry-run` first to see the counts). It works in batches, is safe to run again, and never moves or deletes a file. Switching the Attachments extension off, or deactivating Pro, removes Pro's `.htaccess` files so the free plugin can keep showing every attachment.

## If You Deactivate Pro

Attachment link records live in the free plugin as of 1.8.0. Deactivating or uninstalling Jetonomy Pro does not remove or hide attachments already on a post or reply - the free plugin keeps rendering them exactly as described in "Free vs. Pro" above. You only lose the composer's Attach files control, the lightbox, the inline PDF viewer, and the configurable limits until Pro is reactivated.

## Data Lifecycle

- **Removing an attachment** detaches it from the post or reply; the underlying uploaded file is left alone in case it is still referenced elsewhere.
- **Deleting a topic or reply** removes its attachment links automatically.
- **Deleting the plugin**, even with "remove data" on, never deletes uploaded files. They stay in `wp-content/uploads/jetonomy/` and in the media library.
- **Orphan cleanup** runs once a day: it drops link rows whose underlying file was removed some other way, and deletes community uploads that were never linked to any post or reply within 24 hours of being uploaded. This sweep is scoped strictly to files uploaded through the community composer, so it never touches the site owner's own WordPress media library. Cleanup only removes files this plugin created, never another forum plugin's media, so a migration can never lose files.

## REST API

File Attachments registers these endpoints under `jetonomy-pro/v1`:

| Method | Endpoint | Description |
|--------|----------|--------------|
| `POST` | `/attachments` | Link an already-uploaded attachment to a post or reply |
| `DELETE` | `/attachments/{id}` | Detach an attachment from its post or reply |
| `GET` | `/attachments/files` | Admins: one page of attached files with filters `space_id`, `type`, `search`, `page` (response has `rows`, `page`, `has_next`) |
| `DELETE` | `/attachments/files/{id}` | Admins: remove an attachment and, when nothing else uses it, its media-library file |
| `GET` | `/attachments/{id}/download` | Download the file |
| `GET` | `/attachments/batch` | Batch-read attachments for many posts or replies in one call |

`{id}` on `DELETE` and the download route is the attachment **link** ID, not the underlying WordPress attachment ID. Attaching requires the `jetonomy_create_posts`, `jetonomy_create_replies`, or `jetonomy_upload_media` capability and ownership of the uploaded file; detaching requires the same ownership or the `moderate_comments` capability. The batch route requires `jetonomy_manage_settings` or `moderate_comments` and is meant for admin/moderator listing, not the member-facing composer.

**POST /attachments - body**

```json
{
  "object_type": "post",
  "object_id": 512,
  "attachment_id": 4820,
  "sort": 0
}
```

`attachment_id` is the WordPress attachment ID returned by `POST /jetonomy/v1/media`. The file is re-validated against the Attachments allow-list on attach, and the per-object file cap from the settings page is enforced server-side.

Posts and replies also carry an `attachments[]` array directly on their normal `GET`/list responses, so most clients never need to call these routes directly except to attach or detach a file. See the [REST API reference](../developer-guide/01-rest-api.md) for full payloads.

## Related

- [Extensions](../admin-settings/13-extensions.md) - where File Attachments is enabled or disabled
- [File Attachments (Getting Started)](../getting-started/10-file-attachments.md) - the quick member-facing overview

## What's Next?

You have now seen every Pro feature. Return to the [Pro getting-started guide](00-getting-started-pro.md) to choose which extensions to enable for your community.
