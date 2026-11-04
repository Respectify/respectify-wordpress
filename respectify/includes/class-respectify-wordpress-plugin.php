<?php
namespace Respectify;
use RespectifyScoper\Respectify\RespectifyClientAsync;
use RespectifyScoper\Respectify\Exceptions\FreeAllowanceExhaustedException;
use RespectifyScoper\Respectify\Exceptions\RevisionLimitReachedException;
use RespectifyScoper\Respectify\Schemas\CommentScore;
use RespectifyScoper\Respectify\Schemas\MegaCallResult;
use RespectifyScoper\Respectify\Schemas\DogwhistleResult;
use RespectifyScoper\Respectify\Moderation\HealthItem;
use RespectifyScoper\Respectify\Moderation\ModerationCategory;


/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       https://github.com/vintagedave
 * @since      1.0.0
 *
 * @package    Respectify
 * @subpackage Respectify/includes
 */


require_once plugin_dir_path(__FILE__) . 'respectify-utils.php';
require_once plugin_dir_path(__FILE__) . 'respectify-constants.php';
require_once plugin_dir_path(__FILE__) . 'respectify-comment-rate-limit.php';


/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    Respectify
 * @subpackage Respectify/includes
 * @author     David Millington <dave@respectify.ai>
 */
class RespectifyWordpressPlugin {

	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Respectify_Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $respectify    The string used to uniquely identify this plugin.
	 */
	protected $respectify;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;

	/**
	 * Respectify client: the PHP library instance for accessing the Respectify API.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      RespectifyClientAsync    $respectify_client    Respectify client.
	 */
	protected RespectifyClientAsync $respectify_client;

	/**
	 * Whether WordPress is handling a visitor's submission from the public comment form, so the next comment it
	 * stores is that submission. Set from the pre_comment_on_post action and by ajax_submit_comment(), and used up
	 * by the comment it marks; see is_public_comment_form_submission().
	 *
	 * @var bool
	 */
	private bool $is_handling_comment_form_submission = false;

	/**
	 * Define the core functionality of the plugin.
	 *
	 * Set the plugin name and the plugin version that can be used throughout the plugin.
	 * Load the dependencies, define the locale, and set the hooks for the admin area and
	 * the public-facing side of the site.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		$this->version = \Respectify\RESPECTIFY_VERSION;

		$this->load_dependencies();
		$this->set_locale();
		$this->define_admin_hooks();
		$this->define_public_hooks();

		$this->update_respectify_client();

		// Settings saved by versions before 0.4.0 become comment health levels, once
		\Respectify\respectify_migrate_comment_health_settings();

		$this->register_comment_submission_hooks();
		// JS and CSS must be included too
		add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts_and_styles'));

		// Nonce for the comment form
		add_action('comment_form_after_fields', [$this, 'add_comment_nonce']);
        add_action('comment_form_logged_in_after', [$this, 'add_comment_nonce']);

		// Update the Respectify client when the email and API key are changed
		add_action('update_option_respectify_email', array($this, 'update_respectify_client'));
        add_action('update_option_respectify_api_key_encrypted', array($this, 'update_respectify_client'));
		// and when the URL is changed!
		add_action('update_option_respectify_base_url', array($this, 'update_respectify_client'));
		add_action('update_option_respectify_api_version', array($this, 'update_respectify_client'));

		// Clear cached article IDs when credentials change. Article IDs are scoped on the
		// server to a specific account AND API key, so a different email or key orphans them.
		add_action('update_option_respectify_email', array($this, 'clear_article_ids_on_email_change'), 10, 2);
		add_action('update_option_respectify_api_key_encrypted', array($this, 'clear_article_ids_on_api_key_change'), 10, 2);
	}

	/**
	 * Register the hooks through which comments reach Respectify.
	 */
	public function register_comment_submission_hooks() {
		// The AJAX comment form, for logged-in and logged-out visitors
		add_action('wp_ajax_respectify_submit_comment', array($this, 'ajax_submit_comment'));
		add_action('wp_ajax_nopriv_respectify_submit_comment', array($this, 'ajax_submit_comment'));
		// Fired only by wp_handle_comment_submission(), which both comment form paths use: it marks the request as
		// a public comment form submission, the only kind Respectify evaluates
		add_action('pre_comment_on_post', array($this, 'mark_comment_form_submission'));
		// Every comment WordPress stores with wp_new_comment() passes this filter; it evaluates only comment form
		// submissions, so this one filter is where Respectify is called
		add_filter('preprocess_comment', array($this, 'respectify_preprocess_comment_no_js'));
	}

	/**
	 * The pre_comment_on_post action: WordPress is handling a visitor's comment form submission.
	 */
	public function mark_comment_form_submission() {
		$this->is_handling_comment_form_submission = true;
	}

	/**
	 * Whether a comment WordPress is about to store came from the public comment form, and so is Respectify's to
	 * evaluate, rate limit and check the nonce of. Every other comment is left to WordPress as if the plugin were
	 * not installed.
	 *
	 * The answer comes only from what the server knows about the request, never from the submission: in
	 * particular not from whether the plugin's nonce is present, or leaving the nonce out of a POST to
	 * wp-comments-post.php would skip Respectify. A comment is a form submission when either:
	 *
	 * - WordPress's comment form handling is running: wp_handle_comment_submission(), which wp-comments-post.php
	 *   always calls and ajax_submit_comment() calls too, fires pre_comment_on_post (it is fired nowhere else in
	 *   core) after its post checks and before wp_new_comment(). ajax_submit_comment() also sets the flag itself.
	 *   Another plugin handing a visitor's submission to wp_handle_comment_submission() is a form submission too.
	 *   The mark covers that one comment only, so it cannot make a later comment in the same request (an admin
	 *   reply, say) look like a form submission.
	 * - The script is wp-comments-post.php. WordPress sets $pagenow from PHP_SELF, the script the web server ran,
	 *   so any comment stored on that request is a visitor's.
	 *
	 * Neither holds for admin replies (admin-ajax.php's replyto-comment, which uses wp_new_comment() directly),
	 * the REST API (core's endpoint does not even apply preprocess_comment; a REST route that calls
	 * wp_new_comment() never fires pre_comment_on_post), XML-RPC, pingbacks and trackbacks, WooCommerce reviews
	 * added by code, and comments other plugins create with wp_new_comment(). A REST, XML-RPC or admin request is
	 * a POST, so the request method says nothing.
	 *
	 * Pingbacks and trackbacks are never form submissions whatever the request: they arrive through xmlrpc.php and
	 * wp-trackback.php, and wp_handle_comment_submission() always sets the type of a form comment itself, so a
	 * visitor cannot give a form comment one of those types. (A review WooCommerce types 'review' when it is
	 * posted through the product page's comment form is a form submission and is evaluated.)
	 *
	 * @param array<string, mixed> $commentdata The comment data passed to preprocess_comment.
	 * @return bool
	 */
	private function is_public_comment_form_submission(array $commentdata) {
		$comment_type = isset($commentdata['comment_type']) && is_string($commentdata['comment_type']) ? $commentdata['comment_type'] : '';
		if ($comment_type === 'pingback' || $comment_type === 'trackback') {
			return false;
		}

		// One submission marks one comment: anything else stored later in the request (by code reacting to the new
		// comment, say) is judged afresh
		if ($this->is_handling_comment_form_submission) {
			$this->is_handling_comment_form_submission = false;
			return true;
		}

		global $pagenow;
		return isset($pagenow) && $pagenow === 'wp-comments-post.php';
	}

    /**
     * Create or update the Respectify client instance.
     */
    public function update_respectify_client() {
		\Respectify\respectify_log('Updating Respectify client');
        $this->respectify_client = \Respectify\respectify_create_client();
    }

	/**
	 * Delete every cached Respectify article ID across all posts. Article IDs are scoped
	 * on the server to a specific account + API key, so they must be regenerated after a
	 * genuine credential change.
	 *
	 * @return int|false Number of rows deleted, or false on error.
	 */
	private function delete_all_cached_article_ids() {
		global $wpdb;
		$deleted = $wpdb->delete(
			$wpdb->postmeta,
			array('meta_key' => '_respectify_article_id'),
			array('%s')
		);
		\Respectify\respectify_log('Cleared ' . $deleted . ' cached article IDs due to credential change');
		return $deleted;
	}

	/**
	 * Clear cached article IDs when the account email actually changes.
	 *
	 * @param mixed $old_value The previous email.
	 * @param mixed $new_value The new email.
	 */
	public function clear_article_ids_on_email_change($old_value, $new_value) {
		if ($old_value === $new_value) {
			return;
		}
		$this->delete_all_cached_article_ids();
	}

