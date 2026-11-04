<?php
use RespectifyScoper\Respectify\RespectifyClientAsync;
use RespectifyScoper\Respectify\Exceptions\RespectifyException;
use RespectifyScoper\Respectify\Exceptions\UnauthorizedException;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path(__FILE__) . '../includes/respectify-utils.php';

// Admin notice while the account's free comments are used up: Respectify has stopped moderating and comments are
// going through under WordPress's own settings. It cannot be dismissed; it goes when the account is active again
// (the next successful evaluation, or a credentials test that finds the account active).
add_action('admin_notices', 'respectify_admin_free_allowance_notice');
function respectify_admin_free_allowance_notice() {
    // Only show to users who can manage options
    if (!current_user_can('manage_options')) {
        return;
    }

    $state = \Respectify\respectify_get_free_allowance_exhausted();
    if (!$state) {
        return;
    }

    $settings_url = admin_url('options-general.php?page=respectify');
    ?>
    <div class="notice notice-warning respectify-free-allowance-notice">
        <p>
            <strong><?php esc_html_e('Respectify has stopped moderating comments.', 'respectify'); ?></strong>
            <?php esc_html_e('This account\'s free comments are all used up. New comments are published or held according to your WordPress Discussion settings, with no Respectify check. Add credit to continue, with the same API key.', 'respectify'); ?>
        </p>
        <?php if ($state['since'] !== '') : ?>
        <p>
            <strong><?php esc_html_e('Since:', 'respectify'); ?></strong>
            <?php echo esc_html($state['since']); ?>
        </p>
        <?php endif; ?>
        <p>
            <a href="<?php echo esc_url($state['upgrade_url']); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Add credit', 'respectify'); ?></a>
            <a href="<?php echo esc_url($settings_url); ?>" class="button"><?php esc_html_e('Check Settings', 'respectify'); ?></a>
        </p>
    </div>
    <?php
}

// Admin notice for API errors
add_action('admin_notices', 'respectify_admin_api_error_notice');
function respectify_admin_api_error_notice() {
    // Only show to users who can manage options
    if (!current_user_can('manage_options')) {
        return;
    }

    $error = \Respectify\respectify_get_api_error();
    if (!$error) {
        return;
    }

    // Check if user dismissed this notice
    if (get_transient('respectify_error_notice_dismissed')) {
        return;
    }

    $settings_url = admin_url('options-general.php?page=respectify');
    $dismiss_url = wp_nonce_url(add_query_arg('respectify_dismiss_notice', '1'), 'respectify_dismiss_notice');

    ?>
    <div class="notice notice-error">
        <p>
            <strong><?php esc_html_e('Respectify:', 'respectify'); ?></strong>
            <?php esc_html_e('Some visitors may be unable to post comments due to an API error.', 'respectify'); ?>
        </p>
        <p>
            <strong><?php esc_html_e('Error:', 'respectify'); ?></strong>
            <?php echo esc_html($error['message']); ?>
        </p>
        <p>
            <strong><?php esc_html_e('When:', 'respectify'); ?></strong>
            <?php echo esc_html($error['formatted_time']); ?>
        </p>
        <p>
            <?php esc_html_e('Comments that couldn\'t be processed are being held for manual moderation.', 'respectify'); ?>
        </p>
        <p>
            <a href="<?php echo esc_url($settings_url); ?>" class="button button-primary"><?php esc_html_e('Check Settings', 'respectify'); ?></a>
            <a href="<?php echo esc_url($dismiss_url); ?>" class="button"><?php esc_html_e('Dismiss for 24 hours', 'respectify'); ?></a>
        </p>
    </div>
    <?php
}

// Handle dismissing the admin notice
add_action('admin_init', 'respectify_handle_notice_dismissal');
function respectify_handle_notice_dismissal() {
    if (isset($_GET['respectify_dismiss_notice']) && wp_verify_nonce($_GET['_wpnonce'], 'respectify_dismiss_notice')) {
        set_transient('respectify_error_notice_dismissed', true, DAY_IN_SECONDS);
        // Redirect to remove the query args
        wp_redirect(remove_query_arg(['respectify_dismiss_notice', '_wpnonce']));
        exit;
    }
}

// Admin notice for incompatible WordPress settings and Jetpack
add_action('admin_notices', 'respectify_compatibility_notices');
function respectify_compatibility_notices() {
    // Only show to users who can manage options
    if (!current_user_can('manage_options')) {
        return;
    }

    // Only show on Respectify settings page or plugins page
    $screen = get_current_screen();
    if (!$screen || !in_array($screen->id, array('settings_page_respectify', 'plugins'))) {
        return;
    }

    $issues = array();

    // Check Discussion settings
    $comment_moderation = get_option('comment_moderation');
    $comment_whitelist = get_option('comment_whitelist');

    if ($comment_moderation) {
        $issues['comment_moderation'] = array(
            'message' => __('WordPress is set to hold <strong>all comments</strong> for manual approval. This means comments approved by Respectify will still require manual moderation.', 'respectify'),
            'button_text' => __('Disable manual approval', 'respectify'),
            'setting' => 'comment_moderation',
        );
    }

    if ($comment_whitelist) {
        $issues['comment_whitelist'] = array(
            'message' => __('WordPress requires commenters to have a <strong>previously approved comment</strong> before auto-approval. First-time commenters will be held for moderation even if Respectify approves them.', 'respectify'),
            'button_text' => __('Allow first-time commenters', 'respectify'),
            'setting' => 'comment_whitelist',
        );
    }

    // Check for Jetpack Comments
    if (class_exists('Jetpack') && Jetpack::is_module_active('comments')) {
        $issues['jetpack_comments'] = array(
            'message' => __('<strong>Jetpack Comments is active.</strong> Respectify cannot moderate comments submitted through Jetpack\'s comment system because it bypasses WordPress hooks. Please disable Jetpack Comments to use Respectify.', 'respectify'),
            'button_text' => __('Disable Jetpack Comments', 'respectify'),
            'setting' => 'jetpack_comments',
        );
    }

    if (empty($issues)) {
        return;
    }

    $nonce = wp_create_nonce('respectify_fix_compatibility');

    ?>
    <div class="notice notice-warning respectify-compatibility-notice">
        <p><strong><?php esc_html_e('Respectify Compatibility Notice', 'respectify'); ?></strong></p>
        <?php foreach ($issues as $key => $issue) : ?>
            <div class="respectify-compatibility-issue" data-issue="<?php echo esc_attr($key); ?>">
                <p><?php echo wp_kses($issue['message'], array('strong' => array())); ?></p>
                <p>
                    <button type="button" class="button respectify-fix-button"
                            data-setting="<?php echo esc_attr($issue['setting']); ?>"
                            data-nonce="<?php echo esc_attr($nonce); ?>">
                        <?php echo esc_html($issue['button_text']); ?>
                    </button>
                    <span class="respectify-fix-status"></span>
                </p>
            </div>
        <?php endforeach; ?>
    </div>
    <style>
        .respectify-compatibility-notice .respectify-compatibility-issue {
            margin-bottom: 15px;
            padding-bottom: 15px;
            border-bottom: 1px solid #ddd;
        }
        .respectify-compatibility-notice .respectify-compatibility-issue:last-child {
            margin-bottom: 0;
            padding-bottom: 0;
            border-bottom: none;
        }
        .respectify-fix-status {
            margin-left: 10px;
            font-style: italic;
        }
        .respectify-fix-status.success {
            color: #46b450;
        }
        .respectify-fix-status.error {
            color: #dc3232;
        }
    </style>
    <?php
}

