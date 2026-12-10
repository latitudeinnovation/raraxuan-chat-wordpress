<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drag "Raraxuan Chat" onto any Elementor page: a chat box in that spot, or
 * the floating bubble on this page only.
 */
class Raraxuan_Chat_Elementor_Widget extends \Elementor\Widget_Base
{
    public function get_name()
    {
        return 'raraxuan_chat';
    }

    public function get_title()
    {
        return __('Raraxuan Chat', 'raraxuan-chat');
    }

    public function get_icon()
    {
        return 'eicon-comments';
    }

    public function get_categories()
    {
        return ['general'];
    }

    public function get_keywords()
    {
        return ['chat', 'ai', 'raraxuan', 'support', 'bot'];
    }

    protected function register_controls()
    {
        $this->start_controls_section('content', ['label' => __('Chat', 'raraxuan-chat')]);

        $this->add_control('mode', [
            'label' => __('Show as', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => 'box',
            'options' => [
                'box' => __('Chat box here', 'raraxuan-chat'),
                'bubble' => __('Floating bubble on this page', 'raraxuan-chat'),
            ],
        ]);

        $this->add_control('height', [
            'label' => __('Height', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SLIDER,
            'size_units' => ['px', 'vh'],
            'range' => ['px' => ['min' => 300, 'max' => 1200], 'vh' => ['min' => 30, 'max' => 100]],
            'default' => ['unit' => 'px', 'size' => 600],
            'condition' => ['mode' => 'box'],
        ]);

        $this->end_controls_section();
    }

    protected function render()
    {
        $settings = $this->get_settings_for_display();
        $mode = ($settings['mode'] ?? 'box') === 'bubble' ? 'bubble' : 'box';
        $height = isset($settings['height']['size']) ? (int) $settings['height']['size'].($settings['height']['unit'] ?? 'px') : '600px';

        // The editor does not run the chat: show where it will be.
        if (\Elementor\Plugin::$instance->editor->is_edit_mode()) {
            echo '<div style="border:2px dashed #93c5fd;border-radius:8px;padding:16px;text-align:center;color:#1e3a8a;'.($mode === 'box' ? 'height:'.esc_attr($height).';' : '').'display:flex;align-items:center;justify-content:center">'
                .esc_html($mode === 'box' ? __('Raraxuan chat box appears here', 'raraxuan-chat') : __('Raraxuan floating bubble is on for this page', 'raraxuan-chat'))
                .'</div>';

            return;
        }

        echo raraxuan_chat_place($mode, $height); // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped in raraxuan_chat_place()
    }
}
