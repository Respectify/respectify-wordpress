<?php
/**
 * Minimal stand-ins for the WordPress functions and classes the comment-handling path calls.
 *
 * They model only what the plugin relies on. Request-ending functions throw TerminatedRequest so a test can
 * inspect the outcome. State lives in WordPressStubState and is reset per test.
 */

use Respectify\Tests\Support\TerminatedRequest;
use Respectify\Tests\Support\WordPressStubState;

if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}


class WP_Error {

    /** @var array<string, array<int, string>> Mirrors WordPress's public errors property. */
    public array $errors = [];

    /** @var array<string, mixed> */
    public array $error_data = [];


    public function __construct(string $code = '', string $message = '', mixed $data = '') {
        if ($code !== '') {
            $this->errors[$code][] = $message;
            if ($data !== '') {
                $this->error_data[$code] = $data;
            }
        }
    }


    public function get_error_code(): string {
        $codes = array_keys($this->errors);
        return $codes[0] ?? '';
    }


    public function get_error_message(): string {
        $code = $this->get_error_code();
        return $this->errors[$code][0] ?? '';
    }


    public function get_error_data(): mixed {
        return $this->error_data[$this->get_error_code()] ?? null;
    }
}


function is_wp_error(mixed $thing): bool {
    return $thing instanceof WP_Error;
}


function get_option(string $option, mixed $default_value = false): mixed {
    return array_key_exists($option, WordPressStubState::$options) ? WordPressStubState::$options[$option] : $default_value;
}


function update_option(string $option, mixed $value, bool|string|null $autoload = null): bool {
    WordPressStubState::$options[$option] = $value;
    return true;
}


function add_option(string $option, mixed $value = '', string $deprecated = '', bool|string|null $autoload = null): bool {
    if (array_key_exists($option, WordPressStubState::$options)) {
        return false;
    }
    WordPressStubState::$options[$option] = $value;
    return true;
}


function delete_option(string $option): bool {
    if (!array_key_exists($option, WordPressStubState::$options)) {
        return false;
    }
    unset(WordPressStubState::$options[$option]);
    return true;
}


function add_comment_meta(int $comment_id, string $meta_key, mixed $meta_value, bool $unique = false): int|false {
    WordPressStubState::$comment_meta[$comment_id][$meta_key] = $meta_value;
    return 1;
}


function update_comment_meta(int $comment_id, string $meta_key, mixed $meta_value): bool {
    WordPressStubState::$comment_meta[$comment_id][$meta_key] = $meta_value;
    return true;
}


function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed {
    return WordPressStubState::$post_meta[$post_id][$key] ?? '';
}


function update_post_meta(int $post_id, string $meta_key, mixed $meta_value): bool {
    WordPressStubState::$post_meta[$post_id][$meta_key] = $meta_value;
    return true;
}


function delete_post_meta(int $post_id, string $meta_key): bool {
    unset(WordPressStubState::$post_meta[$post_id][$meta_key]);
    return true;
}


function get_post_field(string $field, int $post_id): string {
    return WordPressStubState::$post_fields[$post_id][$field] ?? '';
}


function get_comment(int $comment_id): ?object {
    return WordPressStubState::$comments[$comment_id] ?? null;
}


/**
 * @param array<string, mixed> $commentdata
 */
function wp_insert_comment(array $commentdata): int {
    WordPressStubState::$inserted_comments[] = $commentdata;
    // IDs start well above any comment a test sets up by hand, so a stored comment never replaces one
    $comment_id = 1000 + count(WordPressStubState::$inserted_comments);
    WordPressStubState::$comments[$comment_id] = (object) array_merge($commentdata, [
        'comment_ID' => $comment_id,
        'comment_approved' => (string) ($commentdata['comment_approved'] ?? '1'),
    ]);
    return $comment_id;
}


function set_transient(string $transient, mixed $value, int $expiration = 0): bool {
    WordPressStubState::$transients[$transient] = $value;
    return true;
}


function get_transient(string $transient): mixed {
    return WordPressStubState::$transients[$transient] ?? false;
}