// AJAX handler for fixing compatibility settings
add_action('wp_ajax_respectify_fix_compatibility', 'respectify_ajax_fix_compatibility');
function respectify_ajax_fix_compatibility() {
    check_ajax_referer('respectify_fix_compatibility', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('Permission denied.', 'respectify')));
    }

    $setting = isset($_POST['setting']) ? sanitize_text_field($_POST['setting']) : '';

    switch ($setting) {
        case 'comment_moderation':
            update_option('comment_moderation', 0);
            wp_send_json_success(array('message' => __('Manual approval disabled. Comments approved by Respectify will now be published automatically.', 'respectify')));
            break;

        case 'comment_whitelist':
            update_option('comment_whitelist', 0);
            wp_send_json_success(array('message' => __('First-time commenters can now be auto-approved by Respectify.', 'respectify')));
            break;

        case 'jetpack_comments':
            if (class_exists('Jetpack')) {
                Jetpack::deactivate_module('comments');
                wp_send_json_success(array('message' => __('Jetpack Comments disabled. WordPress native comments are now active and Respectify can moderate them.', 'respectify')));
            } else {
                wp_send_json_error(array('message' => __('Jetpack not found.', 'respectify')));
            }
            break;

        default:
            wp_send_json_error(array('message' => __('Unknown setting.', 'respectify')));
    }
}

// Add settings page to the admin menu
add_action('admin_menu', 'respectify_add_settings_page');
function respectify_add_settings_page() {
    add_options_page(
        esc_html__('Respectify Settings', 'respectify'),
        esc_html__('Respectify', 'respectify'),
        'manage_options',
        'respectify',
        'respectify_render_settings_page'
    );
}

// Register settings, sections, and fields
add_action('admin_init', 'respectify_register_settings');
function respectify_register_settings() {
    // Register settings
    register_setting('respectify_options_group', \Respectify\OPTION_EMAIL);
    register_setting('respectify_options_group', \Respectify\OPTION_API_KEY_ENCRYPTED);
    register_setting('respectify_options_group', \Respectify\OPTION_RELEVANCE_SETTINGS, array(
        'type' => 'array',
        'sanitize_callback' => 'respectify_sanitize_relevance_settings',
        'default' => \Respectify\RELEVANCE_DEFAULT_SETTINGS,
    ));
    register_setting('respectify_options_group', \Respectify\OPTION_BANNED_TOPICS, array(
        'type' => 'string',
        'sanitize_callback' => 'respectify_sanitize_banned_topics',
        'default' => '',
    ));
    register_setting('respectify_options_group', \Respectify\OPTION_SPAM_HANDLING);
    register_setting('respectify_options_group', \Respectify\OPTION_ASSESSMENT_SETTINGS, array(
        'type' => 'array',
        'sanitize_callback' => 'respectify_sanitize_assessment_settings',
        'default' => \Respectify\ASSESSMENT_DEFAULT_SETTINGS,
    ));
    register_setting('respectify_options_group', \Respectify\OPTION_DOGWHISTLE_SETTINGS, 'respectify_sanitize_dogwhistle_settings');
    register_setting('respectify_options_group', \Respectify\OPTION_SENSITIVE_TOPICS, 'respectify_sanitize_sensitive_topics');
    register_setting('respectify_options_group', \Respectify\OPTION_DOGWHISTLE_EXAMPLES, 'respectify_sanitize_dogwhistle_examples');
    register_setting('respectify_options_group', \Respectify\OPTION_BASE_URL, 'respectify_sanitize_base_url');
    register_setting('respectify_options_group', \Respectify\OPTION_API_VERSION, 'sanitize_text_field');
    register_setting('respectify_options_group', \Respectify\OPTION_TOLERANCES, array(
        'type' => 'array',
        'sanitize_callback' => 'respectify_sanitize_tolerances',
        'default' => \Respectify\respectify_default_comment_health_settings(),
    ));

    // Add settings sections
    add_settings_section(
        'respectify_settings_section',
        esc_html__('API Credentials', 'respectify'),
        null,
        'respectify'
    );

    add_settings_section(
        'respectify_behavior_settings_section',
        esc_html__('Comment Handling', 'respectify'),
        'respectify_behavior_section_callback',
        'respectify'
    );

    add_settings_section(
        'respectify_advanced_settings_section',
        esc_html__('Rarely Used Settings', 'respectify'),
        'respectify_advanced_section_callback',
        'respectify'
    );

    // Add settings fields
    add_settings_field(
        \Respectify\OPTION_EMAIL,
        esc_html__('Email', 'respectify'),
        'respectify_email_callback',
        'respectify',
        'respectify_settings_section'
    );

    add_settings_field(
        'respectify_api_key',
        esc_html__('API Key', 'respectify'),
        'respectify_api_key_callback',
        'respectify',
        'respectify_settings_section'
    );

    // Add assessment checkboxes in their own rows
    add_settings_field(
        'respectify_assess_health',
        '',
        'respectify_assess_health_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    // Directly under the Assess Comment Health checkbox. The admin CSS styles some rows by position, so this
    // takes the place of the earlier Healthy Comments row and moves none of the others.
    add_settings_field(
        \Respectify\OPTION_TOLERANCES,
        esc_html__('Comment Health', 'respectify'),
        'respectify_comment_health_settings_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        'respectify_check_relevance',
        '',
        'respectify_check_relevance_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_RELEVANCE_SETTINGS,
        esc_html__('Off Topic Comments', 'respectify'),
        'respectify_relevance_settings_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_BANNED_TOPICS,
        esc_html__('Undesired Topics', 'respectify'),
        'respectify_banned_topics_settings_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        'respectify_check_dogwhistle',
        '',
        'respectify_check_dogwhistle_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_DOGWHISTLE_SETTINGS,
        esc_html__('Dogwhistle Settings', 'respectify'),
        'respectify_dogwhistle_settings_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        'respectify_check_spam',
        '',
        'respectify_check_spam_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_SPAM_HANDLING,
        esc_html__('How to Handle Spam', 'respectify'),
        'respectify_spam_handling_callback',
        'respectify',
        'respectify_behavior_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_BASE_URL,
        esc_html__('Base URL', 'respectify'),
        'respectify_base_url_callback',
        'respectify',
        'respectify_advanced_settings_section'
    );

    add_settings_field(
        \Respectify\OPTION_API_VERSION,
        esc_html__('API Version', 'respectify'),
        'respectify_api_version_callback',
        'respectify',
        'respectify_advanced_settings_section'
    );
}

// Helper function to create checkbox titles
function respectify_get_checkbox_title($setting, $title) {
    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);
    return sprintf(
        '<label><input type="checkbox" name="respectify_assessment_settings[%s]" value="1" %s /> %s</label>',
        esc_attr($setting),
        checked($assessment_settings[$setting], true, false),
        esc_html__($title, 'respectify')
    );
}

