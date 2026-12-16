# Raraxuan Chat for WordPress

Raraxuan AI chat for any WordPress site: a floating bubble, or a chat box placed with a shortcode or the Elementor widget. The AI can read every public page and post (header, footer, Elementor templates, shop and archive pages included) with the **List pages** and **Read a page** tools (logged-in users only). Visitors who are not logged in get no tools: for them, connect a **Knowledge Base** in Raraxuan (Admin → Knowledge → Connect WordPress), which imports your pages and answers everyone. Logged-in users can ask about their own account (and WooCommerce orders). Read only: it never changes data.

## Install

Download `raraxuan-chat.zip` from the [latest release](../../releases/latest) → WordPress → Plugins → Add New → Upload Plugin → Activate → sidebar **Raraxuan Chat**.

## Updates

Sites update themselves from this repo's releases (plugin header `Update URI`). Auto-update is on by default (Raraxuan Chat → 6. Updates).

## Release a new version

```bash
bin/release.sh 1.2.0
```

Sets the version in `raraxuan-chat.php` and `readme.txt`, commits, tags `v1.2.0` and pushes. The **Release** workflow checks the versions match, lints, builds `raraxuan-chat.zip` (folder `raraxuan-chat/`) and publishes the release. Sites pick it up within about 6 hours (or Raraxuan Chat → Check for updates now).

Never move or delete a published tag: sites compare version numbers, so always release a higher one.
