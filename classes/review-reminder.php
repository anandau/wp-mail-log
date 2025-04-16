<?php

namespace WML\Classes;
/**
 * WordPress Review Reminder
 *
 * A single-class library for WordPress plugins to display review prompts.
 *
 * @version 1.0.0
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Review_Reminder class
 */
class Review_Reminder {
    /**
     * Instance of the class.
     *
     * @var self
     */
    private static $instance = null;
    
    /**
     * Configuration array.
     *
     * @var array
     */
    private $config = [];
    
    /**
     * Option name for storing data.
     *
     * @var string
     */
    private $option_name;
    
    /**
     * Initialize the review reminder.
     *
     * @param array $config Configuration array.
     * @return self
     */
    public static function init($config = []) {
        if (null === self::$instance) {
            self::$instance = new self($config);
        }
        
        return self::$instance;
    }
    
    /**
     * Constructor.
     *
     * @param array $config Configuration array.
     */
    private function __construct($config = []) {

        $this->set_config($config);
        $this->option_name = $this->config['plugin_slug'] . '_review_reminder';
        $this->maybe_init_options();
        $this->register_hooks();

    }

    public function load() {
        
    }
    
    
    /**
     * Set configuration with defaults.
     *
     * @param array $config Configuration array.
     * @return void
     */
    private function set_config($config) {
        $default_config = [
            // Required. Unique identifier for your plugin, typically matches the folder name
            // Used to create the option name in the database
            'plugin_slug'        => '',
            
            // Display name of your plugin shown to users in the review prompt
            // If empty, falls back to plugin_slug
            'plugin_name'        => '',
            
            // Minimum number of days since installation before showing the review prompt
            // This prevents annoying users with requests too early
            'days_before_display' => 7,
            
            // Minimum number of meaningful plugin usages before showing the review prompt
            // Use track_usage() or the 'review_reminder_usage' action to increment this
            'usage_count'        => 5,
            
            // URL where users can leave a review
            // If empty, defaults to the WordPress.org plugin page using plugin_slug
            'review_url'         => '',
            
            // Number of days to wait before showing the prompt again when user clicks "Remind me later"
            'reminder_delay'     => 7,
            
            // How to display the prompt: 'notice' (admin notice) or 'modal' (popup)
            // Notice is less intrusive, modal is more attention-grabbing
            'display_type'       => 'notice',
            
            // URL to the plugin logo to display in the notice (optional)
            // Recommended size: 60px × 60px
            'logo_url'           => '',
            
            // Customizable messages shown to the user
            'messages'           => [
                // Main message asking for a review, supports placeholders:
                // {plugin_name} - Name of your plugin
                // {days_used} - Days since installation
                // {usage_count} - Number of times the plugin has been used
                'notice' => __('Enjoying <b>{plugin_name}</b>? Please consider leaving a review on WordPress.org. It helps a lot!', 'review-reminder'),
                
                // Thank you message shown after user agrees to leave a review
                'thanks' => __('Thank you for your support!', 'review-reminder'),
            ],
            
            // Array of admin screen IDs where the notice should be shown
            // If empty, will show on all admin pages
            // Example: ['toplevel_page_my-plugin', 'my-plugin_page_settings']
            'screen_ids' => [],
        ];
        
        $this->config = wp_parse_args($config, $default_config);
        
        // Validate required fields
        if (empty($this->config['plugin_slug'])) {
            trigger_error(__('Review_Reminder: plugin_slug is required.', 'review-reminder'), E_USER_WARNING);
        }
        
        if (empty($this->config['plugin_name'])) {
            $this->config['plugin_name'] = $this->config['plugin_slug'];
        }
        
        if (empty($this->config['review_url']) && !empty($this->config['plugin_slug'])) {
            $this->config['review_url'] = 'https://wordpress.org/plugins/' . $this->config['plugin_slug'] . '/reviews/#new-post';
        }
    }
    
    /**
     * Initialize options if they don't exist.
     *
     * @return void
     */
    private function maybe_init_options() {
        if (!get_option($this->option_name)) {
            $default_options = [
                'installed_at' => time(),
                'usage_count' => 0,
                'reminder_date' => 0,
                'dismissed' => false,
                'reviewed' => false,
            ];
            update_option($this->option_name, $default_options, false);
        }
    }
    