// Custom sanitization function for base URL
// This uses normal sanitisation, but ensures that either http:// or https:// is added to the URL
// Local intranet sites may not have SSL, so we need to allow http://. Handle that by warning
// in the rendered settings page
function respectify_sanitize_base_url($url) {
    $url = trim($url);
    if (!empty($url) && !preg_match('/^https?:\/\//', $url)) { // http and https
        $url = 'https://' . $url;
    }
    return sanitize_text_field($url);
}

// Callback to render behavior section
function respectify_behavior_section_callback() {
    echo '<p class="description description-match-font-size respectify-section-description">' . esc_html__('Configure how Respectify handles comments, especially the criteria for requesting a comment be revised before being posted.', 'respectify') . '</p>';
}

// Callback to render spam handling field
function respectify_spam_handling_callback() {
    $options = get_option(\Respectify\OPTION_SPAM_HANDLING, \Respectify\ACTION_DELETE);
    ?>
    <select name="respectify_spam_handling" id="respectify_spam_handling">
        <option value="<?php echo \Respectify\ACTION_DELETE; ?>" <?php selected($options, \Respectify\ACTION_DELETE); ?>><?php esc_html_e('Delete', 'respectify'); ?></option>
        <option value="<?php echo \Respectify\ACTION_REVISE; ?>" <?php selected($options, \Respectify\ACTION_REVISE); ?>><?php esc_html_e('Give Opportunity to Revise', 'respectify'); ?></option>
    </select>
    <p class="description"><?php esc_html_e('By default spam is deleted, but you can treat them as normal comments and send them back for revision. Comments that only might be spam are always sent back to the commenter with a suggestion, never deleted.', 'respectify'); ?></p>
    <?php
}

// Callback to render email input
function respectify_email_callback() {
    $email = get_option(\Respectify\OPTION_EMAIL, '');
    echo '<input type="email" name="respectify_email" value="' . esc_attr($email) . '" class="regular-text" required />';
    echo '<p class="description">' . esc_html__('Enter the email associated with your Respectify account.', 'respectify') . '</p>';
}

// Callback to render API key input
//
// The saved key is never written into the page, not even into the password field's value, where it would be
// readable in the page source, by browser extensions and in page caches. The field is always rendered empty;
// a saved key is shown only as a note that one exists. Saving with the field blank keeps the saved key (see
// respectify_encrypt_api_key()), so the field is required only until a key has been saved.
function respectify_api_key_callback() {
    // Only whether a key is saved matters here; the key itself is not decrypted
    $has_saved_api_key = !empty(get_option(\Respectify\OPTION_API_KEY_ENCRYPTED, ''));
    $placeholder = $has_saved_api_key
        ? __('Saved — leave blank to keep the current key', 'respectify')
        : __('Enter your API key', 'respectify');
    ?>
    <div class="respectify-credentials-wrapper">
        <div class="respectify-credentials-left">
            <input type="password" name="respectify_api_key" value="" placeholder="<?php echo esc_attr($placeholder); ?>" class="regular-text" autocomplete="new-password" data-respectify-key-saved="<?php echo $has_saved_api_key ? '1' : '0'; ?>"<?php echo $has_saved_api_key ? '' : ' required'; ?> />
            <?php if ($has_saved_api_key) : ?>
                <p class="description"><?php esc_html_e('An API key is saved for this WordPress site. For security it is not shown; leave the field blank to keep it, or enter a new key to replace it.', 'respectify'); ?></p>
            <?php else : ?>
                <p class="description"><?php esc_html_e('Enter the Respectify API key you wish to use for this WordPress site.', 'respectify'); ?></p>
            <?php endif; ?>

            <div class="respectify-test-container">
                <button type="button" id="respectify-test-button" class="button"><?php esc_html_e('Test', 'respectify'); ?></button>
                <span id="respectify-test-result"></span>
            </div>
            <p><?php esc_html_e('Click "Test" to verify the email and API key are working correctly.', 'respectify'); ?></p>
        </div>
        <div class="respectify-credentials-right">
            <div id="respectify-subscription-status" class="respectify-subscription-status" style="display: none;">
                <h4><?php esc_html_e('Account Status', 'respectify'); ?></h4>
                <p id="respectify-plan-name"></p>
                <p class="description"><?php esc_html_e('Every Respectify feature is available; usage is billed against your credit balance.', 'respectify'); ?></p>
            </div>
        </div>
    </div>
    <?php
}

// Callback to render advanced section
function respectify_advanced_section_callback() {
    echo '<button type="button" class="respectify-accordion" id="respectify-advanced-settings-button">' . esc_html__('Display rarely used settings', 'respectify') . '</button>';
    echo '<div class="respectify-panel">';
    echo '<p class="description">' . esc_html__('Configure a custom Respectify server.', 'respectify') . '</p>';
}

// Callback to render base URL input
function respectify_base_url_callback() {
    $base_url = get_option(\Respectify\OPTION_BASE_URL, '');
    echo '<input type="text" name="respectify_base_url" value="' . esc_attr($base_url) . '" class="regular-text" />';
    echo '<p class="description">' . esc_html__('Enter the server URL for the Respectify API. An example is "app.respectify.org". You can include a port, eg, "localhost:8081". Leave blank for the normal Respectify service.', 'respectify') . '</p>';
}

// Callback to render API version input
function respectify_api_version_callback() {
    $api_version = get_option(\Respectify\OPTION_API_VERSION, '');
    echo '<input type="text" name="respectify_api_version" value="' . esc_attr($api_version) . '" class="regular-text" />';
    echo '<p class="description">' . esc_html__('Enter the API version for the Respectify API. An example is "1.0". Leave blank for the normal Respectify service.', 'respectify') . '</p>';
}

// Clear API error when email is updated
add_filter('pre_update_option_respectify_email', 'respectify_clear_error_on_email_update', 10, 2);
function respectify_clear_error_on_email_update($new_value, $old_value) {
    if ($new_value !== $old_value) {
        // Clear any stored API error when credentials are updated
        \Respectify\respectify_clear_api_error();
        delete_transient('respectify_error_notice_dismissed');
    }
    return $new_value;
}

// Encrypt API key before saving
add_filter('pre_update_option_respectify_api_key_encrypted', 'respectify_encrypt_api_key', 10, 2);
function respectify_encrypt_api_key($new_value, $old_value) {
    respectify_verify_nonce(); // wp_die-is if not valid

    if (!empty($_POST['respectify_api_key'])) {
        $api_key = sanitize_text_field(wp_unslash($_POST['respectify_api_key']));

        // Clear any stored API error when credentials are updated
        // (user is actively fixing the issue by saving new settings)
        \Respectify\respectify_clear_api_error();
        delete_transient('respectify_error_notice_dismissed');

        return \Respectify\respectify_encrypt($api_key);
    }
    return $old_value;
}