function delete_transient(string $transient): bool {
    unset(WordPressStubState::$transients[$transient]);
    return true;
}


function wp_doing_ajax(): bool {
    return WordPressStubState::$is_doing_ajax;
}


function wp_verify_nonce(string $nonce, string $action): bool {
    // The comment form's nonce and the settings page's nonce; any other action is unknown and fails
    return $nonce === 'valid-test-nonce' && in_array($action, ['respectify_submit_comment', 'respectify_save_settings'], true);
}


function wp_send_json_success(mixed $data = null): never {
    throw new TerminatedRequest('wp_send_json_success', $data);
}


function wp_send_json_error(mixed $data = null): never {
    throw new TerminatedRequest('wp_send_json_error', $data);
}


function wp_die(mixed $message = '', mixed $title = '', mixed $args = []): never {
    throw new TerminatedRequest('wp_die', $message);
}


/**
 * @param string|array<int, string> $headers
 * @param string|array<int, string> $attachments
 */
function wp_mail(string $to, string $subject, string $message, string|array $headers = '', string|array $attachments = []): bool {
    WordPressStubState::$sent_mail[] = ['to' => $to, 'subject' => $subject, 'message' => $message];
    return true;
}


function current_time(string $type, bool $gmt = false): string|int {
    return $type === 'mysql' ? '2026-01-01 00:00:00' : 1767225600;
}


function wp_json_encode(mixed $data): string|false {
    return json_encode($data);
}


function wp_salt(string $scheme = 'auth'): string {
    return 'test-salt';
}


function wp_unslash(mixed $value): mixed {
    return is_string($value) ? stripslashes($value) : $value;
}


function sanitize_text_field(string $str): string {
    return trim(strip_tags($str));
}


function sanitize_textarea_field(string $str): string {
    return trim(strip_tags($str));
}


function sanitize_email(string $email): string {
    return trim($email);
}


function esc_url_raw(string $url): string {
    return $url;
}


function esc_url(string $url): string {
    return $url;
}


function esc_html(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}


function __(string $text, string $domain = 'default'): string {
    return $text;
}


function esc_html__(string $text, string $domain = 'default'): string {
    return esc_html($text);
}


function esc_html_e(string $text, string $domain = 'default'): void {
    echo esc_html($text);
}


function absint(mixed $maybeint): int {
    return abs((int) $maybeint);
}


function get_current_user_id(): int {
    return WordPressStubState::$current_user_id;
}


function plugin_dir_path(string $file): string {
    return rtrim(dirname($file), '/') . '/';
}


function plugin_dir_url(string $file): string {
    return 'https://blog.example.test/wp-content/plugins/respectify/';
}


function plugins_url(string $path = '', string $plugin = ''): string {
    return 'https://blog.example.test/wp-content/plugins/respectify/' . ltrim($path, '/');
}


function admin_url(string $path = ''): string {
    return 'https://blog.example.test/wp-admin/' . ltrim($path, '/');
}


function get_bloginfo(string $show = ''): string {
    return 'Test Blog';
}


function get_page_by_path(string $page_path): ?object {
    return null;
}


/**
 * @param array<string, mixed> $args
 * @return array<int, object>
 */
function get_pages(array $args = []): array {
    return [];
}


function get_permalink(mixed $post = 0): string|false {
    return false;
}


function add_action(string $hook_name, callable|string $callback, int $priority = 10, int $accepted_args = 1): bool {
    return add_filter($hook_name, $callback, $priority, $accepted_args);
}


function add_filter(string $hook_name, callable|string $callback, int $priority = 10, int $accepted_args = 1): bool {
    // Registered, and run by apply_filters()/do_action(). Nothing the plugin registers while the test files load
    // survives into a test: WordPressStubState::reset() clears every hook.
    if (is_callable($callback)) {
        WordPressStubState::$hooks[$hook_name][$priority][] = ['callback' => $callback, 'accepted_args' => $accepted_args];
    }
    return true;
}


