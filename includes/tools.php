<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Every tool the plugin knows, read only. my-account and search-site work on
 * any WordPress site; the shop tools appear when WooCommerce is active. Each
 * has a label for the settings page, a description and input schema for the
 * AI, and a handler that gets the signed-in WP_User and the arguments and
 * returns text.
 *
 * Add your own with the raraxuan_tools filter. A tool without
 * 'readOnlyHint' => true is dropped: this plugin never changes data.
 */
function raraxuan_chat_all_tools()
{
    $tools = [
        'my-account' => [
            'label' => 'My account: the user\'s own name, email and member since',
            'description' => "The signed-in user's own account on this website: name, email, member since.",
            'input' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_my_account',
        ],
        'search-site' => [
            'label' => 'Search the site: public pages and posts (title, short text, link)',
            'description' => 'Search this website\'s public pages, posts and other content by words. Returns title, a short text and the link (read-page gives the whole page). Use for questions the FAQ does not answer, e.g. opening hours, a service, a policy page.',
            'input' => [
                'type' => 'object',
                'properties' => ['search' => ['type' => 'string', 'description' => 'One or two key words, e.g. "delivery" or "opening hours"']],
                'required' => ['search'],
            ],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_search_site',
        ],
        'list-pages' => [
            'label' => 'List pages: every published page, post and product type, with links',
            'description' => 'List what this website has: every kind of content (pages, posts, products, services and the site\'s own types) with counts and links, and all pages. Give a type to list its items and categories. Use it to find the right page, then read-page to read it.',
            'input' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'description' => 'Optional: a content type from the first list, e.g. "post" or "product"'],
                    'offset' => ['type' => 'integer', 'description' => 'Optional: skip this many items (for the next 100)'],
                ],
            ],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_list_pages',
        ],
        'read-page' => [
            'label' => 'Read a page: the text of any public page of the site (Elementor, shop, archives)',
            'description' => 'Read one page of this website as a visitor sees it: its text, prices, contact details and links. Works for every public page, including the shop, category and archive pages. When the user asks about the page they are on, read the page address given with the message. Long pages come in parts.',
            'input' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => 'The link or path of a page on this website, e.g. "/shop/" or "https://example.com/about/"'],
                    'part' => ['type' => 'integer', 'description' => 'Optional: which part of a long page, from 1'],
                ],
                'required' => ['url'],
            ],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_read_page',
        ],
        'search-products' => [
            'label' => 'Search products: price, in stock or not, link',
            'needs' => 'woocommerce',
            'description' => 'Search the shop\'s products by name: price, in stock or out of stock, and the product link.',
            'input' => [
                'type' => 'object',
                'properties' => ['search' => ['type' => 'string', 'description' => 'One or two key words of the product name']],
                'required' => ['search'],
            ],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_search_products',
        ],
        'my-orders' => [
            'label' => 'My orders: the user\'s latest 10 orders',
            'needs' => 'woocommerce',
            'description' => "List the signed-in customer's latest orders: number, status, total, date.",
            'input' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_my_orders',
        ],
        'get-my-order' => [
            'label' => 'One order: status, items, total, payment link if unpaid',
            'needs' => 'woocommerce',
            'description' => "Show one of the signed-in customer's orders: status, items, total, and the payment link when it is not paid.",
            'input' => [
                'type' => 'object',
                'properties' => ['order_number' => ['type' => 'string', 'description' => 'The order number, e.g. 1001']],
                'required' => ['order_number'],
            ],
            'annotations' => ['readOnlyHint' => true],
            'handler' => 'raraxuan_tool_get_my_order',
        ],
    ];

    return array_filter(
        apply_filters('raraxuan_tools', $tools),
        function ($tool) {
            return is_array($tool)
                && (($tool['annotations']['readOnlyHint'] ?? false) === true)
                && is_callable($tool['handler'] ?? null);
        }
    );
}

/**
 * The tools switched on in the settings and usable on this site.
 */
function raraxuan_chat_tools()
{
    $on = (array) raraxuan_chat_options()['tools'];

    return array_filter(
        raraxuan_chat_all_tools(),
        function ($tool, $name) use ($on) {
            return in_array($name, $on, true) && raraxuan_chat_tool_available($tool);
        },
        ARRAY_FILTER_USE_BOTH
    );
}