// Verify nonce before saving settings
add_action('admin_post_update', 'respectify_verify_nonce');
function respectify_verify_nonce() {
    // Check if the nonce is set
    if (isset($_POST['respectify_settings_nonce'])) {
        // Sanitize the nonce value
        $nonce = sanitize_text_field(wp_unslash($_POST['respectify_settings_nonce']));

        // Verify the nonce
        if (!wp_verify_nonce($nonce, 'respectify_save_settings')) {
            wp_die(
                esc_html__('Invalid nonce specified', 'respectify'),
                esc_html__('Error', 'respectify'),
                array(
                    'response'  => 403,
                    'back_link' => true,
                )
            );
        }
    } else {
        wp_die(
            esc_html__('No nonce specified', 'respectify'),
            esc_html__('Error', 'respectify'),
            array(
                'response'  => 403,
                'back_link' => true,
            )
        );
    }
}

// Render the settings page
function respectify_render_settings_page() {
    ?>
    <style>
        .respectify-indented th {
            padding-left: 2em !important;
        }
        .respectify-indented td {
            padding-left: 0 !important;
        }
    </style>
    <div class="wrap">
        <?php // Hidden h1 for WordPress to target with notices - keeps notices out of our header ?>
        <h1 class="wp-heading-inline" style="display: none;"></h1>

        <div class="respectify-header">
            <img src="<?php echo esc_url(plugins_url('images/respectify.svg', dirname(__FILE__))); ?>" alt="<?php esc_attr_e('Respectify Logo', 'respectify'); ?>" class="respectify-logo">
            <span class="respectify-title"><?php esc_html_e('Respectify Settings', 'respectify'); ?></span>
        </div>

        <form method="post" action="options.php">
            <?php
            settings_fields('respectify_options_group');
            wp_nonce_field('respectify_save_settings', 'respectify_settings_nonce');
            
            do_settings_sections('respectify');
            echo '</div>'; // end of the advanced settings div
            submit_button();
            ?>
        </form>
        <div id="respectify-test-result"></div>
    </div>
    <?php
}

// Enqueue admin scripts and styles
add_action('admin_enqueue_scripts', 'respectify_enqueue_admin_scripts');
function respectify_enqueue_admin_scripts($hook_suffix) {
    // Load on settings page and plugins page (for compatibility notices)
    if (!in_array($hook_suffix, array('settings_page_respectify', 'plugins.php'))) {
        return;
    }
    wp_enqueue_script('respectify-admin-js', plugin_dir_url(__FILE__) . '../js/respectify-admin.js', array('jquery'), '1.0.0', true);

    // Add localization data
    // Note: Use __() not esc_html__() because JS uses .text() which handles escaping
    wp_localize_script('respectify-admin-js', 'respectify_admin_i18n', array(
        'testing' => __('Testing...', 'respectify'),
        'success_no_message' => '✅ ' . __('Success, but no message provided. Try using Respectify but if you get errors, contact Support.', 'respectify'),
        'error_prefix' => '❌ ' . __('An error occurred: ', 'respectify'),
        'fixing' => __('Applying fix...', 'respectify'),
        'add_credit' => __('Add credit', 'respectify'),
        /* translators: 1: comments used, 2: the free plan's comment limit */
        'free_plan_usage' => __('Free plan: %1$s of %2$s comments used.', 'respectify'),
        /* translators: 1: the free plan's comment limit */
        'free_plan_exhausted' => __('Free plan used up: all %1$s comments used. Respectify has stopped moderating.', 'respectify'),
    ));

    wp_localize_script('respectify-admin-js', 'respectify_ajax_object', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('respectify_test_nonce'),
    ));
}

/**
 * The API key, server and API version the credentials test should use.
 *
 * A key typed into the settings field is tested before it is saved, against the server and API version the
 * request names (falling back to the saved ones), since the admin supplied that key. With the field blank -
 * the normal case once a key is saved, as the settings page never contains the saved key - the saved key is
 * tested, and then only against the saved server and API version: any posted server is ignored, so the
 * stored key can never be sent anywhere other than the server already configured.
 *
 * The caller must have checked the AJAX nonce and the manage_options capability.
 *
 * @return array{api_key: string, base_url: string, api_version: string} Empty api_key when none is entered or saved.
 */
function respectify_test_credentials_connection(): array {
    // The nonce is verified by the caller, respectify_test_credentials()
    $entered_api_key = respectify_posted_text_field('api_key');
    $saved_base_url = (string) get_option(\Respectify\OPTION_BASE_URL, '');
    $saved_api_version = (string) get_option(\Respectify\OPTION_API_VERSION, '');

    if ($entered_api_key !== null && $entered_api_key !== '') {
        return array(
            'api_key' => $entered_api_key,
            'base_url' => respectify_posted_text_field('base_url') ?? $saved_base_url,
            'api_version' => respectify_posted_text_field('api_version') ?? $saved_api_version,
        );
    }

    $saved_api_key = \Respectify\respectify_get_decrypted_api_key();
    return array(
        'api_key' => is_string($saved_api_key) ? $saved_api_key : '',
        'base_url' => $saved_base_url,
        'api_version' => $saved_api_version,
    );
}


/**
 * A posted text field, sanitised, or null when it was not posted as a string.
 *
 * The caller must have verified the request's nonce.
 */
function respectify_posted_text_field(string $field_name): ?string {
    if (!isset($_POST[$field_name]) || !is_string($_POST[$field_name])) {
        return null;
    }
    return sanitize_text_field(wp_unslash($_POST[$field_name]));
}

