<?php

if (! defined('ABSPATH')) {
    exit;
}

/*
 * The two tools that let the AI read the whole website: list-pages (every
 * published page, post and custom type, with archives such as /shop/) and
 * read-page (the text of one page as a visitor sees it). Both read only what
 * is public: read-page opens the page logged out, list-pages lists only
 * published content without a password, of post types the site shows to
 * visitors.
 */

define('RARAXUAN_PAGE_CHARS', 12000);       // characters of page text per read-page answer
define('RARAXUAN_PAGE_LIST', 100);          // items per list-pages answer
define('RARAXUAN_PAGE_CACHE', 10 * MINUTE_IN_SECONDS);

/**
 * Post types a visitor can open, e.g. post, page, product and the site's own
 * types (Elementor templates, menus and attachments excluded). Change with
 * the raraxuan_public_post_types filter.
 *
 * @return array<string, WP_Post_Type>
 */
function raraxuan_public_post_types()
{
    $types = array_filter(
        get_post_types(['public' => true], 'objects'),
        function ($type) {
            return $type->name !== 'attachment'
                && empty($type->exclude_from_search)
                && is_post_type_viewable($type);
        }
    );

    $names = apply_filters('raraxuan_public_post_types', array_keys($types));

    return array_intersect_key($types, array_flip((array) $names));
}

/**
 * The site's host, with and without www, so links either way count as ours.
 *
 * @return array<int, string>
 */
function raraxuan_site_hosts()
{
    $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $bare = preg_replace('/^www\./', '', $host);

    return array_unique([$host, $bare, 'www.'.$bare]);
}

/**
 * A full URL on this website from what the AI gives: a full link, a path
 * ("/shop/") or a slug ("shop"). Another website, the admin, the login and
 * the API are refused.
 *
 * @return string|WP_Error
 */
function raraxuan_page_url($given)
{
    $given = trim((string) $given);

    if ($given === '' || $given === '/') {
        return home_url('/');
    }

    $parts = wp_parse_url($given);

    if ($parts === false) {
        return new WP_Error('raraxuan_url', 'That is not a link.');
    }

    if (isset($parts['host'])) {
        if (! in_array(strtolower($parts['host']), raraxuan_site_hosts(), true)) {
            return new WP_Error('raraxuan_url', 'Only pages of this website can be read.');
        }

        if (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return new WP_Error('raraxuan_url', 'Only web pages can be read.');
        }
    }

    $path = '/'.ltrim((string) ($parts['path'] ?? ''), '/');

    // A site installed in a folder (example.com/shop-site/): the path may already include it.
    $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($base !== '' && strpos($path.'/', $base.'/') === 0) {
        $path = substr($path, strlen($base));
        $path = $path === '' ? '/' : $path;
    }

    $blocked = '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-content|wp-includes)(/|$)#i';
    if (preg_match($blocked, $path) || strpos($path, '..') !== false) {
        return new WP_Error('raraxuan_url', 'That part of the website is not a page to read.');
    }

    $url = home_url($path);

    if (! empty($parts['query'])) {
        $url .= '?'.$parts['query'];
    }

    return $url;
}

/**
 * read-page: the text of one page of this website, as a visitor sees it.
 */
function raraxuan_tool_read_page($user, array $args)
{
    $url = raraxuan_page_url($args['url'] ?? '');

    if (is_wp_error($url)) {
        return $url->get_error_message().' Use list-pages to see the pages of this website.';
    }

    $page = raraxuan_page_read($url);

    if (is_wp_error($page)) {
        return $page->get_error_message();
    }

    $chunks = raraxuan_page_chunks($page['text'], RARAXUAN_PAGE_CHARS);
    $part = min(count($chunks), max(1, absint($args['part'] ?? 1)));
    $head = 'Page: '.($page['title'] !== '' ? $page['title'] : $url)."\nLink: ".$page['url'];

    if (count($chunks) > 1) {
        $head .= "\nPart ".$part.' of '.count($chunks).($part < count($chunks) ? ' (read-page with part='.($part + 1).' for more)' : '');
    }

    return $head."\n\n".$chunks[$part - 1];
}

/**
 * The page's title and text, cached a few minutes.
 *
 * @return array{url: string, title: string, text: string}|WP_Error
 */
