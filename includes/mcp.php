<?php

if (! defined('ABSPATH')) {
    exit;
}

/*
 * The MCP endpoint Raraxuan calls from its servers: JSON-RPC over HTTP POST at
 * /wp-json/raraxuan/v1/mcp. It checks the Bearer token, signs in the user the
 * chat acts for (X-Raraxuan-End-User, the id the bubble signed) and serves the
 * read-only tools switched on in Settings → Raraxuan Chat.
 */

add_action('rest_api_init', function () {
    register_rest_route('raraxuan/v1', '/mcp', [
        'methods' => 'POST',
        'callback' => 'raraxuan_mcp_handle_logged',
        'permission_callback' => '__return_true', // the Bearer token is checked inside
    ]);
});

/**
 * Answers the call and keeps a short log of it for the settings page, so
 * "Test connection failed" can be told apart from "never reached WordPress".
 * No token, body or answer is stored.
 */
function raraxuan_mcp_handle_logged(WP_REST_Request $request)
{
    $GLOBALS['raraxuan_chat_is_self_test'] = false;
    $response = raraxuan_mcp_handle($request);
    $message = json_decode((string) $request->get_body(), true);
    $data = $response->get_data();

    raraxuan_mcp_log([
        'time' => time(),
        'method' => is_array($message) && isset($message['method']) ? substr((string) $message['method'], 0, 40) : '?',
        'tool' => is_array($message) ? substr((string) ($message['params']['name'] ?? ''), 0, 40) : '',
        'end_user' => trim((string) $request->get_header('x_raraxuan_end_user')) !== '',
        'status' => $response->get_status(),
        'note' => is_array($data) && isset($data['error']) ? substr(is_array($data['error']) ? (string) ($data['error']['message'] ?? '') : (string) $data['error'], 0, 120) : '',
        'self_test' => ! empty($GLOBALS['raraxuan_chat_is_self_test']),
    ]);

    return $response;
}

/**
 * @param  array{time: int, method: string, tool: string, end_user: bool, status: int, note: string, self_test: bool}  $entry
 */
function raraxuan_mcp_log(array $entry)
{
    $log = get_option('raraxuan_chat_calls', []);
    $log = is_array($log) ? $log : [];
    array_unshift($log, $entry);
    update_option('raraxuan_chat_calls', array_slice($log, 0, 10), false);
}

function raraxuan_mcp_error($message, $status)
{
    return new WP_REST_Response(['error' => $message], $status);
}

function raraxuan_mcp_handle(WP_REST_Request $request)
{
    if (! raraxuan_chat_options()['enabled']) {
        return raraxuan_mcp_error('The chat is turned off: WordPress → Raraxuan Chat → 1. Turn on → Save Changes.', 503);
    }

    if (! raraxuan_chat_has_token()) {
        return raraxuan_mcp_error('No token yet: WordPress → Raraxuan Chat → 5. Connect Raraxuan → Generate token.', 503);
    }

    $header = (string) $request->get_header('authorization');
    $given = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';
    $message = json_decode((string) $request->get_body(), true);

    if (! raraxuan_chat_token_matches($given) && ! raraxuan_chat_is_self_test($given, $message, $request)) {
        return raraxuan_mcp_error('Invalid MCP token.', 401);
    }

    if (! is_array($message) || ! isset($message['method'])) {
        return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
    }

    $id = $message['id'] ?? null;
    $method = $message['method'];
    $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

    // Notifications have no id and get no answer.
    if (! array_key_exists('id', $message)) {
        return new WP_REST_Response(null, 202);
    }

    // Discovery needs no user. server/discover (the 2026 handshake) gets
    // "Method not found" below, so the client falls back to initialize.
    $discovery = ['server/discover', 'initialize', 'tools/list', 'ping'];

    // The user Raraxuan acts for: the same id the bubble signed (data-user-id).
    $endUser = trim((string) $request->get_header('x_raraxuan_end_user'));
    $user = null;

    if ($endUser !== '') {
        $user = get_user_by('id', absint($endUser));

        if (! $user) {
            return raraxuan_mcp_error('Unknown user.', 403);
        }

        wp_set_current_user($user->ID);
    } elseif (! in_array($method, $discovery, true)) {
        return raraxuan_mcp_error('Missing end user.', 403);
    }

    $ok = function ($result) use ($id) {
        return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200);
    };
    $fail = function ($code, $text) use ($id) {
        return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $text]], 200);
    };

    switch ($method) {
        case 'initialize':
            return $ok([
                'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '2025-06-18',
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => get_bloginfo('name').' (WordPress)', 'version' => RARAXUAN_CHAT_VERSION],
            ]);

        case 'ping':
            return $ok(new stdClass());

        case 'tools/list':
            $list = [];
            foreach (raraxuan_chat_tools() as $name => $tool) {
                $list[] = [
                    'name' => $name,
                    'description' => $tool['description'],
                    'inputSchema' => $tool['input'],
                    'annotations' => $tool['annotations'],
                ];
            }

            return $ok(['tools' => $list]);

        case 'tools/call':
            $tools = raraxuan_chat_tools();
            $name = (string) ($params['name'] ?? '');

            if (! isset($tools[$name])) {
                return $fail(-32602, 'Unknown tool: '.$name);
            }

            $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

            try {
                $text = call_user_func($tools[$name]['handler'], $user, $arguments);
            } catch (Throwable $e) {
                error_log('Raraxuan tool '.$name.' failed: '.$e->getMessage());

                return $ok(['content' => [['type' => 'text', 'text' => 'Something went wrong. Please try again later.']], 'isError' => true]);
            }

            return $ok(['content' => [['type' => 'text', 'text' => (string) $text]], 'isError' => false]);
    }

    return $fail(-32601, 'Method not found: '.$method);
}

/**
 * The settings page's "Run test": a one-time token, valid 60 seconds, that
 * may only list the tools (never call one, never act for a user).
 */
function raraxuan_chat_is_self_test($given, $message, WP_REST_Request $request)
{
    $hash = get_transient('raraxuan_chat_self_test');

    if (! $hash || $given === '' || ! hash_equals((string) $hash, hash('sha256', $given))) {
        return false;
    }

    delete_transient('raraxuan_chat_self_test');
    $GLOBALS['raraxuan_chat_is_self_test'] = true;

    return is_array($message)
        && ($message['method'] ?? '') === 'tools/list'
        && trim((string) $request->get_header('x_raraxuan_end_user')) === '';
}