	/**
	 * Clear cached article IDs when the API key actually changes.
	 *
	 * The key is stored encrypted with a random IV (see respectify_encrypt), so the stored
	 * ciphertext differs on every save even when the underlying key is unchanged. Comparing
	 * ciphertext would wipe every cached article ID on each settings save and force a costly
	 * re-init (a paid initTopic call) on the next comment for every post. Compare the
	 * DECRYPTED values instead, so we only clear on a real key change.
	 *
	 * @param mixed $old_value The previous encrypted API key.
	 * @param mixed $new_value The new encrypted API key.
	 */
	public function clear_article_ids_on_api_key_change($old_value, $new_value) {
		$old_plain = !empty($old_value) ? \Respectify\respectify_decrypt($old_value) : '';
		$new_plain = !empty($new_value) ? \Respectify\respectify_decrypt($new_value) : '';
		if ($old_plain === $new_plain) {
			return;
		}
		$this->delete_all_cached_article_ids();
	}

	/**
     * Adds a nonce field to the comment form for security.
     */
    public function add_comment_nonce() {
        wp_nonce_field('respectify_submit_comment', 'respectify_nonce');
    }

	/**
	 * Verifies the comment nonce.
	 *
	 * Terminates execution with an error if the nonce is invalid.
	 */
	private function verify_comment_nonce() {
		// Retrieve and sanitize the nonce from POST data
		$nonce = isset($_POST['respectify_nonce']) ? sanitize_text_field(wp_unslash($_POST['respectify_nonce'])) : '';

		// Verify the nonce
		if ( ! wp_verify_nonce($nonce, 'respectify_submit_comment') ) {
			\Respectify\respectify_log('Invalid nonce.');

			if ( wp_doing_ajax() ) {
				wp_send_json_error(['message' => 'Invalid nonce.']);
				wp_die(); // Terminate execution
			} else {
				wp_die(esc_html__('Invalid comment submission.', 'respectify'), 400);
			}
		}
	}

	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Include the following files that make up the plugin:
	 *
	 * - Respectify_Loader. Orchestrates the hooks of the plugin.
	 * - Respectify_i18n. Defines internationalization functionality.
	 * - RespectifyAdmin. Defines all hooks for the admin area.
	 * - Respectify_Public. Defines all hooks for the public side of the site.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {

		/**
		 * The class responsible for orchestrating the actions and filters of the
		 * core plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-respectify-loader.php';

		/**
		 * The class responsible for defining internationalization functionality
		 * of the plugin.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'includes/class-respectify-i18n.php';

		/**
		 * The class responsible for defining all actions that occur in the admin area.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'admin/class-respectify-admin.php';

		/**
		 * The class responsible for defining all actions that occur in the public-facing
		 * side of the site.
		 */
		require_once plugin_dir_path( dirname( __FILE__ ) ) . 'public/class-respectify-public.php';

		$this->loader = new Respectify_Loader();

	}

	/**
	 * Define the locale for this plugin for internationalization.
	 *
	 * Uses the Respectify_i18n class in order to set the domain and to register the hook
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function set_locale() {

		$plugin_i18n = new Respectify_i18n();

		$this->loader->add_action( 'plugins_loaded', $plugin_i18n, 'load_plugin_textdomain' );

	}

	/**
	 * Register all of the hooks related to the admin area functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_admin_hooks() {

		$plugin_admin = new Respectify_Admin( $this->get_respectify(), $this->get_version() );

		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_styles' );
		$this->loader->add_action( 'admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts' );

	}

	/**
	 * Register all of the hooks related to the public-facing functionality
	 * of the plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function define_public_hooks() {

		$plugin_public = new Respectify_Public( $this->get_respectify(), $this->get_version() );

		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_styles' );
		$this->loader->add_action( 'wp_enqueue_scripts', $plugin_public, 'enqueue_scripts' );

	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_respectify() {
		return 'respectify';
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    Respectify_Loader    Orchestrates the hooks of the plugin.
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}


	/**
	 * Generate the Respectify ID for a post or page, given its content.
	 *
	 * @return string The custom ID, as string UUID.
	 */
	public function generate_respectify_article_id($post_content) {
		// Generate a custom ID for the post
		$article_id = null;

        $promise = $this->respectify_client->initTopicFromText($post_content);
        $caughtException = null;

        $promise->then(
            function ($id) use (&$article_id) {
                \Respectify\respectify_log('In generate_respectify_article_id, got article ID: ' . $id);
				$article_id = $id;
            },
            function ($e) use (&$caughtException) {
				\Respectify\respectify_log('Exception in initTopicFromText: ' . \Respectify\respectify_describe_exception($e));
                $caughtException = $e;
            }
        );

        $this->respectify_client->run();

        if ($caughtException) {
            throw $caughtException;
        }

		// Never return (and therefore never cache) an empty/invalid article ID. If the
		// service resolved without an error but gave us nothing usable, treat that as a
		// failure so the caller holds the comment rather than caching a blank ID that
		// would trip the "article context must be provided" guard on every later comment.
		if (empty($article_id)) {
			throw new \UnexpectedValueException('Respectify did not return a valid article context ID');
		}

		\Respectify\respectify_log('In generate_respectify_article_id: Returning Respectify article ID: ' . $article_id);
		return $article_id;
	}

	/**
	 * Find or create a Respectify article ID for a post or page.
	 *
	 * @return string The custom ID, as string UUID.
	 */
	public function get_respectify_article_id($post_id) {
		// Check if the custom ID exists for the post
        $article_id = get_post_meta($post_id, '_respectify_article_id', true);
		\Respectify\respectify_log('Got article ID: -' . $article_id . '-');
		// Validate it really is a UUID
		//\Respectify\respectify_log('Checking article ID: ' . $article_id);

        // If the custom ID does not exist, create it and save it as post meta
        if (empty($article_id)) {
			\Respectify\respectify_log('Creating article ID for post ID: ' . $post_id);
			$post_content = get_post_field('post_content', $post_id);

            $article_id = $this->generate_respectify_article_id($post_content);
            // Only persist a non-empty ID. generate_respectify_article_id throws rather
            // than returning empty, but guard here too so we never cache a blank value.
            if (!empty($article_id)) {
                update_post_meta($post_id, '_respectify_article_id', $article_id);
            }
			\Respectify\respectify_log('Got NEW article ID: ' . $article_id);
        }
		// Checking it's a GUID
		\Respectify\respectify_log('Returning Respectify article ID: ' . $article_id);
		assert(!empty($article_id));

		return $article_id;
	}

	/**
	 * Get Wordpress's own ID for a post or page.
	 *
	 * @return string Wordpress post ID.
	 */
	public function get_post_id_from_comment($commentdata) {
		// Get the post ID from the comment
		if (isset($commentdata['comment_post_ID'])) {
            return $commentdata['comment_post_ID'];
        }

        return null;
	}


	/**
	 * Evaluate a comment made on a Wordpress post or page, given the Respectify article ID
	 * for that post/page and the comment text. Only the checks the site has turned on are
	 * requested; with none on, no API call is made and an evaluation with no findings is returned.
	 *
	 * @param string $respectify_article_id The Respectify article ID
	 * @param string $comment_text The comment text to evaluate
	 * @param string|null $reply_to_comment_text The text of the comment being replied to
	 * @param string|null $author_name The name of the comment author
	 * @param string|null $author_email The email of the comment author
	 * @param string|null $revision_token For a revised comment, the revision token the previous evaluation returned
	 *     (see respectify_posted_revision_token()), so a free-plan account is not charged a second free comment
	 * @return MegaCallResult The evaluated information for the comment
	 */
	public function evaluate_comment($respectify_article_id, $comment_text, $reply_to_comment_text = null, $author_name = null, $author_email = null, $revision_token = null) {
		\Respectify\respectify_log('Evaluating comment: article id: ' . $respectify_article_id . ', comment length: ' . strlen($comment_text) . ', has reply-to: ' . (empty($reply_to_comment_text) ? 'no' : 'yes'));

        // Prepend author information to the comment text - email addresses can be used for spam, for example
		// Should look like this:
		// Author: John Doe
		// Author email: john.doe@example.com
		// 
		// This is a test comment.
		// More comment text here... 
		
        $full_comment_text = $comment_text;
        if (!empty($author_name) || !empty($author_email)) {
            $full_comment_text = '';
            if (!empty($author_name)) {
                $full_comment_text .= "Author: " . $author_name . "\n";
            }
            if (!empty($author_email)) {
                $full_comment_text .= "Author email: " . $author_email . "\n";
            }
            $full_comment_text .= "\n" . $comment_text;
        }

        // Get assessment settings to determine which services to request
        $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);
        $services = array();