// Handle AJAX request for testing credentials
add_action('wp_ajax_respectify_test_credentials', 'respectify_test_credentials');
function respectify_test_credentials() {
    check_ajax_referer('respectify_test_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => '❌ ' . __('Unauthorized. Please check your permissions and try again.', 'respectify')));
    }

    $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : get_option(\Respectify\OPTION_EMAIL, '');
    $connection = respectify_test_credentials_connection();
    $api_key = $connection['api_key'];
    $base_url = $connection['base_url'];
    $api_version = $connection['api_version'];

    if (!class_exists('RespectifyScoper\Respectify\RespectifyClientAsync')) {
        wp_send_json_error(array('message' => __('Class not found.', 'respectify')));
    }
    $which_client = \Respectify\get_friendly_message_which_client($base_url, $api_version);
    \Respectify\respectify_log('Testing credentials (email ' . (empty($email) ? 'missing' : 'provided') . ') - ' . $which_client);
    
    // Choose the test client creation method based on advanced settings values
    $client = \Respectify\respectify_create_test_client($email, $api_key, $base_url, $api_version);
    
    $promise = $client->checkUserCredentials();

    $promise->then(
        function ($userCheckResponse) use ($base_url, $api_version) {
            // UserCheckResponse has: active, status, expires, planName, error. (planName carries
            // the credit balance, e.g. "Credit Balance: $12.34"; allowedEndpoints is unused now.)
            $which_client = \Respectify\get_friendly_message_which_client($base_url, $api_version);
            \Respectify\respectify_log('Base url ' . $base_url . ' and API version ' . (!empty($api_version) ? $api_version : 'default') . ' give: which client ' . $which_client);
            // Note: Use __() not esc_html__() because JS uses .text() which handles escaping
            if (!empty($which_client)) {
                $which_client = ' (' . $which_client . ')';
            }

            // Prepare account status data for JS. Respectify is credit-based: there is no
            // per-feature plan gating, so allowed_endpoints is no longer sent or used. A free-plan
            // account has status free_plan (so many of its comments used) or free_plan_exhausted.
            $status = is_string($userCheckResponse->status) ? $userCheckResponse->status : '';
            $is_free_plan = $status === 'free_plan' || $status === 'free_plan_exhausted';
            $upgrade_url = \Respectify\respectify_safe_upgrade_url(null);
            $subscription_data = array(
                'active' => $userCheckResponse->active,
                'status' => $status,
                'plan_name' => $userCheckResponse->planName,
                'free_plan' => $is_free_plan ? \Respectify\respectify_parse_free_plan_usage($userCheckResponse->planName) : null,
                'upgrade_url' => $is_free_plan ? $upgrade_url : null,
            );

            // "active" means the account has usable credit (a positive balance, or free comments left).
            $has_credit = $subscription_data['active'] && !empty($subscription_data['plan_name']);

            // The persistent "moderation has stopped" notice follows what the account says now
            if ($userCheckResponse->active) {
                \Respectify\respectify_clear_free_allowance_exhausted();
            } elseif ($status === 'free_plan_exhausted') {
                \Respectify\respectify_record_free_allowance_exhausted($upgrade_url);
            }

            if ($status === 'free_plan_exhausted') {
                $message = '⚠️ ' . sprintf(
                    /* translators: %s: URL to billing page */
                    __('Authorization successful, but this account\'s free comments are all used up, so Respectify has stopped moderating. <a href="%s" target="_blank" rel="noopener noreferrer">Add credit</a> to continue with the same API key.<br>Click Save Changes to save this email and API key.', 'respectify'),
                    esc_url($upgrade_url)
                );
            } elseif ($has_credit) {
                $message = '✅ ' . __('Authorization successful - click Save Changes, and then you\'re good to go!', 'respectify') . $which_client;
            } else {
                // Auth works but the account has no credit - prompt to add funds.
                $billing_url = 'https://respectify.ai/dashboard/billing';
                $message = '⚠️ ' . sprintf(
                    /* translators: %s: URL to billing page */
                    __('Authorization successful, but your account has no credit. Please visit <a href="%s" target="_blank">your billing page</a> to add funds.<br>Click Save Changes to save this email and API key.', 'respectify'),
                    esc_url($billing_url)
                );
            }

            wp_send_json_success(array(
                'message' => $message,
                'subscription' => $subscription_data,
                'has_subscription' => $has_credit,
            ));
        },
        function ($ex) {
            // Note: Use __() not esc_html__() because JS uses .text() which handles escaping
            $unauth_message = '⛔️ ' . __('Unauthorized. This means there was an error with the email and/or API key. Please check them and try again.', 'respectify');
            $errorMessage = $ex->getMessage();
            if ($ex->getCode() === 401) {
                $errorMessage = $unauth_message;
            }
            if (strpos($errorMessage, 'Connection to') !== false && strpos($errorMessage, 'failed:') !== false) {
                $base_url = get_option(\Respectify\OPTION_BASE_URL, '');
                $api_version = get_option(\Respectify\OPTION_API_VERSION, '');
                if (!empty($base_url) || !empty($api_version)) {
                    $errorMessage = sprintf(
                        /* translators: %1$s: Base URL, %2$s: API Version */
                        '⛔️ ' . __('Connection to %1$s version %2$s failed. Please check the URL and try again.', 'respectify'),
                        $base_url,
                        $api_version
                    ) . ' - ' . $errorMessage;
                }
            }
            wp_send_json_error(array('message' => $errorMessage));
        }
    );

    try {
        $client->run();
    } catch (\Exception $e) {
        wp_send_json_error(array('message' => '❌ ' . __('An unexpected error occurred: ', 'respectify') . $e->getMessage()));
    }
}

/**
 * Sanitise the submitted relevance settings: off-topic handling, undesired topics mode, threshold and handling.
 * A field that is missing (the threshold slider is disabled, so not posted, in "any mention" mode) or invalid keeps
 * its saved value, so a submission can never save a value the comment-handling code does not accept.
 *
 * @param mixed $input The submitted value (untrusted).
 * @return array{off_topic_handling: string, banned_topics_handling: string, banned_topics_threshold: float, banned_topics_mode: string}
 */
function respectify_sanitize_relevance_settings($input) {
    $saved_settings = get_option(\Respectify\OPTION_RELEVANCE_SETTINGS, \Respectify\RELEVANCE_DEFAULT_SETTINGS);
    return \Respectify\respectify_normalize_relevance_settings(
        is_array($input) ? $input : array(),
        is_array($saved_settings) ? $saved_settings : \Respectify\RELEVANCE_DEFAULT_SETTINGS
    );
}

/**
 * Sanitise a submitted one-per-line list (undesired topics, sensitive topics or dogwhistle examples): plain text,
 * one entry per line, within the limits the Respectify API reads. The admin is shown $limit_warning when entries
 * were dropped or shortened to fit, so a list the API would cut short is never saved without them knowing.
 *
 * @param mixed $input The submitted value (untrusted).
 * @param string $option_name The option the list is saved to; the warning is attached to it.
 * @param string $limit_warning Translated warning with %1$d for the entry limit and %2$d for the length limit.
 * @return string The entries, one per line.
 */
function respectify_sanitize_limited_list($input, string $option_name, string $limit_warning): string {
    $outcome = \Respectify\respectify_sanitize_topic_list($input);

    if ($outcome['dropped_entries'] > 0 || $outcome['shortened_entries'] > 0) {
        add_settings_error(
            $option_name,
            "{$option_name}_limited",
            esc_html(sprintf($limit_warning, \Respectify\TOPIC_LIST_MAX_ENTRIES, \Respectify\TOPIC_LIST_MAX_ENTRY_LENGTH)),
            'warning'
        );
    }

    return $outcome['topics'];
}

/**
 * Sanitise the submitted undesired topics within the limits the Respectify API reads.
 *
 * @param mixed $input The submitted value (untrusted).
 * @return string The topics, one per line.
 */
function respectify_sanitize_banned_topics($input) {
    return respectify_sanitize_limited_list(
        $input,
        \Respectify\OPTION_BANNED_TOPICS,
        /* translators: 1: maximum number of topics, 2: maximum characters per topic */
        __('Undesired topics are limited to %1$d topics of up to %2$d characters each. Topics over the limit were removed or shortened.', 'respectify')
    );
}