function raraxuan_page_read($url)
{
    $key = 'raraxuan_page_'.md5($url);
    $cached = get_transient($key);

    if (is_array($cached)) {
        return $cached;
    }

    // Content that is not public is never read, however the page renders it.
    $post = raraxuan_page_post($url);
    if ($post && ! raraxuan_post_is_public($post)) {
        return new WP_Error('raraxuan_private', 'That page is not public.');
    }

    $page = raraxuan_page_fetch($url);

    // Some hosts cannot open their own pages (loopback blocked, a login on
    // the whole staging site): build the text inside WordPress instead.
    if (is_wp_error($page)) {
        $built = raraxuan_page_build($url, $post);

        if ($built === null) {
            return $page->get_error_code() === 'raraxuan_not_found'
                ? $page
                : new WP_Error('raraxuan_read', 'That page could not be opened right now ('.$page->get_error_message().').');
        }

        $page = $built;
    }

    if (trim($page['text']) === '') {
        return new WP_Error('raraxuan_empty', 'That page has no text to read.');
    }

    set_transient($key, $page, RARAXUAN_PAGE_CACHE);

    return $page;
}

/**
 * Opens the page logged out (no cookies are sent) and keeps its main text.
 * Redirects are followed only within this website.
 *
 * @return array{url: string, title: string, text: string}|WP_Error
 */
function raraxuan_page_fetch($url)
{
    for ($hop = 0; $hop < 4; $hop++) {
        $response = wp_safe_remote_get($url, [
            'timeout' => 15,
            'redirection' => 0,
            'limit_response_size' => 4 * MB_IN_BYTES,
            'user-agent' => 'RaraxuanChat/'.RARAXUAN_CHAT_VERSION.' (read-page; '.home_url('/').')',
            'headers' => ['Accept' => 'text/html'],
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);

        if ($status >= 300 && $status < 400) {
            $next = raraxuan_page_url(WP_Http::make_absolute_url(wp_remote_retrieve_header($response, 'location'), $url));

            if (is_wp_error($next)) {
                return $next;
            }

            $url = $next;
            continue;
        }

        if ($status === 404 || $status === 410) {
            return new WP_Error('raraxuan_not_found', 'There is no page at '.$url.'. Use list-pages to see the pages of this website.');
        }

        if ($status !== 200) {
            return new WP_Error('raraxuan_http', 'HTTP '.$status);
        }

        $type = (string) wp_remote_retrieve_header($response, 'content-type');

        if ($type !== '' && stripos($type, 'html') === false) {
            return new WP_Error('raraxuan_type', 'not a web page');
        }

        $page = raraxuan_html_text(wp_remote_retrieve_body($response));
        $page['url'] = $url;

        return $page;
    }

    return new WP_Error('raraxuan_http', 'too many redirects');
}

/**
 * The page built inside WordPress when it cannot be opened over HTTP: a post
 * or page with its content (Elementor too) and custom fields, or an archive
 * (e.g. the blog, a product category) as a list of its items.
 *
 * @return array{url: string, title: string, text: string}|null
 */
function raraxuan_page_build($url, $post)
{
    if ($post && raraxuan_post_is_public($post)) {
        $html = '';

        if (did_action('elementor/loaded') && class_exists('\Elementor\Plugin') && get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
            $html = (string) \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($post->ID, false);
        }

        if (trim(wp_strip_all_tags($html)) === '') {
            $GLOBALS['post'] = $post;
            setup_postdata($post);
            $html = (string) apply_filters('the_content', $post->post_content);
            wp_reset_postdata();
        }

        $page = raraxuan_html_text('<body>'.$html.'</body>');
        $fields = raraxuan_post_fields($post);

        return [
            'url' => get_permalink($post),
            'title' => get_the_title($post),
            'text' => trim($page['text']."\n\n".$fields),
        ];
    }

    $archive = raraxuan_page_archive($url);

    if ($archive === null) {
        return null;
    }

    $lines = [];
    foreach ($archive['posts'] as $item) {
        $line = '- '.get_the_title($item).': '.get_permalink($item);
        $fields = raraxuan_post_fields($item, 6);
        $lines[] = $fields !== '' ? $line."\n  ".str_replace("\n", '; ', $fields) : $line;
    }

    return [
        'url' => $url,
        'title' => $archive['title'],
        'text' => $lines ? implode("\n", $lines) : 'Nothing here yet.',
    ];
}

/**
 * An archive at this address: a post type's archive or a category/tag/term.
 *
 * @return array{title: string, posts: array<int, WP_Post>}|null
 */
function raraxuan_page_archive($url)
{
    $path = untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH));
    $same = function ($link) use ($path) {
        return $link && untrailingslashit((string) wp_parse_url($link, PHP_URL_PATH)) === $path;
    };
    $query = ['post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 50, 'no_found_rows' => true, 'ignore_sticky_posts' => true];

    foreach (raraxuan_public_post_types() as $type) {
        if ($type->has_archive && $same(get_post_type_archive_link($type->name))) {
            return ['title' => $type->labels->name, 'posts' => get_posts($query + ['post_type' => $type->name])];
        }
    }

    foreach (get_taxonomies(['public' => true], 'objects') as $taxonomy) {
        $slug = basename($path);
        $term = get_term_by('slug', $slug, $taxonomy->name);

        if ($term && $same(get_term_link($term))) {
            return ['title' => $term->name, 'posts' => get_posts($query + [
                'post_type' => array_intersect((array) $taxonomy->object_type, array_keys(raraxuan_public_post_types())),
                'tax_query' => [['taxonomy' => $taxonomy->name, 'terms' => $term->term_id]],
            ])];
        }
    }

    return null;
}

