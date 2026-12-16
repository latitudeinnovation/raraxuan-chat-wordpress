<?php

if (! defined('ABSPATH')) {
    exit;
}

/*
 * Raraxuan Chat in the admin sidebar: turn the chat on, paste the Chat Site's
 * keys, pick the read-only tools, get the address + token for Raraxuan's
 * Connected App, and test the connection. Administrators only.
 */

add_action('admin_menu', function () {
    add_menu_page(
        __('Raraxuan Chat', 'raraxuan-chat'),
        __('Raraxuan Chat', 'raraxuan-chat'),
        'manage_options',
        'raraxuan-chat',
        'raraxuan_chat_settings_page',
        'dashicons-format-chat',
        58
    );
});

add_filter('plugin_action_links_'.plugin_basename(RARAXUAN_CHAT_FILE), function ($links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('admin.php?page=raraxuan-chat')).'">'.esc_html__('Settings', 'raraxuan-chat').'</a>');

    return $links;
});

add_action('admin_init', function () {
    register_setting('raraxuan_chat', RARAXUAN_CHAT_OPTION, [
        'type' => 'array',
        'sanitize_callback' => 'raraxuan_chat_sanitize',
        'default' => [],
    ]);
});

/**
 * The settings form. Secrets left empty keep their saved value (the page
 * never prints them back); the MCP token is made by its own button.
 */
function raraxuan_chat_sanitize($input)
{
    $saved = raraxuan_chat_options();
    $input = is_array($input) ? $input : [];
    $known = array_keys(raraxuan_chat_all_tools());
    $secret = isset($input['site_secret']) ? trim((string) $input['site_secret']) : '';

    return [
        'enabled' => ! empty($input['enabled']),
        'site_key' => sanitize_text_field($input['site_key'] ?? ''),
        'site_secret' => $secret !== '' ? sanitize_text_field($secret) : $saved['site_secret'],
        'auto_update' => ! empty($input['auto_update']),
        'tools' => array_values(array_unique(array_merge(
            array_intersect($known, array_map('strval', (array) ($input['tools'] ?? []))),
            // Boxes of tools this site cannot run are disabled and never posted: keep their saved choice.
            array_filter((array) $saved['tools'], function ($name) {
                return ! raraxuan_chat_tool_available($name);
            })
        ))),
        // Every tool shown on this form: one added later is switched on once (see raraxuan_chat_options).
        'tools_offered' => $known,
        'audience' => ($input['audience'] ?? '') === 'logged_in' ? 'logged_in' : 'all',
        'floating' => ! empty($input['floating']),
        'hide_paths' => sanitize_textarea_field($input['hide_paths'] ?? ''),
        'bottom' => min(400, max(0, absint($input['bottom'] ?? 20))),
        'bottom_mobile' => min(400, max(0, absint($input['bottom_mobile'] ?? 20))),
        'side' => min(400, max(0, absint($input['side'] ?? 20))),
        'side_mobile' => min(400, max(0, absint($input['side_mobile'] ?? 20))),
        'own_button' => ! empty($input['own_button']),
        'hide_mobile' => ! empty($input['hide_mobile']),
        'follow_look' => ! empty($input['follow_look']),
    ];
}

add_action('admin_post_raraxuan_chat_token', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('Not allowed.', 'raraxuan-chat'), 403);
    }

    check_admin_referer('raraxuan_chat_token');

    $token = bin2hex(random_bytes(32));
    update_option(RARAXUAN_CHAT_TOKEN_OPTION, hash('sha256', $token), false);

    // Shown once on the next page load, to this admin only, then gone.
    set_transient('raraxuan_chat_new_token_'.get_current_user_id(), $token, 600);

    wp_safe_redirect(admin_url('admin.php?page=raraxuan-chat&token=new'));
    exit;
});

add_action('admin_post_raraxuan_chat_test', function () {
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('Not allowed.', 'raraxuan-chat'), 403);
    }

    check_admin_referer('raraxuan_chat_test');
    set_transient('raraxuan_chat_test_'.get_current_user_id(), raraxuan_chat_self_test(), 300);

    wp_safe_redirect(admin_url('admin.php?page=raraxuan-chat#test'));
    exit;
});