        // Check all enabled services based on user settings
        if ($assessment_settings['check_spam']) {
            $services[] = 'spam';
        }
        if ($assessment_settings['assess_health']) {
            $services[] = 'commentscore';
        }
        if ($assessment_settings['check_relevance'] && $respectify_article_id) {
            $services[] = 'relevance';
        }
        if (isset($assessment_settings['check_dogwhistle']) && $assessment_settings['check_dogwhistle'] && $respectify_article_id) {
            $services[] = 'dogwhistle';
        }

        // Every service is charged per use, so a check the site turned off is never requested. With no
        // check on there is nothing to ask the API: an evaluation with no findings publishes the comment
        // exactly as one that passed every check.
        if (empty($services)) {
            \Respectify\respectify_log('No checks are enabled - publishing without calling the API');
            return new MegaCallResult(array());
        }

        // Get banned topics if relevance checking is enabled and we have an article ID
        $banned_topics = null;
        if ($assessment_settings['check_relevance'] && $respectify_article_id) {
            $banned_topics_str = get_option(\Respectify\OPTION_BANNED_TOPICS, '');
            if (!empty($banned_topics_str)) {
                // Split by newlines and remove empty lines
                $banned_topics = array_values(array_filter(explode("\n", $banned_topics_str)));
                if (empty($banned_topics)) {
                    $banned_topics = null;
                }
            }
        }

        // Get sensitive topics and dogwhistle examples if dogwhistle checking is enabled
        $sensitive_topics = null;
        $dogwhistle_examples = null;
        if (in_array('dogwhistle', $services)) {
            $sensitive_topics_str = get_option(\Respectify\OPTION_SENSITIVE_TOPICS, '');
            if (!empty($sensitive_topics_str)) {
                $sensitive_topics = array_values(array_filter(explode("\n", $sensitive_topics_str)));
                if (empty($sensitive_topics)) {
                    $sensitive_topics = null;
                }
            }
            
            $dogwhistle_examples_str = get_option(\Respectify\OPTION_DOGWHISTLE_EXAMPLES, '');
            if (!empty($dogwhistle_examples_str)) {
                $dogwhistle_examples = array_values(array_filter(explode("\n", $dogwhistle_examples_str)));
                if (empty($dogwhistle_examples)) {
                    $dogwhistle_examples = null;
                }
            }
        }

        $promise = $this->respectify_client->megacall(
            comment: $full_comment_text,
            articleContextId: $respectify_article_id,
            services: $services,
            bannedTopics: $banned_topics,
            replyToComment: $reply_to_comment_text,
            sensitiveTopics: $sensitive_topics,
            dogwhistleExamples: $dogwhistle_examples,
            // Every comment health level, on every call: nothing is stored per API key. Only used with commentscore.
            tolerances: \Respectify\respectify_build_comment_health_tolerances(),
            // Ties a revision to the comment it revises, for the free plan's count. Null for a new comment.
            revisionToken: $revision_token
        );
        $caughtException = null;

		$res = null;

        $promise->then(
            function ($megaResult) use(&$res, &$caughtException) {
                if ($megaResult instanceof MegaCallResult) {
                    $res = $megaResult;
                } else {
                    $caughtException = new \UnexpectedValueException('Mega call result is not an instance of MegaCallResult');
                }
            },
            function ($e) use (&$caughtException) {
                $caughtException = $e;
            }
        );

        $this->respectify_client->run();

        if ($caughtException) {
            throw $caughtException;
        }