    /**
     * Register hooks.
     *
     * @return void
     */
    private function register_hooks() {
        
        // Check conditions and show notice if needed
        add_action('current_screen', [$this, 'maybe_show_notice']);
        
        // AJAX handlers
        add_action('wp_ajax_review_reminder_action', [$this, 'handle_reminder_action']);
        
        // This hook must be called manually in your plugin when meaningful usage occurs
        // Example: do_action('review_reminder_usage', $this->config['plugin_slug']);
        add_action('review_reminder_usage', [$this, 'handle_usage_event']);
    }
    
    /**
     * Track plugin usage.
     *
     * This method can be called externally when meaningful plugin actions occur.
     * Example: do_action('my_plugin_usage_event');
     *
     * @return void
     */
    public function track_usage() {
        $options = $this->get_options();
        $options['usage_count']++;
        update_option($this->option_name, $options, false);
    }
    
    /**
     * Get the option value.
     *
     * @return array
     */
    private function get_options() {
        $options = get_option($this->option_name, []);
        
        // Default values
        $defaults = [
            'installed_at' => time(),
            'usage_count' => 0,
            'reminder_date' => 0,
            'dismissed' => false,
            'reviewed' => false,
        ];
        
        return wp_parse_args($options, $defaults);
    }
    
    /**
     * Check conditions and show notice if needed.
     *
     * @return void
     */
    public function maybe_show_notice() {
        if ($this->should_show_notice()) {
            $this->show_notice();
        }
    }
    
    /**
     * Check if the notice should be shown.
     *
     * @return bool
     */
    private function should_show_notice() {
        // Admin page check
        if (!is_admin()) {
            return false;
        }
        
        // Screen ID check
        if (!empty($this->config['screen_ids'])) {
            $screen = get_current_screen();
            
            if (!in_array($screen->id, $this->config['screen_ids'], true)) {
                return false;
            }
        }
        
        // Get options
        $options = $this->get_options();
        
        // Check if already dismissed or reviewed
        if ($options['dismissed'] || $options['reviewed']) {
            return false;
        }
        
        // Check if reminder date is set and not reached
        if ($options['reminder_date'] > 0 && $options['reminder_date'] > time()) {
            return false;
        }
        
        // Check if enough time has passed
        $days_installed = $this->get_days_installed($options['installed_at']);
        $days_condition = $days_installed >= $this->config['days_before_display'];
        
        // Check if usage count threshold is met
        $usage_condition = $options['usage_count'] >= $this->config['usage_count'];
        
        // Final decision based on conditions (both time and usage should be met)
        $show_notice = $days_condition && $usage_condition;
        
        // Allow filtering the condition
        return apply_filters(
            'review_reminder_should_show',
            $show_notice,
            $options,
            $this->config
        );
    }
    
    /**
     * Get the number of days since installation.
     *
     * @param int $installed_at Installation timestamp.
     * @return int
     */
    private function get_days_installed($installed_at) {
        $seconds_diff = time() - $installed_at;
        return floor($seconds_diff / DAY_IN_SECONDS);
    }
    
    /**
     * Get days used.
     *
     * @return int
     */
    private function get_days_used() {
        $options = $this->get_options();
        $installed_at = isset($options['installed_at']) ? $options['installed_at'] : time();
        return floor((time() - $installed_at) / DAY_IN_SECONDS);
    }
    
    /**
     * Get usage count.
     *
     * @return int
     */
    private function get_usage_count() {
        $options = $this->get_options();
        return isset($options['usage_count']) ? $options['usage_count'] : 0;
    }
    
    /**
     * Show the notice.
     *
     * @return void
     */
    private function show_notice() {
        // Add the notice
        if ('notice' === $this->config['display_type']) {
            add_action('admin_notices', [$this, 'render_notice']);
        } else {
            add_action('admin_footer', [$this, 'render_modal']);
        }
        
        // Enqueue assets
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }
    