/**
 * Calls this site's own MCP address the way Raraxuan does (Bearer token,
 * tools/list). Catches what the settings cannot: a host that strips the
 * Authorization header, plain permalinks, a firewall on the REST API.
 *
 * @return array{ok: bool, message: string}
 */
function raraxuan_chat_self_test()
{
    if (! raraxuan_chat_options()['enabled']) {
        return ['ok' => false, 'message' => __('Turn the chat on and save first.', 'raraxuan-chat')];
    }

    if (! raraxuan_chat_has_token()) {
        return ['ok' => false, 'message' => __('Make a token first (Connect Raraxuan → Generate token).', 'raraxuan-chat')];
    }

    // A one-time test token: the real one is not kept anywhere to send.
    $token = bin2hex(random_bytes(32));
    set_transient('raraxuan_chat_self_test', hash('sha256', $token), 60);

    $response = wp_remote_post(raraxuan_chat_mcp_url(), [
        'timeout' => 15,
        'headers' => [
            'Authorization' => 'Bearer '.$token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ],
        'body' => wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']),
    ]);

    if (is_wp_error($response)) {
        return ['ok' => false, 'message' => sprintf(
            /* translators: %s: error message */
            __('This site could not call itself (%s). Some hosts block that: use Test connection in Raraxuan instead.', 'raraxuan-chat'),
            $response->get_error_message()
        )];
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode((string) wp_remote_retrieve_body($response), true);

    if ($status === 200 && isset($body['result']['tools'])) {
        $names = array_column($body['result']['tools'], 'name');

        return ['ok' => true, 'message' => sprintf(
            /* translators: 1: number of tools, 2: tool names */
            _n('Working: %1$d read-only tool (%2$s).', 'Working: %1$d read-only tools (%2$s).', count($names), 'raraxuan-chat'),
            count($names),
            $names ? implode(', ', $names) : __('none switched on', 'raraxuan-chat')
        )];
    }

    $hints = [
        401 => __('401: the token did not arrive. Your host probably strips the Authorization header. On Apache add this line to .htaccess, above "# BEGIN WordPress": SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1', 'raraxuan-chat'),
        403 => __('403: a security plugin or firewall blocks /wp-json/raraxuan/. Allow that address (Wordfence, Cloudflare, host firewall).', 'raraxuan-chat'),
        404 => __('404: the address is not found. Settings → Permalinks → choose "Post name" → Save.', 'raraxuan-chat'),
        503 => __('503: turned off or no token. Turn the chat on, save, and generate a token.', 'raraxuan-chat'),
    ];

    return ['ok' => false, 'message' => $hints[$status] ?? sprintf(
        /* translators: %d: HTTP status */
        __('Unexpected answer (HTTP %d). Check the PHP error log.', 'raraxuan-chat'),
        $status
    )];
}

function raraxuan_chat_settings_page()
{
    if (! current_user_can('manage_options')) {
        return;
    }

    $options = raraxuan_chat_options();
    $hasToken = raraxuan_chat_has_token();
    $newToken = get_transient('raraxuan_chat_new_token_'.get_current_user_id());
    if ($newToken) {
        delete_transient('raraxuan_chat_new_token_'.get_current_user_id());
    }
    $hasWoo = function_exists('wc_get_orders');
    $test = get_transient('raraxuan_chat_test_'.get_current_user_id());
    $checks = [
        [__('Chat turned on', 'raraxuan-chat'), $options['enabled']],
        [__('Site key', 'raraxuan-chat'), raraxuan_chat_setting('site_key') !== ''],
        [__('Signing secret', 'raraxuan-chat'), raraxuan_chat_setting('site_secret') !== ''],
        [__('Token for Raraxuan', 'raraxuan-chat'), $hasToken],
        [$hasWoo ? __('WooCommerce: shop tools available', 'raraxuan-chat') : __('WooCommerce not installed (optional: only for shop tools)', 'raraxuan-chat'), $hasWoo ? true : null],
        [__('Pretty permalinks', 'raraxuan-chat'), (string) get_option('permalink_structure') !== ''],
    ];
    ?>
    <div class="wrap raraxuan-chat">
        <h1><span class="dashicons dashicons-format-chat"></span> <?php esc_html_e('Raraxuan Chat', 'raraxuan-chat'); ?>
            <span class="rxc-meta">v<?php echo esc_html(RARAXUAN_CHAT_VERSION); ?>
                · <a href="<?php echo esc_url('https://github.com/'.RARAXUAN_CHAT_REPO.'/releases'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Release notes', 'raraxuan-chat'); ?></a>
                · <a href="<?php echo esc_url('https://github.com/'.RARAXUAN_CHAT_REPO); ?>" target="_blank" rel="noopener">GitHub</a></span></h1>
        <p><?php esc_html_e('An AI chat on your site. Visitors get answers from your FAQ and Knowledge Base; logged-in users can also ask about their own account (and their orders, with WooCommerce). The chat only reads: it never changes anything.', 'raraxuan-chat'); ?></p>

        <?php if (isset($_GET['token']) && ! $newToken) { ?>
            <div class="notice notice-warning"><p><?php esc_html_e('The new token was already shown once. Lost it? Generate a new one.', 'raraxuan-chat'); ?></p></div>
        <?php } ?>

        <div class="rxc-grid">
            <div class="rxc-card">
                <h2><?php esc_html_e('Status', 'raraxuan-chat'); ?></h2>
                <ul class="rxc-checks">
                    <?php foreach ($checks as $check) { ?>
                        <li class="<?php echo $check[1] === null ? 'optional' : ($check[1] ? 'ok' : 'no'); ?>"><span class="dashicons dashicons-<?php echo $check[1] === null ? 'minus' : ($check[1] ? 'yes-alt' : 'warning'); ?>"></span> <?php echo esc_html($check[0]); ?></li>
                    <?php } ?>
                </ul>
            </div>

            <div class="rxc-card">
                <h2><?php esc_html_e('How to set up', 'raraxuan-chat'); ?></h2>
                <ol>
                    <li><?php esc_html_e('In Raraxuan: create an agent and a Chat Site for this website.', 'raraxuan-chat'); ?></li>
                    <li><?php esc_html_e('Chat Site → Embed code: copy the site key. New signing secret: copy it. Paste both below, turn the chat on, Save.', 'raraxuan-chat'); ?></li>
                    <li><?php esc_html_e('Connect Raraxuan below: Generate token, then in Raraxuan → Connected Apps → New: paste the App URL and the token.', 'raraxuan-chat'); ?></li>
                    <li><?php esc_html_e('Run the test here, then Test connection in Raraxuan, and attach the app to the agent.', 'raraxuan-chat'); ?></li>
                </ol>
            </div>
        </div>

        <form method="post" action="options.php" class="rxc-card">
            <?php settings_fields('raraxuan_chat'); ?>
            <h2><?php esc_html_e('1. Chat bubble', 'raraxuan-chat'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Turn on', 'raraxuan-chat'); ?></th>
                    <td><label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[enabled]" value="1" <?php checked($options['enabled']); ?>> <?php esc_html_e('Show the chat on the site', 'raraxuan-chat'); ?></label></td>
                </tr>
                <tr>
                    <th scope="row"><label for="rxc-site-key"><?php esc_html_e('Site key', 'raraxuan-chat'); ?></label></th>
                    <td>
                        <?php if (raraxuan_chat_from_config('site_key')) { ?>
                            <em><?php esc_html_e('Set in wp-config.php', 'raraxuan-chat'); ?></em>
                        <?php } else { ?>
                            <input id="rxc-site-key" class="regular-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[site_key]" value="<?php echo esc_attr($options['site_key']); ?>" placeholder="rrx_pk_…" autocomplete="off">
                            <p class="description"><?php esc_html_e('Raraxuan → Chat Sites → your site → Embed code. Public: safe to show.', 'raraxuan-chat'); ?></p>
                        <?php } ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="rxc-secret"><?php esc_html_e('Signing secret', 'raraxuan-chat'); ?></label></th>
                    <td>
                        <?php if (raraxuan_chat_from_config('site_secret')) { ?>
                            <em><?php esc_html_e('Set in wp-config.php', 'raraxuan-chat'); ?></em>
                        <?php } else { ?>
                            <input id="rxc-secret" type="password" class="regular-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[site_secret]" value="" placeholder="<?php echo $options['site_secret'] !== '' ? esc_attr__('Saved: leave empty to keep it', 'raraxuan-chat') : ''; ?>" autocomplete="new-password">
                            <p class="description"><?php esc_html_e('Raraxuan → Chat Sites → New signing secret (shown once). Never shown here again.', 'raraxuan-chat'); ?></p>
                        <?php } ?>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e('2. Where it shows', 'raraxuan-chat'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Who sees the chat', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><input type="radio" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[audience]" value="all" <?php checked($options['audience'], 'all'); ?>> <?php esc_html_e('Everyone (visitors get FAQ answers, logged-in users also their own data)', 'raraxuan-chat'); ?></label><br>
                        <label><input type="radio" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[audience]" value="logged_in" <?php checked($options['audience'], 'logged_in'); ?>> <?php esc_html_e('Only logged-in users', 'raraxuan-chat'); ?></label>
                        <p class="description"><?php esc_html_e('Match this with "Who can chat" on the Raraxuan Chat Site.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Floating bubble', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[floating]" value="1" <?php checked($options['floating']); ?>> <?php esc_html_e('Show the bubble in the corner of every page', 'raraxuan-chat'); ?></label>
                        <p class="description"><?php esc_html_e('Off: the chat shows only where you place it (shortcode or Elementor widget below). Left or right corner, colours and title: Raraxuan → Chat Site → Look.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="rxc-hide"><?php esc_html_e('Hide the bubble on', 'raraxuan-chat'); ?></label></th>
                    <td>
                        <textarea id="rxc-hide" class="large-text code" rows="3" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[hide_paths]" placeholder="/checkout&#10;/cart&#10;/members/*"><?php echo esc_textarea($options['hide_paths']); ?></textarea>
                        <p class="description"><?php esc_html_e('One address per line, without the domain. End with * for a whole section (/shop/*).', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Distance from the bottom', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><?php esc_html_e('Computer', 'raraxuan-chat'); ?> <input type="number" min="0" max="400" class="small-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[bottom]" value="<?php echo esc_attr((string) $options['bottom']); ?>"> px</label>
                        &nbsp; <label><?php esc_html_e('Phone', 'raraxuan-chat'); ?> <input type="number" min="0" max="400" class="small-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[bottom_mobile]" value="<?php echo esc_attr((string) $options['bottom_mobile']); ?>"> px</label>
                        <p class="description"><?php esc_html_e('Raise it when the bubble covers a sticky footer, cart bar, WhatsApp button or mobile menu.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Distance from the side', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><?php esc_html_e('Computer', 'raraxuan-chat'); ?> <input type="number" min="0" max="400" class="small-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[side]" value="<?php echo esc_attr((string) $options['side']); ?>"> px</label>
                        &nbsp; <label><?php esc_html_e('Phone', 'raraxuan-chat'); ?> <input type="number" min="0" max="400" class="small-text" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[side_mobile]" value="<?php echo esc_attr((string) $options['side_mobile']); ?>"> px</label>
                        <p class="description"><?php esc_html_e('From the right edge (or the left, when Raraxuan → Chat Site → Look puts it bottom left). Line it up with your other floating buttons.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Your own button', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[own_button]" value="1" <?php checked($options['own_button']); ?>> <?php esc_html_e('Hide the round bubble: my own button opens the chat', 'raraxuan-chat'); ?></label><br>
                        <label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[hide_mobile]" value="1" <?php checked($options['hide_mobile']); ?>> <?php esc_html_e('Hide the round bubble on phones only', 'raraxuan-chat'); ?></label>
                        <p class="description"><?php esc_html_e('Any button or link to', 'raraxuan-chat'); ?> <code>#raraxuan-chat</code> <?php esc_html_e('opens the chat, for example a button in your WhatsApp / phone / email stack (Elementor: Link → #raraxuan-chat). Works with the bubble shown too.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Buttons follow Raraxuan', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[follow_look]" value="1" <?php checked($options['follow_look']); ?>> <?php esc_html_e('My own buttons use the look set in Raraxuan → Chat Sites → Look', 'raraxuan-chat'); ?></label>
                        <p class="description">
                            <code>#raraxuan-chat</code> <?php esc_html_e('buttons get the accent colour, the assistant\'s picture and the bubble label beside them.', 'raraxuan-chat'); ?><br>
                            <code>#raraxuan-contact</code> <?php esc_html_e('buttons become "Talk to an expert": they open WhatsApp or a call to the number set in Raraxuan, in the same colour (hidden when no number is set).', 'raraxuan-chat'); ?><br>
                            <?php esc_html_e('Empty Look fields keep your own colours and icons. Turn this off to style the buttons only in your page builder.', 'raraxuan-chat'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Place it in a page', 'raraxuan-chat'); ?></th>
                    <td>
                        <p><strong><?php esc_html_e('Elementor:', 'raraxuan-chat'); ?></strong> <?php esc_html_e('search the widget "Raraxuan Chat" and drag it where you want it. Choose "Chat box here", "Floating bubble on this page" or "Button that opens the chat" (style it like your other floating buttons; in a footer template it is on every page).', 'raraxuan-chat'); ?></p>
                        <p><strong><?php esc_html_e('Any editor (blocks, classic, other builders):', 'raraxuan-chat'); ?></strong> <?php esc_html_e('add a Shortcode block with', 'raraxuan-chat'); ?> <code>[raraxuan_chat]</code> <?php esc_html_e('for a chat box, height optional:', 'raraxuan-chat'); ?> <code>[raraxuan_chat height="500px"]</code>. <?php esc_html_e('Bubble on that page only:', 'raraxuan-chat'); ?> <code>[raraxuan_chat mode="bubble"]</code></p>
                        <p class="description"><?php esc_html_e('One chat per page: a chat box replaces the bubble on that page.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e('3. What the chat may look up (read only)', 'raraxuan-chat'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Tools', 'raraxuan-chat'); ?></th>
                    <td>
                        <?php foreach (raraxuan_chat_all_tools() as $name => $tool) {
                            $available = raraxuan_chat_tool_available($tool); ?>
                            <label class="rxc-tool">
                                <input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[tools][]" value="<?php echo esc_attr($name); ?>" <?php checked($available && in_array($name, (array) $options['tools'], true)); ?> <?php disabled(! $available); ?>>
                                <code><?php echo esc_html($name); ?></code> <?php echo esc_html($tool['label'] ?? $tool['description']); ?>
                                <?php if (! $available) { ?><em>(<?php esc_html_e('needs WooCommerce', 'raraxuan-chat'); ?>)</em><?php } ?>
                            </label><br>
                        <?php } ?>
                        <p class="description"><?php esc_html_e('Each user only ever sees their own data. Visitors who are not logged in get no lookups.', 'raraxuan-chat'); ?></p>
                        <p class="description"><?php esc_html_e('To answer them too, connect a Knowledge Base in Raraxuan → Knowledge → Connect WordPress: it imports your pages and works for every visitor.', 'raraxuan-chat'); ?></p>
                    </td>
                </tr>
            </table>
            <h2 id="updates"><?php esc_html_e('4. Updates', 'raraxuan-chat'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Install updates', 'raraxuan-chat'); ?></th>
                    <td>
                        <label><input type="checkbox" name="<?php echo esc_attr(RARAXUAN_CHAT_OPTION); ?>[auto_update]" value="1" <?php checked($options['auto_update']); ?>> <?php esc_html_e('Automatically, when a new version is released', 'raraxuan-chat'); ?></label>
                        <p class="description">
                            <?php
                            $release = raraxuan_chat_latest_release();
                            echo esc_html(sprintf(
                                /* translators: 1: installed version, 2: latest version */
                                __('Installed: %1$s. Latest: %2$s.', 'raraxuan-chat'),
                                RARAXUAN_CHAT_VERSION,
                                $release ? $release['version'] : __('unknown (could not reach GitHub)', 'raraxuan-chat')
                            ));
                            ?>
                            <?php esc_html_e('Settings are kept when it updates.', 'raraxuan-chat'); ?>
                            <a href="<?php echo esc_url($release ? $release['url'] : 'https://github.com/'.RARAXUAN_CHAT_REPO.'/releases'); ?>" target="_blank" rel="noopener"><?php esc_html_e('Release notes', 'raraxuan-chat'); ?></a>
                            · <a href="<?php echo esc_url('https://github.com/'.RARAXUAN_CHAT_REPO); ?>" target="_blank" rel="noopener">GitHub</a>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
        <?php if (current_user_can('update_plugins')) { ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="rxc-inline">
                <input type="hidden" name="action" value="raraxuan_chat_check_update">
                <?php wp_nonce_field('raraxuan_chat_check_update'); ?>
                <?php submit_button(__('Check for updates now', 'raraxuan-chat'), 'secondary small', 'submit', false); ?>
            </form>
        <?php } ?>

        <div class="rxc-card">
            <h2><?php esc_html_e('5. Connect Raraxuan', 'raraxuan-chat'); ?></h2>
            <p><?php esc_html_e('In Raraxuan → Connected Apps → New connected app, paste these two:', 'raraxuan-chat'); ?></p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('App URL', 'raraxuan-chat'); ?></th>
                    <td><input type="text" class="regular-text code" readonly value="<?php echo esc_attr(raraxuan_chat_mcp_url()); ?>" id="rxc-url"> <button type="button" class="button rxc-copy" data-target="rxc-url"><?php esc_html_e('Copy', 'raraxuan-chat'); ?></button></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Secret key', 'raraxuan-chat'); ?></th>
                    <td>
                        <?php if (raraxuan_chat_from_config('mcp_token')) { ?>
                            <em><?php esc_html_e('Set in wp-config.php (RARAXUAN_MCP_TOKEN)', 'raraxuan-chat'); ?></em>
                        <?php } elseif ($newToken) { ?>
                            <input type="text" class="regular-text code" readonly value="<?php echo esc_attr($newToken); ?>" id="rxc-token">
                            <button type="button" class="button button-primary rxc-copy" data-target="rxc-token"><?php esc_html_e('Copy', 'raraxuan-chat'); ?></button>
                            <p class="rxc-once"><strong><?php esc_html_e('Shown only this once.', 'raraxuan-chat'); ?></strong> <?php esc_html_e('Paste it now in Raraxuan → Connected Apps → Secret key, and Save there. The site keeps only a fingerprint of it; the old token stopped working.', 'raraxuan-chat'); ?></p>
                        <?php } elseif ($hasToken) { ?>
                            <em><?php esc_html_e('Saved and hidden. Lost it or leaked? Generate a new one, then paste it in Raraxuan.', 'raraxuan-chat'); ?></em>
                        <?php } else { ?>
                            <em><?php esc_html_e('No token yet.', 'raraxuan-chat'); ?></em>
                        <?php } ?>
                    </td>
                </tr>
            </table>
            <?php if (! raraxuan_chat_from_config('mcp_token')) { ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="raraxuan_chat_token">
                    <?php wp_nonce_field('raraxuan_chat_token'); ?>
                    <?php submit_button($hasToken ? __('Generate a new token (old one stops working)', 'raraxuan-chat') : __('Generate token', 'raraxuan-chat'), 'secondary', 'submit', false); ?>
                </form>
            <?php } ?>
            <p class="description"><?php esc_html_e('The token is a password between Raraxuan and this site: never share it anywhere else. Developers can put it in wp-config.php instead: define(\'RARAXUAN_MCP_TOKEN\', \'…\');', 'raraxuan-chat'); ?></p>
        </div>

        <div class="rxc-card" id="test">
            <h2><?php esc_html_e('6. Test', 'raraxuan-chat'); ?></h2>
            <?php if (is_array($test)) { ?>
                <div class="notice inline <?php echo $test['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($test['message']); ?></p></div>
            <?php } ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="raraxuan_chat_test">
                <?php wp_nonce_field('raraxuan_chat_test'); ?>
                <?php submit_button(__('Run test', 'raraxuan-chat'), 'secondary', 'submit', false); ?>
            </form>
            <?php $calls = get_option('raraxuan_chat_calls', []); ?>
            <h3><?php esc_html_e('Recent calls to this site', 'raraxuan-chat'); ?></h3>
            <?php if (! is_array($calls) || ! $calls) { ?>
                <p class="description"><?php esc_html_e('None yet. If Raraxuan\'s Test connection fails and nothing shows here, the call was blocked before WordPress (Cloudflare, host firewall or a security plugin): allow /wp-json/raraxuan/ there.', 'raraxuan-chat'); ?></p>
            <?php } else { ?>
                <table class="widefat striped rxc-calls">
                    <thead><tr><th><?php esc_html_e('When', 'raraxuan-chat'); ?></th><th><?php esc_html_e('From', 'raraxuan-chat'); ?></th><th><?php esc_html_e('Call', 'raraxuan-chat'); ?></th><th><?php esc_html_e('Result', 'raraxuan-chat'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($calls as $call) { ?>
                        <tr>
                            <td><?php echo esc_html(human_time_diff((int) $call['time']).' '.__('ago', 'raraxuan-chat')); ?></td>
                            <td><?php echo esc_html(! empty($call['self_test']) ? __('Run test (this site)', 'raraxuan-chat') : (! empty($call['end_user']) ? __('Raraxuan, for a user', 'raraxuan-chat') : __('Raraxuan', 'raraxuan-chat'))); ?></td>
                            <td><code><?php echo esc_html($call['method'].($call['tool'] !== '' ? ' '.$call['tool'] : '')); ?></code></td>
                            <td><?php echo esc_html($call['status'].($call['note'] !== '' ? ' · '.$call['note'] : '')); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                <p class="description"><?php esc_html_e('Raraxuan\'s Test connection failed but is not listed? It was blocked before WordPress (Cloudflare, host firewall or a security plugin): allow /wp-json/raraxuan/ there.', 'raraxuan-chat'); ?></p>
            <?php } ?>
            <p class="description"><?php esc_html_e('Calls this site the way Raraxuan does. Then the owner (an Administrator) logs in, opens the chat bubble, agrees to the consent and switches Read on.', 'raraxuan-chat'); ?></p>
        </div>
    </div>
    <style>
        .raraxuan-chat h1 .dashicons { font-size: 28px; width: 28px; height: 28px; margin-right: 4px; }
        .rxc-grid { display: grid; grid-template-columns: 1fr 2fr; gap: 16px; }
        .rxc-once { color: #b32d2e; }
        .rxc-inline { margin: -8px 0 16px; }
        .rxc-calls { margin: 6px 0 8px; } .rxc-calls td, .rxc-calls th { padding: 6px 10px; }
        .rxc-card { background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 4px 20px 16px; margin: 16px 0; }
        .rxc-checks li { margin: 6px 0; } .rxc-checks .ok .dashicons { color: #00a32a; } .rxc-checks .no .dashicons { color: #d63638; } .rxc-checks .optional { color: #646970; } .rxc-checks .optional .dashicons { color: #a7aaad; }
        .rxc-meta { font-size: 13px; font-weight: 400; margin-left: 8px; color: #646970; }
        .rxc-tool { display: inline-block; margin: 4px 0; }
        @media (max-width: 960px) { .rxc-grid { grid-template-columns: 1fr; } }
    </style>
    <script>
        document.querySelectorAll('.rxc-copy').forEach(function (button) {
            button.addEventListener('click', function () {
                var field = document.getElementById(button.dataset.target);
                navigator.clipboard.writeText(field.value).then(function () { button.textContent = '<?php echo esc_js(__('Copied', 'raraxuan-chat')); ?>'; });
            });
        });
        document.querySelectorAll('.rxc-show').forEach(function (button) {
            button.addEventListener('click', function () {
                var field = document.getElementById(button.dataset.target);
                field.type = field.type === 'password' ? 'text' : 'password';
            });
        });
    </script>
    <?php
}
