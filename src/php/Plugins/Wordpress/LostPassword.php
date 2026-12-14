<?php

namespace CaptchaFox\Plugins\Wordpress;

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
        add_action( 'lostpassword_form', [ CaptchaFox::class, 'get_html' ] );
        add_action( 'login_form_lostpassword', [ $this, 'listen' ] );
        add_action( 'login_form_retrievepassword', [ $this, 'listen' ] );
    }

    /**
     * Check the request of the login page's lost password form only: lostpassword_post also fires for other
     * forms and for resets an administrator sends, which show no widget.
     *
     * @return void
     */
    public function listen() {
        add_action( 'lostpassword_post', [ $this, 'verify' ] );
    }

    /**
     * Verify Form
     *
     * @param  WP_Error $errors Errors of the lost password request; WordPress refuses the request when it holds any.
     * @return void
     */
    public function verify( $errors ) {
        if ( Request::validate_post( 'wordpress-lost-password' ) ) {
            return;
        }

        $errors->add( 'invalid_captcha', CaptchaFox::get_error_message() );
    }
}
