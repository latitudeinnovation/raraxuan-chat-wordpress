<?php

if (! defined('ABSPATH')) {
    exit;
}

/*
 * Updates come from this plugin's GitHub releases (Update URI header, WP 5.8+).
 * A release is a tag "v1.2.0" with the asset raraxuan-chat.zip, built by the
 * repo's release workflow. WordPress shows "update available" like any
 * plugin; with auto-update on (default) it installs it by itself, about
 * twice a day. No account, token or setting is needed on the site.
 */

/**
 * The latest GitHub release, cached 6 hours (1 hour after a failure).
 *
 * @return array{version: string, package: string, url: string, notes: string, published: string}|null
 */
function raraxuan_chat_latest_release($fresh = false)
{
    $cached = get_site_transient('raraxuan_chat_release');

    if (! $fresh && is_array($cached)) {
        return $cached ?: null;
    }

    $release = [];
    $response = wp_remote_get('https://api.github.com/repos/'.RARAXUAN_CHAT_REPO.'/releases/latest', [
        'timeout' => 10,
        'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'raraxuan-chat-wordpress'],
    ]);

    if (! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $version = ltrim((string) ($body['tag_name'] ?? ''), 'vV');
        $package = '';

        foreach ((array) ($body['assets'] ?? []) as $asset) {
            if (($asset['name'] ?? '') === 'raraxuan-chat.zip') {
                $package = (string) $asset['browser_download_url'];
            }
        }

        // Only a download from github.com is accepted.
        if (preg_match('/^\d+\.\d+\.\d+$/', $version) && strpos($package, 'https://github.com/'.RARAXUAN_CHAT_REPO.'/') === 0) {
            $release = [
                'version' => $version,
                'package' => $package,
                'url' => (string) ($body['html_url'] ?? 'https://github.com/'.RARAXUAN_CHAT_REPO),
                'notes' => (string) ($body['body'] ?? ''),
                'published' => (string) ($body['published_at'] ?? ''),
            ];
        }
    }

    set_site_transient('raraxuan_chat_release', $release, $release ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);

    return $release ?: null;
}

add_filter('update_plugins_github.com', function ($update, $pluginData, $pluginFile) {
    if ($pluginFile !== plugin_basename(RARAXUAN_CHAT_FILE)) {
        return $update;
    }

    $release = raraxuan_chat_latest_release();

    if (! $release) {
        return $update;
    }

    return [
        'slug' => 'raraxuan-chat',
        'version' => $release['version'],
        'url' => $release['url'],
        'package' => $release['package'],
        'requires' => '6.0',
        'requires_php' => '7.4',
    ];
}, 10, 3);

// "View details" in Plugins and Updates.
add_filter('plugins_api', function ($result, $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'raraxuan-chat') {
        return $result;
    }

    $release = raraxuan_chat_latest_release();

    return (object) [
        'name' => 'Raraxuan Chat',
        'slug' => 'raraxuan-chat',
        'version' => $release ? $release['version'] : RARAXUAN_CHAT_VERSION,
        'author' => 'Latitude Innovation',
        'homepage' => 'https://github.com/'.RARAXUAN_CHAT_REPO,
        'requires' => '6.0',
        'requires_php' => '7.4',
        'last_updated' => $release ? $release['published'] : '',
        'download_link' => $release ? $release['package'] : '',
        'sections' => [
            'description' => esc_html__('Raraxuan AI chat for any WordPress site. Read only.', 'raraxuan-chat'),
            'changelog' => $release ? wpautop(esc_html($release['notes'])) : '',
        ],
    ];
}, 10, 3);

// Auto-update on by default; the site owner can turn it off in Raraxuan Chat settings.
add_filter('auto_update_plugin', function ($update, $item) {
    if (isset($item->plugin) && $item->plugin === plugin_basename(RARAXUAN_CHAT_FILE)) {
        return (bool) raraxuan_chat_options()['auto_update'];
    }

    return $update;
}, 10, 2);

add_action('admin_post_raraxuan_chat_check_update', function () {
    if (! current_user_can('update_plugins')) {
        wp_die(esc_html__('Not allowed.', 'raraxuan-chat'), 403);
    }

    check_admin_referer('raraxuan_chat_check_update');
    raraxuan_chat_latest_release(true);
    delete_site_transient('update_plugins');
    wp_update_plugins();

    wp_safe_redirect(admin_url('admin.php?page=raraxuan-chat#updates'));
    exit;
});
