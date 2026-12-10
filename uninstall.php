<?php

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('raraxuan_chat');
delete_option('raraxuan_chat_token_hash');
delete_option('raraxuan_chat_calls');
