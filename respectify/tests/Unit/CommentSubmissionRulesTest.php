<?php

namespace Respectify\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Respectify\RespectifyWordpressPlugin;
use Respectify\Tests\Support\FakeRespectifyClient;
use Respectify\Tests\Support\TerminatedRequest;
use Respectify\Tests\Support\WordPressStubState;
use RespectifyScoper\Respectify\Schemas\MegaCallResult;

/**
 * Every comment, AJAX or not, goes through WordPress's own comment rules before Respectify is paid to evaluate it:
 * the post must accept comments from this visitor, the Discussion settings apply (registration, name and email,
 * manual approval, moderation and disallowed keys), the duplicate and flood checks and other plugins' comment
 * filters run, and one address can only have a handful of comments evaluated a minute. A comment refused by any of
 * those never reaches the API, so it costs the site owner no credit.
 *
 * The AJAX tests submit as the front-end script does, to ajax_submit_comment(). The other tests submit as
 * wp-comments-post.php does, to wp_handle_comment_submission(). Either way the plugin's preprocess_comment filter
 * is registered just as the plugin's constructor registers it.
 *
 * NOTE: some refusals log messages that look like errors. They are EXPECTED.
 */
final class CommentSubmissionRulesTest extends TestCase {

    private const POST_ID = 42;
    private const MISSING_POST_ID = 4242;
    private const VISITOR_IP = '198.51.100.23';
    private const OTHER_VISITOR_IP = '198.51.100.99';

    /** The default rate limit: this many comments evaluated per address per window. */
    private const DEFAULT_EVALUATIONS_PER_WINDOW = 5;
    private const DEFAULT_WINDOW_SECONDS = 60;

    private string|false $previous_error_log;


    protected function setUp(): void {
        WordPressStubState::reset();
        WordPressStubState::$options['admin_email'] = 'site-admin@example.test';
        WordPressStubState::$options[\Respectify\OPTION_ASSESSMENT_SETTINGS] = [
            'assess_health' => true,
            'check_relevance' => false,
            'check_spam' => true,
            'check_dogwhistle' => false,
        ];
        WordPressStubState::addPost(self::POST_ID);
        WordPressStubState::$post_fields[self::POST_ID]['post_content'] = 'The article.';
        WordPressStubState::$post_meta[self::POST_ID]['_respectify_article_id'] = 'test-article-context-id';
        $_POST = [];
        $_SERVER['REMOTE_ADDR'] = self::VISITOR_IP;
        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REQUEST_METHOD'], $GLOBALS['pagenow']);

        // Refusals are logged; keep that out of the test output
        $this->previous_error_log = ini_set('error_log', '/dev/null');
    }


    protected function tearDown(): void {
        ini_set('error_log', $this->previous_error_log === false ? '' : $this->previous_error_log);
        $_POST = [];
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REQUEST_METHOD'], $GLOBALS['pagenow']);
    }


    public function testAjaxSubmitComment_NonexistentPost_RefusedWithoutApiCall(): void {
        // Without a cached article ID the API would first be asked to create one for the missing post's empty content
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $termination = $this->submitAjax($plugin, ['comment_post_ID' => (string) self::MISSING_POST_ID]);

        $this->assertRefusedWithoutApiCall($termination, $client);
        $this->assertSame([], $client->init_topic_texts, 'No article context should be created for a missing post');
        $this->assertSame([], WordPressStubState::$sent_mail, 'The admin should not be emailed about a missing post');
        $this->assertArrayNotHasKey('respectify_api_error', WordPressStubState::$transients, 'No API error should be reported');
    }


    public function testAjaxSubmitComment_CommentsClosed_RefusedWithoutApiCall(): void {
        WordPressStubState::addPost(self::POST_ID, ['comment_status' => 'closed']);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
        $this->assertStringContainsString('closed', $termination->response_payload['message'], 'The commenter should be told comments are closed');
    }


