<?php
/**
 * Plugin Name:       Raraxuan Chat
 * Plugin URI:        https://github.com/latitudeinnovation/raraxuan-chat-wordpress
 * Description:       Raraxuan AI chat for any WordPress site: a floating bubble, or a chat box placed with a shortcode or Elementor widget. Logged-in users can ask about their own account (and WooCommerce orders). Read only.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Latitude Innovation
 * License:           GPL-2.0-or-later
 * Text Domain:       raraxuan-chat
 * Update URI:        https://github.com/latitudeinnovation/raraxuan-chat-wordpress
 */

if (! defined('ABSPATH')) {
    exit;
}

define('RARAXUAN_CHAT_VERSION', '1.4.0');
define('RARAXUAN_CHAT_FILE', __FILE__);
define('RARAXUAN_CHAT_OPTION', 'raraxuan_chat');
// sha256 of the MCP token, in its own option: the settings form never touches it.
define('RARAXUAN_CHAT_TOKEN_OPTION', 'raraxuan_chat_token_hash');
define('RARAXUAN_CHAT_REPO', 'latitudeinnovation/raraxuan-chat-wordpress');
define('RARAXUAN_CHAT_SCRIPT', 'https://ai.raraxuan.com/chat/v1/raraxuan-chat.js');

/**
 * Settings, with defaults.
 *
 * @return array{enabled: bool, site_key: string, site_secret: string, auto_update: bool, tools: array<int, string>, audience: string, floating: bool, hide_paths: string, bottom: int, bottom_mobile: int, side: int, side_mobile: int, own_button: bool, hide_mobile: bool, follow_look: bool}
 */
function raraxuan_chat_options()
{
    $saved = get_option(RARAXUAN_CHAT_OPTION, []);

    return array_merge([
        'enabled' => false,
        'site_key' => '',
        'site_secret' => '',
        'auto_update' => true,        // install new GitHub releases automatically
        'tools' => ['my-account', 'search-site', 'search-products', 'my-orders', 'get-my-order'],
        'audience' => 'all',          // all | logged_in
        'floating' => true,           // the bubble on every page (except hide_paths)
        'hide_paths' => '',           // one path per line, /checkout or /shop/*
        'bottom' => 20,               // px from the bottom, desktop
        'bottom_mobile' => 20,        // px from the bottom, phones
        'side' => 20,                 // px from the left or right edge, desktop
        'side_mobile' => 20,          // px from the left or right edge, phones
        'own_button' => false,        // no round bubble: the site's own #raraxuan-chat link opens the chat
        'hide_mobile' => false,       // no round bubble on phones (#raraxuan-chat links still open it)
        'follow_look' => true,        // #raraxuan-chat / #raraxuan-contact links take the Look set in Raraxuan
    ], is_array($saved) ? $saved : []);
}

/**
 * The constant in wp-config.php wins over the settings page, so a host can
 * keep secrets out of the database: RARAXUAN_SITE_KEY, RARAXUAN_SITE_SECRET,
 * RARAXUAN_MCP_TOKEN.
 */
function raraxuan_chat_setting($key)
{
    $constant = 'RARAXUAN_'.strtoupper($key);

    if (defined($constant) && (string) constant($constant) !== '') {
        return (string) constant($constant);
    }

    $options = raraxuan_chat_options();

    return isset($options[$key]) ? $options[$key] : '';
}

function raraxuan_chat_from_config($key)
{
    $constant = 'RARAXUAN_'.strtoupper($key);

    return defined($constant) && (string) constant($constant) !== '';
}

/**
 * The saved sha256 of the MCP token ('' = none). The token itself is shown
 * once when it is made and never stored.
 */
function raraxuan_chat_token_hash()
{
    return (string) get_option(RARAXUAN_CHAT_TOKEN_OPTION, '');
}

/**
 * Whether a token for Raraxuan exists (wp-config constant or the saved hash).
 */
function raraxuan_chat_has_token()
{
    return raraxuan_chat_from_config('mcp_token') || raraxuan_chat_token_hash() !== '';
}

/**
 * Checks a Bearer token. Only its sha256 is in the database, so a database
 * leak does not give the token away.
 */
function raraxuan_chat_token_matches($given)
{
    $given = (string) $given;

    if ($given === '') {
        return false;
    }

    if (raraxuan_chat_from_config('mcp_token')) {
        return hash_equals((string) constant('RARAXUAN_MCP_TOKEN'), $given);
    }

    $hash = raraxuan_chat_token_hash();

    return $hash !== '' && hash_equals($hash, hash('sha256', $given));
}

function raraxuan_chat_mcp_url()
{
    return rest_url('raraxuan/v1/mcp');
}

require_once __DIR__.'/includes/tools.php';
require_once __DIR__.'/includes/bubble.php';
require_once __DIR__.'/includes/mcp.php';
require_once __DIR__.'/includes/placement.php';
require_once __DIR__.'/includes/updater.php';

if (is_admin()) {
    require_once __DIR__.'/includes/admin.php';
}

register_activation_hook(__FILE__, function () {
    if (get_option(RARAXUAN_CHAT_OPTION) === false) {
        add_option(RARAXUAN_CHAT_OPTION, raraxuan_chat_options(), '', false);
    }
});
