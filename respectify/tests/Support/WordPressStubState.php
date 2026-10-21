<?php

namespace Respectify\Tests\Support;

/**
 * In-memory state behind the WordPress function stubs. Reset before every test so tests share nothing.
 */
final class WordPressStubState {

    /** @var array<string, mixed> Options keyed by option name, read by get_option(). */
    public static array $options = [];

    /** @var array<int, array<string, mixed>> Post meta keyed by post ID then meta key. */
    public static array $post_meta = [];

    /** @var array<int, array<string, string>> Post fields keyed by post ID then field name. */
    public static array $post_fields = [];

    /** @var array<int, object> Existing comments keyed by comment ID, returned by get_comment(). */
    public static array $comments = [];

    /** @var array<int, array<string, mixed>> Comments passed to wp_insert_comment(), in order. */
    public static array $inserted_comments = [];

    /** @var array<string, mixed> Transients keyed by name. */
    public static array $transients = [];

    /** @var array<int, array<string, mixed>> Comment meta keyed by comment ID then meta key. */
    public static array $comment_meta = [];

    /** @var array<int, array{to: string, subject: string, message: string}> Mail passed to wp_mail(), in order. */
    public static array $sent_mail = [];

    /** Whether wp_doing_ajax() reports an AJAX request. */
    public static bool $is_doing_ajax = false;

    /** @var array<string, array{option_group: string, args: mixed}> Settings passed to register_setting(), keyed by option name. */
    public static array $registered_settings = [];

    /** @var array<int, array{setting: string, code: string, message: string, type: string}> Errors passed to add_settings_error(), in order. */
    public static array $settings_errors = [];

    /**
     * Callbacks passed to add_filter() and add_action(), keyed by hook name then priority. apply_filters() and
     * do_action() call them, so a test can register the plugin's own hooks, or a core or third-party behaviour,
     * and see it run as it would in WordPress.
     *
     * @var array<string, array<int, array<int, array{callback: callable, accepted_args: int}>>>
     */
    public static array $hooks = [];

    /** @var array<int, object> Posts keyed by post ID, returned by get_post(). See WordPressStubState::addPost(). */
    public static array $posts = [];

    /** @var array<int, int> IDs of password-protected posts whose password the visitor has entered. */
    public static array $unlocked_post_ids = [];

    /** The logged-in user's ID; 0 means a logged-out visitor. */
    public static int $current_user_id = 0;

    /** @var array<int, string> Capabilities the logged-in user has, for current_user_can(). */
    public static array $current_user_capabilities = [];


    public static function reset(): void {
        self::$options = [];
        self::$post_meta = [];
        self::$post_fields = [];
        self::$comments = [];
        self::$inserted_comments = [];
        self::$transients = [];
        self::$comment_meta = [];
        self::$sent_mail = [];
        self::$is_doing_ajax = false;
        self::$registered_settings = [];
        self::$settings_errors = [];
        self::$hooks = [];
        self::$posts = [];
        self::$unlocked_post_ids = [];
        self::$current_user_id = 0;
        self::$current_user_capabilities = [];
    }


    /**
     * Add a post that WordPress would accept comments on unless a field is overridden: published, open for
     * comments and with no password.
     *
     * @param array<string, mixed> $overrides Post fields to change, eg ['comment_status' => 'closed'].
     */
    public static function addPost(int $post_id, array $overrides = []): void {
        self::$posts[$post_id] = (object) array_merge([
            'ID' => $post_id,
            'post_type' => 'post',
            'post_status' => 'publish',
            'comment_status' => 'open',
            'post_password' => '',
        ], $overrides);
    }
}