function raraxuan_chat_tool_available($tool)
{
    return ($tool['needs'] ?? '') !== 'woocommerce' || function_exists('wc_get_orders');
}

function raraxuan_find_own_order($user, $number)
{
    $order = wc_get_order(absint($number));

    // Only the customer's own order. Anyone else's looks the same as "not found".
    if (! $order || (int) $order->get_customer_id() !== (int) $user->ID) {
        return null;
    }

    return $order;
}

function raraxuan_tool_my_orders($user, array $args)
{
    $orders = wc_get_orders(['customer_id' => $user->ID, 'limit' => 10, 'orderby' => 'date', 'order' => 'DESC']);

    if (! $orders) {
        return 'This customer has no orders yet.';
    }

    $lines = [];
    foreach ($orders as $order) {
        $lines[] = sprintf(
            '#%s: %s, %s %s, %s',
            $order->get_order_number(),
            wc_get_order_status_name($order->get_status()),
            $order->get_currency(),
            $order->get_total(),
            $order->get_date_created() ? $order->get_date_created()->date_i18n('j M Y') : '-'
        );
    }

    return implode("\n", $lines);
}

function raraxuan_tool_get_my_order($user, array $args)
{
    $order = raraxuan_find_own_order($user, $args['order_number'] ?? '');

    if (! $order) {
        return 'No order with that number for this customer.';
    }

    $lines = [
        'Order #'.$order->get_order_number().': '.wc_get_order_status_name($order->get_status()),
        'Total: '.$order->get_currency().' '.$order->get_total().($order->is_paid() ? ' (paid)' : ' (not paid: pay at '.$order->get_checkout_payment_url().')'),
        'Items:',
    ];
    foreach ($order->get_items() as $item) {
        $lines[] = '- '.$item->get_name().' x '.$item->get_quantity();
    }

    return implode("\n", $lines);
}

function raraxuan_tool_my_account($user, array $args)
{
    $lines = [
        'Name: '.($user->display_name !== '' ? $user->display_name : $user->user_login),
        'Email: '.$user->user_email,
        'Member since: '.mysql2date('j M Y', $user->user_registered),
    ];

    if (function_exists('wc_get_customer_order_count')) {
        $lines[] = 'Orders: '.wc_get_customer_order_count($user->ID);
    }

    return implode("\n", $lines);
}

function raraxuan_tool_search_site($user, array $args)
{
    $search = sanitize_text_field($args['search'] ?? '');

    if ($search === '') {
        return 'Say what to search for.';
    }

    $query = new WP_Query([
        's' => $search,
        'post_type' => array_keys(raraxuan_public_post_types()),
        'post_status' => 'publish',
        'has_password' => false,
        'posts_per_page' => 5,
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
    ]);

    if (! $query->posts) {
        return 'Nothing on this website matches "'.$search.'". Try one other key word.';
    }

    $lines = [];
    foreach ($query->posts as $post) {
        $text = wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_excerpt !== '' ? $post->post_excerpt : $post->post_content)), 40);

        // Built with custom fields only (e.g. a product card): show those.
        if ($text === '') {
            $text = str_replace("\n", '; ', raraxuan_post_fields($post, 6));
        }
        $lines[] = '- '.get_the_title($post).': '.$text.' '.get_permalink($post);
    }

    return implode("\n", $lines);
}

function raraxuan_tool_search_products($user, array $args)
{
    $search = sanitize_text_field($args['search'] ?? '');

    if ($search === '') {
        return 'Say which product to look for.';
    }

    $query = new WP_Query([
        's' => $search,
        'post_type' => 'product',
        'post_status' => 'publish',
        'has_password' => false,
        'posts_per_page' => 10,
        'no_found_rows' => true,
    ]);

    $lines = [];
    foreach ($query->posts as $post) {
        $product = wc_get_product($post);

        if (! $product || ! $product->is_visible()) {
            continue;
        }

        $lines[] = sprintf(
            '- %s: %s %s, %s, %s',
            $product->get_name(),
            get_woocommerce_currency(),
            $product->get_price(),
            $product->is_in_stock() ? 'in stock' : 'out of stock',
            $product->get_permalink()
        );
    }

    return $lines ? implode("\n", $lines) : 'No product matches "'.$search.'". Try one shorter key word.';
}
