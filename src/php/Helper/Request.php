<?php

namespace CaptchaFox\Helper;

class Request {

    /**
     * Build a stable validation result object.
     *
     * @param bool     $success Whether validation passed.
     * @param string[] $errors  Error codes.
     *
     * @return object
     */
    private static function result( $success, array $errors = [] ) {
        return (object) [
            'success' => (bool) $success,
            'errors'  => $errors,
        ];
    }

    /**
     * Validate POST request
     *
     * @param string $source Integration that handled the request.
     *
     * @return bool
     */
    public static function validate_post( $source = '' ) {
        if ( CaptchaFox::should_skip_captcha() ) {
            return true;
        }

        if ( CaptchaFox::is_ip_denied() ) {
            Analytics::record_failure( 'ip_denied', $source );
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $response = isset( $_POST['cf-captcha-response'] ) && is_string( $_POST['cf-captcha-response'] ) ?
            filter_var( wp_unslash( $_POST['cf-captcha-response'] ), FILTER_SANITIZE_FULL_SPECIAL_CHARS ) :
            '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return self::validate( $response, $source )->success;
    }

    /**
     * Validate request using response
     *
     * @param string $response Response.
     * @param string $source   Integration that handled the request.
     *
     * @return object
     */
    public static function validate( string $response, $source = '' ) {
        if ( CaptchaFox::should_skip_captcha() ) {
            return self::result( true );
        }

        if ( CaptchaFox::is_ip_denied() ) {
            Analytics::record_failure( 'ip_denied', $source );
            return self::result( false, [ 'ip_denied' ] );
        }

        if ( ! self::passed_honeypot() ) {
            Analytics::record_failure( 'honeypot', $source );
            return self::result( false, [ 'honeypot' ] );
        }

        if ( ! self::passed_min_time() ) {
            Analytics::record_failure( 'min_time', $source );
            return self::result( false, [ 'min_time' ] );
        }

        $response = sanitize_text_field( $response );

        // Rejected before siteverify, so that a client withholding the token never reaches the outage handling.
        if ( '' === $response ) {
            Analytics::record_failure( 'captcha', $source );
            return self::result( false, [ 'missing-input-response' ] );
        }

        $secret = CaptchaFox::get_secret();
        $url = 'https://api.captchafox.com/siteverify';
        $data = [
            'secret'   => $secret,
            'response' => $response,
        ];

        $post_response = wp_remote_post( $url, array(
            'body'    => $data,
            'timeout' => 5,
        ) );

        if ( is_wp_error( $post_response ) ) {
            return self::outage( 'request failed: ' . $post_response->get_error_message(), $source );
        }

        $status_code = (int) wp_remote_retrieve_response_code( $post_response );

        // Only gateway errors show that siteverify could not be reached; any other status is an answer.
        if ( in_array( $status_code, [ 502, 503, 504 ], true ) ) {
            return self::outage( 'HTTP status ' . $status_code, $source );
        }

        if ( $status_code < 200 || $status_code > 299 ) {
            return self::unusable_answer( 'HTTP status ' . $status_code, $source );
        }

        $body = wp_remote_retrieve_body( $post_response );
        $result = json_decode( $body );

        if ( ! is_object( $result ) || ! property_exists( $result, 'success' ) || ! is_bool( $result->success ) ) {
            return self::unusable_answer( 'answer without a boolean success', $source );
        }

        if ( $result->success ) {
            Analytics::record_pass( $source );
            return self::result( true );
        }

        $errors = [];

        if ( isset( $result->{'error-codes'} ) && is_array( $result->{'error-codes'} ) ) {
            $errors = array_map( 'sanitize_text_field', $result->{'error-codes'} );
        }

        if ( empty( $errors ) ) {
            $errors = [ 'captcha' ];
        }

        Analytics::record_failure( 'captcha', $source );
        return self::result( false, $errors );
    }

    /**
     * Log a siteverify outage and pass or reject the request after the site owner's setting.
     *
     * @param string $cause  Why siteverify could not be reached.
     * @param string $source Integration that handled the request.
     *
     * @return object
     */
    private static function outage( $cause, $source ) {
        self::log( 'siteverify could not be reached', $cause, $source );
        Analytics::record_failure( 'api_error', $source );

        if ( self::blocks_on_outage() ) {
            return self::result( false, [ 'api_error' ] );
        }

        return self::result( true );
    }

    /**
     * Log and reject an answer of siteverify that carries no result, whatever the outage setting.
     *
     * @param string $cause  What was wrong with the answer.
     * @param string $source Integration that handled the request.
     *
     * @return object
     */
    private static function unusable_answer( $cause, $source ) {
        self::log( 'siteverify gave no usable answer, the request is rejected', $cause, $source );
        Analytics::record_failure( 'api_error', $source );

        return self::result( false, [ 'api_error' ] );
    }

    /**
     * Write one line about a failed verification to the PHP error log.
     *
     * @param string $event  What happened.
     * @param string $cause  Why.
     * @param string $source Integration that handled the request.
     *
     * @return void
     */
    private static function log( $event, $cause, $source ) {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Site owners need these in the server log, also without analytics.
        error_log( sprintf( 'CaptchaFox: %s (source: %s): %s', $event, $source, sanitize_text_field( $cause ) ) );
    }

    /**
     * Whether a siteverify outage rejects the request instead of passing it.
     *
     * @return bool
     */
    private static function blocks_on_outage() {
        $options = get_option( 'captchafox_security' );
        $enabled = isset( $options['field_block_on_outage'] ) && '1' === $options['field_block_on_outage'];

        return (bool) apply_filters( 'capf_block_on_outage', $enabled );
    }

    /**
     * Check that the honeypot field was not filled in.
     *
     * Returns true when the honeypot is disabled or empty (the request is
     * allowed to continue), and false when it was filled in (likely a bot).
     *
     * @return bool
     */
    public static function passed_honeypot() {
        if ( ! CaptchaFox::is_honeypot_enabled() ) {
            return true;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $value = isset( $_POST[ CaptchaFox::HONEYPOT_NAME ] ) ?
            sanitize_text_field( wp_unslash( $_POST[ CaptchaFox::HONEYPOT_NAME ] ) ) :
            '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return '' === $value;
    }

    /**
     * Check that the form was not submitted faster than the configured minimum.
     *
     * Returns true when the time trap is disabled, when the signed timestamp is
     * absent (integrations that do not render it are not penalised), or when
     * enough time has elapsed. Returns false for forged tokens or submissions
     * that arrived too quickly (likely a bot).
     *
     * @return bool
     */
    public static function passed_min_time() {
        $min = CaptchaFox::get_min_time();

        if ( $min <= 0 ) {
            return true;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $value = isset( $_POST[ CaptchaFox::TIMESTAMP_NAME ] ) ?
            sanitize_text_field( wp_unslash( $_POST[ CaptchaFox::TIMESTAMP_NAME ] ) ) :
            '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( '' === $value ) {
            return true;
        }

        $timestamp = CaptchaFox::verify_timestamp( $value );

        if ( null === $timestamp ) {
            return false;
        }

        return ( time() - $timestamp ) >= $min;
    }
}
