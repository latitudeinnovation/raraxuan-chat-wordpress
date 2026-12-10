<?php

if (! defined('ABSPATH')) {
    exit;
}

/*
 * Where the chat appears. One chat per page:
 *  - a chat box placed in the page ([raraxuan_chat] or the Elementor widget,
 *    mode "box") replaces the floating bubble on that page;
 *  - [raraxuan_chat mode="bubble"] / the widget in bubble mode shows the
 *    floating bubble on that page even when it is off site-wide;
 *  - otherwise the floating bubble follows the settings (on/off, hidden paths).
 */

$GLOBALS['raraxuan_chat_placement'] = ['box' => null, 'bubble' => false, 'own_button' => false];

/**
 * The page's chat box, or a marker that turns the bubble on for this page.
 *
 * @param  string  $mode  box | bubble | button (a button on this page opens the chat)
 * @param  string  $height  e.g. 600px, 70vh
 * @param  bool  $hideBubble  button mode: hide the round bubble on this page
 */
function raraxuan_chat_place($mode = 'box', $height = '600px', $hideBubble = false)
{
    $placement = &$GLOBALS['raraxuan_chat_placement'];

    if ($mode === 'button') {
        $placement['bubble'] = true;
        $placement['own_button'] = $placement['own_button'] || $hideBubble;

        return '';
    }

    if ($mode === 'bubble') {
        $placement['bubble'] = true;

        return '';
    }

    if ($placement['box'] !== null) {
        return ''; // one chat per page
    }

    $placement['box'] = 'raraxuan-chat-box';
    $height = preg_match('/^\d{2,4}(px|vh)$/', (string) $height) ? $height : '600px';

    return '<div id="raraxuan-chat-box" class="raraxuan-chat-box" style="height:'.esc_attr($height).';width:100%;"></div>';
}

add_shortcode('raraxuan_chat', function ($attributes) {
    $attributes = shortcode_atts(['mode' => 'box', 'height' => '600px'], $attributes, 'raraxuan_chat');

    return raraxuan_chat_place($attributes['mode'] === 'bubble' ? 'bubble' : 'box', $attributes['height']);
});

/**
 * Whether the floating bubble is hidden on this request's path. A line ending
 * in * hides every path that starts with it ("/shop/*").
 */
function raraxuan_chat_path_hidden($hidePaths, $requestPath)
{
    $path = '/'.trim((string) $requestPath, '/');

    foreach (preg_split('/\R/', (string) $hidePaths) as $line) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        if (substr($line, -1) === '*') {
            $prefix = '/'.trim(substr($line, 0, -1), '/');

            if ($prefix === '/' || $path === $prefix || strpos($path, $prefix.'/') === 0) {
                return true;
            }
        } elseif ($path === '/'.trim($line, '/')) {
            return true;
        }
    }

    return false;
}

/*
 * Elementor: a "Raraxuan Chat" widget, under General, when Elementor is active.
 */
add_action('elementor/widgets/register', function ($widgets) {
    require_once __DIR__.'/elementor-widget.php';
    $widgets->register(new Raraxuan_Chat_Elementor_Widget());
});
