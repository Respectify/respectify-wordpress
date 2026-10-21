<?php
/**
 * Per-address rate limit on comment evaluations, so a script cannot spend the site owner's Respectify credit by
 * submitting comment after comment.
 *
 * @package    Respectify
 * @subpackage Respectify/includes
 */

namespace Respectify;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}


/**
 * The commenter's address as WordPress itself records it for a comment (wp_new_comment): REMOTE_ADDR, with
 * everything but address characters removed. Headers such as X-Forwarded-For are never read: the client sets them,
 * so a script could claim a fresh address on every request.
 *
 * @return string The address, or '' if there is none (eg WP-CLI).
 */
function respectify_get_comment_client_ip() {
    $remote_addr = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
    return (string) preg_replace('/[^0-9a-fA-F:., ]/', '', (string) $remote_addr);
}


/**
 * Use up one of an address's comment evaluations for the current window, if it has one left.
 *
 * The window is fixed: it starts with the address's first evaluation and lasts the window length. The address is
 * stored only as a keyed hash, in the transient's name, so the options table never holds commenters' addresses.
 * Transients are not atomic, so requests arriving at the same instant may each be counted from the same value; the
 * limit is a brake on scripted credit draining, not an exact quota.
 *
 * @param string $client_ip See respectify_get_comment_client_ip().
 * @return bool True if the comment may be evaluated, false if the address has used its allowance for this window.
 */
function respectify_consume_comment_evaluation_allowance($client_ip) {
    $max_evaluations = (int) apply_filters('respectify_comment_evaluations_per_window', COMMENT_EVALUATION_RATE_LIMIT_MAX);
    if ($max_evaluations < 1) {
        $max_evaluations = COMMENT_EVALUATION_RATE_LIMIT_MAX;
    }
    $window_seconds = (int) apply_filters('respectify_comment_evaluation_window_seconds', COMMENT_EVALUATION_RATE_LIMIT_WINDOW_SECONDS);
    if ($window_seconds < 1) {
        $window_seconds = COMMENT_EVALUATION_RATE_LIMIT_WINDOW_SECONDS;
    }

    $transient_name = 'respectify_rate_' . hash_hmac('sha256', $client_ip, wp_salt('nonce'));
    $now = time();
    $window = get_transient($transient_name);

    $is_window_current = is_array($window)
        && isset($window['started_at'], $window['count'])
        && $now - (int) $window['started_at'] < $window_seconds;
    if (!$is_window_current) {
        set_transient($transient_name, array('started_at' => $now, 'count' => 1), $window_seconds);
        return true;
    }

    if ((int) $window['count'] >= $max_evaluations) {
        return false;
    }

    $window['count'] = (int) $window['count'] + 1;
    // Keep the window's original end rather than extending it with each evaluation
    set_transient($transient_name, $window, max(1, $window_seconds - ($now - (int) $window['started_at'])));
    return true;
}