/**
 * The post at this address, if it is one.
 *
 * @return WP_Post|null
 */
function raraxuan_page_post($url)
{
    $path = untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH));

    if ($path === untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH))) {
        $id = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
    } else {
        $id = url_to_postid($url);
    }

    return $id ? get_post($id) : null;
}

function raraxuan_post_is_public($post)
{
    return $post->post_status === 'publish'
        && $post->post_password === ''
        && isset(raraxuan_public_post_types()[$post->post_type]);
}

/**
 * A post's own fields (ACF and other custom fields a visitor may see, e.g. a
 * price or a size), as "label: value" lines. Hidden fields (starting with _)
 * and long or structured values are left out.
 */
function raraxuan_post_fields($post, $max = 30)
{
    $lines = [];

    if (function_exists('get_field_objects')) {
        foreach ((array) get_field_objects($post->ID) as $field) {
            $value = $field['value'] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                $lines[] = ($field['label'] ?? $field['name']).': '.wp_strip_all_tags((string) $value);
            }
        }
    } else {
        foreach ((array) get_post_meta($post->ID) as $name => $values) {
            $value = $values[0] ?? '';

            if ($name[0] === '_' || ! is_string($value) || trim($value) === '' || is_serialized($value) || strlen($value) > 500) {
                continue;
            }

            $lines[] = ucfirst(str_replace(['_', '-'], ' ', $name)).': '.wp_strip_all_tags($value);
        }
    }

    return implode("\n", array_slice($lines, 0, $max));
}

/**
 * The readable text of an HTML page, header, footer and menus included;
 * scripts and what a visitor never sees taken out, links kept as "text (link)".
 *
 * @return array{title: string, text: string}
 */
