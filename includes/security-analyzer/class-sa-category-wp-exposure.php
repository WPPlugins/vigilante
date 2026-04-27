<?php
/**
 * Security Analyzer — WP information exposure category (18 pts).
 *
 * Checks: meta_generator (2), rest_users_enum (3), author_scanning (2),
 * wp_version_public (1), readme_exists (1), license_exists (1),
 * rsd_link (1), wlw_manifest (1), shortlink (1), active_theme_info (info, 5 pts
 * reserved for bonus "theme up-to-date" when applicable).
 *
 * @package Vigilante
 * @since   2.1.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WordPress exposure checks.
 */
class Vigilante_SA_Category_WP_Exposure {

    const SLUG = 'wp_exposure';

    /**
     * @var Vigilante_Settings
     */
    private $settings;

    public function __construct( Vigilante_Settings $settings ) {
        $this->settings = $settings;
    }

    /**
     * Run the category.
     *
     * @param string $phase 'fast' | 'slow' | 'all'.
     * @return Vigilante_SA_Check_Result[]
     */
    public function run( $phase = 'all' ) {
        $results = array();

        if ( 'fast' === $phase || 'all' === $phase ) {
            $results[] = $this->check_readme_exists();
            $results[] = $this->check_license_exists();
            $results[] = $this->check_rsd_link();
            $results[] = $this->check_wlw_manifest();
            $results[] = $this->check_shortlink();
            $results[] = $this->check_active_theme_info();
        }

        if ( 'slow' === $phase || 'all' === $phase ) {
            $results[] = $this->check_meta_generator();
            $results[] = $this->check_rest_users_enum();
            $results[] = $this->check_author_scanning();
            $results[] = $this->check_wp_version_public();
        }

        return $results;
    }

