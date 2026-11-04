<?php

namespace Respectify\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Respectify\RespectifyWordpressPlugin;
use Respectify\Tests\Support\FakeRespectifyClient;
use Respectify\Tests\Support\TerminatedRequest;
use Respectify\Tests\Support\WordPressStubState;
use RespectifyScoper\Respectify\Exceptions\FreeAllowanceExhaustedException;
use RespectifyScoper\Respectify\Exceptions\PaymentRequiredException;
use RespectifyScoper\Respectify\Exceptions\RateLimitedException;
use RespectifyScoper\Respectify\Exceptions\RevisionLimitReachedException;
use RespectifyScoper\Respectify\Schemas\MegaCallResult;

/**
 * The free plan. When the account's free comments are used up, Respectify has stopped moderating: the comment goes
 * through untouched for WordPress to apply its own settings, the commenter sees no error, and the site owner gets a
 * persistent notice with the upgrade link (cleared when the account is moderating again). When a comment has been
 * revised as often as the plan allows, it is held for the moderators with a thank-you. A revision token issued with
 * revision feedback goes to the browser and comes back to the API with the revised comment. The pre-existing 402 for
 * a spent credit balance keeps holding the comment and telling the commenter it could not be processed.
 */
final class FreePlanTest extends TestCase {

    private const POST_ID = 42;
    private const ADMIN_EMAIL = 'site-admin@example.test';

    /** What secrets.token_urlsafe(32) produces: 43 URL-safe base64 characters. */
    private const TOKEN = 'Ab3-_cD9eFgHiJkLmNoPqRsTuVwXyZ0123456789abc';

    private const UPGRADE_URL = 'https://respectify.ai/dashboard/billing';

    private string|false $previous_error_log;


    protected function setUp(): void {
        WordPressStubState::reset();
        WordPressStubState::addPost(self::POST_ID);
        $_POST = ['respectify_nonce' => 'valid-test-nonce'];
        WordPressStubState::$options['admin_email'] = self::ADMIN_EMAIL;
        WordPressStubState::$options[\Respectify\OPTION_ASSESSMENT_SETTINGS] = [
            'assess_health' => true,
            'check_relevance' => false,
            'check_spam' => true,
            'check_dogwhistle' => false,
        ];
        WordPressStubState::$post_meta[self::POST_ID]['_respectify_article_id'] = 'test-article-context-id';
        // Stored and emailed data is inspected, not the log; keep log output out of the test run
        $this->previous_error_log = ini_set('error_log', '/dev/null');
    }


    protected function tearDown(): void {
        ini_set('error_log', $this->previous_error_log === false ? '' : $this->previous_error_log);
        $_POST = [];
    }


    // ----- Free comments used up: let the comment through, tell the site owner -----------------------------------

