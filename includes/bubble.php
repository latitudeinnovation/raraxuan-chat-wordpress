<?php

if (! defined('ABSPATH')) {
    exit;
}

add_action('wp_footer', 'raraxuan_chat_bubble');

/**
 * The chat script: in the page's chat box when one is placed, otherwise as
 * the floating bubble where the settings allow it. A logged-in user is
 * signed with an HMAC of their id (the signing secret stays on the server,
 * the hash is fetched after load), so the chat can look up their own data;
 * a visitor chats without lookups. Administrators are marked
 * super_admin: they give the consent in the bubble.
 */
function raraxuan_chat_bubble()
{
    $options = raraxuan_chat_options();
    $key = raraxuan_chat_setting('site_key');

    if (! $options['enabled'] || $key === '') {
        return;
    }

    if ($options['audience'] === 'logged_in' && ! is_user_logged_in()) {
        return;
    }

    $placement = $GLOBALS['raraxuan_chat_placement'] ?? ['box' => null, 'bubble' => false];
    $box = $placement['box'];
    $path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/', PHP_URL_PATH);

    if ($box === null && ! $placement['bubble'] && (! $options['floating'] || raraxuan_chat_path_hidden($options['hide_paths'], $path))) {
        return;
    }

    $data = ['key' => $key];

    // The site's own #raraxuan-chat / #raraxuan-contact buttons take the colour, picture, bubble label
    // and contact number set in Raraxuan → Chat Sites → Look (widget 1.16.0+).
    if ($options['follow_look']) {
        $data['styleButtons'] = '';
    }

    if ($box !== null) {
        $data['target'] = '#'.$box;
    } else {
        // A "Button that opens the chat" on this page (Elementor) can hide the bubble.
        $css = $options;
        $css['own_button'] = $options['own_button'] || ! empty($placement['own_button']);
        echo '<style>'.raraxuan_chat_bubble_css($css)."</style>\n";
    }

    // The user's signed id is never written into the page, so a page cache
    // cannot hand it to someone else: the browser asks for it after load
    // (admin-ajax, never cached). A visitor served a cached logged-in page
    // just gets an anonymous chat.
    $identify = is_user_logged_in() && raraxuan_chat_setting('site_secret') !== '';

    // Keys typed in the chat stay in the chat: a page script listening for
    // Space or arrows (a game, a slider) must not swallow them. Links to
    // #raraxuan-chat open the chat (the site's own button).
    echo "<script>(function(){var d=document;function el(){return d.querySelector('raraxuan-chat')}function keep(c){if(c._rxcKeys)return;c._rxcKeys=1;['keydown','keyup','keypress'].forEach(function(t){c.addEventListener(t,function(e){e.stopPropagation()})})}var n=0,t=setInterval(function(){var c=el();if(c){keep(c);clearInterval(t)}else if(++n>100){clearInterval(t)}},200);d.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href\$=\"#raraxuan-chat\"],.raraxuan-chat-open');var c=el();if(!a||!c||typeof c.open!=='function')return;e.preventDefault();e.stopPropagation();c.hasAttribute('data-open')?c.close():c.open()},true)})();</script>\n";

    printf(
        "<script>(function(){var d=document,s=d.createElement('script'),a=%s,k;s.src=%s;s.async=true;for(k in a)s.dataset[k]=a[k];function go(){d.body.appendChild(s)}if(!%s||!window.fetch){go();return}fetch(%s,{method:'POST',credentials:'same-origin',cache:'no-store',body:new URLSearchParams({action:'raraxuan_chat_identity'})}).then(function(r){return r.ok?r.json():null}).then(function(j){if(j&&j.success)for(k in j.data)s.dataset[k]=j.data[k]}).catch(function(){}).then(go)})();</script>\n",
        wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        wp_json_encode(RARAXUAN_CHAT_SCRIPT, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES),
        $identify ? 'true' : 'false',
        wp_json_encode(admin_url('admin-ajax.php'), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES)
    );
}

/**
 * Where the floating bubble sits: distance from the bottom and from its side
 * (right, or left when Raraxuan puts it bottom left or the visitor dragged it
 * there), and whether the round bubble shows at all. The open chat always shows.
 *
 * @param  array{bottom: int, bottom_mobile: int, side: int, side_mobile: int, own_button: bool, hide_mobile: bool}  $options
 */
function raraxuan_chat_bubble_css(array $options)
{
    $place = function ($bottom, $side) {
        $bottom = max(0, (int) $bottom);
        $side = max(0, (int) $side);

        return "raraxuan-chat{--rc-bottom:{$bottom}px}"
            ."raraxuan-chat:not([position=bottom-left]):not([data-side=left]){right:{$side}px}"
            ."raraxuan-chat[position=bottom-left]:not([data-side=right]),raraxuan-chat[data-side=left]{left:{$side}px}";
    };
    $hidden = 'raraxuan-chat:not([data-open]):not([inline]){display:none}';

    $css = $place($options['bottom'], $options['side'])
        .'@media (max-width:767px){'.$place($options['bottom_mobile'], $options['side_mobile']).($options['hide_mobile'] ? $hidden : '').'}';

    return $css.($options['own_button'] ? $hidden : '');
}

/**
 * The signed identity of the logged-in user, for the chat script. Logged
 * out: nothing. Another website cannot read this answer (no CORS).
 *
 * @return array{userId?: string, userHash?: string, userRole?: string, userRoleHash?: string}
 */
function raraxuan_chat_identity($user)
{
    $secret = raraxuan_chat_setting('site_secret');

    if (! $user || ! $user->ID || $secret === '' || ! raraxuan_chat_options()['enabled']) {
        return [];
    }

    $identity = [
        'userId' => (string) $user->ID,
        'userHash' => hash_hmac('sha256', (string) $user->ID, $secret),
    ];

    if (apply_filters('raraxuan_is_super_admin', user_can($user, 'manage_options'), $user)) {
        $identity['userRole'] = 'super_admin';
        $identity['userRoleHash'] = hash_hmac('sha256', 'super_admin:'.$user->ID, $secret);
    }

    return $identity;
}

add_action('wp_ajax_raraxuan_chat_identity', function () {
    nocache_headers();
    $identity = raraxuan_chat_identity(wp_get_current_user());
    $identity ? wp_send_json_success($identity) : wp_send_json_error();
});

add_action('wp_ajax_nopriv_raraxuan_chat_identity', function () {
    nocache_headers();
    wp_send_json_error();
});

/*
 * Belt and braces: logged-in pages must never be stored by a page cache or a
 * CDN (Cloudflare respects Cache-Control: private, no-store).
 */
add_action('template_redirect', function () {
    if (! is_user_logged_in() || ! raraxuan_chat_options()['enabled']) {
        return;
    }

    if (! defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }

    nocache_headers();
});