function raraxuan_html_text($html)
{
    if (! class_exists('DOMDocument')) {
        return ['title' => '', 'text' => raraxuan_tidy_text(wp_strip_all_tags($html))];
    }

    $document = new DOMDocument();
    $errors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($errors);

    $xpath = new DOMXPath($document);
    $title = trim((string) $xpath->evaluate('string(//title)'));
    $title = trim(html_entity_decode(preg_replace('/\s+/u', ' ', $title), ENT_QUOTES, 'UTF-8'));

    $chrome = [
        '//script', '//style', '//noscript', '//template', '//svg', '//iframe', '//canvas', '//link', '//meta',
        '//raraxuan-chat', '//*[@hidden]', '//*[@id="wpadminbar"]',
        // The site's header, footer, menus and Elementor templates stay: they carry the
        // contact details, opening hours and links. Only what a visitor never sees goes.
        '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]',
        '//*[contains(concat(" ", normalize-space(@class), " "), " skip-link ")]',
        '//*[contains(translate(@style, " ", ""), "display:none")]',
        // Elementor: hidden on desktop, tablet and phone alike, so shown nowhere.
        '//*[contains(concat(" ", normalize-space(@class), " "), " elementor-hidden-desktop ")'
            .' and contains(concat(" ", normalize-space(@class), " "), " elementor-hidden-tablet ")'
            .' and contains(concat(" ", normalize-space(@class), " "), " elementor-hidden-mobile ")]',
    ];

    foreach ($chrome as $query) {
        $nodes = $xpath->query($query);

        if (! $nodes) {
            continue;
        }

        foreach (iterator_to_array($nodes) as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    $body = $xpath->query('//body')->item(0) ?: $document->documentElement;
    $text = $body ? raraxuan_node_text($body) : '';

    return ['title' => $title, 'text' => raraxuan_tidy_text($text)];
}

function raraxuan_node_text(DOMNode $node)
{
    static $blocks = [
        'address', 'article', 'aside', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset', 'figcaption',
        'figure', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'li', 'main', 'ol', 'p', 'pre', 'section',
        'summary', 'table', 'tr', 'ul', 'header', 'footer', 'nav', 'caption',
    ];

    if ($node instanceof DOMText) {
        return preg_replace('/\s+/u', ' ', $node->nodeValue);
    }

    if (! $node instanceof DOMElement && ! $node instanceof DOMDocument) {
        return '';
    }

    $name = $node instanceof DOMElement ? strtolower($node->tagName) : '';

    if ($name === 'br') {
        return "\n";
    }

    if (in_array($name, ['input', 'select', 'textarea', 'option'], true)) {
        return '';
    }

    // Cloudflare's email protection: the page shows the address once its script runs.
    if ($name !== '' && $node->hasAttribute('data-cfemail')) {
        return raraxuan_cf_email($node->getAttribute('data-cfemail'));
    }

    if ($name === 'img') {
        $alt = trim($node->getAttribute('alt'));

        return $alt !== '' ? ' ['.$alt.'] ' : '';
    }

    $inner = '';
    foreach ($node->childNodes as $child) {
        $inner .= raraxuan_node_text($child);
    }

    if ($name === 'a') {
        $label = trim(preg_replace('/\s+/u', ' ', $inner));
        $href = trim($node->getAttribute('href'));

        if (preg_match('#/cdn-cgi/l/email-protection\#([0-9a-f]+)#i', $href, $match)) {
            $href = 'mailto:'.raraxuan_cf_email($match[1]);
        }

        // A very long link (a map route, a tracking link) says nothing the text does not.
        if (strlen($href) > 200) {
            return ' '.$label.' ';
        }

        if ($label !== '' && preg_match('#^(https?:|mailto:|tel:|/[^/])#i', $href) && $href !== $label) {
            return ' '.$label.' ('.raraxuan_link_text($href).') ';
        }

        return $inner;
    }

    if (in_array($name, ['td', 'th'], true)) {
        return $inner.' | ';
    }

    if (in_array($name, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
        return "\n\n".str_repeat('#', (int) substr($name, 1)).' '.trim($inner)."\n";
    }

    if ($name === 'li') {
        return "\n- ".trim($inner)."\n";
    }

    return in_array($name, $blocks, true) ? "\n".$inner."\n" : $inner;
}

/**
 * An address hidden by Cloudflare: hex bytes, the first is the key.
 */
function raraxuan_cf_email($hex)
{
    if (! preg_match('/^(?:[0-9a-f]{2})+$/i', $hex)) {
        return '';
    }

    $key = hexdec(substr($hex, 0, 2));
    $email = '';
    for ($i = 2; $i < strlen($hex); $i += 2) {
        $email .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
    }

    return $email;
}

/**
 * A link as the AI should give it: a full address.
 */
function raraxuan_link_text($href)
{
    if ($href[0] === '/') {
        return home_url($href);
    }

    return html_entity_decode($href, ENT_QUOTES, 'UTF-8');
}

/**
 * One line per piece of text, no runs of blank lines, no line repeated right
 * after itself, and a link line only once (themes print the menu twice, for
 * phone and desktop).
 */
function raraxuan_tidy_text($text)
{
    $out = [];
    $links = [];
    $blank = true;

    foreach (preg_split('/\R/u', html_entity_decode($text, ENT_QUOTES, 'UTF-8')) as $line) {
        $line = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line), " |\t");

        if ($line === '') {
            $blank = true;
            continue;
        }

        if (preg_match('/^- .*\)$/u', $line)) {
            if (isset($links[$line])) {
                continue;
            }
            $links[$line] = true;
        }

        if ($out && end($out) === $line) {
            continue;
        }

        // A blank line between blocks, none inside a list.
        if ($blank && $out && ! ($line[0] === '-' && end($out)[0] === '-')) {
            $out[] = '';
        }

        $out[] = $line;
        $blank = false;
    }

    return implode("\n", $out);
}

/**
 * The text cut into parts of at most $size characters, at a line break.
 *
 * @return array<int, string>
 */
function raraxuan_page_chunks($text, $size)
{
    $chunks = [];

    while (mb_strlen($text) > $size) {
        $cut = mb_strrpos(mb_substr($text, 0, $size), "\n");
        $cut = $cut === false || $cut < $size / 2 ? $size : $cut;
        $chunks[] = rtrim(mb_substr($text, 0, $cut));
        $text = ltrim(mb_substr($text, $cut));
    }

    $chunks[] = $text;

    return $chunks;
}

/**
 * list-pages: what this website has. Without a type: every kind of content
 * with its count and archive link, the categories, and all pages. With a
 * type: its items, 100 at a time.
 */
function raraxuan_tool_list_pages($user, array $args)
{
    $types = raraxuan_public_post_types();
    $type = sanitize_key($args['type'] ?? '');
    $offset = absint($args['offset'] ?? 0);

    if ($type === '') {
        return raraxuan_list_overview($types);
    }

    if (! isset($types[$type])) {
        return 'No content type "'.$type.'" here. Types: '.implode(', ', array_keys($types)).'.';
    }

    $query = new WP_Query([
        'post_type' => $type,
        'post_status' => 'publish',
        'has_password' => false,
        'posts_per_page' => RARAXUAN_PAGE_LIST,
        'offset' => $offset,
        'orderby' => $types[$type]->hierarchical ? ['menu_order' => 'ASC', 'title' => 'ASC'] : 'date',
        'order' => $types[$type]->hierarchical ? 'ASC' : 'DESC',
        'ignore_sticky_posts' => true,
    ]);

    if (! $query->posts) {
        return $offset ? 'No more '.$types[$type]->labels->name.'.' : 'No '.$types[$type]->labels->name.' yet.';
    }

    $lines = [$types[$type]->labels->name.' ('.$query->found_posts.'):'];
    foreach ($query->posts as $post) {
        $lines[] = '- '.get_the_title($post).': '.get_permalink($post);
    }

    $lines = array_merge($lines, raraxuan_list_terms($type));

    if ($offset + count($query->posts) < $query->found_posts) {
        $lines[] = 'More: list-pages with type='.$type.' and offset='.($offset + count($query->posts)).'.';
    }

    return implode("\n", $lines);
}

/**
 * @param  array<string, WP_Post_Type>  $types
 */
function raraxuan_list_overview(array $types)
{
    $lines = [get_bloginfo('name').': '.home_url('/'), '', 'Content on this website:'];

    foreach ($types as $type) {
        $count = (int) (new WP_Query([
            'post_type' => $type->name, 'post_status' => 'publish', 'has_password' => false,
            'posts_per_page' => 1, 'fields' => 'ids',
        ]))->found_posts;

        if ($count === 0) {
            continue;
        }

        $archive = $type->has_archive ? get_post_type_archive_link($type->name) : '';
        $lines[] = '- '.$type->labels->name.' (type='.$type->name.'): '.$count.($archive ? ', all at '.$archive : '');
    }

    if (get_option('show_on_front') === 'posts') {
        $lines[] = '- Blog: '.home_url('/');
    } elseif ((int) get_option('page_for_posts')) {
        $lines[] = '- Blog: '.get_permalink((int) get_option('page_for_posts'));
    }

    if (isset($types['page'])) {
        $pages = get_posts([
            'post_type' => 'page', 'post_status' => 'publish', 'has_password' => false,
            'posts_per_page' => RARAXUAN_PAGE_LIST, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'],
        ]);

        if ($pages) {
            $lines[] = '';
            $lines[] = 'Pages:';
            foreach ($pages as $page) {
                $lines[] = '- '.get_the_title($page).': '.get_permalink($page);
            }
        }
    }

    $lines[] = '';
    $lines[] = 'list-pages with a type lists its items; read-page reads any of these links.';

    return implode("\n", $lines);
}

/**
 * The categories (and other public groupings) of a content type, with links.
 *
 * @return array<int, string>
 */
function raraxuan_list_terms($type)
{
    $lines = [];

    foreach (get_object_taxonomies($type, 'objects') as $taxonomy) {
        if (! $taxonomy->public || ! $taxonomy->publicly_queryable || $taxonomy->name === 'post_format') {
            continue;
        }

        $terms = get_terms(['taxonomy' => $taxonomy->name, 'hide_empty' => true, 'number' => 50]);

        if (is_wp_error($terms) || ! $terms) {
            continue;
        }

        $lines[] = '';
        $lines[] = $taxonomy->labels->name.':';
        foreach ($terms as $term) {
            $link = get_term_link($term);
            $lines[] = '- '.$term->name.' ('.$term->count.')'.(is_wp_error($link) ? '' : ': '.$link);
        }
    }

    return $lines;
}