		return $res;
	}


	/**
	* Intercept and modify comments before they are inserted into the database.
	*
	* @param array $commentdata The comment data.
	* @return array Modified comment data.
	*/
	public function intercept_comment($commentdata) {
		// How this all works:
		// 1. Submission:
		//    The JavaScript code submits the comment via AJAX to ajax_submit_comment, which hands it to
		//    wp_handle_comment_submission exactly as wp-comments-post.php does for the plain comment form.
		// 2. WordPress's comment rules:
		//    WordPress checks the post accepts the comment (exists, open, not a draft or locked, registration, name
		//    and email), then wp_new_comment applies preprocess_comment, where respectify_preprocess_comment_no_js
		//    runs the duplicate, flood and approval checks and the rate limit before calling this method.
		// 3. intercept_comment method:
		//    Evaluates the comment and decides on an action: post, reject with feedback, or trash. See ACTION_ constants

		// Log the incoming comment data, but be careful not to log sensitive info
		$log_data = array(
			'post_id' => isset($commentdata['comment_post_ID']) ? $commentdata['comment_post_ID'] : 'missing',
			'parent_id' => isset($commentdata['comment_parent']) ? $commentdata['comment_parent'] : 'none',
			'content_length' => isset($commentdata['comment_content']) ? strlen($commentdata['comment_content']) : 0,
			'has_author' => isset($commentdata['comment_author']) && !empty($commentdata['comment_author']),
			'has_email' => isset($commentdata['comment_author_email']) && !empty($commentdata['comment_author_email']),
			'is_ajax' => wp_doing_ajax(),
			'timestamp' => current_time('mysql')
		);
		\Respectify\respectify_log('Processing comment: ' . wp_json_encode($log_data));

		// Verify nonce
		// This is ALREADY done in ajax_submit_comment, and in respectify_preprocess_comment_no_js
		// But no harm doing it here as well to be safe.
		$this->verify_comment_nonce();

		// Validate required fields - be flexible but log issues
		$missing_fields = array();
		if (empty($commentdata['comment_post_ID'])) {
			$missing_fields[] = 'post_ID';
		}
		if (empty($commentdata['comment_content'])) {
			$missing_fields[] = 'content';
		}
		if (!empty($missing_fields)) {
			\Respectify\respectify_log('Missing required fields: ' . implode(', ', $missing_fields));
			// Return an error if content is missing
			if (in_array('content', $missing_fields)) {
				return new \WP_Error('missing_content', 'Comment content is required.');
			}
			// Don't fail for other missing fields - WordPress will handle them
		}

		// Get assessment settings to determine which services we need
		$assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

		// Fetch the article context ID if ANY context-dependent check is enabled. Comment
		// quality scoring (assess_health), relevance, and dogwhistle all require the article
		// context on the server; spam does not. (Previously only relevance triggered this, so
		// a score- or dogwhistle-only configuration sent no context and tripped the server's
		// "article context must be provided" guard.) The ID is cached in post meta and only
		// generated when missing, so this stays cheap for repeat comments on the same post.
		$post_id = $commentdata['comment_post_ID'];
		$needs_article_context = !empty($assessment_settings['assess_health'])
			|| !empty($assessment_settings['check_relevance'])
			|| !empty($assessment_settings['check_dogwhistle']);
		$article_id = null;
		if ($needs_article_context) {
			try {
				$article_id = $this->get_respectify_article_id($post_id);
			} catch (\Exception $e) {
				\Respectify\respectify_log('Exception getting article ID: ' . \Respectify\respectify_describe_exception($e));
				return $this->handle_evaluation_failure($e, $commentdata);
			}

			if (!$article_id) {
				\Respectify\respectify_log('Invalid article ID: ' . $article_id);
				// Return an error
				return new \WP_Error('invalid_article_id', 'Invalid article ID.');
			}
		}

		// Wordpress adds slashes, so remove them before sanitising to avoid double slashes
		// Caught by words like "don't": visible to the user as "don\'t"
		$comment_text = sanitize_textarea_field(wp_unslash($commentdata['comment_content']));
		
		// Ensure we have valid comment text after sanitization
		if (empty($comment_text)) {
			\Respectify\respectify_log('Comment text is empty after sanitization');
			return new \WP_Error('empty_comment', 'Comment content is required.');
		}

		// Get the comment being replied to if this is a reply
		$reply_to_comment_text = null;
		if (!empty($commentdata['comment_parent'])) {
			$parent_comment = get_comment($commentdata['comment_parent']);
			if ($parent_comment) {
				// Verify parent comment belongs to the same post
				if ($parent_comment->comment_post_ID != $commentdata['comment_post_ID']) {
					\Respectify\respectify_log('Parent comment belongs to different post - ignoring parent context');
				} else {
					$reply_to_comment_text = sanitize_textarea_field(wp_unslash($parent_comment->comment_content));
					\Respectify\respectify_log('Found comment being replied to: parent ID ' . (int) $commentdata['comment_parent'] . ', length ' . strlen($reply_to_comment_text));
				}
			} else {
				\Respectify\respectify_log('Parent comment not found - ignoring parent context');
			}
		}

		// Get author information if available
		$author_name = isset($commentdata['comment_author']) ? sanitize_text_field(wp_unslash($commentdata['comment_author'])) : null;
		$author_email = isset($commentdata['comment_author_email']) ? sanitize_email(wp_unslash($commentdata['comment_author_email'])) : null;

		// A revised comment comes back with the revision token its previous evaluation issued (free plan only),
		// read straight from the request: the plugin never stores it
		$revision_token = \Respectify\respectify_posted_revision_token();

		// Log evaluation attempt
		\Respectify\respectify_log('Evaluating comment with Respectify API...' . ($revision_token !== null ? ' (a revision)' : ''));

		// Evaluate the comment. If the cached article context is stale - e.g. it was created
		// under a previous API key, so the server no longer resolves it - regenerate it once
		// and retry. This is guarded against runaway regeneration: we retry AT MOST once, only
		// on the specific "article context not found" signal (never on auth/billing/network
		// errors, where regenerating would not help and would waste a paid initTopic call),
		// and we re-cache the fresh ID so subsequent comments reuse it.
		try {
			$evaluation = $this->evaluate_comment($article_id, $comment_text, $reply_to_comment_text, $author_name, $author_email, $revision_token);
		} catch (\Exception $e) {
			if ($article_id && \Respectify\respectify_is_article_context_not_found($e)) {
				\Respectify\respectify_log('Article context not found - regenerating once and retrying');
				delete_post_meta($post_id, '_respectify_article_id');
				try {
					// Regenerates with the current credentials and re-caches in post meta.
					$article_id = $this->get_respectify_article_id($post_id);
					$evaluation = $this->evaluate_comment($article_id, $comment_text, $reply_to_comment_text, $author_name, $author_email, $revision_token);
				} catch (\Exception $retry_e) {
					\Respectify\respectify_log('Retry after regenerating article context failed: ' . \Respectify\respectify_describe_exception($retry_e));
					return $this->handle_evaluation_failure($retry_e, $commentdata);
				}
			} else {
				\Respectify\respectify_log('Exception evaluating comment: ' . \Respectify\respectify_describe_exception($e));
				return $this->handle_evaluation_failure($e, $commentdata);
			}
		}

		// The account is moderating: if it had run out of free comments, it has credit again
		if ($evaluation instanceof MegaCallResult) {
			\Respectify\respectify_clear_free_allowance_exhausted();
		}

		if (is_wp_error($evaluation)) {
			\Respectify\respectify_log('Error evaluating comment: ' . $evaluation->get_error_code());
			$commentdata['comment_approved'] = 0; // Set to pending rather than spam
			$commentdata['comment_type'] = 'respectify_error';
			$commentdata['comment_meta'] = array(
				// The code, not the message: a WP_Error message can carry text quoting the comment.
				'respectify_error' => $evaluation->get_error_code(),
				'respectify_evaluated_at' => current_time('mysql')
			);
			// Return error to prevent comment from being posted
			return new \WP_Error('evaluation_error', 'Respectify encountered an error while processing your comment. Please try again later.');
		} elseif ($evaluation === null) {
			// Evaluation returned null (unexpected error) - hold for moderation
			\Respectify\respectify_log('Evaluation returned null - holding comment for moderation');
			$held_comment = \Respectify\respectify_handle_api_error(new \UnexpectedValueException('Evaluation returned null unexpectedly'), $commentdata);
			wp_insert_comment($held_comment);
			return new \WP_Error('evaluation_error', 'Respectify encountered an error while processing your comment. Please try again later.');
		} else {
			// Handle the evaluation result
			$action = $this->get_comment_action($evaluation);
			$feedback_html = $this->build_feedback_html($evaluation);
			
			\Respectify\respectify_log('Comment evaluation result: ' . $action);
			if ($feedback_html) {
				\Respectify\respectify_log('Feedback length: ' . strlen($feedback_html));
			}

			// Log the final decision
			$decision_log = array(
				'action' => $action,
				'has_feedback' => !empty($feedback_html),
				'comment_length' => strlen($comment_text),
				'has_parent' => !empty($reply_to_comment_text),
				'timestamp' => current_time('mysql')
			);
			\Respectify\respectify_log('Final decision: ' . wp_json_encode($decision_log));

			if ($action === \Respectify\ACTION_PUBLISH) {
				// Comment is good to go - will be stored in database and displayed
				$commentdata['comment_approved'] = 1;
				$commentdata['comment_type'] = 'respectify_approved';
				$commentdata['comment_meta'] = array(
					'respectify_evaluation' => $evaluation,
					'respectify_action' => $action,
					'respectify_health' => $this->get_health_summary($evaluation),
					'respectify_evaluated_at' => current_time('mysql')
				);
				\Respectify\respectify_log('Comment result before insertion: ' . \Respectify\respectify_comment_log_summary($commentdata));
				return $commentdata;
			} elseif ($action === \Respectify\ACTION_REVISE) {
				// Comment needs revision - we will NOT store it in the database
				// Instead, we return a WP_Error which will be caught by the AJAX handler
				// The error message (feedback_html) will be shown to the user
				// The user can then revise their comment and try again
				$feedback_html = $this->build_feedback_html($evaluation);
				if (empty($feedback_html)) {
					// No feedback to show
					$feedback_html = 'Respectify suggests revising your comment to be more constructive.';
				}
				// Note: setting comment_approved = 0 is not used since we return WP_Error
				// before wp_new_comment() is called
				$commentdata['comment_approved'] = 0;
				$commentdata['comment_type'] = 'respectify_revision';
				$commentdata['comment_meta'] = array(
					'respectify_evaluation' => $evaluation,
					'respectify_action' => $action,
					'respectify_feedback' => $feedback_html,
					'respectify_health' => $this->get_health_summary($evaluation),
					'respectify_evaluated_at' => current_time('mysql')
				);
				// On the free plan the API issued a revision token for this comment: it travels to the browser
				// with the feedback and comes back with the revision (see respectify_posted_revision_token()),
				// so the revision is not counted as a new comment. Paid accounts get none.
				$error_data = array();
				if ($evaluation->getRevisionToken() !== null) {
					$error_data['revision_token'] = $evaluation->getRevisionToken();
				}
				return new \WP_Error(\Respectify\ACTION_REVISE, '<div class="respectify-feedback">' . $feedback_html . \Respectify\respectify_get_branding_footer() . '</div>', $error_data);
			} elseif ($action === \Respectify\ACTION_DELETE) {
				// Comment is rejected - we will NOT store it in the database
				// Instead, we return a WP_Error which will be caught by the AJAX handler
				// The error message (feedback_html) will be shown to the user
				$feedback_html = $this->build_feedback_html($evaluation);
				if (empty($feedback_html)) {
					// No feedback to show
					$feedback_html = 'Respectify has determined this comment doesn\'t meet the community guidelines.';
				}
				// Note: setting comment_approved = 'spam' is not used since we return WP_Error
				// before wp_new_comment() is called
				$commentdata['comment_approved'] = 'spam';
				$commentdata['comment_type'] = 'respectify_rejected';
				$commentdata['comment_meta'] = array(
					'respectify_evaluation' => $evaluation,
					'respectify_action' => $action,
					'respectify_feedback' => $feedback_html,
					'respectify_health' => $this->get_health_summary($evaluation),
					'respectify_evaluated_at' => current_time('mysql')
				);
				return new \WP_Error(\Respectify\ACTION_DELETE, '<div class="respectify-feedback">' . $feedback_html . \Respectify\respectify_get_branding_footer() . '</div>');
			}
		}
	}

	/**
	 * Decide what happens to a comment the API could not evaluate.
	 *
	 * - The account's free comments are used up (FreeAllowanceExhaustedException): Respectify has stopped
	 *   moderating, so the comment goes through exactly as submitted for WordPress to apply the site's own
	 *   comment settings. The commenter sees no error; the site owner gets a persistent notice and an email.
	 * - The free plan will not assess this comment again (RevisionLimitReachedException, after the original and
	 *   four revisions): the comment is held for the moderators and the commenter is thanked, not shown an error.
	 * - Anything else (rate limited, no credit, server or network error): as before, the comment is held for
	 *   moderation, the site owner is told, and the commenter is told it could not be processed.
	 *
	 * @param \Throwable $e What the evaluation failed with.
	 * @param array<string, mixed> $commentdata The comment data.
	 * @return array<string, mixed>|\WP_Error The comment data for WordPress to store, or how the request ends.
	 */
	private function handle_evaluation_failure(\Throwable $e, array $commentdata) {
		if ($e instanceof FreeAllowanceExhaustedException) {
			return \Respectify\respectify_handle_free_allowance_exhausted($e, $commentdata);
		}

		if ($e instanceof RevisionLimitReachedException) {
			\Respectify\respectify_log('Revision limit reached - holding the comment for the moderators');
			$held_comment = \Respectify\respectify_hold_comment_for_review($commentdata, 'revision_limit');
			$comment_id = wp_insert_comment($held_comment);
			return new \WP_Error(
				\Respectify\COMMENT_HELD_FOR_REVIEW,
				\Respectify\respectify_get_held_for_review_message(),
				array('comment_id' => (int) $comment_id)
			);
		}

		// Handle API error: notify admin, hold comment for moderation
		$held_comment = \Respectify\respectify_handle_api_error($e, $commentdata);
		wp_insert_comment($held_comment);
		return new \WP_Error('api_error', \Respectify\respectify_get_commenter_error_message());
	}

	/**
	 * The revision token a sent-back comment's WP_Error carries for the browser, if any.
	 *
	 * @param \WP_Error $result The result of intercept_comment().
	 * @return string|null The token, or null.
	 */
	private function revision_token_from_error(\WP_Error $result) {
		$error_data = $result->get_error_data();
		if (is_array($error_data) && isset($error_data['revision_token']) && is_string($error_data['revision_token'])) {
			return $error_data['revision_token'];
		}
		return null;
	}

	/**
     * When a comment was sent for revision, we need to show feedback to the user. This
	 * builds that feedback (as HTML)
     *
     * @param MegaCallResult $megaResult The comment evaluation result.
     * @return string (HTML) feedback to show to the user.
     */
	private function build_feedback_html(MegaCallResult $megaResult) {
		$feedback_content = $this->get_feedback_content($megaResult);

		if (empty($feedback_content)) {
			return '';
		}

		// Wrap with intro and outro
		$intro = '<p>' . esc_html__('We aim for thoughtful, engaged conversation.', 'respectify') . '</p>';
		$outro = '<p>' . esc_html__('Can you edit your comment to take the above feedback into account, please?', 'respectify') . '</p>';

		return $intro . $feedback_content . $outro;
	}

	/**
	 * Convert text with newlines into HTML paragraphs.
	 * Each line becomes a separate <p> tag, empty lines are skipped.
	 *
	 * @param string $text The text to convert.
	 * @return string HTML with <p> tags.
	 */
	private function text_to_paragraphs($text) {
		$lines = preg_split('/\r\n|\r|\n/', $text);
		$paragraphs = array();
		foreach ($lines as $line) {
			$line = trim($line);
			if (!empty($line)) {
				$paragraphs[] = '<p>' . esc_html($line) . '</p>';
			}
		}
		return implode('', $paragraphs);
	}

	/**
	 * Get the feedback content for a comment (without intro/outro wrapper).
	 * Checks are ordered by priority: most actionable/severe first, banned topics last. Suspected spam is not
	 * spam: its suggestion comes first and is combined with the feedback of whichever other check applies.
	 *
	 * @param MegaCallResult $megaResult The comment evaluation result.
	 * @return string (HTML) feedback content, or empty string if no issues.
	 */
	private function get_feedback_content(MegaCallResult $megaResult) {
		// Get assessment settings
		$assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

		// 1. Check for spam first (most severe)
		if ($assessment_settings['check_spam'] && isset($megaResult->spamCheck) && $megaResult->spamCheck->isSpam) {
			$feedback = '<ul><li>';
			$feedback .= '<p>' . esc_html__('This looks like spam.', 'respectify') . '</p>';
			if (!empty($megaResult->spamCheck->reasoning)) {
				$feedback .= $this->text_to_paragraphs($megaResult->spamCheck->reasoning);
			}
			$feedback .= '</li></ul>';
			return $feedback;
		}

		$suspected_spam_feedback = '';
		if ($this->is_suspected_spam($megaResult, $assessment_settings)) {
			$suggestion = $megaResult->spamCheck->suggestion ?? '';
			// The server always sends a suggestion with suspected spam; this fallback covers one that does not
			$suspected_spam_feedback = '<ul><li>'
				. ($suggestion !== ''
					? $this->text_to_paragraphs($suggestion)
					: '<p>' . esc_html__('This looks like spam.', 'respectify') . '</p>')
				. '</li></ul>';
		}

		return $suspected_spam_feedback . $this->get_non_spam_feedback_content($megaResult, $assessment_settings);
	}

	/**
	 * Whether spam checking is on and the API suspects, without being certain, that the comment is spam. A
	 * suspected comment is sent back to its writer with the API's suggestion, never deleted for being suspected.
	 *
	 * @param MegaCallResult $megaResult The comment evaluation result.
	 * @param array<string, mixed> $assessment_settings The site's assessment settings.
	 * @return bool
	 */
	private function is_suspected_spam(MegaCallResult $megaResult, array $assessment_settings) {
		// empty() also covers a library too old to have the property, which reads as not suspected
		return !empty($assessment_settings['check_spam'])
			&& isset($megaResult->spamCheck)
			&& !$megaResult->spamCheck->isSpam
			&& !empty($megaResult->spamCheck->suspectedSpam);
	}

	/**
	 * Feedback content for every check except spam, by priority: comment health, dogwhistles, relevance, then
	 * banned topics.
	 *
	 * @param MegaCallResult $megaResult The comment evaluation result.
	 * @param array<string, mixed> $assessment_settings The site's assessment settings.
	 * @return string (HTML) feedback content, or empty string if no issues.
	 */
	private function get_non_spam_feedback_content(MegaCallResult $megaResult, array $assessment_settings) {
		// 2-6. Comment health, only when the API says the comment exceeds the site's tolerances. The finding lists
		// arrive already filtered: findings an item accepts, and items turned off, have been removed.
		if ($assessment_settings['assess_health'] && isset($megaResult->commentScore) && $megaResult->commentScore->exceedsTolerance) {
			$health_feedback = $this->get_health_feedback_content($megaResult->commentScore);
			if ($health_feedback !== '') {
				return $health_feedback;
			}
		}

		// 7. Check for dogwhistles
		if (isset($assessment_settings['check_dogwhistle']) && $assessment_settings['check_dogwhistle'] && isset($megaResult->dogwhistleCheck)) {
			$dogwhistle_settings = get_option(\Respectify\OPTION_DOGWHISTLE_SETTINGS, array('handling' => \Respectify\DOGWHISTLE_DEFAULT_HANDLING));
			if ($megaResult->dogwhistleCheck->detection->dogwhistlesDetected &&
				$dogwhistle_settings['handling'] !== \Respectify\ACTION_PUBLISH) {
				$feedback = '<ul><li>';
				$feedback .= '<p>' . esc_html__('Your comment contains language that may carry unintended meanings.', 'respectify') . '</p>';
				$feedback .= $this->text_to_paragraphs($megaResult->dogwhistleCheck->detection->reasoning);
				if (isset($megaResult->dogwhistleCheck->details) && !empty($megaResult->dogwhistleCheck->details->dogwhistleTerms)) {
					$feedback .= '<p><strong>' . esc_html__('Detected terms:', 'respectify') . '</strong> ' . esc_html(implode(', ', $megaResult->dogwhistleCheck->details->dogwhistleTerms)) . '</p>';
				}
				$feedback .= '</li></ul>';
				return $feedback;
			}
		}

		// 8. Check if comment is off-topic
		if ($assessment_settings['check_relevance'] && isset($megaResult->relevanceCheck)) {
			$relevance_settings = $this->get_relevance_settings();
			if ($megaResult->relevanceCheck->onTopic->onTopic === false) {
				if ($relevance_settings['off_topic_handling'] !== \Respectify\ACTION_PUBLISH) {
					$feedback = '<ul><li>';
					$feedback .= '<p>' . esc_html__('Your comment doesn\'t seem to relate to the article.', 'respectify') . '</p>';
					$feedback .= $this->text_to_paragraphs($megaResult->relevanceCheck->onTopic->reasoning);
					$feedback .= '</li></ul>';
					return $feedback;
				}
			}
		}

		// 9. Check for banned topics (last priority), by the same rule the decision uses
		if ($assessment_settings['check_relevance'] && isset($megaResult->relevanceCheck)) {
			$relevance_settings = $this->get_relevance_settings();
			if ($this->is_undesired_topics_triggered($megaResult, $relevance_settings) &&
				$relevance_settings['banned_topics_handling'] !== \Respectify\ACTION_PUBLISH) {
				$feedback = '<ul><li>';
				$feedback .= '<p>' . esc_html__('Your comment touches on topics that the site owner prefers not to have discussed here.', 'respectify') . '</p>';
				$feedback .= $this->text_to_paragraphs($megaResult->relevanceCheck->bannedTopics->reasoning);
				$feedback .= '</li></ul>';
				return $feedback;
			}
		}

		// No issues found
		return '';
	}

	/**
	 * Feedback for a comment that exceeds the site's comment health tolerances, most actionable first: quoted
	 * findings with suggested rewrites, then low effort, then quality, then overall hostility.
	 *
	 * @param CommentScore $comment_score The comment score from the API, with exceedsTolerance true.
	 * @return string (HTML) feedback content.
	 */
	private function get_health_feedback_content(CommentScore $comment_score) {
		if (!empty($comment_score->objectionablePhrases)) {
			$feedback = '<p>' . esc_html__('Your comment will be read by others as rude.', 'respectify') . '</p><ul>';
			foreach ($comment_score->objectionablePhrases as $phrase) {
				$feedback .= '<li><em>' . esc_html($phrase->quotedObjectionablePhrase) . '</em>';
				$feedback .= $this->text_to_paragraphs($phrase->explanation);
				if (!empty($phrase->suggestedRewrite)) {
					$feedback .= '<div class="respectify-suggestion">' . esc_html($phrase->suggestedRewrite) . '</div>';
				}
				$feedback .= '</li>';
			}
			$feedback .= '</ul>';
			return $feedback;
		}

		if (!empty($comment_score->negativeTonePhrases)) {
			$feedback = '<p>' . esc_html__('Your comment may discourage others from engaging.', 'respectify') . '</p><ul>';
			foreach ($comment_score->negativeTonePhrases as $tone) {
				$feedback .= '<li><em>' . esc_html($tone->quotedNegativeTonePhrase) . '</em>';
				$feedback .= $this->text_to_paragraphs($tone->explanation);
				if (!empty($tone->suggestedRewrite)) {
					$feedback .= '<div class="respectify-suggestion">' . esc_html($tone->suggestedRewrite) . '</div>';
				}
				$feedback .= '</li>';
			}
			$feedback .= '</ul>';
			return $feedback;
		}

		if (!empty($comment_score->logicalFallacies)) {
			$feedback = '<p>' . esc_html__('Your comment contains reasoning that may not hold up.', 'respectify') . '</p><ul>';
			foreach ($comment_score->logicalFallacies as $fallacy) {
				$feedback .= '<li><em>' . esc_html($fallacy->quotedLogicalFallacyExample) . '</em>';
				$feedback .= $this->text_to_paragraphs($fallacy->explanation);
				if (!empty($fallacy->suggestedRewrite)) {
					$feedback .= '<div class="respectify-suggestion">' . esc_html($fallacy->suggestedRewrite) . '</div>';
				}
				$feedback .= '</li>';
			}
			$feedback .= '</ul>';
			return $feedback;
		}

		// appears_low_effort is reported even when low effort is accepted or off, so the item's verdict decides
		if (\Respectify\respectify_is_health_item_unacceptable($comment_score, ModerationCategory::LOW_EFFORT)) {
			return '<ul><li><p>' . esc_html__('Your comment doesn\'t add much to the discussion.', 'respectify') . '</p></li></ul>';
		}

		if (\Respectify\respectify_is_health_item_unacceptable($comment_score, HealthItem::QUALITY)) {
			return '<ul><li><p>' . esc_html__('Your comment could add more to the discussion. Explaining your reasoning, or engaging with the article or other comments, would help.', 'respectify') . '</p></li></ul>';
		}

		// Nothing item-specific to show, so the comment exceeds tolerance on overall hostility
		$feedback = '<ul><li>';
		$feedback .= '<p>' . esc_html__('Your comment may come across as hostile to others.', 'respectify') . '</p>';
		if (!empty($comment_score->toxicityExplanation)) {
			$feedback .= $this->text_to_paragraphs($comment_score->toxicityExplanation);
		}
		$feedback .= '</li></ul>';
		return $feedback;
	}

	/**
	 * The comment health summary to keep with a comment, or null if comment health was not assessed.
	 *
	 * @param MegaCallResult $megaResult The comment evaluation result.
	 * @return array<string, mixed>|null See respectify_comment_health_summary(). Numbers, booleans and item names only.
	 */
	private function get_health_summary(MegaCallResult $megaResult) {
		if (!isset($megaResult->commentScore)) {
			return null;
		}
		return \Respectify\respectify_comment_health_summary($megaResult->commentScore);
	}

	/**
	 * The site's relevance settings, with any missing or invalid field replaced by its default.
	 *
	 * @return array{off_topic_handling: string, banned_topics_handling: string, banned_topics_threshold: float, banned_topics_mode: string}
	 */
	private function get_relevance_settings() {
		$saved_settings = get_option(\Respectify\OPTION_RELEVANCE_SETTINGS, \Respectify\RELEVANCE_DEFAULT_SETTINGS);
		return \Respectify\respectify_normalize_relevance_settings(is_array($saved_settings) ? $saved_settings : array());
	}

	/**
	 * Whether the comment is on undesired topics enough to act on. In "any mention" mode any mention counts;
	 * only threshold mode compares the share of the comment on undesired topics with the threshold. The
	 * decision and the feedback both use this, so a comment acted on always gets the matching explanation.
	 *
	 * @param MegaCallResult $megaResult The comment evaluation result.
	 * @param array{banned_topics_threshold: float, banned_topics_mode: string} $relevance_settings See get_relevance_settings().
	 * @return bool
	 */
	private function is_undesired_topics_triggered(MegaCallResult $megaResult, array $relevance_settings) {
		// Nothing to act on unless the site has undesired topics and the API found the comment mentions one
		$banned_topics = get_option(\Respectify\OPTION_BANNED_TOPICS, '');
		if (empty($banned_topics) || !isset($megaResult->relevanceCheck) || empty($megaResult->relevanceCheck->bannedTopics->bannedTopics)) {
			return false;
		}

		if ($relevance_settings['banned_topics_mode'] === \Respectify\RELEVANCE_BANNED_TOPICS_MODE_ANY) {
			return true;
		}
		return $megaResult->relevanceCheck->bannedTopics->quantityOnBannedTopics >= $relevance_settings['banned_topics_threshold'];
	}

	/**
     * Determine the action to take on the comment based on score and settings.
     *
     * @param MegaCallResult $megaResult The comment evaluation result.
     * @return string Action to take -- see ACTION_ constants
     */
    private function get_comment_action(MegaCallResult $megaResult) {
        // Null should be handled by caller - this is a defensive check
        if ($megaResult === null) {
            \Respectify\respectify_log('get_comment_action: megaResult is null - this should not happen');
            throw new \Exception('get_comment_action called with null megaResult');
        }

        // Get assessment settings
        $assessment_settings = get_option(\Respectify\OPTION_ASSESSMENT_SETTINGS, \Respectify\ASSESSMENT_DEFAULT_SETTINGS);

        // Initialize array to store all issues found
        $issues = array();

        // Check for spam if spam checking is enabled
        if ($assessment_settings['check_spam'] && isset($megaResult->spamCheck) && $megaResult->spamCheck->isSpam) {
            $spam_handling = get_option(\Respectify\OPTION_SPAM_HANDLING, \Respectify\DEFAULT_SPAM_HANDLING);
            return $spam_handling; // Spam is always handled first as it's the most critical
        }

        // Suspected spam is not spam: send it back with the API's suggestion, like a comment-health revision. A
        // real person will fix it; a spammer won't bother. The spam handling setting applies only to spam.
        if ($this->is_suspected_spam($megaResult, $assessment_settings)) {
            $issues[] = array(
                'type' => 'suspected_spam',
                'action' => \Respectify\ACTION_REVISE
            );
        }

        // Only check relevance if it's enabled
        if ($assessment_settings['check_relevance'] && isset($megaResult->relevanceCheck)) {
            $relevance_settings = $this->get_relevance_settings();

            // Check if comment is off-topic
            if ($megaResult->relevanceCheck->onTopic->onTopic === false) {
                // If off-topic comments are allowed (ACTION_PUBLISH), don't add it as an issue
                if ($relevance_settings['off_topic_handling'] !== \Respectify\ACTION_PUBLISH) {
                    $issues[] = array(
                        'type' => 'off_topic',
                        'action' => $relevance_settings['off_topic_handling']
                    );
                }
            }
            
            if ($this->is_undesired_topics_triggered($megaResult, $relevance_settings)) {
                $issues[] = array(
                    'type' => 'banned_topics',
                    'action' => $relevance_settings['banned_topics_handling']
                );
            }
        }

        // Check for dogwhistles if dogwhistle checking is enabled
        if (isset($assessment_settings['check_dogwhistle']) && $assessment_settings['check_dogwhistle'] && isset($megaResult->dogwhistleCheck)) {
            $dogwhistle_settings = get_option(\Respectify\OPTION_DOGWHISTLE_SETTINGS, array('handling' => \Respectify\DOGWHISTLE_DEFAULT_HANDLING));
            
            // Validate dogwhistle handling setting
            if (!isset($dogwhistle_settings['handling']) || 
                !in_array($dogwhistle_settings['handling'], [\Respectify\ACTION_DELETE, \Respectify\ACTION_REVISE, \Respectify\ACTION_PUBLISH])) {
                $dogwhistle_settings['handling'] = \Respectify\DOGWHISTLE_DEFAULT_HANDLING;
            }
            
            // Check if dogwhistles were detected
            if ($megaResult->dogwhistleCheck->detection->dogwhistlesDetected) {
                // Only add as an issue if the handling is not to publish (allow)
                if ($dogwhistle_settings['handling'] !== \Respectify\ACTION_PUBLISH) {
                    $issues[] = array(
                        'type' => 'dogwhistle',
                        'action' => $dogwhistle_settings['handling']
                    );
                }
            }
        }

        // Comment health: the API judges every health item against the levels sent with the call, and reports
        // the verdict as exceeds_tolerance. A comment over tolerance is sent back for revision.
        if ($assessment_settings['assess_health'] && isset($megaResult->commentScore) && $megaResult->commentScore->exceedsTolerance) {
            $issues[] = array(
                'type' => 'comment_health',
                'action' => \Respectify\ACTION_REVISE
            );
        }

        // If no issues were found, publish the comment
        if (empty($issues)) {
            return \Respectify\ACTION_PUBLISH;
        }

        // Determine the most severe action needed
        $actions = array_column($issues, 'action');
        if (in_array(\Respectify\ACTION_DELETE, $actions)) {
            return \Respectify\ACTION_DELETE;
        }
        if (in_array(\Respectify\ACTION_REVISE, $actions)) {
            return \Respectify\ACTION_REVISE;
        }

        // Default to publish if somehow we get here
        return \Respectify\ACTION_PUBLISH;
    }

	/**
	 * AJAX handler for submitting comments, for logged-in and logged-out visitors.
	 *
	 * The submission is handed to wp_handle_comment_submission(), the function wp-comments-post.php uses, so an AJAX
	 * comment obeys every rule a comment posted through the form does: the post must exist, be published (or private
	 * and readable by this user), be open for comments and not be locked by a password; the Discussion settings for
	 * registration and name and email apply; and wp_new_comment() runs other plugins' preprocess_comment filters
	 * (Akismet among them), this plugin's own filter (which calls Respectify, once), the duplicate and flood checks,
	 * and decides the approval status, so manual approval and moderation keys still hold a comment. Nothing is
	 * evaluated, so nothing is charged, until WordPress has accepted the submission.
	 *
	 * Responds with wp_send_json_error(['message' => ...]) for a refusal or feedback, and wp_send_json_success()
	 * saying whether the comment was published or is awaiting moderation.
	 */
	public function ajax_submit_comment() {
		\Respectify\respectify_log('ajax_submit_comment called');

		// The logged-out nonce is the same for every visitor, so it stops cross-site requests, not scripts; WordPress's
		// rules and the rate limit in preflight_comment handle those
		$this->verify_comment_nonce();

		// The fields wp-comments-post.php reads from the comment form, unslashed as it passes them
		$comment_submission = array(
			'comment_post_ID' => isset($_POST['comment_post_ID']) ? absint(wp_unslash($_POST['comment_post_ID'])) : 0,
			'author'          => isset($_POST['author']) ? sanitize_text_field(wp_unslash($_POST['author'])) : '',
			'email'           => isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '',
			'url'             => isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '',
			'comment'         => isset($_POST['comment_content']) ? sanitize_textarea_field(wp_unslash($_POST['comment_content'])) : '',
			'comment_parent'  => isset($_POST['comment_parent']) ? absint(wp_unslash($_POST['comment_parent'])) : 0,
		);

		// The plugin's own comment form: Respectify evaluates it, whether or not WordPress's comment handling marks it
		$this->is_handling_comment_form_submission = true;
		$comment = wp_handle_comment_submission($comment_submission);
		// Used up by the comment it marked, or still unused if WordPress refused the submission first: either way
		// it must not carry over to another comment
		$this->is_handling_comment_form_submission = false;

		if (is_wp_error($comment)) {
			\Respectify\respectify_log('Comment submission refused by WordPress: ' . $comment->get_error_code());
			wp_send_json_error([
				'message' => $this->get_comment_refusal_message($comment),
				'data'    => $comment->get_error_data(),
			]);
			return;
		}

		// WordPress decided the status: a comment Respectify passed can still be held by manual approval, a
		// moderation key or another plugin. Only a published comment is described as posted.
		$is_approved = (string) $comment->comment_approved === '1';
		\Respectify\respectify_log('Comment stored: ' . ($is_approved ? 'approved' : 'not approved'));
		wp_send_json_success([
			'message'     => $is_approved
				? esc_html__('Your comment has been posted.', 'respectify')
				: esc_html__('Your comment is awaiting moderation.', 'respectify'),
			'comment_id'  => (int) $comment->comment_ID,
			'is_approved' => $is_approved,
		]);
	}

	/**
	 * The message to show for a refused submission. WordPress gives some refusals no message (a missing, draft,
	 * trashed or password-protected post), so as not to say which of those it is; those get a general one.
	 *
	 * @param \WP_Error $refusal The refusal from WordPress or from this plugin's checks.
	 * @return string Message HTML. It comes from WordPress, its filters or this plugin, never from the submission.
	 */
	private function get_comment_refusal_message(\WP_Error $refusal) {
		$message = $refusal->get_error_message();
		if ($message === '') {
			return esc_html__('Sorry, comments are not allowed for this item.', 'respectify');
		}
		return $message;
	}

	/**
	 * End the request for a comment refused before it was evaluated, in the form the request expects: JSON for the
	 * AJAX comment form, an error page like wp-comments-post.php's for the plain one.
	 *
	 * @param \WP_Error $refusal Why the comment is refused.
	 */
	private function refuse_comment_submission(\WP_Error $refusal) {
		$message = $this->get_comment_refusal_message($refusal);
		$error_data = $refusal->get_error_data();

		if (wp_doing_ajax()) {
			wp_send_json_error([
				'message' => $message,
				'data'    => $error_data,
			]);
		}

		$status_code = is_int($error_data) && $error_data >= 400 ? $error_data : 403;
		wp_die('<p>' . $message . '</p>', esc_html__('Comment Submission Failure', 'respectify'), array('response' => $status_code, 'back_link' => true));
	}

	/**
	 * Decide whether a comment WordPress is about to store should be evaluated, before any paid API call.
	 *
	 * WordPress applies preprocess_comment before its duplicate and flood checks and before it decides the approval
	 * status (wp_new_comment calls wp_allow_comment afterwards), so this runs wp_allow_comment first, on the comment
	 * as wp_new_comment will present it. A refusal there (duplicate, flood) is returned. A comment WordPress will
	 * store as spam or trash (disallowed keys, or another anti-spam plugin's verdict) is not evaluated: it is never
	 * shown, so evaluating it would spend credit for nothing. Last comes the per-address rate limit, which counts
	 * only comments that would otherwise be evaluated.
	 *
	 * @param array<string, mixed> $commentdata The comment data passed to preprocess_comment.
	 * @return bool|\WP_Error True to evaluate, false to pass the comment to WordPress unevaluated, or why it is refused.
	 */
	private function preflight_comment(array $commentdata) {
		// wp_handle_comment_submission has already checked the post; other callers of wp_new_comment may not have.
		// A missing post must never reach the API: its empty content would start a paid article context request.
		$post_id = isset($commentdata['comment_post_ID']) ? (int) $commentdata['comment_post_ID'] : 0;
		if ($post_id <= 0 || get_post($post_id) === null) {
			\Respectify\respectify_log('Comment refused: the post does not exist');
			return new \WP_Error('comment_id_not_found', '', 404);
		}

		$approval = wp_allow_comment($this->prepare_comment_for_acceptance_check($commentdata), true);
		if (is_wp_error($approval)) {
			\Respectify\respectify_log('Comment refused by WordPress before evaluation: ' . $approval->get_error_code());
			return $approval;
		}
		if ($approval === 'spam' || $approval === 'trash') {
			\Respectify\respectify_log('WordPress will store the comment as ' . $approval . ' - not evaluating it');
			return false;
		}

		if (!\Respectify\respectify_consume_comment_evaluation_allowance(\Respectify\respectify_get_comment_client_ip())) {
			\Respectify\respectify_log('Comment refused: the address is rate limited');
			return new \WP_Error(
				'respectify_rate_limited',
				esc_html__('You are submitting comments too quickly. Please wait a minute and try again.', 'respectify'),
				429
			);
		}

		return true;
	}

	/**
	 * The comment as wp_new_comment() hands it to wp_allow_comment(): the fields it fills in after preprocess_comment
	 * (address, user agent, dates, type) are filled in the same way, then wp_filter_comment() applies the same
	 * filters, so the duplicate, flood and key checks see what they will see when WordPress stores the comment.
	 *
	 * @param array<string, mixed> $commentdata The comment data passed to preprocess_comment (slashed).
	 * @return array<string, mixed>
	 */
	private function prepare_comment_for_acceptance_check(array $commentdata) {
		$candidate = $commentdata;
		if (isset($candidate['user_ID'])) {
			$candidate['user_id'] = (int) $candidate['user_ID'];
		}
		$candidate['comment_post_ID'] = (int) ($candidate['comment_post_ID'] ?? 0);
		$candidate['user_id'] = (int) ($candidate['user_id'] ?? 0);
		$candidate['comment_parent'] = absint($candidate['comment_parent'] ?? 0);
		$candidate += array(
			'comment_author'       => '',
			'comment_author_email' => '',
			'comment_author_url'   => '',
			'comment_content'      => '',
		);
		if (!isset($candidate['comment_author_IP'])) {
			$candidate['comment_author_IP'] = \Respectify\respectify_get_comment_client_ip();
		}
		$candidate['comment_author_IP'] = (string) preg_replace('/[^0-9a-fA-F:., ]/', '', (string) $candidate['comment_author_IP']);
		if (!isset($candidate['comment_agent'])) {
			$candidate['comment_agent'] = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';
		}
		$candidate['comment_agent'] = substr((string) $candidate['comment_agent'], 0, 254);
		if (empty($candidate['comment_date'])) {
			$candidate['comment_date'] = current_time('mysql');
		}
		if (empty($candidate['comment_date_gmt'])) {
			$candidate['comment_date_gmt'] = current_time('mysql', true);
		}
		if (empty($candidate['comment_type'])) {
			$candidate['comment_type'] = 'comment';
		}

		return wp_filter_comment($candidate);
	}

	/**
	 * The preprocess_comment filter: evaluate a comment WordPress is about to store, from the plain comment form
	 * (wp-comments-post.php) and from ajax_submit_comment alike. Any other comment (see
	 * is_public_comment_form_submission()) is returned untouched. Its name is kept from when it served only the
	 * form without JavaScript, so code that removes it by name still can.
	 *
	 * Refused (duplicate, flood, rate limited) or sent-back comments end the request: JSON for AJAX, an error page
	 * otherwise. A comment to publish is returned for WordPress to store; WordPress then decides its approval
	 * status, so manual approval and moderation keys still apply.
	 *
	 * @param array<string, mixed> $commentdata The comment data.
	 * @return array<string, mixed> The comment data, with Respectify's evaluation for a comment to publish.
	 */
	public function respectify_preprocess_comment_no_js($commentdata) {
		// Admin replies, REST and XML-RPC comments, pingbacks, trackbacks and comments other code stores are not
		// Respectify's: returned untouched, with no nonce check, no rate limit and no API call
		if (!$this->is_public_comment_form_submission($commentdata)) {
			return $commentdata;
		}

		\Respectify\respectify_log('Intercepting comment: ' . \Respectify\respectify_comment_log_summary($commentdata));

		// Verify nonce
		$this->verify_comment_nonce();

		// Nothing is sent to the API until WordPress would accept the comment and the address is within its limit
		$preflight = $this->preflight_comment($commentdata);
		if (is_wp_error($preflight)) {
			$this->refuse_comment_submission($preflight);
			return $commentdata;
		}
		if ($preflight === false) {
			return $commentdata;
		}

		$result = $this->intercept_comment($commentdata);

		\Respectify\respectify_log('Result of the comment interception: ' . (is_wp_error($result) ? 'error ' . $result->get_error_code() : 'allowed'));

		if (is_wp_error($result)) {
			\Respectify\respectify_log('Comment rejected: ' . $result->get_error_code());

			// Held for the moderators because the free plan will not assess it again: already stored as pending,
			// and not an error for the commenter, so the request ends the way an accepted comment's does
			if ($result->get_error_code() === \Respectify\COMMENT_HELD_FOR_REVIEW) {
				$held_data = $result->get_error_data();
				if (wp_doing_ajax()) {
					wp_send_json_success([
						'message'     => $result->get_error_message(),
						'comment_id'  => is_array($held_data) ? (int) ($held_data['comment_id'] ?? 0) : 0,
						'is_approved' => false,
					]);
					return $commentdata;
				}
				wp_die(
					'<p>' . $result->get_error_message() . '</p>',
					esc_html__('Comment received', 'respectify'),
					array('response' => 200, 'back_link' => true)
				);
			}

			$revision_token = $this->revision_token_from_error($result);

			if (wp_doing_ajax()) {
				// The shape the front-end script shows: data.message, here the escaped feedback HTML. The revision
				// token, when there is one, is sent back by the script with the revised comment.
				$payload = [
					'message' => $result->get_error_message(),
					'data'    => $result->get_error_data(),
				];
				if ($revision_token !== null) {
					$payload['revision_token'] = $revision_token;
				}
				wp_send_json_error($payload);
				return $commentdata;
			}

			// Create a properly formatted HTML error page
			$html = '<!DOCTYPE html>
			<html>
			<head>
				<title>' . esc_html__('Please revise your comment', 'respectify') . '</title>
				<link rel="stylesheet" href="' . esc_url(plugins_url('public/css/respectify-comments.css', dirname(__FILE__))) . '" type="text/css" media="all" />
			</head>
			<body>
				<div class="respectify-message respectify-error">
					' . $result->get_error_message() . '
				</div>
				' . $this->no_js_revision_form_html($commentdata, $revision_token) . '
			</body>
			</html>';

			// Handle the error with proper HTML formatting
			wp_die($html, esc_html__('Please revise your comment', 'respectify'), array('back_link' => false));
		}

		\Respectify\respectify_log('Comment allowed: ' . \Respectify\respectify_comment_log_summary($result));
		// Return processed comment data
		return $result;
	}

	/**
	 * The part of the no-JavaScript feedback page where the commenter revises and resubmits.
	 *
	 * The comment form without JavaScript posts to wp-comments-post.php, so the feedback page carries a form that
	 * posts there again: the comment to edit, the same post, parent and commenter details as hidden fields, this
	 * plugin's nonce, and the revision token (free plan) as a hidden field so the revision is not counted as a new
	 * comment. Every value shown comes from the commenter's own submission and is escaped.
	 *
	 * @param array<string, mixed> $commentdata The comment as submitted (slashed, as WordPress passes it).
	 * @param string|null $revision_token The token the evaluation returned, or null.
	 * @return string HTML.
	 */
	private function no_js_revision_form_html(array $commentdata, $revision_token) {
		$hidden_fields = array(
			'comment_post_ID' => (string) absint($commentdata['comment_post_ID'] ?? 0),
			'comment_parent'  => (string) absint($commentdata['comment_parent'] ?? 0),
			'author'          => sanitize_text_field(wp_unslash((string) ($commentdata['comment_author'] ?? ''))),
			'email'           => sanitize_email(wp_unslash((string) ($commentdata['comment_author_email'] ?? ''))),
			'url'             => esc_url_raw(wp_unslash((string) ($commentdata['comment_author_url'] ?? ''))),
		);
		if ($revision_token !== null) {
			$hidden_fields[\Respectify\REVISION_TOKEN_FIELD] = $revision_token;
		}

		$html = '<div class="respectify-comment-text">
					<form class="respectify-revision-form" method="post" action="' . esc_url(site_url('/wp-comments-post.php')) . '">
						<p><label for="respectify-revised-comment">' . esc_html__('Your comment:', 'respectify') . '</label></p>
						<p><textarea id="respectify-revised-comment" name="comment" rows="8" cols="60" required>' . esc_textarea(wp_unslash((string) ($commentdata['comment_content'] ?? ''))) . '</textarea></p>';
		foreach ($hidden_fields as $name => $value) {
			$html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" />';
		}
		$html .= wp_nonce_field('respectify_submit_comment', 'respectify_nonce', false, false);
		$html .= '<p><button type="submit">' . esc_html__('Submit revised comment', 'respectify') . '</button></p>
					</form>
					<p>' . esc_html__('Or use your browser\'s back button to return to the previous page.', 'respectify') . '</p>
				</div>';
		return $html;
	}

	/**
     * Enqueue the JavaScript file to handle comment feedback
	 * Plus the CSS as well.
     */
    public function enqueue_scripts_and_styles() {
		wp_enqueue_script('respectify-comments-js', plugins_url('public/js/respectify-comments.js', __DIR__), array('jquery'), $this->version, true);
	
		wp_localize_script('respectify-comments-js', 'respectify_ajax_object', array(
			'ajax_url' => admin_url('admin-ajax.php'),
		));
	
		wp_enqueue_style('respectify-comments', plugins_url('public/css/respectify-comments.css', __DIR__), array(), $this->version);
	}

}
