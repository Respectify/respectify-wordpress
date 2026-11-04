(function( $ ) {
	'use strict';

	/**
	 * All of the code for your admin-facing JavaScript source
	 * should reside in this file.
	 *
	 * Note: It has been assumed you will write jQuery code here, so the
	 * $ function reference has been prepared for usage within the scope
	 * of this function.
	 *
	 * This enables you to define handlers, for when the DOM is ready:
	 *
	 * $(function() {
	 *
	 * });
	 *
	 * When the window is loaded:
	 *
	 * $( window ).load(function() {
	 *
	 * });
	 *
	 * ...and/or other possibilities.
	 *
	 * Ideally, it is not considered best practise to attach more than a
	 * single DOM-ready or window-load handler for a particular page.
	 * Although scripts in the WordPress core, Plugins and Themes may be
	 * practising this, we should strive to set a better example in our own work.
	 */

    // Show the account's credit status from the usercheck endpoint.
    //
    // Respectify uses credit-based billing: every feature is available and charged per use,
    // so there is no per-feature "in your plan" gating to display. We just show the current
    // credit balance / status. (Earlier versions rendered a features table and per-checkbox
    // "In your plan / Not in your plan" indicators from an allowed_endpoints list the server
    // no longer returns; that is intentionally gone.)
    function updateSubscriptionStatus(subscription) {
        var $container = $('#respectify-subscription-status');
        var $planName = $('#respectify-plan-name');
        var $featuresList = $('#respectify-features-list');

        // Remove any legacy per-checkbox plan indicators left by older plugin versions.
        $('.respectify-feature-indicator').remove();
        if ($featuresList.length) {
            $featuresList.empty();
        }

        if (!subscription) {
            $container.hide();
            return;
        }

        $container.show();

        var escape = function(text) {
            return $('<div>').text(text).html();
        };

        // The free plan: show how much of the allowance is used, and when it is used up, that moderation has
        // stopped and where to add credit (the server's URL, already restricted to respectify.ai by the plugin).
        if (subscription.status === 'free_plan' || subscription.status === 'free_plan_exhausted') {
            var usage = subscription.free_plan || null;
            var upgradeLink = subscription.upgrade_url
                ? ' <a href="' + escape(subscription.upgrade_url) + '" target="_blank" rel="noopener noreferrer">' + escape(respectify_admin_i18n.add_credit || 'Add credit') + '</a>'
                : '';
            if (subscription.status === 'free_plan_exhausted') {
                var exhausted = usage
                    ? (respectify_admin_i18n.free_plan_exhausted || 'Free plan used up: all %1$s comments used. Respectify has stopped moderating.').replace('%1$s', usage.limit)
                    : (subscription.plan_name || 'Free plan used up. Respectify has stopped moderating.');
                $planName.html('<span style="color: #d63638;">●</span> <em>' + escape(exhausted) + '</em>' + upgradeLink);
                $container.css('border-left', '4px solid #d63638');
            } else {
                var used = usage
                    ? (respectify_admin_i18n.free_plan_usage || 'Free plan: %1$s of %2$s comments used.').replace('%1$s', usage.used).replace('%2$s', usage.limit)
                    : (subscription.plan_name || 'Free plan');
                $planName.html('<span style="color: #46b450;">●</span> ' + escape(used) + upgradeLink);
                $container.css('border-left', '4px solid #46b450');
            }
            return;
        }

        // plan_name from the server already carries the balance, e.g. "Credit Balance: $12.34"
        // (or "Internal Unlimited"). Show it directly; flag a depleted balance in red.
        if (subscription.active && subscription.plan_name) {
            $planName.html('<span style="color: #46b450;">●</span> ' + $('<div>').text(subscription.plan_name).html());
            $container.css('border-left', '4px solid #46b450');
        } else {
            var label = subscription.plan_name
                ? $('<div>').text(subscription.plan_name).html() + ' — add funds to continue'
                : 'No credit — add funds to continue';
            $planName.html('<span style="color: #d63638;">●</span> <em>' + label + '</em>');
            $container.css('border-left', '4px solid #d63638');
        }
    }

    // Function to fetch subscription status (used on page load and test click)
    function fetchSubscriptionStatus(showTestResult) {
        var email = $('input[name="respectify_email"]').val();
        var $apiKeyField = $('input[name="respectify_api_key"]');
        // The saved key is never in the page, so the field is blank unless a new key has been typed.
        // With it blank, the server tests the saved key.
        var apiKey = $apiKeyField.val();
        var hasSavedApiKey = $apiKeyField.data('respectify-key-saved') === 1;
        var baseUrl = $('input[name="respectify_base_url"]').val();
        var apiVersion = $('input[name="respectify_api_version"]').val();

        // Don't fetch if no credentials
        if (!email || (!apiKey && !hasSavedApiKey)) {
            return;
        }

        if (showTestResult) {
            $('#respectify-test-result').html('Testing...');
        }

        $.post(respectify_ajax_object.ajax_url, {
            action: 'respectify_test_credentials',
            nonce: respectify_ajax_object.nonce,
            email: email,
            api_key: apiKey,
            base_url: baseUrl,
            api_version: apiVersion
        }, function(response) {
            if (showTestResult) {
                console.log('AJAX response:', response);
                if (response.success) {
                    if (response.data && response.data.message) {
                        // Check if there's an active subscription to determine color
                        var hasSubscription = response.data.has_subscription;
                        var color = hasSubscription ? 'green' : '#b26200';
                        // Use .html() for the message since it may contain a link
                        $('#respectify-test-result').html('<span style="color:' + color + ';">' + response.data.message + '</span>');
                    } else {
                        console.log('Success response but no message:', response);
                        $('#respectify-test-result').html('<span style="color:green;"></span>').find('span').text(respectify_admin_i18n.success_no_message);
                    }
                } else {
                    if (response.data && response.data.message) {
                        $('#respectify-test-result').html('<span style="color:red;"></span>').find('span').text(response.data.message);
                    } else {
                        console.log('Error response but no message:', response);
                        $('#respectify-test-result').html('<span style="color:red;"></span>').find('span').text(respectify_admin_i18n.error_prefix + response.data.message);
                    }
                }
            }

            // Update subscription status display (on success only)
            if (response.success && response.data && response.data.subscription) {
                updateSubscriptionStatus(response.data.subscription);
            } else if (showTestResult) {
                $('#respectify-subscription-status').hide();
            }
        }).fail(function(jqXHR, textStatus, errorThrown) {
            if (showTestResult) {
                console.log('AJAX request failed:', textStatus, errorThrown);
                $('#respectify-test-result').html('<span style="color:red;"></span>').find('span').text(respectify_admin_i18n.error_generic);
                $('#respectify-subscription-status').hide();
            }
        });
    }

    // For the admin page, button to test credentials
    $(document).ready(function() {
        // Fetch subscription status on page load (silently)
        fetchSubscriptionStatus(false);

        $('#respectify-test-button').on('click', function() {
            fetchSubscriptionStatus(true);
        });


        // Banned topics threshold slider
        document.getElementById('respectify_banned_topics_threshold')?.addEventListener('input', function(e) {
            const value = parseFloat(e.target.value);
            const percentage = Math.round(value * 100);
            const textElement = e.target.closest('.respectify-slider-row').querySelector('.description');
            if (textElement) {
                textElement.textContent = `It's ok for ${percentage}% of the comment to be about an unwanted topic.`;
            }
            
            // Update color class
            const step = Math.floor(percentage / 10);
            e.target.classList.remove('slider-value-0', 'slider-value-1', 'slider-value-2', 'slider-value-3', 
                                    'slider-value-4', 'slider-value-5', 'slider-value-6', 'slider-value-7', 
                                    'slider-value-8', 'slider-value-9', 'slider-value-10');
            e.target.classList.add('slider-value-' + step);
        });

        // Set initial value
        const bannedTopicsSlider = document.getElementById('respectify_banned_topics_threshold');
        if (bannedTopicsSlider) {
            bannedTopicsSlider.dispatchEvent(new Event('input'));
        }

        // Handle the banned topics mode radio buttons
        $('input[name="respectify_relevance_settings[banned_topics_mode]"]').on('change', function() {
            var isThreshold = $(this).val() === 'threshold';
            var $slider = $('#banned-topics-threshold-slider');
            var $sliderInput = $('#respectify_banned_topics_threshold');
            
            if (isThreshold) {
                $slider.css('opacity', '1');
                $sliderInput.prop('disabled', false);
            } else {
                $slider.css('opacity', '0.5');
                $sliderInput.prop('disabled', true);
            }
        });

        // Advanced settings: accordion hiding them
        $('#respectify-advanced-settings-button').click(function() {
            var panel = $(this).next('.respectify-panel');
            panel.toggleClass('active');
            if (panel.css('max-height') === '0px') {
                panel.css('max-height', panel.prop('scrollHeight') + 'px');
            } else {
                panel.css('max-height', '0px');
            }

            //$(this).css('display', 'none'); // Hides the button once expanded
        });

        // Compatibility fix buttons
        $(document).on('click', '.respectify-fix-button', function() {
            var $button = $(this);
            var $status = $button.siblings('.respectify-fix-status');
            var $issue = $button.closest('.respectify-compatibility-issue');
            var setting = $button.data('setting');
            var nonce = $button.data('nonce');

            // Disable button and show progress
            $button.prop('disabled', true);
            $status.removeClass('success error').text(respectify_admin_i18n.fixing || 'Applying fix...');

            $.post(respectify_ajax_object.ajax_url, {
                action: 'respectify_fix_compatibility',
                setting: setting,
                nonce: nonce
            }, function(response) {
                if (response.success) {
                    $status.addClass('success').text(response.data.message);
                    // Fade out the issue after a delay
                    setTimeout(function() {
                        $issue.fadeOut(400, function() {
                            $(this).remove();
                            // If no more issues, remove the entire notice
                            if ($('.respectify-compatibility-issue').length === 0) {
                                $('.respectify-compatibility-notice').fadeOut(400, function() {
                                    $(this).remove();
                                });
                            }
                        });
                    }, 2000);
                } else {
                    $status.addClass('error').text(response.data.message || 'An error occurred.');
                    $button.prop('disabled', false);
                }
            }).fail(function() {
                $status.addClass('error').text('Request failed. Please try again.');
                $button.prop('disabled', false);
            });
        });
    });

})( jQuery );
