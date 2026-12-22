# Appearance

The Appearance settings tab gives you direct control over the visual style of your community - from a single accent color override to a full custom CSS field.

![Appearance settings with logo, color palette, layout and custom CSS](../images/admin-appearance.webp)

## What You Will Learn

- How Jetonomy adopts your theme's brand color automatically
- How to set a custom accent color to override it
- How layout density affects the community UI
- How to use the custom CSS field safely

Go to **Jetonomy → Settings → Appearance** to access these settings.

## How Jetonomy's Visual System Works

Jetonomy uses CSS custom properties (`--jt-*` tokens) throughout its stylesheet. Every color, font, radius, and spacing value references a token. By default, those tokens inherit from your active theme's `theme.json` values automatically.

The Appearance tab gives you a set of override controls on top of that inheritance layer. You can use them without writing any CSS.

## Brand Color

**Setting:** `accent_color`
**Default:** `#0073aa` shown in the picker, which means "not set - adopt the active theme's brand color"
**Location:** Appearance tab → Colors section

The accent color drives buttons, links, vote arrows, trust-level highlights, and other interactive elements.

By default Jetonomy adopts the active theme's own brand color automatically, with no custom CSS from you. It reads each theme's native brand token, falling back to the next one in this chain until it finds one:

1. BuddyX and BuddyX Pro
2. Reign
3. BuddyNext
4. Any theme's WordPress `primary` color preset
5. Astra
6. Kadence
7. Blocksy
8. Neve
9. GeneratePress (and any theme's WordPress `accent` color preset)
10. A neutral default (`#0073aa`) when the theme exposes none of the above

Because Jetonomy reads each theme's live token rather than a fixed value, the adopted color follows the theme in **both light and dark mode**. When the theme repaints its brand token for dark mode, Jetonomy's accent repaints with it.

Jetonomy does not inject its own color into your site's global or block-editor color palette. It reads the theme's color rather than overriding it, and the plugin's own `theme.json` is merged in only as a baseline layer, so the active theme's presets always win.

**To pin an exact accent** instead of the adopted one, set this picker to any value other than the `#0073aa` default. Your chosen color then overrides the theme adoption on every theme, and theme updates no longer change Jetonomy's accent. Leaving the picker at `#0073aa` keeps automatic adoption active.

> **Tip:** You do not need to worry about button-text legibility. Jetonomy runs a built-in WCAG contrast guard: it measures the accent color it ends up using and automatically flips button text to black or white so it stays AA-readable, even on pale or muted theme brand colors. The theme's brand color itself is never changed - only the text on top of it adapts.

## Logo

**Setting:** `logo_url`
**Default:** empty
**Location:** Appearance tab → Logo card

Your community logo, as an image URL. It appears in the mobile app - on the login screen and in the header - and anywhere else a brand mark is needed. A square or wide PNG or SVG works best.

Leave it empty and the Community Title is shown as text instead, which is a reasonable choice if your logo is mostly a wordmark anyway.

> This is not the same as the **Email Logo** on the Settings → Email tab. That one appears at the top of notification emails and is sized for that context (around 200x40px). They are separate settings and can point at different images - an email header often needs a wider, lighter version than an app icon.

## Color Palette

**Location:** Appearance tab → Color Palette section

Beyond the accent color, you can set the community's core surface colors directly. This is useful when your theme has no color tokens for Jetonomy to inherit, or when you simply want exact surface colors. Any field you set overrides the corresponding default; leave a field empty to keep the default - secondary shades (hover, muted text) derive automatically.

Each field accepts a hex color value:

- **Text** (`text_color`) - Body copy and headings. Secondary and muted text derive from it.
- **Background** (`bg_color`) - Cards and content surfaces.
- **Subtle Background** (`bg_subtle_color`) - Secondary surfaces such as table headers, code, and quiet panels.
- **Border** (`border_color`) - Card outlines, dividers, and input borders.

## Layout

Jetonomy 1.4.0 added a Layout panel with three controls that decide how the community canvas sits inside your active theme. Every option defaults to **Theme Default**, so existing installs see no visual change after the upgrade. When you do change a value, Jetonomy emits a small block of CSS scoped to `body.jt-page` - the rules only apply on community routes and never leak into the rest of your site.

### Container Width

**Setting:** `container_width`
**Default:** Theme Default
**Options:** Theme Default, Full Width, Custom (px)
**Location:** Appearance tab → Layout section

Controls how wide the community canvas can grow before it stops expanding.

- **Theme Default** - Inherits the host theme's content container width. Use this when your theme's reading width already feels right.
- **Full Width** - Lets the community stretch edge-to-edge of the viewport. Best for kanban-style spaces, leaderboards, and dense feeds that benefit from horizontal room.
- **Custom (px)** - Pins the canvas to a specific pixel width (e.g. `1280`). Useful when you want a wider reading column than the theme provides without going fully edge-to-edge.

> **Changed in 2.0.4:** the Theme Sidebar setting is removed. Community pages never show a theme sidebar.

### Community sidebar widgets

**Community Sidebar Widgets** (since 2.1.0) controls Jetonomy's three built-in sidebar widgets: **Trending**, **Top Members** and **Popular Tags**. Untick **Show** to hide a widget, and drag a row by its handle, or use its up and down arrows, to change the order. Save the Appearance tab to apply. By default all three show in that order, so a site that never touches this card looks the same as before. On a space page **About** and **Managed by** always come first. A widget with nothing to show (for example, no tags yet) stays hidden even when ticked. If you untick all three, the sidebar shows only About, Managed by and any WordPress widgets you add.

The setting is `sidebar_widgets`, also writable through `POST /jetonomy/v1/admin/settings` and `wp jetonomy config set --key=sidebar_widgets --value='[{"id":"popular_tags"},{"id":"trending","enabled":false}]'`: a list of `{id, enabled}` in display order, ids `trending`, `top_members` and `popular_tags`. A widget left out is appended switched on, and `enabled` defaults to on. An unknown id or key, a repeated id or an empty list is refused (`400 rest_invalid_param`, and the CLI exits with an error) and the saved order stays as it was.

Community pages never show your theme's sidebar; they show Jetonomy's own sidebar. To add your own widgets or blocks to it, go to **Appearance → Widgets** and add them to **Community Sidebar**. They appear at the bottom of the sidebar on every community page, on any theme, and nothing shows when the area is empty.

### Page Padding

**Setting:** `padding_preset`
**Default:** Theme Default
**Options:** Theme Default, None, Comfortable
**Location:** Appearance tab → Layout section

Adjusts the inline padding around the community canvas.

- **Theme Default** - Uses whatever inline padding the theme provides.
- **None** - Removes the inline padding so the community sits flush against the viewport edges. Good for themes that already hug the edges.
- **Comfortable** - Adds a generous inline padding. Useful for themes that hug the edges too tightly and leave content butting against the screen on mobile.

> **Tip:** To make the community feel like a standalone app, set **Container Width** to Full Width and **Page Padding** to Comfortable. Community pages never show your theme's sidebar; they show Jetonomy's own sidebar. The rest of your site keeps the original theme layout.

## Subcategory Layout

**Setting:** `subcategory_layout`
**Default:** `compact`
**Options:** Compact, Cards
**Location:** Appearance tab → Layout section
**Since:** 2.2.2

**Compact** - Each category lists its sub-categories as a row of chips, as in every version before 2.2.2. Updating keeps this.

**Cards** - Each category shows its own spaces first, then a card for each sub-category with its cover image, name and space count. **Read more** opens the sub-category page; the arrow opens its spaces right under that row. Category and sub-category pages get a banner with the cover image. Set a cover on **Jetonomy > Categories** (add form or Edit). A card without a cover shows the category's icon on its color.

Labels use the names you set for categories and spaces. To restyle the cards without a template override, set these CSS variables in **Custom CSS**: `--jt-card-label-bg`, `--jt-card-label-fg`, `--jt-card-radius` and `--jt-subcat-panel-inset`.

## Layout Density

**Setting:** `layout_density`
**Default:** `comfortable`
**Options:** Compact, Comfortable, Spacious
**Location:** Appearance tab → Layout section

**Compact** - Reduced padding and tighter spacing. Fits more content on screen at once. Best for high-volume spaces where members scan many posts quickly.

**Comfortable** - Standard spacing between post cards, reply cards, and interface elements. Best for general communities and long-form discussion.

**Spacious** - Extra-roomy spacing between cards and interface elements. Best for low-volume, reading-focused communities that favor breathing room over density.

When you change this setting, Jetonomy adds `data-jt-density="compact"` (or `"comfortable"`) to the `.jt-app` wrapper element. CSS rules keyed to this attribute apply the appropriate spacing.

## Phone bottom bar

Since 2.1.0, community pages show a bar of tabs along the bottom of the screen on phones (640px wide and narrower). There is no setting for it; it follows the member's state.

- **Signed-in members** get **Home**, **Spaces**, **New**, **Alerts** (with the unread count) and **Me**. **New** opens the composer inside a space, and elsewhere opens a "Start a topic in..." list of the spaces the member can post in (with a filter box past eight), or goes straight to the composer when there is only one. **Me** opens a menu with My profile, My topics (named after your topic label), Bookmarks, Leaderboard and Edit profile, plus Moderation and Messages where the member has them.
- **Guests** get **Home**, **Search** and **Sign in**.

The bar is not shown when BuddyNext is active, because BuddyNext provides its own. Developers can reorder, add or remove tabs with the `jetonomy_mobile_tabs` filter (see the [hooks reference](../developer-guide/02-hooks-reference.md)).

## Custom CSS

**Setting:** `custom_css`
**Default:** Empty
**Location:** Appearance tab → Custom CSS section

The Custom CSS field accepts any valid CSS. Jetonomy outputs this CSS as an inline style block at the end of the `<head>` on all community pages, scoped after the main `jetonomy.css` stylesheet.

Use this field to override `--jt-*` tokens, adjust component styles, or add community-specific visual tweaks:

```css
/* Override accent color and border radius */
.jt-app {
    --jt-accent: #7c3aed;
    --jt-radius: 12px;
}

/* Increase heading size in post titles */
.jt-post-title {
    font-size: 1.25rem;
}
```

> **Note:** Custom CSS is output as-is - no minification, no scoping, no sandboxing. Write only CSS you control. If you enter invalid CSS here, it may break parts of the community UI.

> **Tip:** For larger CSS customizations, consider using a child theme's `style.css` or a dedicated CSS plugin instead of this field. The Custom CSS field is best for quick, targeted overrides.

## What's Next?

Configure how Jetonomy appears in search engines - XML sitemaps, schema markup, and meta title patterns.

[SEO Settings →](05-seo.md)