// Add the callback for relevance settings
function respectify_relevance_settings_callback() {
    $relevance_settings = get_option(\Respectify\OPTION_RELEVANCE_SETTINGS, \Respectify\RELEVANCE_DEFAULT_SETTINGS);
    ?>
    <div class="respectify-settings-column">
        <div class="respectify-settings-row">
            <div class="respectify-settings-control">
                <select name="respectify_relevance_settings[off_topic_handling]" id="respectify_off_topic_handling">
                    <option value="<?php echo \Respectify\ACTION_PUBLISH; ?>" <?php selected($relevance_settings['off_topic_handling'], \Respectify\ACTION_PUBLISH); ?>><?php esc_html_e('Are Okay', 'respectify'); ?></option>
                    <option value="<?php echo \Respectify\ACTION_DELETE; ?>" <?php selected($relevance_settings['off_topic_handling'], \Respectify\ACTION_DELETE); ?>><?php esc_html_e('Delete', 'respectify'); ?></option>
                    <option value="<?php echo \Respectify\ACTION_REVISE; ?>" <?php selected($relevance_settings['off_topic_handling'], \Respectify\ACTION_REVISE); ?>><?php esc_html_e('Give Opportunity to Revise', 'respectify'); ?></option>
                </select>
            </div>
            <div class="respectify-settings-label">
                <p class="description"><?php esc_html_e('By default off-topic comments are allowed, for freely flowing conversation, but you can require comments are related to the main topic.', 'respectify'); ?></p>
            </div>
            
        </div>
    </div>
    <?php
}

// Add a new callback for banned topics settings
function respectify_banned_topics_settings_callback() {
    $relevance_settings = get_option(\Respectify\OPTION_RELEVANCE_SETTINGS, \Respectify\RELEVANCE_DEFAULT_SETTINGS);
    $banned_topics = get_option(\Respectify\OPTION_BANNED_TOPICS, '');
    ?>
    <div class="respectify-settings-column">
        <div class="respectify-settings-row">
            <div class="respectify-settings-label">
                <p class="description"><?php esc_html_e('What topics do you just not want to see in your comments? Enter one per line.', 'respectify'); ?></p>
                <p class="description" style="margin-bottom: 10px;"><?php esc_html_e('Be descriptive: instead of "politics", try "US politics after 1970". This avoids over-blocking.', 'respectify'); ?></p>
            
            </div>
            <div class="respectify-settings-control">
                <textarea name="respectify_banned_topics" id="respectify_banned_topics" rows="5" class="large-text"><?php echo esc_textarea($banned_topics); ?></textarea>
                
                <p class="description" style="margin-bottom: 10px;"><?php esc_html_e('When a comment mentions something you don\'t want discussed:', 'respectify'); ?></p>
                
                
                <div class="respectify-radio-group" style="display: flex; flex-direction: column; gap: 10px;">
                    <label>
                        <input type="radio" name="respectify_relevance_settings[banned_topics_mode]" 
                               value="any" <?php checked($relevance_settings['banned_topics_mode'], 'any'); ?> />
                        <?php esc_html_e('Any mention at all', 'respectify'); ?>
                    </label>
                    <label>
                        <input type="radio" name="respectify_relevance_settings[banned_topics_mode]" 
                               value="threshold" <?php checked($relevance_settings['banned_topics_mode'], 'threshold'); ?> />
                        <?php esc_html_e('The comment can mention something, but only a little bit', 'respectify'); ?>
                    </label>
                </div>
                
                <div id="banned-topics-threshold-slider" class="respectify-slider-row" style="margin-top: 10px; <?php echo $relevance_settings['banned_topics_mode'] === 'threshold' ? '' : 'opacity: 0.5;'; ?>">
                    <div class="slider-controls">
                        <span class="respectify-slider-indicator" aria-hidden="true">○</span>
                        <input type="range" id="respectify_banned_topics_threshold"
                               name="respectify_relevance_settings[banned_topics_threshold]"
                               value="<?php echo esc_attr($relevance_settings['banned_topics_threshold']); ?>"
                               min="0.1" max="1" step="0.1" class="regular-text"
                               aria-label="<?php esc_attr_e('Banned topics threshold - how much of a comment can be about unwanted topics', 'respectify'); ?>"
                               <?php echo $relevance_settings['banned_topics_mode'] === 'threshold' ? '' : 'disabled'; ?>>
                        <span class="respectify-slider-indicator" aria-hidden="true">●</span>
                    </div>
                    <span class="description" style="margin-top: 10px; margin-left: 0.35rem;">
                        <?php 
                        printf(
                            esc_html__('It\'s ok for %d%% of the comment to be about an unwanted topic.', 'respectify'),
                            round($relevance_settings['banned_topics_threshold'] * 100)
                        );
                        ?>
                    </span>
                </div>

                <select name="respectify_relevance_settings[banned_topics_handling]" id="respectify_banned_topics_handling">
                    <option value="<?php echo \Respectify\ACTION_DELETE; ?>" <?php selected($relevance_settings['banned_topics_handling'], \Respectify\ACTION_DELETE); ?>><?php esc_html_e('Delete', 'respectify'); ?></option>
                    <option value="<?php echo \Respectify\ACTION_REVISE; ?>" <?php selected($relevance_settings['banned_topics_handling'], \Respectify\ACTION_REVISE); ?>><?php esc_html_e('Give Opportunity to Revise', 'respectify'); ?></option>
                </select>
            </div>
        </div>
    </div>
    <?php
}

// Add sanitization function for assessment settings
function respectify_sanitize_assessment_settings($input) {
    // Check if this is a real form submission by checking $_POST directly.
    // We can't rely on $input because WordPress's 'type' => 'array' preprocessing
    // may filter out unexpected keys or modify the data.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by Settings API
    if (empty($_POST) || !isset($_POST['option_page']) || $_POST['option_page'] !== 'respectify_options_group') {
        // Not a form submission to our settings page - preserve existing or use defaults.
        // This prevents all checkboxes from being set to false during plugin upgrade
        // or other WordPress internal operations that call sanitize callbacks.
        return get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);
    }

    // This IS a real form submission. Read checkbox values directly from $_POST
    // to bypass any WordPress preprocessing that might filter $input.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by Settings API
    $post_data = isset($_POST['respectify_assessment_settings']) ? (array) $_POST['respectify_assessment_settings'] : array();

    $sanitized_input = array();

    $checkboxes = array('assess_health', 'check_relevance', 'check_spam', 'check_dogwhistle');
    foreach ($checkboxes as $checkbox) {
        $sanitized_input[$checkbox] = isset($post_data[$checkbox]) && $post_data[$checkbox] === '1' ? true : false;
    }

    return $sanitized_input;
}

// Add the callbacks for individual assessment checkboxes
function respectify_assess_health_callback() {
    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

    // Safety check: if settings are not an array, use defaults for display only
    if (!is_array($assessment_settings)) {
        $assessment_settings = \Respectify\ASSESSMENT_DEFAULT_SETTINGS;
    }

    ?>
    <tr class="respectify-checkbox-row">
        <th scope="row">
            <label>
                <input type="checkbox" name="respectify_assessment_settings[assess_health]" value="1" <?php checked($assessment_settings['assess_health'] ?? true, true); ?> />
                <?php esc_html_e('Assess Comment Health', 'respectify'); ?>
            </label>
        </th>
        <td></td>
    </tr>
    <?php
}

function respectify_check_relevance_callback() {
    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

    // Safety check: if settings are not an array, use defaults for display only
    if (!is_array($assessment_settings)) {
        $assessment_settings = \Respectify\ASSESSMENT_DEFAULT_SETTINGS;
    }

    ?>
    <tr class="respectify-checkbox-row respectify-checkbox-row-with-spacing">
        <th scope="row">
            <label>
                <input type="checkbox" name="respectify_assessment_settings[check_relevance]" value="1" <?php checked($assessment_settings['check_relevance'] ?? true, true); ?> />
                <?php esc_html_e('Check Topic Relevance', 'respectify'); ?>
            </label>
        </th>
        <td></td>
    </tr>
    <?php
}

