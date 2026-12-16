=== Raraxuan Chat ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later

Raraxuan AI chat for any WordPress site: floating bubble, shortcode or Elementor widget. Logged-in users can ask about their own account and WooCommerce orders. Read only. Updates itself from GitHub releases.

== Description ==

* Chat bubble on every page. Visitors get answers from your agent's FAQ and Knowledge Base.
* For logged-in users, the AI can read every public page and post of the site, header, footer and Elementor templates included: shop and category pages, prices in custom fields, contact details. Tools "List pages" and "Read a page". Only what a logged-out visitor can see.
* Logged-in customers are signed, so the chat can look up their own orders. Nobody else's.
* Read only: the plugin never changes, cancels or deletes anything.
* Settings in the admin sidebar: Raraxuan Chat.

== Installation ==

1. Plugins → Add New → Upload Plugin → raraxuan-chat.zip → Install → Activate.
2. Sidebar → Raraxuan Chat. Paste the site key and signing secret from your Raraxuan Chat Site, turn the chat on, Save.
3. Generate token. In Raraxuan → Connected Apps → New: paste the App URL and the token, Save, Test connection.
4. Attach the Connected App to your agent's live version.
5. Log in as an Administrator, open the chat bubble, agree to the consent, switch Read on.

Optional: put secrets in wp-config.php instead of the database. They then win over the settings page:

    define('RARAXUAN_SITE_KEY', 'rrx_pk_...');
    define('RARAXUAN_SITE_SECRET', '...');
    define('RARAXUAN_MCP_TOKEN', '...');

== Adding a tool (developers) ==

Use the raraxuan_tools filter. Every tool needs 'annotations' => ['readOnlyHint' => true] and a handler that only reads; anything else is dropped.

Read a page opens the page over HTTP, logged out. If your host blocks a site from opening its own pages, it builds the text inside WordPress instead (content, Elementor, custom fields). Change which content types are listed with the raraxuan_public_post_types filter.

== Frequently Asked Questions ==

= Visitors who are not logged in get "I don't know" =
The tools here work only for logged-in users. For everyone else, in Raraxuan → Knowledge: create a knowledge base, Connect WordPress (this site's address), Scan site, import the pages, then attach it to your agent. It re-checks the site every night. It reads /wp-json/wp/v2/: a security plugin that blocks the REST API must allow it.

= The AI says it only sees the page title =
Settings → Raraxuan Chat → tools: tick "List pages" and "Read a page", Save. Updating to 1.6.0 switches them on by itself.

= Test says 401 =
Your host strips the Authorization header. On Apache add to .htaccess, above "# BEGIN WordPress":
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1

= Test says 404 =
Settings → Permalinks → Post name → Save.

= One customer sees another's chat =
A page cache stores logged-in pages. The plugin asks caches not to (DONOTCACHEPAGE); also make sure your cache plugin skips logged-in users.

= My own icons (Elementor Social Icons) should look like the chat =
Settings → Raraxuan Chat → tick "Use own button" and "Buttons follow Raraxuan". Set the icon links in Elementor: #raraxuan-chat opens the chat, #raraxuan-contact is "Talk to an expert". Then change the colour, picture, bubble label and contact number in Raraxuan → Chat Sites → Look: the icons follow on the next page load, with no change in WordPress.
