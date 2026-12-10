<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Drag "Raraxuan Chat" onto any Elementor page: a chat box in that spot,
 * the floating bubble on this page only, or a button that opens the chat
 * (put it with the site's own WhatsApp / phone buttons; in a footer template
 * it is on every page).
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

    /**
     * Never served from Elementor's element cache: rendering is what tells the
     * plugin this page has a chat box or button.
     */
    protected function is_dynamic_content(): bool
    {
        return true;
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
                'button' => __('Button that opens the chat', 'raraxuan-chat'),
            ],
        ]);

        $this->add_control('icon', [
            'label' => __('Icon', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::ICONS,
            'default' => ['value' => 'fas fa-comment-dots', 'library' => 'fa-solid'],
            'condition' => ['mode' => 'button'],
        ]);

        $this->add_control('text', [
            'label' => __('Text', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => '',
            'placeholder' => __('Empty: icon only', 'raraxuan-chat'),
            'condition' => ['mode' => 'button'],
        ]);

        $this->add_control('hide_bubble', [
            'label' => __('Hide the round bubble', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SWITCHER,
            'default' => 'yes',
            'description' => __('This button opens the chat instead.', 'raraxuan-chat'),
            'condition' => ['mode' => 'button'],
        ]);

        $this->add_responsive_control('align', [
            'label' => __('Alignment', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::CHOOSE,
            'options' => [
                'left' => ['title' => __('Left', 'raraxuan-chat'), 'icon' => 'eicon-text-align-left'],
                'center' => ['title' => __('Center', 'raraxuan-chat'), 'icon' => 'eicon-text-align-center'],
                'right' => ['title' => __('Right', 'raraxuan-chat'), 'icon' => 'eicon-text-align-right'],
            ],
            'selectors' => ['{{WRAPPER}} .elementor-widget-container' => 'text-align: {{VALUE}};'],
            'condition' => ['mode' => 'button'],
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

        $this->start_controls_section('button_style', [
            'label' => __('Button', 'raraxuan-chat'),
            'tab' => \Elementor\Controls_Manager::TAB_STYLE,
            'condition' => ['mode' => 'button'],
        ]);

        $this->add_responsive_control('size', [
            'label' => __('Size', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SLIDER,
            'range' => ['px' => ['min' => 24, 'max' => 120]],
            'default' => ['unit' => 'px', 'size' => 50],
            'selectors' => ['{{WRAPPER}} .rxc-button' => 'min-width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};'],
        ]);

        $this->add_responsive_control('icon_size', [
            'label' => __('Icon size', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SLIDER,
            'range' => ['px' => ['min' => 10, 'max' => 64]],
            'default' => ['unit' => 'px', 'size' => 22],
            'selectors' => ['{{WRAPPER}} .rxc-button i' => 'font-size: {{SIZE}}{{UNIT}};', '{{WRAPPER}} .rxc-button svg' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};'],
        ]);

        $this->add_control('color', [
            'label' => __('Icon and text colour', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::COLOR,
            'default' => '#ffffff',
            'selectors' => ['{{WRAPPER}} .rxc-button' => 'color: {{VALUE}};', '{{WRAPPER}} .rxc-button svg' => 'fill: {{VALUE}};'],
        ]);

        $this->add_control('background', [
            'label' => __('Background', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::COLOR,
            'default' => '#0f766e',
            'selectors' => ['{{WRAPPER}} .rxc-button' => 'background-color: {{VALUE}};'],
        ]);

        $this->add_control('background_hover', [
            'label' => __('Background on hover', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::COLOR,
            'selectors' => ['{{WRAPPER}} .rxc-button:hover, {{WRAPPER}} .rxc-button:focus-visible' => 'background-color: {{VALUE}};'],
        ]);

        $this->add_responsive_control('radius', [
            'label' => __('Round corners', 'raraxuan-chat'),
            'type' => \Elementor\Controls_Manager::SLIDER,
            'size_units' => ['px', '%'],
            'range' => ['px' => ['min' => 0, 'max' => 60], '%' => ['min' => 0, 'max' => 50]],
            'default' => ['unit' => '%', 'size' => 50],
            'selectors' => ['{{WRAPPER}} .rxc-button' => 'border-radius: {{SIZE}}{{UNIT}};'],
        ]);

        $this->add_group_control(\Elementor\Group_Control_Box_Shadow::get_type(), [
            'name' => 'shadow',
            'selector' => '{{WRAPPER}} .rxc-button',
        ]);

        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), [
            'name' => 'typography',
            'selector' => '{{WRAPPER}} .rxc-button',
        ]);

        $this->end_controls_section();
    }

    protected function render()
    {
        $settings = $this->get_settings_for_display();
        $mode = in_array($settings['mode'] ?? 'box', ['bubble', 'button'], true) ? $settings['mode'] : 'box';

        if ($mode === 'button') {
            if (! \Elementor\Plugin::$instance->editor->is_edit_mode()) {
                raraxuan_chat_place('button', '', ($settings['hide_bubble'] ?? 'yes') === 'yes');
            }

            $text = trim((string) ($settings['text'] ?? ''));
            echo '<a href="#raraxuan-chat" class="raraxuan-chat-open rxc-button" role="button" aria-label="'.esc_attr($text !== '' ? $text : __('Open the chat', 'raraxuan-chat')).'" style="display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:0 '.($text !== '' ? '16px' : '0').';text-decoration:none;cursor:pointer;transition:background-color .2s">';
            if (! empty($settings['icon']['value'])) {
                \Elementor\Icons_Manager::render_icon($settings['icon'], ['aria-hidden' => 'true']);
            }
            if ($text !== '') {
                echo '<span>'.esc_html($text).'</span>';
            }
            echo '</a>';

            return;
        }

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
