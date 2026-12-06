<?php
/**
 * Plugin Name: Cloudfactory sign-in links
 * Description: Signs in to WordPress with a one-time link from the Cloudfactory panel.
 * Version: 1
 *
 * Cloudfactory sign-in links. Cloudfactory writes this file when a user asks the panel for a
 * sign-in link. Do not change the file: Cloudfactory writes it again.
 *
 * The panel makes a random token and gives the link /wp-login.php?cloudfactory-sign-in=TOKEN
 * to the user. The agent keeps the SHA-256 hash of the token, the user and the end time in
 * the option "cloudfactory_sign_in". A correct token signs in one time, before the end time.
 */

defined('ABSPATH') || exit;

final class Cloudfactory_Sign_In
{
    const OPTION = 'cloudfactory_sign_in';

    const PARAMETER = 'cloudfactory-sign-in';

    public static function start()
    {
        // Before the plugins that hide wp-login.php: they stop the request on plugins_loaded.
        add_action('plugins_loaded', [self::class, 'signIn'], 1);
    }

    public static function signIn()
    {
        if (!isset($_GET[self::PARAMETER]) || !self::isSignInPage()) {
            return;
        }
        $token = $_GET[self::PARAMETER];
        $link = get_option(self::OPTION);
        if (!is_string($token) || strlen($token) < 32 || !is_array($link) || !isset($link['hash'], $link['user'], $link['expires']) || !is_string($link['hash'])) {
            self::refuse();
        }
        if ((int) $link['expires'] < time()) {
            delete_option(self::OPTION);
            self::refuse();
        }
        if (!hash_equals($link['hash'], hash('sha256', $token))) {
            self::refuse();
        }
        // The link works one time: only the request that removes the option signs in.
        if (!delete_option(self::OPTION)) {
            self::refuse();
        }
        $user = is_int($link['user']) ? get_user_by('id', $link['user']) : get_user_by('login', (string) $link['user']);
        if (!$user) {
            self::refuse();
        }
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, false);
        do_action('wp_login', $user->user_login, $user);
        nocache_headers();
        wp_safe_redirect(admin_url());
        exit;
    }

    private static function isSignInPage()
    {
        $path = wp_parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);

        return is_string($path) && substr($path, -strlen('/wp-login.php')) === '/wp-login.php';
    }

    private static function refuse()
    {
        nocache_headers();
        wp_die(
            esc_html('This sign-in link is not valid. A link works one time, for five minutes. Open the WordPress tab of the website in the panel, and get a new link.'),
            esc_html('Sign-in link'),
            ['response' => 403]
        );
        exit;
    }
}

Cloudfactory_Sign_In::start();