    public function testAjaxSubmitComment_DraftPost_RefusedWithoutApiCall(): void {
        WordPressStubState::addPost(self::POST_ID, ['post_status' => 'draft']);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAjaxSubmitComment_PrivatePostLoggedOut_RefusedWithoutApiCall(): void {
        WordPressStubState::addPost(self::POST_ID, ['post_status' => 'private']);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAjaxSubmitComment_PasswordProtectedPostNotUnlocked_RefusedWithoutApiCall(): void {
        WordPressStubState::addPost(self::POST_ID, ['post_password' => 'secret']);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAjaxSubmitComment_RegistrationRequiredAndLoggedOut_RefusedWithoutApiCall(): void {
        WordPressStubState::$options['comment_registration'] = 1;
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
        $this->assertStringContainsString('logged in', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_NameAndEmailRequiredButMissing_RefusedWithoutApiCall(): void {
        WordPressStubState::$options['require_name_email'] = 1;
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client), ['author' => '', 'email' => '']);

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAjaxSubmitComment_Flood_RefusedWithoutApiCall(): void {
        add_filter('wp_is_comment_flood', static fn (): bool => true);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
        $this->assertStringContainsString('too quickly', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_Duplicate_RefusedWithoutApiCall(): void {
        WordPressStubState::$comments[7] = (object) [
            'comment_ID' => 7,
            'comment_post_ID' => self::POST_ID,
            'comment_parent' => 0,
            'comment_approved' => '1',
            'comment_author' => 'Visitor',
            'comment_author_email' => 'visitor@example.test',
            'comment_content' => 'A thoughtful point about the article.',
        ];
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertRefusedWithoutApiCall($termination, $client);
        $this->assertStringContainsString('Duplicate', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_DisallowedKey_StoredAsWordPressDecidesWithoutApiCall(): void {
        WordPressStubState::$options['disallowed_keys'] = "thoughtful";
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertSame([], $client->megacall_comments, 'A comment WordPress has already binned should not be evaluated');
        $this->assertSame('wp_send_json_success', $termination->terminating_function, 'WordPress accepts the submission, as it would without the plugin');
        $this->assertCount(1, WordPressStubState::$inserted_comments);
        $this->assertSame('trash', WordPressStubState::$inserted_comments[0]['comment_approved'], 'WordPress\'s verdict should be kept');
        $this->assertFalse($termination->response_payload['is_approved'], 'The commenter should not be told it was posted');
    }


    public function testAjaxSubmitComment_SpamFlaggedByAnotherPlugin_NotEvaluated(): void {
        // An anti-spam plugin such as Akismet gives its verdict through pre_comment_approved
        add_filter('pre_comment_approved', static fn (): string => 'spam', 99);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertSame([], $client->megacall_comments, 'Spam another plugin caught should not cost Respectify credit');
        $this->assertSame('wp_send_json_success', $termination->terminating_function);
        $this->assertSame('spam', WordPressStubState::$inserted_comments[0]['comment_approved']);
    }


    public function testAjaxSubmitComment_ManualApprovalOn_EvaluatedThenHeldForModeration(): void {
        WordPressStubState::$options['comment_moderation'] = 1;
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertCount(1, $client->megacall_comments, 'The comment should be evaluated once');
        $this->assertSame('wp_send_json_success', $termination->terminating_function);
        $this->assertCount(1, WordPressStubState::$inserted_comments);
        $this->assertSame(0, WordPressStubState::$inserted_comments[0]['comment_approved'], 'A comment Respectify passes still waits for manual approval');
        $this->assertFalse($termination->response_payload['is_approved']);
        $this->assertStringContainsString('awaiting moderation', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_ModerationKey_EvaluatedThenHeldForModeration(): void {
        WordPressStubState::$options['moderation_keys'] = "article";
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertSame('wp_send_json_success', $termination->terminating_function);
        $this->assertSame(0, WordPressStubState::$inserted_comments[0]['comment_approved'], 'A moderation key should hold the comment');
    }


    public function testAjaxSubmitComment_CleanComment_EvaluatedOnceAndPublishedThroughWordPress(): void {
        $filtered_by_other_plugin = [];
        add_filter('preprocess_comment', static function (array $commentdata) use (&$filtered_by_other_plugin): array {
            $filtered_by_other_plugin[] = $commentdata['comment_content'];
            return $commentdata;
        }, 1);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertSame('wp_send_json_success', $termination->terminating_function);
        $this->assertCount(1, $client->megacall_comments, 'The API should be called exactly once, not again by the plugin\'s own filter');
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'The comment should be stored once');
        $this->assertSame(1, WordPressStubState::$inserted_comments[0]['comment_approved']);
        $this->assertSame('respectify_approved', WordPressStubState::$inserted_comments[0]['comment_type']);
        $this->assertArrayHasKey('respectify_evaluation', WordPressStubState::$inserted_comments[0]['comment_meta']);
        $this->assertSame(['A thoughtful point about the article.'], $filtered_by_other_plugin, 'Other plugins\' comment filters should run');
        $this->assertTrue($termination->response_payload['is_approved']);
    }


    public function testAjaxSubmitComment_SentBackForRevision_NotStoredAndFeedbackEscaped(): void {
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('<script>alert(1)</script> is hostile.'));

        $termination = $this->submitAjax($this->createPlugin($client));

        $this->assertSame('wp_send_json_error', $termination->terminating_function, 'A comment sent back is refused');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'A comment sent back for revision is not stored');
        $this->assertStringContainsString('respectify-feedback', $termination->response_payload['message'], 'The feedback is shown in the front-end\'s error shape');
        $this->assertStringNotContainsString('<script>', $termination->response_payload['message'], 'AI feedback is escaped');
        $this->assertStringContainsString('&lt;script&gt;', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_InvalidNonce_RefusedWithoutApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $termination = $this->submitAjax($this->createPlugin($client), ['respectify_nonce' => 'forged']);

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAjaxSubmitComment_RateLimit_RefusesWithoutApiCallOncePerIpAllowanceIsUsed(): void {
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('Hostile.'));
        $plugin = $this->createPlugin($client);

        for ($attempt = 1; $attempt <= self::DEFAULT_EVALUATIONS_PER_WINDOW; $attempt++) {
            $this->submitAjax($plugin, ['comment_content' => "Revised attempt {$attempt}."]);
            $this->assertCount($attempt, $client->megacall_comments, "Attempt {$attempt} should be evaluated");
        }
        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW, $client->megacall_comments);

        $termination = $this->submitAjax($plugin, ['comment_content' => 'One attempt too many.']);

        $this->assertSame('wp_send_json_error', $termination->terminating_function);
        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW, $client->megacall_comments, 'The attempt over the limit should not reach the API');
        $this->assertStringContainsString('too quickly', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_RateLimit_KeysOnRemoteAddrNotForwardedHeader(): void {
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('Hostile.'));
        $plugin = $this->createPlugin($client);
        $this->useUpRateLimit($plugin);

        // A script choosing a fresh X-Forwarded-For each time is still the same client
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.' . random_int(1, 254);
        $this->submitAjax($plugin, ['comment_content' => 'Spoofed forwarding header.']);
        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW, $client->megacall_comments, 'A forwarded-for header should not reset the limit');

        // A different connecting address has its own allowance
        $_SERVER['REMOTE_ADDR'] = self::OTHER_VISITOR_IP;
        $this->submitAjax($plugin, ['comment_content' => 'Another visitor.']);
        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW + 1, $client->megacall_comments, 'Another address should be evaluated');
    }


    public function testAjaxSubmitComment_RateLimit_StoresNoRawIpAddress(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::cleanMegaCallResult()));

        $this->submitAjax($plugin);

        $this->assertNotSame([], WordPressStubState::$transients, 'The rate limit should be recorded');
        $this->assertStringNotContainsString(self::VISITOR_IP, (string) json_encode(WordPressStubState::$transients), 'The visitor\'s address should not be stored');
        $this->assertStringNotContainsString(self::VISITOR_IP, implode(' ', array_keys(WordPressStubState::$transients)));
    }


    public function testAjaxSubmitComment_RateLimitWindowOver_EvaluatesAgain(): void {
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('Hostile.'));
        $plugin = $this->createPlugin($client);
        $this->useUpRateLimit($plugin);

        // Move the recorded window into the past, as the passing of time would
        foreach (WordPressStubState::$transients as $name => $window) {
            if (is_array($window) && isset($window['started_at'])) {
                WordPressStubState::$transients[$name]['started_at'] = time() - self::DEFAULT_WINDOW_SECONDS - 1;
            }
        }
        $this->submitAjax($plugin, ['comment_content' => 'After waiting.']);

        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW + 1, $client->megacall_comments, 'A new window should allow evaluation again');
    }


    public function testCommentFormPost_Flood_RefusedBeforeApiCall(): void {
        // WordPress applies preprocess_comment before its flood check, so the plugin must not spend credit first
        add_filter('wp_is_comment_flood', static fn (): bool => true);
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $outcome = $this->submitCommentForm($plugin);

        $this->assertSame([], $client->megacall_comments, 'A flood should not reach the API');
        $this->assertNotInstanceOf(\stdClass::class, $outcome, 'The flood should not be stored');
        $this->assertSame([], WordPressStubState::$inserted_comments);
    }


    public function testCommentFormPost_Duplicate_RefusedBeforeApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);
        $this->submitCommentForm($plugin);
        $this->assertCount(1, $client->megacall_comments);