    public function testInterceptComment_FreeAllowanceExhausted_ReturnsTheCommentUntouched(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::allowanceExhausted()));
        $commentdata = self::commentData();

        $result = $plugin->intercept_comment($commentdata);

        $this->assertSame($commentdata, $result, 'The comment should go through exactly as submitted, for WordPress to apply its own settings');
        $this->assertSame([], WordPressStubState::$inserted_comments, 'The comment must not be held by the plugin');
        $this->assertArrayNotHasKey('respectify_api_error', WordPressStubState::$transients, 'This is not an API error for the "visitors may be unable to post" notice');
    }


    public function testInterceptComment_FreeAllowanceExhausted_SetsThePersistentNoticeWithTheUpgradeUrl(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::allowanceExhausted('https://app.respectify.ai/dashboard/billing/top-up')));

        $plugin->intercept_comment(self::commentData());

        $state = \Respectify\respectify_get_free_allowance_exhausted();
        $this->assertIsArray($state, 'The site owner should be told moderation has stopped');
        $this->assertSame('https://app.respectify.ai/dashboard/billing/top-up', $state['upgrade_url'], 'The notice should link to the upgrade URL the API gave');
        $this->assertNotSame('', $state['since']);
        $this->assertArrayHasKey(\Respectify\OPTION_FREE_ALLOWANCE_EXHAUSTED, WordPressStubState::$options, 'The state is an option, not an expiring transient');
    }


    public function testInterceptComment_FreeAllowanceExhausted_EmailsTheSiteOwnerOnce(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::allowanceExhausted()));

        $plugin->intercept_comment(self::commentData());
        $plugin->intercept_comment(self::commentData());

        $this->assertCount(1, WordPressStubState::$sent_mail, 'The email is rate limited like every error email');
        $email = WordPressStubState::$sent_mail[0];
        $this->assertSame(self::ADMIN_EMAIL, $email['to']);
        $this->assertStringContainsString('free comments are all used up', $email['message']);
        $this->assertStringContainsString(self::UPGRADE_URL, $email['message'], 'The email should say where to add credit');
        $this->assertStringContainsString('NOT being held', $email['message'], 'The email must not claim comments are being held');
        $this->assertStringNotContainsString('are being held for manual moderation', $email['message']);
    }


    public function testAjaxSubmitComment_FreeAllowanceExhausted_CommentIsStoredByWordPressAndCommenterSeesNoError(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::allowanceExhausted()));
        $this->submitAjaxComment();

        $termination = $this->runUntilTerminated(static fn () => $plugin->ajax_submit_comment());

        $this->assertSame('wp_send_json_success', $termination->terminating_function, 'The commenter must not be shown an error');
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'WordPress stores the comment itself');
        $stored = WordPressStubState::$inserted_comments[0];
        $this->assertSame(1, $stored['comment_approved'], 'With default Discussion settings WordPress publishes it');
        $this->assertArrayNotHasKey('comment_meta', $stored, 'No Respectify verdict or error is attached: it was not checked');
    }


    public function testPreprocessCommentNoJs_FreeAllowanceExhausted_ReturnsTheCommentForWordPress(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::allowanceExhausted()));
        $GLOBALS['pagenow'] = 'wp-comments-post.php';
        $commentdata = self::commentData();

        $result = $plugin->respectify_preprocess_comment_no_js($commentdata);

        unset($GLOBALS['pagenow']);
        $this->assertSame($commentdata, $result, 'The plain comment form gets the same let-through');
    }


    public function testInterceptComment_SuccessfulEvaluation_ClearsTheNotice(): void {
        \Respectify\respectify_record_free_allowance_exhausted(self::UPGRADE_URL);
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::cleanResult()));

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertIsArray($result, 'The comment is published');
        $this->assertFalse(\Respectify\respectify_get_free_allowance_exhausted(), 'The account is moderating again, so the notice goes');
    }


    public function testInterceptComment_FailureThatIsNotTheFreePlan_LeavesAnExistingNoticeAlone(): void {
        \Respectify\respectify_record_free_allowance_exhausted(self::UPGRADE_URL);
        $plugin = $this->createPlugin(new FakeRespectifyClient(new RateLimitedException('Too Many Requests (HTTP 429)', 429)));

        $plugin->intercept_comment(self::commentData());

        $this->assertIsArray(\Respectify\respectify_get_free_allowance_exhausted(), 'Only a successful evaluation shows the account is moderating again');
    }


    public function testSafeUpgradeUrl_OnlyRespectifyHttpsUrlsAreKept(): void {
        $this->assertSame('https://respectify.ai/dashboard/billing', \Respectify\respectify_safe_upgrade_url('https://respectify.ai/dashboard/billing'));
        $this->assertSame('https://app.respectify.ai/billing', \Respectify\respectify_safe_upgrade_url('https://app.respectify.ai/billing'));
        foreach (['http://respectify.ai/x', 'https://evil.example/respectify.ai', 'https://respectify.ai.evil.example/', 'javascript:alert(1)', '', null, 7] as $bad) {
            $this->assertSame(self::UPGRADE_URL, \Respectify\respectify_safe_upgrade_url($bad), 'Rejected: ' . var_export($bad, true));
        }
    }


    public function testGetFreeAllowanceExhausted_TamperedStoredUrl_FallsBackToTheBillingPage(): void {
        WordPressStubState::$options[\Respectify\OPTION_FREE_ALLOWANCE_EXHAUSTED] = ['upgrade_url' => 'https://evil.example/pay', 'since' => '2026-11-04 10:00:00'];

        $state = \Respectify\respectify_get_free_allowance_exhausted();

        $this->assertSame(self::UPGRADE_URL, $state['upgrade_url']);
    }


    // ----- The pre-existing 402 (credit balance spent) is unchanged ---------------------------------------------

    public function testInterceptComment_CreditBalanceSpent_IsStillHeldAndTheCommenterToldItCouldNotBeProcessed(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(new PaymentRequiredException('Payment Required (HTTP 402)', 402)));

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('api_error', $result->get_error_code());
        $this->assertStringContainsString('couldn\'t process your comment', $result->get_error_message());
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'The comment is held for moderation');
        $this->assertSame(0, WordPressStubState::$inserted_comments[0]['comment_approved']);
        $this->assertFalse(\Respectify\respectify_get_free_allowance_exhausted(), 'A spent balance is not the free plan running out');
        $this->assertArrayHasKey('respectify_api_error', WordPressStubState::$transients, 'The API error notice is stored as before');
    }


    // ----- Revision limit: hold for the moderators with a thank-you ---------------------------------------------

    public function testInterceptComment_RevisionLimitReached_HoldsTheCommentAndThanksTheCommenter(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(new RevisionLimitReachedException('Conflict (HTTP 409)', 409)));

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertInstanceOf(\WP_Error::class, $result, 'The request ends here: the comment is already stored');
        $this->assertSame(\Respectify\COMMENT_HELD_FOR_REVIEW, $result->get_error_code());
        $this->assertSame('Thanks, your comment has been sent to the moderators for review.', $result->get_error_message());
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'The comment is held for moderation');
        $held = WordPressStubState::$inserted_comments[0];
        $this->assertSame(0, $held['comment_approved'], 'Pending, for the moderators');
        $this->assertSame('revision_limit', $held['comment_meta']['respectify_held_reason']);
        $this->assertSame([], WordPressStubState::$sent_mail, 'Nothing is wrong, so the site owner is not emailed');
        $this->assertArrayNotHasKey('respectify_api_error', WordPressStubState::$transients, 'Nothing is wrong, so no error notice');
    }


    public function testAjaxSubmitComment_RevisionLimitReached_RespondsAsAnAcceptedCommentAwaitingModeration(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(new RevisionLimitReachedException('Conflict (HTTP 409)', 409)));
        $this->submitAjaxComment();

        $termination = $this->runUntilTerminated(static fn () => $plugin->ajax_submit_comment());

        $this->assertSame('wp_send_json_success', $termination->terminating_function, 'Not an error for the commenter');
        $this->assertSame('Thanks, your comment has been sent to the moderators for review.', $termination->response_payload['message']);
        $this->assertFalse($termination->response_payload['is_approved']);
        $this->assertCount(1, WordPressStubState::$inserted_comments, 'Held once, not stored again by WordPress');
    }


    public function testPreprocessCommentNoJs_RevisionLimitReached_ShowsTheThankYouNotTheRevisePage(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(new RevisionLimitReachedException('Conflict (HTTP 409)', 409)));
        $GLOBALS['pagenow'] = 'wp-comments-post.php';

        $termination = $this->runUntilTerminated(fn () => $plugin->respectify_preprocess_comment_no_js(self::commentData()));

        unset($GLOBALS['pagenow']);
        $this->assertSame('wp_die', $termination->terminating_function);
        $this->assertStringContainsString('sent to the moderators for review', $termination->response_payload);
        $this->assertStringNotContainsString('Please revise', $termination->response_payload);
    }


    // ----- Revision tokens: browser -> plugin -> API, and API -> plugin -> browser ---------------------------------

    public function testInterceptComment_PostedRevisionToken_IsPassedToTheClient(): void {
        $client = new FakeRespectifyClient(self::cleanResult());
        $plugin = $this->createPlugin($client);
        $_POST[\Respectify\REVISION_TOKEN_FIELD] = self::TOKEN;

        $plugin->intercept_comment(self::commentData());

        $this->assertSame([self::TOKEN], $client->megacall_revision_tokens, 'The revision should be tied to the comment it revises');
    }


    public function testInterceptComment_NoRevisionToken_PassesNull(): void {
        $client = new FakeRespectifyClient(self::cleanResult());
        $plugin = $this->createPlugin($client);

        $plugin->intercept_comment(self::commentData());

        $this->assertSame([null], $client->megacall_revision_tokens);
    }


    public function testInterceptComment_MalformedRevisionToken_IsDroppedNotSent(): void {
        $client = new FakeRespectifyClient(self::cleanResult());
        $plugin = $this->createPlugin($client);
        $_POST[\Respectify\REVISION_TOKEN_FIELD] = "not a token\r\nX-Injected: yes";

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertIsArray($result, 'The comment is evaluated as a new one');
        $this->assertSame([null], $client->megacall_revision_tokens);
    }


    public function testInterceptComment_ReviseVerdictWithToken_HandsTheTokenToTheBrowser(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::reviseResult(self::TOKEN)));

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(\Respectify\ACTION_REVISE, $result->get_error_code());
        $this->assertSame(['revision_token' => self::TOKEN], $result->get_error_data());
        $this->assertSame([], WordPressStubState::$inserted_comments, 'A comment sent back is not stored');
        $persisted = print_r([WordPressStubState::$options, WordPressStubState::$transients, WordPressStubState::$comment_meta, WordPressStubState::$post_meta], true);
        $this->assertStringNotContainsString(self::TOKEN, $persisted, 'The token is never persisted server-side');
    }


    public function testInterceptComment_ReviseVerdictWithoutToken_HandsNoToken(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::reviseResult(null)));

        $result = $plugin->intercept_comment(self::commentData());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(\Respectify\ACTION_REVISE, $result->get_error_code());
        $this->assertSame([], $result->get_error_data(), 'A paid account has no token to send');
    }


    public function testAjaxSubmitComment_ReviseVerdictWithToken_PutsTheTokenInTheErrorPayload(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::reviseResult(self::TOKEN)));
        $this->submitAjaxComment();

        $termination = $this->runUntilTerminated(static fn () => $plugin->ajax_submit_comment());

        $this->assertSame('wp_send_json_error', $termination->terminating_function, 'Revision feedback is shown as before');
        $this->assertSame(self::TOKEN, $termination->response_payload['revision_token'] ?? null, 'The script sends this back with the revision');
        $this->assertStringContainsString('respectify-feedback', $termination->response_payload['message']);
    }


    public function testAjaxSubmitComment_ReviseVerdictWithoutToken_HasNoTokenInThePayload(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::reviseResult(null)));
        $this->submitAjaxComment();

        $termination = $this->runUntilTerminated(static fn () => $plugin->ajax_submit_comment());

        $this->assertSame('wp_send_json_error', $termination->terminating_function);
        $this->assertArrayNotHasKey('revision_token', $termination->response_payload);
    }


    public function testPreprocessCommentNoJs_ReviseVerdictWithToken_FeedbackPageCarriesTheTokenAsAHiddenField(): void {
        $plugin = $this->createPlugin(new FakeRespectifyClient(self::reviseResult(self::TOKEN)));
        $GLOBALS['pagenow'] = 'wp-comments-post.php';

        $termination = $this->runUntilTerminated(fn () => $plugin->respectify_preprocess_comment_no_js(self::commentData()));

        unset($GLOBALS['pagenow']);
        $this->assertSame('wp_die', $termination->terminating_function);
        $page = $termination->response_payload;
        $this->assertStringContainsString('name="' . \Respectify\REVISION_TOKEN_FIELD . '" value="' . self::TOKEN . '"', $page, 'The plain form resubmits with the token');
        $this->assertStringContainsString('action="https://example.test/wp-comments-post.php"', $page);
        $this->assertStringContainsString('name="comment_post_ID" value="' . self::POST_ID . '"', $page);
        $this->assertStringContainsString('<textarea', $page, 'The comment can be edited on the page');
        $this->assertStringContainsString('name="respectify_nonce"', $page);
    }


    // ----- Helpers -----------------------------------------------------------------------------------------------

    private static function allowanceExhausted(string $upgrade_url = self::UPGRADE_URL): FreeAllowanceExhaustedException {
        return new FreeAllowanceExhaustedException('Payment Required (HTTP 402)', 402, [
            'error' => 'Free comment allowance used up',
            'code' => 402,
            'error_code' => 'free_allowance_exhausted',
            'upgrade_url' => $upgrade_url,
        ]);
    }


    private static function cleanResult(): MegaCallResult {
        return new MegaCallResult([
            'spam_check' => ['is_spam' => false, 'confidence' => 0.01, 'reasoning' => ''],
            'comment_score' => ['exceeds_tolerance' => false, 'toxicity_score' => 0.1, 'toxicity_explanation' => '', 'overall_score' => 4],
        ]);
    }


    private static function reviseResult(?string $revision_token): MegaCallResult {
        $result = new MegaCallResult([
            'spam_check' => ['is_spam' => false, 'confidence' => 0.01, 'reasoning' => ''],
            'comment_score' => ['exceeds_tolerance' => true, 'toxicity_score' => 0.9, 'toxicity_explanation' => 'The comment is hostile throughout.', 'overall_score' => 1],
        ]);
        $result->setRevisionToken($revision_token);
        return $result;
    }


    private function createPlugin(FakeRespectifyClient $client): RespectifyWordpressPlugin {
        // The real constructor registers WordPress hooks and builds a live API client; neither is wanted here.
        $plugin_class = new \ReflectionClass(RespectifyWordpressPlugin::class);
        $plugin = $plugin_class->newInstanceWithoutConstructor();
        $plugin_class->getProperty('respectify_client')->setValue($plugin, $client);
        $plugin_class->getProperty('version')->setValue($plugin, 'test');
        // As the constructor registers it: the AJAX handler reaches it through WordPress's comment handling
        add_filter('preprocess_comment', [$plugin, 'respectify_preprocess_comment_no_js']);
        return $plugin;
    }


    private function submitAjaxComment(): void {
        WordPressStubState::$is_doing_ajax = true;
        $_POST = array_merge($_POST, [
            'comment_post_ID' => (string) self::POST_ID,
            'author' => 'A commenter',
            'email' => 'commenter@example.test',
            'comment_content' => 'I think this is a fair point.',
        ]);
    }


    /**
     * The comment array WordPress hands to the preprocess_comment filter.
     *
     * @return array<string, mixed>
     */
    private static function commentData(): array {
        return [
            'comment_post_ID' => self::POST_ID,
            'comment_parent' => 0,
            'comment_author' => 'A commenter',
            'comment_author_email' => 'commenter@example.test',
            'comment_author_url' => '',
            'comment_content' => 'I think this is a fair point.',
            'comment_type' => '',
            'user_id' => 0,
        ];
    }


    /**
     * @param callable(): mixed $request_handler
     */
    private function runUntilTerminated(callable $request_handler): TerminatedRequest {
        try {
            $request_handler();
        } catch (TerminatedRequest $termination) {
            return $termination;
        }
        $this->fail('Request handler should have ended the request');
    }
}