function respectify_check_spam_callback() {
    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

    // Safety check: if settings are not an array, use defaults for display only
    if (!is_array($assessment_settings)) {
        $assessment_settings = \Respectify\ASSESSMENT_DEFAULT_SETTINGS;
    }

    ?>
    <tr class="respectify-checkbox-row respectify-checkbox-row-with-spacing">
        <th scope="row">
            <label>
                <input type="checkbox" name="respectify_assessment_settings[check_spam]" value="1" <?php checked($assessment_settings['check_spam'] ?? true, true); ?> />
                <?php esc_html_e('Check for Spam', 'respectify'); ?>
            </label>
        </th>
        <td></td>
    </tr>
    <?php
}

function respectify_check_dogwhistle_callback() {
    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

    // Safety check: if settings are not an array, use defaults for display only
    if (!is_array($assessment_settings)) {
        $assessment_settings = \Respectify\ASSESSMENT_DEFAULT_SETTINGS;
    }

    ?>
    <tr class="respectify-checkbox-row respectify-checkbox-row-with-spacing">
        <th scope="row">
            <label>
                <input type="checkbox" name="respectify_assessment_settings[check_dogwhistle]" value="1" <?php checked($assessment_settings['check_dogwhistle'] ?? true, true); ?> />
                <?php esc_html_e('Check for Dogwhistles', 'respectify'); ?>
            </label>
        </th>
        <td></td>
    </tr>
    <?php
}