    private function check_meta_generator() {
        $args = array(
            'id'       => 'meta_generator',
            'category' => self::SLUG,
            'max'      => 2,
            'label'    => __( 'No <meta name="generator"> in HTML', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'wp-hardening', 'vigilante-section-hardening-headers' ),
        );

        $remove_generator = (int) $this->settings->get_option( 'wp_hardening', 'remove_wp_generator', 0 );
        $probe            = Vigilante_SA_Helpers::probe_home();

        if ( null === $probe ) {
            $args['detail'] = __( 'Could not fetch the homepage to inspect HTML meta tags.', 'vigilante' );
            return Vigilante_SA_Check_Result::skip( $args );
        }

        $found = (bool) preg_match( '#<meta\s+name=["\']generator["\']#i', $probe['body'] );
        if ( ! $found ) {
            $args['detail'] = __( 'No generator meta tag exposed in the homepage HTML.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        if ( $remove_generator ) {
            $args['detail'] = __( 'The "remove generator" setting is on, but a generator meta tag is still rendered — likely from a plugin or theme.', 'vigilante' );
            return Vigilante_SA_Check_Result::warn( $args );
        }

        $args['detail'] = __( 'The homepage exposes the WordPress version through a <meta name="generator"> tag.', 'vigilante' );
        return Vigilante_SA_Check_Result::fail( $args );
    }

    private function check_rest_users_enum() {
        $args = array(
            'id'       => 'rest_users_enum',
            'category' => self::SLUG,
            'max'      => 3,
            'label'    => __( 'REST /wp/v2/users blocked for the public', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'rest-api', 'field-block-user-enumeration' ),
        );

        // The sub-toggle is only effective when the REST hardening module itself is enabled.
        $module_on   = (int) $this->settings->get_option( 'rest_api_security', 'enabled', 0 );
        $sub_on      = (int) $this->settings->get_option( 'rest_api_security', 'block_user_enumeration', 0 );
        $setting_on  = $module_on && $sub_on;
        $args['data'] = array(
            'rest_module_enabled' => (bool) $module_on,
            'block_sub_toggle'    => (bool) $sub_on,
        );

        $url      = rest_url( 'wp/v2/users' );
        $response = Vigilante_SA_Helpers::get( $url, array( 'redirection' => 0 ) );

        if ( is_wp_error( $response ) ) {
            $args['detail'] = __( 'Could not probe the REST users endpoint.', 'vigilante' );
            return Vigilante_SA_Check_Result::skip( $args );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );
        $args['data']['code'] = $code;

        // 401/403 => protected at the auth layer (e.g. Vigilante REST mode = authenticated_only).
        if ( in_array( $code, array( 401, 403 ), true ) ) {
            $args['detail'] = __( 'The REST users endpoint refuses unauthenticated requests.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        // 404 with rest_no_route => Vigilante's rest_endpoints filter removed the route. Correct protection.
        if ( 404 === $code ) {
            if ( false !== strpos( $body, 'rest_no_route' ) || false !== strpos( $body, '"code":"rest_no_route"' ) ) {
                $args['detail'] = __( 'The REST users endpoint is unregistered for anonymous clients (route hidden).', 'vigilante' );
                return Vigilante_SA_Check_Result::pass( $args );
            }
            $args['detail'] = __( 'The REST users endpoint returned 404 — likely blocked by a firewall rule.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        if ( 200 === $code ) {
            $decoded = json_decode( $body, true );
            if ( is_array( $decoded ) && empty( $decoded ) ) {
                $args['detail'] = __( 'The REST users endpoint returns an empty list to unauthenticated clients.', 'vigilante' );
                return Vigilante_SA_Check_Result::pass( $args );
            }
            if ( is_array( $decoded ) && ! empty( $decoded ) ) {
                $args['data']['users_leaked'] = count( $decoded );

                // Most common trap: sub-toggle is on but the REST hardening module master is off.
                if ( $sub_on && ! $module_on ) {
                    $args['detail'] = __( 'The "block user enumeration" option is on, but the REST API hardening module itself is disabled — so the filter never runs. Enable the REST API module to activate the block.', 'vigilante' );
                    return Vigilante_SA_Check_Result::fail( $args );
                }

                // Both flags on + still returning data → cache/CDN/priority override.
                if ( $setting_on ) {
                    $args['detail'] = sprintf(
                        /* translators: %d: number of users returned by the probe */
                        __( 'Block is fully enabled, but the probe still sees %d user records. A page cache, CDN, or higher-priority plugin filter is overriding the block — flush caches and re-scan.', 'vigilante' ),
                        count( $decoded )
                    );
                    return Vigilante_SA_Check_Result::warn( $args );
                }

                // Nothing on at all → real exposure.
                $args['detail'] = sprintf(
                    /* translators: %d: number of users leaked */
                    __( 'The REST users endpoint exposes %d user records publicly.', 'vigilante' ),
                    count( $decoded )
                );
                return Vigilante_SA_Check_Result::fail( $args );
            }
        }

        // Anything else (5xx, odd proxies): trust the Vigilante setting as authoritative
        // only when BOTH flags are on (module + sub-toggle).
        if ( $setting_on ) {
            $args['detail'] = sprintf(
                /* translators: %d: HTTP status code */
                __( 'The probe returned status %d, but Vigilant\'s user enumeration block is fully active.', 'vigilante' ),
                $code
            );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        $args['detail'] = sprintf(
            /* translators: %d: HTTP status code */
            __( 'The REST users endpoint responded with status %d — manual review recommended.', 'vigilante' ),
            $code
        );
        return Vigilante_SA_Check_Result::warn( $args );
    }

    private function check_author_scanning() {
        $args = array(
            'id'       => 'author_scanning',
            'category' => self::SLUG,
            'max'      => 2,
            'label'    => __( '?author=N not enumerable', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'users', 'field-block-author-scanning' ),
        );

        // The sub-toggle is only effective when the User Security module is enabled.
        // If the master module is off, the class is never instantiated and the hook is
        // never registered — the sub-toggle alone does nothing. Detect both so we can
        // tell the user exactly which switch is missing.
        $module_on  = (int) $this->settings->is_module_enabled( 'user_security' );
        $sub_on     = (int) $this->settings->get_option( 'user_security', 'block_author_scanning', 0 );
        $setting_on = $module_on && $sub_on;

        $url      = add_query_arg( 'author', 1, home_url( '/' ) );
        $response = Vigilante_SA_Helpers::get( $url, array( 'redirection' => 0 ) );

        if ( is_wp_error( $response ) ) {
            $args['detail'] = __( 'Could not probe ?author=1.', 'vigilante' );
            return Vigilante_SA_Check_Result::skip( $args );
        }

        $code     = (int) wp_remote_retrieve_response_code( $response );
        $location = (string) wp_remote_retrieve_header( $response, 'location' );
        $args['data'] = array(
            'code'             => $code,
            'location'         => $location,
            'module_enabled'   => (bool) $module_on,
            'block_sub_toggle' => (bool) $sub_on,
        );

        // Stock WP redirects /?author=1 to /author/USERNAME/ — that's the leak.
        if ( $code >= 300 && $code < 400 && $location && preg_match( '#/author/([^/?]+)#i', $location, $m ) ) {
            $args['data']['leaked_login'] = $m[1];

            // Common configuration trap: sub-toggle on but master module off.
            if ( $sub_on && ! $module_on ) {
                $args['detail'] = sprintf(
                    /* translators: %s: leaked username */
                    __( 'Author scanning still leaks the username "%s". The "Block author scanning" option is on, but the User Security module itself is disabled — so the protection never runs. Enable the module from the Dashboard modules grid.', 'vigilante' ),
                    $m[1]
                );
                return Vigilante_SA_Check_Result::fail( $args );
            }

            // Both flags on but the probe still leaks — usually a caching/CDN layer
            // serving a stale anonymous response, or a server cache bypassing PHP.
            if ( $setting_on ) {
                $args['detail'] = sprintf(
                    /* translators: %s: leaked username */
                    __( 'Author scanning still leaks the username "%s" even though the protection is enabled. A cache or CDN may be serving an old response — purge your page cache and re-scan.', 'vigilante' ),
                    $m[1]
                );
                return Vigilante_SA_Check_Result::warn( $args );
            }

            // Both flags off: clean FAIL.
            $args['detail'] = sprintf(
                /* translators: %s: leaked username */
                __( 'Author scanning leaks the username "%s" via redirect to /author/NAME/.', 'vigilante' ),
                $m[1]
            );
            return Vigilante_SA_Check_Result::fail( $args );
        }

        // Any 3xx redirect that does NOT point to /author/NAME/ is a valid protection
        // (Vigilant's block_author_scan redirects to home_url() with 301).
        if ( $code >= 300 && $code < 400 ) {
            $args['detail'] = __( 'Author scanning redirects elsewhere (no username leaked).', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        if ( 200 === $code || 404 === $code || 403 === $code ) {
            $args['detail'] = __( 'Author scanning is blocked or does not leak a username.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        // Anything else: trust the setting if it's on.
        if ( $setting_on ) {
            $args['detail'] = sprintf(
                /* translators: %d: HTTP status code */
                __( '?author=1 returned %d. Vigilant\'s block is active so the protection is applied.', 'vigilante' ),
                $code
            );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        $args['detail'] = sprintf(
            /* translators: %d: HTTP status code */
            __( '?author=1 returned %d. Manual review recommended.', 'vigilante' ),
            $code
        );
        return Vigilante_SA_Check_Result::warn( $args );
    }

    private function check_wp_version_public() {
        $args = array(
            'id'       => 'wp_version_public',
            'category' => self::SLUG,
            'max'      => 1,
            'label'    => __( 'WordPress version not exposed in assets', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'wp-hardening', 'vigilante-section-hardening-headers' ),
        );

        $probe = Vigilante_SA_Helpers::probe_home();
        if ( null === $probe ) {
            $args['detail'] = __( 'Could not read homepage HTML.', 'vigilante' );
            return Vigilante_SA_Check_Result::skip( $args );
        }

        $version = get_bloginfo( 'version' );
        $leaked  = false;
        if ( $version && strpos( $probe['body'], '?ver=' . $version ) !== false ) {
            $leaked = true;
        }
        if ( $version && preg_match( '#content=["\']WordPress ' . preg_quote( $version, '#' ) . '["\']#i', $probe['body'] ) ) {
            $leaked = true;
        }

        if ( $leaked ) {
            $args['detail'] = sprintf(
                /* translators: %s: WordPress version */
                __( 'The exact WordPress version (%s) is present in homepage asset URLs.', 'vigilante' ),
                $version
            );
            return Vigilante_SA_Check_Result::fail( $args );
        }

        $args['detail'] = __( 'The WordPress version is not visible in homepage assets.', 'vigilante' );
        return Vigilante_SA_Check_Result::pass( $args );
    }

    private function check_readme_exists() {
        $args = array(
            'id'       => 'readme_exists',
            'category' => self::SLUG,
            'max'      => 1,
            'label'    => __( 'readme.html removed', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'tools', 'vigilante-section-tools-cleanup' ),
        );

        if ( ! Vigilante_SA_Helpers::abspath_file_exists( 'readme.html' ) ) {
            $args['detail'] = __( 'readme.html is not present at the WordPress root.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        $args['detail'] = __( 'readme.html is present at the site root and leaks the WordPress version to anyone who visits it.', 'vigilante' );
        return Vigilante_SA_Check_Result::fail( $args );
    }

    private function check_license_exists() {
        $args = array(
            'id'       => 'license_exists',
            'category' => self::SLUG,
            'max'      => 1,
            'label'    => __( 'license.txt removed', 'vigilante' ),
            'fix_link' => Vigilante_SA_Helpers::build_fix_url( 'tools', 'vigilante-section-tools-cleanup' ),
        );

        if ( ! Vigilante_SA_Helpers::abspath_file_exists( 'license.txt' ) ) {
            $args['detail'] = __( 'license.txt is not present at the WordPress root.', 'vigilante' );
            return Vigilante_SA_Check_Result::pass( $args );
        }

        $args['detail'] = __( 'license.txt is reachable publicly at the site root.', 'vigilante' );
        return Vigilante_SA_Check_Result::fail( $args );
    }

    private function check_rsd_link() {
        return $this->boolean_setting_check(
            'rsd_link',
            'wp_hardening',
            'remove_rsd_link',
            __( 'RSD link removed', 'vigilante' ),
            __( 'The Really Simple Discovery link is being removed from the HTML head.', 'vigilante' ),
            __( 'The RSD link is still rendered in the HTML head. Disable it under WP Hardening.', 'vigilante' ),
            1,
            Vigilante_SA_Helpers::build_fix_url( 'wp-hardening', 'vigilante-section-hardening-headers' )
        );
    }

    private function check_wlw_manifest() {
        return $this->boolean_setting_check(
            'wlw_manifest',
            'wp_hardening',
            'remove_wlw_manifest',
            __( 'Windows Live Writer manifest removed', 'vigilante' ),
            __( 'The WLW manifest link is being removed from the HTML head.', 'vigilante' ),
            __( 'The WLW manifest link is still rendered. Disable it under WP Hardening.', 'vigilante' ),
            1,
            Vigilante_SA_Helpers::build_fix_url( 'wp-hardening', 'vigilante-section-hardening-headers' )
        );
    }

    private function check_shortlink() {
        return $this->boolean_setting_check(
            'shortlink',
            'wp_hardening',
            'remove_shortlink',
            __( 'Shortlink header removed', 'vigilante' ),
            __( 'The Shortlink header is being removed from the response.', 'vigilante' ),
            __( 'The Shortlink header is still rendered. Disable it under WP Hardening.', 'vigilante' ),
            1,
            Vigilante_SA_Helpers::build_fix_url( 'wp-hardening', 'vigilante-section-hardening-headers' )
        );
    }

    private function check_active_theme_info() {
        $theme = wp_get_theme();
        $args  = array(
            'id'       => 'active_theme_info',
            'category' => self::SLUG,
            'max'      => 5,
            'label'    => __( 'Active theme', 'vigilante' ),
            'fix_link' => '',
        );

        if ( ! $theme || ! $theme->exists() ) {
            $args['detail'] = __( 'Could not read active theme metadata.', 'vigilante' );
            return Vigilante_SA_Check_Result::skip( $args );
        }

        $name    = $theme->get( 'Name' );
        $version = $theme->get( 'Version' );
        $author  = $theme->get( 'Author' );

        $args['data']   = array(
            'name'    => $name,
            'version' => $version,
            'author'  => $author,
        );
        $args['detail'] = sprintf(
            /* translators: 1: theme name, 2: version, 3: author */
            __( '%1$s %2$s by %3$s.', 'vigilante' ),
            $name,
            $version,
            wp_strip_all_tags( (string) $author )
        );

        // Give full info points if no theme update is pending; otherwise warn.
        if ( ! function_exists( 'get_theme_updates' ) ) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        $updates = function_exists( 'get_theme_updates' ) ? get_theme_updates() : array();
        $slug    = $theme->get_stylesheet();

        if ( isset( $updates[ $slug ] ) ) {
            $args['detail'] .= ' ' . __( 'An update is available.', 'vigilante' );
            return Vigilante_SA_Check_Result::warn( $args );
        }

        return Vigilante_SA_Check_Result::pass( $args );
    }

    /**
     * Shared helper for the three "remove X from head" boolean checks.
     */
    private function boolean_setting_check( $id, $section, $key, $label, $pass_detail, $fail_detail, $max, $fix_link ) {
        $args = array(
            'id'       => $id,
            'category' => self::SLUG,
            'max'      => $max,
            'label'    => $label,
            'fix_link' => $fix_link,
        );

        $enabled = (int) $this->settings->get_option( $section, $key, 0 );
        if ( $enabled ) {
            $args['detail'] = $pass_detail;
            return Vigilante_SA_Check_Result::pass( $args );
        }

        $args['detail'] = $fail_detail;
        return Vigilante_SA_Check_Result::fail( $args );
    }
}
