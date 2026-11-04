(function($) {
    $(document).ready(function() {
        // Track submission state to prevent double-submits
        var isSubmitting = false;

        // The revision token the server issued with the last "please revise" feedback (free plan only). Sent back
        // with the revised comment so it counts as a revision, not a new comment. Lives only in this page.
        var revisionToken = null;

        $('#commentform').on('submit', function(event) {
            event.preventDefault();

            // Prevent duplicate submissions while AJAX is in flight
            if (isSubmitting) {
                return;
            }
            isSubmitting = true;

            var form = $(this);
            // Get the form data
            var formData = {
                action: 'respectify_submit_comment',
                comment_post_ID: form.find('input[name="comment_post_ID"]').val(),
                comment_content: form.find('textarea[name="comment"]').val(),
                comment_parent: form.find('input[name="comment_parent"]').val(),
                respectify_nonce: form.find('input[name="respectify_nonce"]').val(),
                respectify_revision_token: revisionToken || ''
            };

            // Get user info regardless of login status
            formData.author = form.find('input[name="author"]').val();
            formData.email = form.find('input[name="email"]').val();
            formData.url = form.find('input[name="url"]').val();

            // If user is logged in, get their user_id
            if (form.find('input[name="user_id"]').length) {
                formData.user_id = form.find('input[name="user_id"]').val();
            }

            // Remove previous messages
            $('.respectify-message').remove();

            // Show a loading message
            var loadingMessage = $('<p class="respectify-message">' + respectify_comments_i18n.submitting + '</p>');
            form.before(loadingMessage);

            $.ajax({
                type: 'POST',
                url: respectify_ajax_object.ajax_url,
                data: formData,
                success: function(response) {
                    // Remove the loading message
                    loadingMessage.remove();

                    if (response.success) {
                        // This comment is done with, published or held: the next one is new
                        revisionToken = null;
                        // Reset the form
                        form[0].reset();
                        // Display success message
                        var successMessage = $('<p class="respectify-message respectify-success">' + response.data.message + '</p>');
                        form.before(successMessage);
                        // Append the new comment to the comment list
                        if (response.data.is_approved === false) {
                            // Held for moderation (or otherwise not published): there is nothing new to show,
                            // so keep the message on screen instead of reloading it away
                            isSubmitting = false;
                        } else if (response.data.comment_html) {
                            // Assuming the comments are in a <ol> or <ul> with class 'comment-list'
                            $('.comment-list').append(response.data.comment_html);
                            // Allow new submissions for another comment
                            isSubmitting = false;
                        } else {
                            // If comment HTML is not provided, reload the page
                            // (isSubmitting will reset on reload)
                            location.reload();
                        }
                    } else {
                        // Display error message (e.g., revision requested)
                        var message = response.data.message || respectify_comments_i18n.error_occurred;
                        // A revision request on the free plan carries the token to send back with the revision
                        if (response.data && typeof response.data.revision_token === 'string') {
                            revisionToken = response.data.revision_token;
                        }
                        var errorMessage = $('<div class="respectify-message respectify-error">' + message + '</div>');
                        form.before(errorMessage);
                        // Allow resubmission after user revises their comment
                        isSubmitting = false;
                    }
                },
                error: function() {
                    // Remove the loading message
                    loadingMessage.remove();
                    var errorMessage = $('<p class="respectify-message error">' + respectify_comments_i18n.error_try_again + '</p>');
                    form.before(errorMessage);
                    // Allow retry after error
                    isSubmitting = false;
                }
            });
        });
    });
})(jQuery);