        $this->submitCommentForm($plugin);

        $this->assertCount(1, $client->megacall_comments, 'A duplicate should not reach the API');
        $this->assertCount(1, WordPressStubState::$inserted_comments);
    }


    public function testCommentFormPost_RateLimit_RefusesWithoutApiCallOncePerIpAllowanceIsUsed(): void {
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('Hostile.'));
        $plugin = $this->createPlugin($client);
        for ($attempt = 1; $attempt <= self::DEFAULT_EVALUATIONS_PER_WINDOW; $attempt++) {
            $this->submitCommentForm($plugin, "Revised attempt {$attempt}.");
        }

        $outcome = $this->submitCommentForm($plugin, 'One attempt too many.');

        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW, $client->megacall_comments, 'The attempt over the limit should not reach the API');
        $this->assertInstanceOf(TerminatedRequest::class, $outcome);
        $this->assertSame('wp_die', $outcome->terminating_function);
        $this->assertStringContainsString('too quickly', (string) $outcome->response_payload);
    }


    public function testCommentFormPost_ManualApprovalOn_HeldForModeration(): void {
        WordPressStubState::$options['comment_moderation'] = 1;
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());

        $this->submitCommentForm($this->createPlugin($client));

        $this->assertCount(1, $client->megacall_comments);
        $this->assertSame(0, WordPressStubState::$inserted_comments[0]['comment_approved'], 'A comment Respectify passes still waits for manual approval');
    }


    /*
     * Which comments Respectify sees. It evaluates (and rate limits, and requires its nonce on) only submissions
     * from the public comment form: the plugin's AJAX action and the form POST to wp-comments-post.php. Every other
     * comment WordPress stores - admin replies, REST API comments, pingbacks and trackbacks, WooCommerce reviews
     * and comments other code creates with wp_new_comment() - is stored as if the plugin were not installed.
     */


    public function testAdminReplyFromEditCommentsScreen_StoredUntouchedWithoutApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        $this->actAsAdministrator();
        // wp_ajax_replyto_comment(): an admin-ajax.php POST with WordPress's own nonce, not the plugin's
        WordPressStubState::$is_doing_ajax = true;
        $GLOBALS['pagenow'] = 'admin-ajax.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'action' => 'replyto-comment',
            '_ajax_nonce-replyto-comment' => 'core-replyto-nonce',
            'comment_post_ID' => (string) self::POST_ID,
            'comment_ID' => '7',
            'content' => 'Thanks, fixed now.',
        ];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Logged In User',
            'comment_author_email' => 'logged-in-user@example.test',
            'comment_author_url' => '',
            'comment_content' => 'Thanks, fixed now.',
            'comment_type' => '',
            'comment_parent' => 7,
            'user_ID' => 1,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    public function testRestApiComment_StoredUntouchedWithoutApiCall(): void {
        // Core's comments endpoint stores with wp_insert_comment(); a REST route that uses wp_new_comment() (a
        // plugin's, or the mobile app's through one) must not be refused for lacking the comment form's nonce
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        $this->actAsAdministrator();
        $GLOBALS['pagenow'] = 'index.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Logged In User',
            'comment_author_email' => 'logged-in-user@example.test',
            'comment_author_url' => '',
            'comment_content' => 'Posted from the app.',
            'comment_type' => 'comment',
            'comment_parent' => 0,
            'user_id' => 1,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pingbackAndTrackbackProvider(): array {
        return [
            'pingback through xmlrpc.php' => ['pingback', 'xmlrpc.php'],
            'trackback through wp-trackback.php' => ['trackback', 'wp-trackback.php'],
        ];
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('pingbackAndTrackbackProvider')]
    public function testPingbackOrTrackback_StoredUntouchedWithoutApiCall(string $comment_type, string $script): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        $GLOBALS['pagenow'] = $script;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['title' => 'Linking post', 'url' => 'https://linking.example.test/post', 'blog_name' => 'Linking blog'];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Linking blog',
            'comment_author_email' => '',
            'comment_author_url' => 'https://linking.example.test/post',
            'comment_content' => '[...] an excerpt of the linking post [...]',
            'comment_type' => $comment_type,
            'comment_parent' => 0,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    public function testWooCommerceReviewInsertedWithWpNewComment_StoredUntouchedWithoutApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        WordPressStubState::addPost(self::POST_ID, ['post_type' => 'product']);
        $GLOBALS['pagenow'] = 'admin.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Verified Buyer',
            'comment_author_email' => 'buyer@example.test',
            'comment_author_url' => '',
            'comment_content' => 'Works as described.',
            'comment_type' => 'review',
            'comment_parent' => 0,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    public function testProgrammaticWpNewComment_StoredUntouchedWithoutApiCall(): void {
        // Another plugin, an import or a cron job creating a comment: no form, no POST, no nonce
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        $GLOBALS['pagenow'] = 'wp-cron.php';
        $_POST = [];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Importer',
            'comment_author_email' => 'importer@example.test',
            'comment_author_url' => '',
            'comment_content' => 'Imported from the old site.',
            'comment_type' => 'comment',
            'comment_parent' => 0,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    public function testCommentFormPost_MissingNonce_RefusedWithoutApiCall(): void {
        // Leaving the nonce out must not be a way to skip Respectify: whether a comment is a public form
        // submission is decided by the script and the comment handling WordPress ran, never by the nonce
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $outcome = $this->submitCommentForm($plugin, 'A thoughtful point about the article.', ['respectify_nonce' => null]);

        $this->assertInstanceOf(TerminatedRequest::class, $outcome, 'The submission should be refused');
        $this->assertSame('wp_die', $outcome->terminating_function);
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    public function testCommentFormPost_InvalidNonce_RefusedWithoutApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $outcome = $this->submitCommentForm($plugin, 'A thoughtful point about the article.', ['respectify_nonce' => 'forged']);

        $this->assertInstanceOf(TerminatedRequest::class, $outcome, 'The submission should be refused');
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    public function testCommentFormPost_ValidNonce_EvaluatedAndStored(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $outcome = $this->submitCommentForm($plugin);

        $this->assertNotInstanceOf(TerminatedRequest::class, $outcome, 'A clean comment should be stored');
        $this->assertCount(1, $client->megacall_comments, 'The comment should be evaluated once');
        $this->assertCount(1, WordPressStubState::$inserted_comments);
        $this->assertSame('respectify_approved', WordPressStubState::$inserted_comments[0]['comment_type']);
    }


    public function testCommentFormPost_PingbackTypeInPostWithoutNonce_StillRefused(): void {
        // wp_handle_comment_submission() sets the type itself; a visitor's POST cannot make a form comment a pingback
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $outcome = $this->submitCommentForm($plugin, 'A thoughtful point about the article.', ['comment_type' => 'pingback', 'respectify_nonce' => null]);

        $this->assertInstanceOf(TerminatedRequest::class, $outcome, 'The submission should still need the nonce');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    public function testWpHandleCommentSubmissionFromAnotherScript_MissingNonce_RefusedWithoutApiCall(): void {
        // A visitor's submission handed to WordPress's comment handling by some other entry point (another plugin's
        // AJAX comment form, say) is still a public comment form submission
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        WordPressStubState::$is_doing_ajax = true;
        $GLOBALS['pagenow'] = 'admin-ajax.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'another_plugins_comment_form', 'comment_post_ID' => (string) self::POST_ID, 'comment' => 'Hello.'];

        try {
            wp_handle_comment_submission(['comment_post_ID' => self::POST_ID, 'author' => 'Visitor', 'email' => 'visitor@example.test', 'comment' => 'Hello.']);
            $this->fail('The submission should have been refused');
        } catch (TerminatedRequest $termination) {
            $this->assertSame('wp_send_json_error', $termination->terminating_function);
        }
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    public function testWpNewCommentDuringCommentFormRequest_MissingNonce_RefusedWithoutApiCall(): void {
        // On wp-comments-post.php every comment is the visitor's, even one stored without going through
        // wp_handle_comment_submission()
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $this->createPlugin($client);
        $GLOBALS['pagenow'] = 'wp-comments-post.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [];

        try {
            wp_new_comment(wp_slash([
                'comment_post_ID' => self::POST_ID,
                'comment_author' => 'Visitor',
                'comment_author_email' => 'visitor@example.test',
                'comment_author_url' => '',
                'comment_content' => 'Hello.',
                'comment_type' => 'comment',
                'comment_parent' => 0,
            ]), true);
            $this->fail('The comment should have been refused');
        } catch (TerminatedRequest $termination) {
            $this->assertSame('wp_die', $termination->terminating_function);
        }
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    public function testAjaxSubmitComment_MissingNonce_RefusedWithoutApiCall(): void {
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);

        $termination = $this->submitAjax($plugin, ['respectify_nonce' => '']);

        $this->assertRefusedWithoutApiCall($termination, $client);
    }


    public function testAdminReply_AfterVisitorUsedRateLimit_StillStoredWithoutApiCall(): void {
        // A visitor at the same address (an office, say) using up the allowance must not hold up admin replies
        $client = new FakeRespectifyClient(self::reviseMegaCallResult('Hostile.'));
        $plugin = $this->createPlugin($client);
        $this->useUpRateLimit($plugin);
        $this->actAsAdministrator();
        WordPressStubState::$is_doing_ajax = true;
        $GLOBALS['pagenow'] = 'admin-ajax.php';
        $_POST = ['action' => 'replyto-comment'];

        $this->storeCommentOutsideCommentForm([
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Logged In User',
            'comment_author_email' => 'logged-in-user@example.test',
            'comment_author_url' => '',
            'comment_content' => 'An admin reply.',
            'comment_type' => '',
            'comment_parent' => 0,
            'user_ID' => 1,
        ]);

        $this->assertCount(self::DEFAULT_EVALUATIONS_PER_WINDOW, $client->megacall_comments, 'The admin reply should not be evaluated');
        $this->assertCount(1, WordPressStubState::$inserted_comments);
    }


    public function testAdminReply_AfterAjaxSubmissionRefusedByWordPress_StoredWithoutApiCall(): void {
        // The refused submission's mark must not carry over to the next comment the plugin instance sees
        WordPressStubState::$options['require_name_email'] = 1;
        $client = new FakeRespectifyClient(self::cleanMegaCallResult());
        $plugin = $this->createPlugin($client);
        $termination = $this->submitAjax($plugin, ['author' => '', 'email' => '']);
        $this->assertSame('wp_send_json_error', $termination->terminating_function, 'WordPress should refuse the submission');
        $this->actAsAdministrator();
        $GLOBALS['pagenow'] = 'admin-ajax.php';
        $_POST = ['action' => 'replyto-comment'];
        $commentdata = [
            'comment_post_ID' => self::POST_ID,
            'comment_author' => 'Logged In User',
            'comment_author_email' => 'logged-in-user@example.test',
            'comment_author_url' => '',
            'comment_content' => 'An admin reply.',
            'comment_type' => '',
            'comment_parent' => 0,
            'user_ID' => 1,
        ];

        $comment_id = $this->storeCommentOutsideCommentForm($commentdata);

        $this->assertStoredUntouchedWithoutApiCall($comment_id, $commentdata, $client);
    }


    private function actAsAdministrator(): void {
        WordPressStubState::$current_user_id = 1;
        WordPressStubState::$current_user_capabilities = ['moderate_comments', 'edit_comment', 'edit_post', 'read_post'];
    }


    private function useUpRateLimit(RespectifyWordpressPlugin $plugin): void {
        for ($attempt = 1; $attempt <= self::DEFAULT_EVALUATIONS_PER_WINDOW; $attempt++) {
            $this->submitAjax($plugin, ['comment_content' => "Revised attempt {$attempt}."]);
        }
    }


    private function assertRefusedWithoutApiCall(TerminatedRequest $termination, FakeRespectifyClient $client): void {
        $this->assertSame('wp_send_json_error', $termination->terminating_function, 'The submission should be refused');
        $this->assertIsArray($termination->response_payload);
        $this->assertIsString($termination->response_payload['message'] ?? null, 'The front-end shows data.message');
        $this->assertNotSame('', $termination->response_payload['message']);
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], $client->init_topic_texts, 'No article context should be created');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'Nothing should be stored');
    }


    private function createPlugin(FakeRespectifyClient $client): RespectifyWordpressPlugin {
        // The real constructor registers WordPress hooks and builds a live API client; neither is wanted here.
        $plugin_class = new \ReflectionClass(RespectifyWordpressPlugin::class);
        $plugin = $plugin_class->newInstanceWithoutConstructor();
        $plugin_class->getProperty('respectify_client')->setValue($plugin, $client);
        $plugin_class->getProperty('version')->setValue($plugin, 'test');
        // As the constructor registers them
        $plugin->register_comment_submission_hooks();
        return $plugin;
    }


    /**
     * Submit as the front-end script does.
     *
     * @param array<string, string> $overrides Fields of the POST to change.
     */
    private function submitAjax(RespectifyWordpressPlugin $plugin, array $overrides = []): TerminatedRequest {
        WordPressStubState::$is_doing_ajax = true;
        $_POST = array_merge([
            'action' => 'respectify_submit_comment',
            'respectify_nonce' => 'valid-test-nonce',
            'comment_post_ID' => (string) self::POST_ID,
            'comment_parent' => '0',
            'author' => 'Visitor',
            'email' => 'visitor@example.test',
            'url' => '',
            'comment_content' => 'A thoughtful point about the article.',
        ], $overrides);
        try {
            $plugin->ajax_submit_comment();
        } catch (TerminatedRequest $termination) {
            return $termination;
        }
        $this->fail('ajax_submit_comment should have ended the request');
    }


    /**
     * Submit as the comment form does without JavaScript: the browser POSTs to wp-comments-post.php, which WordPress
     * identifies as $pagenow, and that script hands the POST to WordPress.
     *
     * @param array<string, string|null> $post_overrides Fields of the POST to change; null leaves a field out.
     * @return object|TerminatedRequest The stored comment, WordPress's WP_Error, or the request the plugin ended.
     */
    private function submitCommentForm(RespectifyWordpressPlugin $plugin, string $comment_text = 'A thoughtful point about the article.', array $post_overrides = []): object {
        WordPressStubState::$is_doing_ajax = false;
        $GLOBALS['pagenow'] = 'wp-comments-post.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array_filter(array_merge([
            'respectify_nonce' => 'valid-test-nonce',
            'comment_post_ID' => (string) self::POST_ID,
            'comment_parent' => '0',
            'author' => 'Visitor',
            'email' => 'visitor@example.test',
            'url' => '',
            'comment' => $comment_text,
        ], $post_overrides), static fn (?string $value): bool => $value !== null);
        try {
            return wp_handle_comment_submission(wp_unslash($_POST));
        } catch (TerminatedRequest $termination) {
            return $termination;
        }
    }


    /**
     * Store a comment as WordPress code other than the public comment form does, by calling wp_new_comment()
     * directly, and fail the test if the plugin ends the request instead of letting WordPress store it.
     *
     * @param array<string, mixed> $commentdata Unslashed; slashed here as wp_new_comment expects.
     * @return int The new comment's ID.
     */
    private function storeCommentOutsideCommentForm(array $commentdata): int {
        try {
            $comment_id = wp_new_comment(wp_slash($commentdata), true);
        } catch (TerminatedRequest $termination) {
            $this->fail('The plugin ended a request that was not a public comment form submission, via '
                . $termination->terminating_function . ': ' . json_encode($termination->response_payload));
        }
        $this->assertIsInt($comment_id, 'WordPress should store the comment: ' . json_encode($comment_id));
        return $comment_id;
    }


    /**
     * The comment WordPress stored is exactly what it would have stored without the plugin: nothing evaluated,
     * nothing charged, no rate limit counted, the comment's type and content untouched.
     *
     * @param array<string, mixed> $commentdata What was passed to wp_new_comment (unslashed).
     */
    private function assertStoredUntouchedWithoutApiCall(int $comment_id, array $commentdata, FakeRespectifyClient $client): void {
        $this->assertSame([], $client->megacall_comments, 'The comment should not be evaluated');
        $this->assertSame([], $client->init_topic_texts, 'No article context should be created');
        $this->assertSame([], WordPressStubState::$transients, 'Nothing should be counted against a rate limit');
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'WordPress should store the comment once');
        $stored = WordPressStubState::$inserted_comments[0];
        $this->assertArrayHasKey($comment_id, WordPressStubState::$comments, 'The returned ID should be the stored comment\'s');
        $expected_type = ($commentdata['comment_type'] ?? '') === '' ? 'comment' : $commentdata['comment_type'];
        $this->assertSame($expected_type, $stored['comment_type'], 'The comment type should be left as the caller set it');
        $this->assertSame($commentdata['comment_content'], wp_unslash($stored['comment_content']), 'The content should be left alone');
        $this->assertArrayNotHasKey('comment_meta', $stored, 'No Respectify evaluation should be attached');
    }


    private static function cleanMegaCallResult(): MegaCallResult {
        return new MegaCallResult([
            'spam_check' => ['is_spam' => false, 'confidence' => 0.02, 'reasoning' => ''],
            'comment_score' => self::commentScore(['exceeds_tolerance' => false]),
        ]);
    }


    private static function reviseMegaCallResult(string $toxicity_explanation): MegaCallResult {
        return new MegaCallResult([
            'spam_check' => ['is_spam' => false, 'confidence' => 0.02, 'reasoning' => ''],
            'comment_score' => self::commentScore([
                'exceeds_tolerance' => true,
                'toxicity_score' => 0.9,
                'toxicity_explanation' => $toxicity_explanation,
            ]),
        ]);
    }


    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function commentScore(array $overrides): array {
        return array_merge([
            'logical_fallacies' => [],
            'objectionable_phrases' => [],
            'negative_tone_phrases' => [],
            'appears_low_effort' => false,
            'overall_score' => 4,
            'toxicity_score' => 0.05,
            'toxicity_explanation' => '',
            'exceeds_tolerance' => false,
        ], $overrides);
    }
}
