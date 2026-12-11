<?php

namespace CaptchaFox\Plugins\Woocommerce;

use CaptchaFox\Helper\CaptchaFox;
use CaptchaFox\Helper\Request;
use CaptchaFox\Plugins\Plugin;
use WP_Error;

class LostPassword extends Plugin {

    /**
     * Setup
     *
     * @return void
     */
    public function setup() {
		add_action( 'woocommerce_lostpassword_form', [ CaptchaFox::class, 'get_html' ] );
        add_action( 'lostpassword_post', [ $this, 'verify' ] );
    }

    /**
     * Verify Form
     *
     * @param  WP_Error $errors Errors of the lost password request; WordPress refuses the request when it holds any.
     * @return void
     */
    public function verify( $errors ) {
        // lostpassword_post also fires for other forms and for resets an administrator sends, which show no widget.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only tells which form sent the request.
        if ( ! isset( $_POST['wc_reset_password'] ) ) {
            return;
        }

        if ( Request::validate_post( 'woocommerce-lost-password' ) ) {
            return;
        }

        $errors->add( 'invalid_captcha', CaptchaFox::get_error_message() );
    }
}