function apply_filters(string $hook_name, mixed $value, mixed ...$args): mixed {
    $priorities = WordPressStubState::$hooks[$hook_name] ?? [];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $hooked) {
            $value = call_user_func_array($hooked['callback'], array_slice([$value, ...$args], 0, $hooked['accepted_args']));
        }
    }
    return $value;
}


function do_action(string $hook_name, mixed ...$args): void {
    $priorities = WordPressStubState::$hooks[$hook_name] ?? [];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $hooked) {
            call_user_func_array($hooked['callback'], array_slice($args, 0, $hooked['accepted_args']));
        }
    }
}


function register_setting(string $option_group, string $option_name, mixed $args = []): void {
    WordPressStubState::$registered_settings[$option_name] = ['option_group' => $option_group, 'args' => $args];
}


/**
 * @param array<string, mixed> $args
 */
function add_settings_section(string $id, string $title, mixed $callback, string $page, array $args = []): void {
}


/**
 * @param array<string, mixed> $args
 */
function add_settings_field(string $id, string $title, mixed $callback, string $page, string $section = 'default', array $args = []): void {
}


function add_settings_error(string $setting, string $code, string $message, string $type = 'error'): void {
    WordPressStubState::$settings_errors[] = ['setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type];
}


function checked(mixed $checked, mixed $current = true, bool $display = true): string {
    $result = (string) $checked === (string) $current ? " checked='checked'" : '';
    if ($display) {
        echo $result;
    }
    return $result;
}


function esc_attr(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}


function esc_textarea(string $text): string {
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}


function site_url(string $path = '', ?string $scheme = null): string {
    return 'https://example.test' . $path;
}


function wp_nonce_field(string $action = '', string $name = '_wpnonce', bool $referer = true, bool $display = true): string {
    $field = '<input type="hidden" name="' . esc_attr($name) . '" value="valid-test-nonce" />';
    if ($display) {
        echo $field;
    }
    return $field;
}



/*
 * WordPress's comment pipeline: wp_handle_comment_submission() (what wp-comments-post.php calls), wp_new_comment(),
 * wp_filter_comment() and wp_allow_comment(), condensed from WordPress 6.9. They keep core's order and the checks the
 * plugin depends on: the post checks, the registration and name/email settings, the preprocess_comment filter, then
 * the duplicate and flood checks and the approval status (manual approval, moderation and disallowed keys, and the
 * pre_comment_approved filter). The database queries become reads of the stub state.
 */


final class WP_User {

    public function __construct(
        public int $ID = 0,
        public string $display_name = '',
        public string $user_login = '',
        public string $user_email = '',
        public string $user_url = ''
    ) {
    }


    public function exists(): bool {
        return $this->ID !== 0;
    }
}


function wp_get_current_user(): WP_User {
    $user_id = WordPressStubState::$current_user_id;
    return $user_id === 0
        ? new WP_User()
        : new WP_User($user_id, 'Logged In User', 'loggedin', 'logged-in-user@example.test', '');
}


function current_user_can(string $capability, mixed ...$args): bool {
    return WordPressStubState::$current_user_id !== 0 && in_array($capability, WordPressStubState::$current_user_capabilities, true);
}


function get_post(mixed $post = null): ?object {
    $post_id = is_object($post) ? (int) $post->ID : (int) $post;
    return WordPressStubState::$posts[$post_id] ?? null;
}


function get_post_status(mixed $post = null): string|false {
    $post_object = get_post($post);
    return $post_object === null ? false : (string) $post_object->post_status;
}


function get_post_status_object(string $post_status): ?object {
    $statuses = [
        'publish' => ['public' => true, 'private' => false],
        'future' => ['public' => false, 'private' => false],
        'draft' => ['public' => false, 'private' => false],
        'pending' => ['public' => false, 'private' => false],
        'private' => ['public' => false, 'private' => true],
        'trash' => ['public' => false, 'private' => false],
        'inherit' => ['public' => false, 'private' => false],
    ];
    return isset($statuses[$post_status]) ? (object) ($statuses[$post_status] + ['name' => $post_status]) : null;
}


function comments_open(mixed $post = null): bool {
    $post_object = get_post($post);
    $is_open = $post_object !== null && $post_object->comment_status === 'open';
    return (bool) apply_filters('comments_open', $is_open, $post_object === null ? 0 : (int) $post_object->ID);
}


function post_password_required(mixed $post = null): bool {
    $post_object = get_post($post);
    if ($post_object === null || $post_object->post_password === '') {
        return false;
    }
    return !in_array((int) $post_object->ID, WordPressStubState::$unlocked_post_ids, true);
}


function is_email(string $email): string|false {
    return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? false : $email;
}


/**
 * @param array<string, mixed> $comment_data
 */
function wp_check_comment_data_max_lengths(array $comment_data): bool|WP_Error {
    if (mb_strlen((string) ($comment_data['comment_content'] ?? '')) > 65525) {
        return new WP_Error('comment_content_column_length', 'Your comment is too long.', 200);
    }
    return true;
}


function wp_slash(mixed $value): mixed {
    if (is_array($value)) {
        return array_map('wp_slash', $value);
    }
    return is_string($value) ? addslashes($value) : $value;
}


/**
 * @param array<string, mixed> $comment_data Unslashed, as wp-comments-post.php passes wp_unslash($_POST).
 */
function wp_handle_comment_submission(array $comment_data): object {
    $comment_post_id = isset($comment_data['comment_post_ID']) ? (int) $comment_data['comment_post_ID'] : 0;
    $comment_author = isset($comment_data['author']) && is_string($comment_data['author']) ? trim(strip_tags($comment_data['author'])) : '';
    $comment_author_email = isset($comment_data['email']) && is_string($comment_data['email']) ? trim($comment_data['email']) : '';
    $comment_author_url = isset($comment_data['url']) && is_string($comment_data['url']) ? trim($comment_data['url']) : '';
    $comment_content = isset($comment_data['comment']) && is_string($comment_data['comment']) ? trim($comment_data['comment']) : '';
    $comment_parent = isset($comment_data['comment_parent']) ? absint($comment_data['comment_parent']) : 0;

    $post = get_post($comment_post_id);
    if ($post === null || empty($post->comment_status)) {
        do_action('comment_id_not_found', $comment_post_id);
        return new WP_Error('comment_id_not_found');
    }

    $status = (string) get_post_status($post);
    if ($status === 'private' && !current_user_can('read_post', $comment_post_id)) {
        return new WP_Error('comment_id_not_found');
    }
    $status_obj = get_post_status_object($status);

    if (!comments_open($comment_post_id)) {
        do_action('comment_closed', $comment_post_id);
        return new WP_Error('comment_closed', 'Sorry, comments are closed for this item.', 403);
    } elseif ($status === 'trash') {
        do_action('comment_on_trash', $comment_post_id);
        return new WP_Error('comment_on_trash');
    } elseif ($status_obj === null || (!$status_obj->public && !$status_obj->private)) {
        do_action('comment_on_draft', $comment_post_id);
        return current_user_can('read_post', $comment_post_id)
            ? new WP_Error('comment_on_draft', 'Sorry, comments are not allowed for this item.', 403)
            : new WP_Error('comment_on_draft');
    } elseif (post_password_required($comment_post_id)) {
        do_action('comment_on_password_protected', $comment_post_id);
        return new WP_Error('comment_on_password_protected');
    }
    do_action('pre_comment_on_post', $comment_post_id);

    $user = wp_get_current_user();
    $user_id = 0;
    if ($user->exists()) {
        $comment_author = $user->display_name !== '' ? $user->display_name : $user->user_login;
        $comment_author_email = $user->user_email;
        $comment_author_url = $user->user_url;
        $user_id = $user->ID;
    } elseif (get_option('comment_registration')) {
        return new WP_Error('not_logged_in', 'Sorry, you must be logged in to comment.', 403);
    }

    if (get_option('require_name_email') && !$user->exists()) {
        if ($comment_author_email === '' || $comment_author === '') {
            return new WP_Error('require_name_email', '<strong>Error:</strong> Please fill the required fields.', 200);
        } elseif (!is_email($comment_author_email)) {
            return new WP_Error('require_valid_email', '<strong>Error:</strong> Please enter a valid email address.', 200);
        }
    }

    $commentdata = [
        'comment_post_ID' => $comment_post_id,
        'comment_author' => $comment_author,
        'comment_author_email' => $comment_author_email,
        'comment_author_url' => $comment_author_url,
        'comment_content' => $comment_content,
        'comment_type' => 'comment',
        'comment_parent' => $comment_parent,
        'user_id' => $user_id,
    ];

    $check_max_lengths = wp_check_comment_data_max_lengths($commentdata);
    if ($check_max_lengths instanceof WP_Error) {
        return $check_max_lengths;
    }

    if ($comment_content === '') {
        return new WP_Error('require_valid_comment', '<strong>Error:</strong> Please type your comment text.', 200);
    }

    $comment_id = wp_new_comment(wp_slash($commentdata), true);
    if ($comment_id instanceof WP_Error) {
        return $comment_id;
    }
    if (!$comment_id) {
        return new WP_Error('comment_save_error', 'The comment could not be saved. Please try again later.', 500);
    }

    return get_comment($comment_id) ?? new WP_Error('comment_save_error', 'The comment could not be saved.', 500);
}


/**
 * @param array<string, mixed> $commentdata Slashed.
 */
function wp_new_comment(array $commentdata, bool $wp_error = false): int|false|WP_Error {
    if (isset($commentdata['user_ID'])) {
        $commentdata['user_id'] = (int) $commentdata['user_ID'];
    }

    $commentdata = apply_filters('preprocess_comment', $commentdata);

    $commentdata['comment_post_ID'] = (int) $commentdata['comment_post_ID'];
    $commentdata['user_id'] = (int) ($commentdata['user_id'] ?? 0);
    $commentdata['comment_parent'] = isset($commentdata['comment_parent']) ? absint($commentdata['comment_parent']) : 0;
    if (!isset($commentdata['comment_author_IP'])) {
        $commentdata['comment_author_IP'] = $_SERVER['REMOTE_ADDR'] ?? '';
    }
    $commentdata['comment_author_IP'] = preg_replace('/[^0-9a-fA-F:., ]/', '', (string) $commentdata['comment_author_IP']);
    if (!isset($commentdata['comment_agent'])) {
        $commentdata['comment_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
    }
    $commentdata['comment_agent'] = substr((string) $commentdata['comment_agent'], 0, 254);
    if (empty($commentdata['comment_date'])) {
        $commentdata['comment_date'] = current_time('mysql');
    }
    if (empty($commentdata['comment_date_gmt'])) {
        $commentdata['comment_date_gmt'] = current_time('mysql', true);
    }
    if (empty($commentdata['comment_type'])) {
        $commentdata['comment_type'] = 'comment';
    }

    $commentdata = wp_filter_comment($commentdata);

    $commentdata['comment_approved'] = wp_allow_comment($commentdata, $wp_error);
    if ($commentdata['comment_approved'] instanceof WP_Error) {
        return $commentdata['comment_approved'];
    }

    $comment_id = wp_insert_comment($commentdata);
    do_action('comment_post', $comment_id, $commentdata['comment_approved'], $commentdata);
    return $comment_id;
}


/**
 * @param array<string, mixed> $commentdata
 * @return array<string, mixed>
 */
function wp_filter_comment(array $commentdata): array {
    $commentdata['user_id'] = apply_filters('pre_user_id', $commentdata['user_id'] ?? 0);
    $commentdata['comment_agent'] = apply_filters('pre_comment_user_agent', $commentdata['comment_agent'] ?? '');
    $commentdata['comment_author'] = apply_filters('pre_comment_author_name', $commentdata['comment_author'] ?? '');
    $commentdata['comment_content'] = apply_filters('pre_comment_content', $commentdata['comment_content'] ?? '');
    $commentdata['comment_author_IP'] = apply_filters('pre_comment_user_ip', $commentdata['comment_author_IP'] ?? '');
    $commentdata['comment_author_url'] = apply_filters('pre_comment_author_url', $commentdata['comment_author_url'] ?? '');
    $commentdata['comment_author_email'] = apply_filters('pre_comment_author_email', $commentdata['comment_author_email'] ?? '');
    $commentdata['filtered'] = true;
    return $commentdata;
}


/**
 * Whether any line of a newline-separated keys option appears in any of the given comment fields, as core's
 * check_comment() and wp_check_comment_disallowed_list() match them.
 *
 * @param array<int, string> $fields
 */
function respectify_test_stub_keys_match(string $option_name, array $fields): bool {
    $keys = array_filter(array_map('trim', explode("\n", (string) get_option($option_name, ''))));
    foreach ($keys as $key) {
        foreach ($fields as $field) {
            if (stripos($field, $key) !== false) {
                return true;
            }
        }
    }
    return false;
}


/**
 * @param array<string, mixed> $commentdata
 */
function wp_allow_comment(array $commentdata, bool $wp_error = false): int|string|WP_Error {
    // Duplicate check: the same text from the same author or email on the same post and parent, unless trashed
    $dupe_id = null;
    foreach (WordPressStubState::$comments as $existing_id => $existing) {
        if ((int) ($existing->comment_post_ID ?? 0) !== (int) $commentdata['comment_post_ID']
            || (int) ($existing->comment_parent ?? 0) !== (int) $commentdata['comment_parent']
            || (string) ($existing->comment_approved ?? '1') === 'trash'
            || wp_unslash((string) ($existing->comment_content ?? '')) !== wp_unslash((string) $commentdata['comment_content'])) {
            continue;
        }
        $same_author = (string) ($existing->comment_author ?? '') === (string) $commentdata['comment_author'];
        $same_email = $commentdata['comment_author_email'] !== '' && (string) ($existing->comment_author_email ?? '') === (string) $commentdata['comment_author_email'];
        if ($same_author || $same_email) {
            $dupe_id = $existing_id;
            break;
        }
    }
    $dupe_id = apply_filters('duplicate_comment_id', $dupe_id, $commentdata);
    if ($dupe_id) {
        do_action('comment_duplicate_trigger', $commentdata);
        $comment_duplicate_message = apply_filters('comment_duplicate_message', 'Duplicate comment detected; it looks as though you&#8217;ve already said that!');
        if ($wp_error) {
            return new WP_Error('comment_duplicate', $comment_duplicate_message, 409);
        }
        wp_die($comment_duplicate_message, 409);
    }

    do_action('check_comment_flood', $commentdata['comment_author_IP'], $commentdata['comment_author_email'], $commentdata['comment_date_gmt'], $wp_error);
    $is_flood = apply_filters('wp_is_comment_flood', false, $commentdata['comment_author_IP'], $commentdata['comment_author_email'], $commentdata['comment_date_gmt'], $wp_error);
    if ($is_flood) {
        $comment_flood_message = apply_filters('comment_flood_message', 'You are posting comments too quickly. Slow down.');
        return new WP_Error('comment_flood', $comment_flood_message, 429);
    }

    $comment_fields = [
        (string) $commentdata['comment_author'],
        (string) $commentdata['comment_author_email'],
        (string) $commentdata['comment_author_url'],
        (string) $commentdata['comment_content'],
        (string) $commentdata['comment_author_IP'],
        (string) $commentdata['comment_agent'],
    ];
    if (!empty($commentdata['user_id']) && current_user_can('moderate_comments')) {
        $approved = 1;
    } else {
        $needs_moderation = (int) get_option('comment_moderation', 0) === 1
            || respectify_test_stub_keys_match('moderation_keys', $comment_fields);
        $approved = $needs_moderation ? 0 : 1;
        if (respectify_test_stub_keys_match('disallowed_keys', $comment_fields)) {
            // EMPTY_TRASH_DAYS is 30 by default, so a disallowed comment goes to the trash
            $approved = 'trash';
        }
    }

    return apply_filters('pre_comment_approved', $approved, $commentdata);
}