// Callback for dogwhistle settings (handling, sensitive topics, examples)
function respectify_dogwhistle_settings_callback() {
    $dogwhistle_settings = get_option(\Respectify\OPTION_DOGWHISTLE_SETTINGS, array('handling' => \Respectify\DOGWHISTLE_DEFAULT_HANDLING));
    $sensitive_topics = get_option(\Respectify\OPTION_SENSITIVE_TOPICS, '');
    $dogwhistle_examples = get_option(\Respectify\OPTION_DOGWHISTLE_EXAMPLES, '');

    // Ensure settings array has the expected structure
    if (!is_array($dogwhistle_settings)) {
        $dogwhistle_settings = array('handling' => \Respectify\DOGWHISTLE_DEFAULT_HANDLING);
    }
    if (!isset($dogwhistle_settings['handling'])) {
        $dogwhistle_settings['handling'] = \Respectify\DOGWHISTLE_DEFAULT_HANDLING;
    }
    ?>
    <div class="respectify-settings-column">
        <p class="description"><?php esc_html_e('Dogwhistles are coded language that appears innocent but contains hidden meanings, often used for harmful purposes.', 'respectify'); ?></p>

        <div class="respectify-settings-row" style="margin-top: 15px;">
            <div class="respectify-settings-label">
                <label for="respectify_sensitive_topics"><strong><?php esc_html_e('Sensitive Topics', 'respectify'); ?></strong></label>
                <p class="description"><?php esc_html_e('What topics are sensitive in your community where dogwhistles might appear? Enter one per line.', 'respectify'); ?></p>
                <p class="description"><?php esc_html_e('For example: nationalism, racial issues, LGBTQ+ rights, conspiracy theories. This helps focus detection on discussions where coded language is more likely.', 'respectify'); ?></p>
            </div>
            <div class="respectify-settings-control">
                <textarea name="respectify_sensitive_topics" id="respectify_sensitive_topics" rows="4" class="large-text"><?php echo esc_textarea($sensitive_topics); ?></textarea>
            </div>
        </div>

        <div class="respectify-settings-row" style="margin-top: 15px;">
            <div class="respectify-settings-label">
                <label for="respectify_dogwhistle_examples"><strong><?php esc_html_e('Dogwhistle Examples', 'respectify'); ?></strong></label>
                <p class="description"><?php esc_html_e('Have you noticed specific coded language being used in your community\'s comments? Enter one per line.', 'respectify'); ?></p>
                <p class="description"><?php esc_html_e('Examples might include: inside jokes with hidden meanings, references that seem innocent but aren\'t, or terms you have seen used differently than their standard meaning. Respectify detects dogwhistles automatically, but this helps it understand your community\'s specific context.', 'respectify'); ?></p>
            </div>
            <div class="respectify-settings-control">
                <textarea name="respectify_dogwhistle_examples" id="respectify_dogwhistle_examples" rows="4" class="large-text"><?php echo esc_textarea($dogwhistle_examples); ?></textarea>
            </div>
        </div>

        <div class="respectify-settings-row" style="margin-top: 15px;">
            <div class="respectify-settings-label">
                <label for="respectify_dogwhistle_handling"><strong><?php esc_html_e('When Dogwhistles Detected', 'respectify'); ?></strong></label>
            </div>
            <div class="respectify-settings-control">
                <select name="respectify_dogwhistle_settings[handling]" id="respectify_dogwhistle_handling">
                    <option value="<?php echo esc_attr(\Respectify\ACTION_PUBLISH); ?>" <?php selected($dogwhistle_settings['handling'], \Respectify\ACTION_PUBLISH); ?>><?php esc_html_e('Allow (Publish)', 'respectify'); ?></option>
                    <option value="<?php echo esc_attr(\Respectify\ACTION_REVISE); ?>" <?php selected($dogwhistle_settings['handling'], \Respectify\ACTION_REVISE); ?>><?php esc_html_e('Give Opportunity to Revise', 'respectify'); ?></option>
                    <option value="<?php echo esc_attr(\Respectify\ACTION_DELETE); ?>" <?php selected($dogwhistle_settings['handling'], \Respectify\ACTION_DELETE); ?>><?php esc_html_e('Delete', 'respectify'); ?></option>
                </select>
                <p class="description"><?php esc_html_e('Choose how to handle comments that contain potential dogwhistles.', 'respectify'); ?></p>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Human-readable labels for each comment health item, in the order the API documents them: the nine problem
 * categories, then quality.
 *
 * @return array<string, string> Map of health item to translated label.
 */
function respectify_get_comment_health_item_labels() {
    return array(
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::THREAT => __('Threats of violence or harm', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::IDENTITY_ATTACK => __('Identity attacks and slurs', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::SEXUAL_CONTENT => __('Sexual content', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::HARASSMENT => __('Harassment', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::INSULT => __('Insults and put-downs', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::PROFANITY => __('Profanity', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::DISMISSIVE_TONE => __('Dismissive or sarcastic tone', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::LOGICAL_FALLACY => __('Logical fallacies', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ModerationCategory::LOW_EFFORT => __('Low effort posts', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\HealthItem::QUALITY => __('Comment quality', 'respectify'),
    );
}

/**
 * Human-readable labels for each comment health level, from most to least accepting.
 *
 * @return array<string, string> Map of level to translated label.
 */
function respectify_get_comment_health_level_labels() {
    return array(
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::OFF => __('Off', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::PERMISSIVE => __('Permissive', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::RELAXED => __('Relaxed', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::STANDARD => __('Standard', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::STRICT => __('Strict', 'respectify'),
        \RespectifyScoper\Respectify\Moderation\ToleranceLevel::ZERO_TOLERANCE => __('Zero tolerance', 'respectify'),
    );
}

// Callback to render the comment health settings: one level per health item
function respectify_comment_health_settings_callback() {
    $levels = \Respectify\respectify_get_comment_health_settings();
    $level_labels = respectify_get_comment_health_level_labels();
    ?>
    <div class="respectify-settings-column">
        <p class="description"><?php esc_html_e('How much of each problem your site accepts, and how good a comment must be. Comments that fall short are sent back to the commenter with feedback so they can revise them.', 'respectify'); ?></p>
        <p class="description"><?php esc_html_e('Off: not checked. Permissive: filters only the very worst; only extreme problems are sent back. Relaxed: severe problems are sent back. Standard (recommended): minor problems are accepted, clear ones are sent back. Strict: any problem is sent back. Zero tolerance: any problem is sent back, and any hint of one gets Respectify\'s full review.', 'respectify'); ?></p>
        <p class="description"><?php esc_html_e('For comment quality, the level sets the quality needed: Permissive and Relaxed accept most comments, Standard accepts normal good-quality comments, Strict and Zero tolerance accept only outstanding ones.', 'respectify'); ?></p>
        <table class="respectify-tolerances-table" role="presentation">
            <tbody>
            <?php foreach (respectify_get_comment_health_item_labels() as $item => $item_label) :
                $is_floored = \RespectifyScoper\Respectify\Moderation\HealthItem::isFloored($item);
                $field_id = 'respectify_tolerance_' . $item;
                $note_id = $field_id . '_note';
                ?>
                <tr>
                    <td class="respectify-tolerance-label">
                        <label for="<?php echo esc_attr($field_id); ?>"><?php echo esc_html($item_label); ?></label>
                    </td>
                    <td class="respectify-tolerance-control">
                        <select name="<?php echo esc_attr(\Respectify\OPTION_TOLERANCES . '[' . $item . ']'); ?>" id="<?php echo esc_attr($field_id); ?>"<?php if ($is_floored) : ?> aria-describedby="<?php echo esc_attr($note_id); ?>"<?php endif; ?>>
                            <?php foreach (\RespectifyScoper\Respectify\Moderation\HealthItem::allowedLevels($item) as $level) : ?>
                                <option value="<?php echo esc_attr($level); ?>" <?php selected($levels[$item], $level); ?>><?php echo esc_html($level_labels[$level] ?? $level); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($is_floored) : ?>
                            <span class="description respectify-tolerance-note" id="<?php echo esc_attr($note_id); ?>"><?php esc_html_e('Can be made stricter, but not relaxed or turned off.', 'respectify'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * Sanitize the comment health settings. Only known items are kept, each with an allowed level. A disallowed value
 * (an unknown level, or 'permissive', 'relaxed' or 'off' on a floored category) is rejected: that item keeps its previously
 * saved level and the admin is shown an error.
 *
 * @param mixed $input The submitted value (untrusted).
 * @return array<string, string> Map of every health item to an allowed level.
 */
function respectify_sanitize_tolerances($input) {
    // Start from what is saved, so a rejected value never changes (and never relaxes) an item
    $outcome = \Respectify\respectify_sanitize_comment_health_levels($input, \Respectify\respectify_get_comment_health_settings());

    if (!empty($outcome['rejected'])) {
        $item_labels = respectify_get_comment_health_item_labels();
        $rejected_labels = array();
        foreach ($outcome['rejected'] as $item) {
            $rejected_labels[] = $item_labels[$item] ?? $item;
        }
        add_settings_error(
            \Respectify\OPTION_TOLERANCES,
            'respectify_invalid_tolerances',
            esc_html(sprintf(
                /* translators: %s: comma-separated list of comment health items */
                __('These comment health levels are not allowed and were not changed: %s. Threats, identity attacks, sexual content and harassment cannot be relaxed or turned off.', 'respectify'),
                implode(', ', $rejected_labels)
            )),
            'error'
        );
    }

    return $outcome['levels'];
}

// Sanitization function for dogwhistle settings
function respectify_sanitize_dogwhistle_settings($input) {
    $sanitized_input = array();

    if (isset($input['handling'])) {
        $valid_actions = array(\Respectify\ACTION_PUBLISH, \Respectify\ACTION_REVISE, \Respectify\ACTION_DELETE);
        if (in_array($input['handling'], $valid_actions)) {
            $sanitized_input['handling'] = $input['handling'];
        } else {
            $sanitized_input['handling'] = \Respectify\DOGWHISTLE_DEFAULT_HANDLING;
        }
    } else {
        $sanitized_input['handling'] = \Respectify\DOGWHISTLE_DEFAULT_HANDLING;
    }

    return $sanitized_input;
}

/**
 * Sanitise the submitted sensitive topics within the limits the Respectify API reads.
 *
 * @param mixed $input The submitted value (untrusted).
 * @return string The topics, one per line.
 */
function respectify_sanitize_sensitive_topics($input) {
    return respectify_sanitize_limited_list(
        $input,
        \Respectify\OPTION_SENSITIVE_TOPICS,
        /* translators: 1: maximum number of topics, 2: maximum characters per topic */
        __('Sensitive topics are limited to %1$d topics of up to %2$d characters each. Topics over the limit were removed or shortened.', 'respectify')
    );
}

/**
 * Sanitise the submitted dogwhistle examples within the limits the Respectify API reads.
 *
 * @param mixed $input The submitted value (untrusted).
 * @return string The examples, one per line.
 */
function respectify_sanitize_dogwhistle_examples($input) {
    return respectify_sanitize_limited_list(
        $input,
        \Respectify\OPTION_DOGWHISTLE_EXAMPLES,
        /* translators: 1: maximum number of examples, 2: maximum characters per example */
        __('Dogwhistle examples are limited to %1$d examples of up to %2$d characters each. Examples over the limit were removed or shortened.', 'respectify')
    );
}

// Add filter to modify the field titles
add_filter('gettext', 'respectify_modify_field_titles', 10, 3);
function respectify_modify_field_titles($translated_text, $text, $domain) {
    if ($domain !== 'respectify') {
        return $translated_text;
    }

    $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

    switch ($text) {
        case 'respectify_assess_health_title':
            return sprintf(
                '<label><input type="checkbox" name="respectify_assessment_settings[assess_health]" value="1" %s /> %s</label>',
                checked($assessment_settings['assess_health'], true, false),
                esc_html__('Assess Comment Health', 'respectify')
            );
        case 'respectify_check_relevance_title':
            return sprintf(
                '<label><input type="checkbox" name="respectify_assessment_settings[check_relevance]" value="1" %s /> %s</label>',
                checked($assessment_settings['check_relevance'], true, false),
                esc_html__('Check Topic Relevance', 'respectify')
            );
        case 'respectify_check_spam_title':
            return sprintf(
                '<label><input type="checkbox" name="respectify_assessment_settings[check_spam]" value="1" %s /> %s</label>',
                checked($assessment_settings['check_spam'], true, false),
                esc_html__('Check for Spam', 'respectify')
            );
        default:
            return $translated_text;
    }
}