    /**
     * Enqueue assets.
     *
     * @return void
     */
    public function enqueue_assets() {
        wp_enqueue_style('dashicons');
        
        // Inline CSS
        $css = $this->get_css();
        wp_add_inline_style('dashicons', $css);
        
        // Inline JS
        $js = $this->get_js();
        wp_enqueue_script('jquery');
        wp_add_inline_script('jquery', $js);
        
        // Localize script data
        wp_localize_script(
            'jquery',
            'reviewReminderData',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('review_reminder_nonce'),
                'pluginSlug' => $this->config['plugin_slug'],
            ]
        );
    }
    
    /**
     * Get CSS for the notices.
     *
     * @return string
     */
    private function get_css() {
        return "
        /* Review Reminder CSS */
        .review-reminder-notice {
            position: relative;
            padding: 10px 15px;
            border-left-color: #2271b1;
            display: flex;
            align-items: center;
        }
        
        .review-reminder-notice-logo {
            margin-right: 15px;
            flex-shrink: 0;
        }
        
        .review-reminder-notice-logo img {
            width: 60px;
            height: auto;
            border-radius: 3px;
        }
        
        .review-reminder-notice-content {
            flex-grow: 1;
        }
        
        .review-reminder-notice p {
            margin: 0.5em 0;
        }
        
        .review-reminder-notice .button {
            margin-right: 5px;
        }
        
        /* Modal styling */
        .review-reminder-modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.7);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 99999;
        }
        
        .review-reminder-modal {
            background: #fff;
            border-radius: 5px;
            padding: 30px;
            max-width: 500px;
            width: 100%;
            position: relative;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
            text-align: center;
        }
        
        .review-reminder-modal-logo {
            margin: 0 auto 15px;
            width: 60px;
            height: 60px;
        }
        
        .review-reminder-modal-logo img {
            max-width: 100%;
            height: auto;
            border-radius: 3px;
        }
        
        .review-reminder-modal h2 {
            margin-top: 0;
            margin-bottom: 1em;
            color: #23282d;
            font-size: 1.4em;
        }
        
        .review-reminder-modal p {
            font-size: 14px;
            line-height: 1.5;
            margin-bottom: 20px;
        }
        
        .review-reminder-actions {
            display: flex;
            justify-content: flex-start;
            gap: 10px;
        }
        
        .review-reminder-close {
            position: absolute;
            top: 10px;
            right: 10px;
            cursor: pointer;
            color: #666;
            font-size: 20px;
        }
        
        .review-reminder-close:hover {
            color: #000;
        }
        
        /* For smaller screens */
        @media (max-width: 600px) {
            .review-reminder-modal {
                width: calc(100% - 30px);
                margin: 0 15px;
                padding: 20px;
            }
        
            .review-reminder-actions {
                flex-direction: column;
            }
        
            .review-reminder-actions .button {
                margin-bottom: 10px;
                text-align: center;
            }
        }
        ";
    }
    
    /**
     * Get JavaScript for handling actions.
     *
     * @return string
     */
    private function get_js() {
        return "
        jQuery(document).ready(function($) {
            // Handle notice actions
            $(document).on('click', '.review-reminder-action', function(e) {
                var \$this = $(this);
                var action = \$this.data('action');
                var \$notice = \$this.closest('.review-reminder-notice, .review-reminder-modal-overlay');
                var pluginSlug = \$notice.data('plugin');
        
                // If the action is not 'already_reviewed' and it's a link, prevent default
                if (action !== 'already_reviewed' || !\$this.attr('href') || \$this.attr('href') === '#') {
                    e.preventDefault();
                }
        
                // Send AJAX request
                $.ajax({
                    url: reviewReminderData.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'review_reminder_action',
                        reminder_action: action,
                        plugin_slug: pluginSlug,
                        nonce: reviewReminderData.nonce
                    },
                    success: function(response) {
                        if (response.success) {
                            if (action === 'already_reviewed') {
                                // If the user clicked 'Leave a Review', we'll let the link open
                                // but still remove the notice
                                \$notice.fadeOut(300, function() {
                                    $(this).remove();
                                });
                            } else {
                                // For other actions, just remove the notice
                                \$notice.fadeOut(300, function() {
                                    $(this).remove();
                                });
                            }
                        }
                    }
                });
            });
        
            // Close modal when clicking the close button or outside the modal
            $(document).on('click', '.review-reminder-close, .review-reminder-modal-overlay', function(e) {
                if ($(e.target).is('.review-reminder-modal-overlay') || $(e.target).is('.review-reminder-close')) {
                    $('.review-reminder-modal-overlay').fadeOut(300);
                }
            });
        
            // Stop propagation when clicking inside the modal
            $(document).on('click', '.review-reminder-modal', function(e) {
                e.stopPropagation();
            });
        });
        ";
    }
    
    /**
     * Parse message placeholders.
     *
     * @param string $message Message to parse.
     * @return string
     */
    private function parse_message($message) {
        $placeholders = [
            '{plugin_name}' => $this->config['plugin_name'],
            '{days_used}' => $this->get_days_used(),
            '{usage_count}' => $this->get_usage_count(),
        ];
        
        return str_replace(array_keys($placeholders), array_values($placeholders), $message);
    }
    
    /**
     * Render the notice.
     *
     * @return void
     */
    public function render_notice() {
        $notice_message = $this->parse_message($this->config['messages']['notice']);
        $review_url = esc_url($this->config['review_url']);
        $plugin_name = esc_html($this->config['plugin_name']);
        ?>
        <div class="notice notice-info is-dismissible review-reminder-notice" data-plugin="<?php echo esc_attr($this->config['plugin_slug']); ?>">
            <?php if (!empty($this->config['logo_url'])) : ?>
            <div class="review-reminder-notice-logo">
                <img src="<?php echo esc_url($this->config['logo_url']); ?>" alt="<?php echo esc_attr($plugin_name); ?> logo">
            </div>
            <?php endif; ?>
            
            <div class="review-reminder-notice-content">
                <p><?php echo wp_kses_post($notice_message); ?></p>
                <p>
                    <a href="<?php echo $review_url; ?>" class="button button-primary review-reminder-action" data-action="already_reviewed" target="_blank">
                        <?php esc_html_e('Leave a Review', 'review-reminder'); ?>
                    </a>
                    <a href="#" class="button review-reminder-action" data-action="remind_later">
                        <?php esc_html_e('Remind Me Later', 'review-reminder'); ?>
                    </a>
                    <a href="#" class="button review-reminder-action" data-action="already_reviewed">
                        <?php esc_html_e('Already Done', 'review-reminder'); ?>
                    </a>
                </p>
            </div>
        </div>
        <?php
    }
    
    /**
     * Render the modal.
     *
     * @return void
     */
    public function render_modal() {
        $notice_message = $this->parse_message($this->config['messages']['notice']);
        $review_url = esc_url($this->config['review_url']);
        $plugin_name = esc_html($this->config['plugin_name']);
        ?>
        <div class="review-reminder-modal-overlay" data-plugin="<?php echo esc_attr($this->config['plugin_slug']); ?>">
            <div class="review-reminder-modal">
                <span class="review-reminder-close dashicons dashicons-no-alt"></span>
                
                <?php if (!empty($this->config['logo_url'])) : ?>
                <div class="review-reminder-modal-logo">
                    <img src="<?php echo esc_url($this->config['logo_url']); ?>" alt="<?php echo esc_attr($plugin_name); ?> logo">
                </div>
                <?php endif; ?>
                
                <h2><?php printf(esc_html__('Enjoying %s?', 'review-reminder'), $plugin_name); ?></h2>
                <p><?php echo wp_kses_post($notice_message); ?></p>
                <div class="review-reminder-actions">
                    <a href="<?php echo $review_url; ?>" class="button button-primary review-reminder-action" data-action="already_reviewed" target="_blank">
                        <?php esc_html_e('Leave a Review', 'review-reminder'); ?>
                    </a>
                    <a href="#" class="button review-reminder-action" data-action="remind_later">
                        <?php esc_html_e('Remind Me Later', 'review-reminder'); ?>
                    </a>
                    <a href="#" class="button review-reminder-action" data-action="already_reviewed">
                        <?php esc_html_e('Already Done', 'review-reminder'); ?>
                    </a>
                </div>
            </div>
        </div>
        <?php
    }
    
    /**
     * Handle reminder actions via AJAX.
     *
     * @return void
     */
    public function handle_reminder_action() {
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'review_reminder_nonce')) {
            wp_send_json_error('Invalid nonce');
        }
        
        $action = isset($_POST['reminder_action']) ? sanitize_text_field($_POST['reminder_action']) : '';
        $plugin_slug = isset($_POST['plugin_slug']) ? sanitize_text_field($_POST['plugin_slug']) : $this->config['plugin_slug'];
        
        $options = $this->get_options();
        
        switch ($action) {
            case 'remind_later':
                $options['reminder_date'] = time() + (DAY_IN_SECONDS * $this->config['reminder_delay']);
                update_option($this->option_name, $options, false);
                wp_send_json_success('Reminder set for later');
                break;
                
            case 'already_reviewed':
                $options['reviewed'] = true;
                update_option($this->option_name, $options, false);
                wp_send_json_success('Thank you for your review!');
                break;
                
            case 'dismiss':
                $options['dismissed'] = true;
                update_option($this->option_name, $options, false);
                wp_send_json_success('Notice dismissed');
                break;
                
            default:
                wp_send_json_error('Invalid action');
                break;
        }
    }
    
    /**
     * Handle usage event from external trigger.
     *
     * @param string $plugin_slug The plugin slug that triggered the event.
     * @return void
     */
    public function handle_usage_event($plugin_slug = '') {
        // Only increment usage if this event is for our plugin
        if (empty($plugin_slug) || $plugin_slug === $this->config['plugin_slug']) {
            $this->track_usage();
        }
    }
}