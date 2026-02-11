<?php
/**
 * Activity Log Class
 *
 * Handles security event logging with configurable retention
 *
 * @package Vigilante
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class Vigilante_Activity_Log
 *
 * Manages activity logging
 */
class Vigilante_Activity_Log {

    /**
     * Settings instance
     *
     * @var Vigilante_Settings
     */
    private $settings;

    /**
     * Database instance
     *
     * @var Vigilante_Database
     */
    private $database;

    /**
     * Activity log options
     *
     * @var array
     */
    private $options;

    /**
     * Constructor
     *
     * @param Vigilante_Settings $settings Settings instance.
     * @param Vigilante_Database $database Database instance.
     */
    public function __construct( $settings, $database ) {
        $this->settings = $settings;
        $this->database = $database;
        $this->options  = $settings->get_section( 'activity_log' );

        if ( ! empty( $this->options['enabled'] ) ) {
            $this->init_hooks();
        }
    }

    /**
     * Initialize logging hooks
     */
    private function init_hooks() {
        // Post changes
        if ( ! empty( $this->options['log_post_changes'] ) ) {
            add_action( 'transition_post_status', array( $this, 'log_post_status_change' ), 10, 3 );
            add_action( 'delete_post', array( $this, 'log_post_delete' ) );
        }

        // Plugin changes
        if ( ! empty( $this->options['log_plugin_changes'] ) ) {
            add_action( 'activated_plugin', array( $this, 'log_plugin_activated' ) );
            add_action( 'deactivated_plugin', array( $this, 'log_plugin_deactivated' ) );
            add_action( 'upgrader_process_complete', array( $this, 'log_plugin_update' ), 10, 2 );
            add_action( 'deleted_plugin', array( $this, 'log_plugin_deleted' ), 10, 2 );
        }

        // Theme changes
        if ( ! empty( $this->options['log_theme_changes'] ) ) {
            add_action( 'switch_theme', array( $this, 'log_theme_switch' ), 10, 3 );
        }

        // Option changes
        if ( ! empty( $this->options['log_option_changes'] ) ) {
            add_action( 'updated_option', array( $this, 'log_option_update' ), 10, 3 );
        }

        // Comment changes
        if ( ! empty( $this->options['log_comments'] ) ) {
            add_action( 'wp_insert_comment', array( $this, 'log_comment_insert' ), 10, 2 );
            add_action( 'spam_comment', array( $this, 'log_comment_spam' ) );
            add_action( 'trash_comment', array( $this, 'log_comment_trash' ) );
            add_action( 'delete_comment', array( $this, 'log_comment_delete' ) );
        }

        // Media uploads
        if ( ! empty( $this->options['log_media'] ) ) {
            add_action( 'add_attachment', array( $this, 'log_media_upload' ) );
            add_action( 'delete_attachment', array( $this, 'log_media_delete' ) );
        }
    }

    /**
     * Log an event
     *
     * @param string $type     Event type.
     * @param string $action   Event action.
     * @param string $message  Event message.
     * @param array  $data     Additional data.
     * @param string $severity Severity level: info, warning, critical.
     * @return int|false Log ID or false.
     */
    public function log( $type, $action, $message, $data = array(), $severity = 'info' ) {
        // Always check current settings (not cached from constructor)
        $current_options = $this->settings->get_section( 'activity_log' );
        
        // Check if logging is enabled in current settings
        if ( empty( $current_options['enabled'] ) ) {
            return false;
        }

        // Also check if the activity_log module is enabled
        $all_options = $this->settings->get_all_options();
        if ( empty( $all_options['modules']['activity_log'] ) ) {
            return false;
        }

        // Check if user is excluded
        $user_id = get_current_user_id();
        if ( $this->is_user_excluded( $user_id ) ) {
            return false;
        }

        // Check if IP is excluded
        $ip = $this->database->get_client_ip();
        if ( $this->is_ip_excluded( $ip ) ) {
            return false;
        }

        $log_data = array(
            'event_type'    => $type,
            'event_action'  => $action,
            'event_message' => $message,
            'user_id'       => $user_id,
            'ip_address'    => $ip,
            'severity'      => $severity,
            'extra_data'    => $data,
        );

        // Extract object info from data if present
        if ( isset( $data['object_type'] ) ) {
            $log_data['object_type'] = $data['object_type'];
            unset( $data['object_type'] );
        }

        if ( isset( $data['object_id'] ) ) {
            $log_data['object_id'] = $data['object_id'];
            unset( $data['object_id'] );
        }

        if ( isset( $data['object_name'] ) ) {
            $log_data['object_name'] = $data['object_name'];
            unset( $data['object_name'] );
        }

        return $this->database->insert_activity_log( $log_data );
    }

    /**
     * Log post status change
     *
     * @param string  $new_status New status.
     * @param string  $old_status Old status.
     * @param WP_Post $post       Post object.
     */
    public function log_post_status_change( $new_status, $old_status, $post ) {
        // Skip auto-saves and revisions
        if ( wp_is_post_autosave( $post ) || wp_is_post_revision( $post ) ) {
            return;
        }

        // Skip if status didn't change
        if ( $new_status === $old_status ) {
            return;
        }

        // Skip certain post types
        $skip_types = array( 'nav_menu_item', 'revision', 'attachment' );
        if ( in_array( $post->post_type, $skip_types, true ) ) {
            return;
        }

        $action = 'updated';
        $severity = 'info';

        if ( 'auto-draft' === $old_status && 'draft' === $new_status ) {
            $action = 'created';
        } elseif ( 'publish' === $new_status ) {
            $action = 'published';
        } elseif ( 'trash' === $new_status ) {
            $action = 'trashed';
            $severity = 'warning';
        }

        $this->log(
            'content',
            $action,
            sprintf(
                /* translators: 1: Post type, 2: Post title, 3: Old status, 4: New status */
                __( '%1$s "%2$s" status changed: %3$s -> %4$s', 'vigilante' ),
                ucfirst( $post->post_type ),
                $post->post_title,
                $old_status,
                $new_status
            ),
            array(
                'object_type' => $post->post_type,
                'object_id'   => $post->ID,
                'object_name' => $post->post_title,
                'old_status'  => $old_status,
                'new_status'  => $new_status,
            ),
            $severity
        );
    }

    /**
     * Log post deletion
     *
     * @param int $post_id Post ID.
     */
    public function log_post_delete( $post_id ) {
        $post = get_post( $post_id );

        if ( ! $post || wp_is_post_revision( $post ) ) {
            return;
        }

        $skip_types = array( 'nav_menu_item', 'revision' );
        if ( in_array( $post->post_type, $skip_types, true ) ) {
            return;
        }

        $this->log(
            'content',
            'deleted',
            sprintf(
                /* translators: 1: Post type, 2: Post title */
                __( '%1$s "%2$s" permanently deleted', 'vigilante' ),
                ucfirst( $post->post_type ),
                $post->post_title
            ),
            array(
                'object_type' => $post->post_type,
                'object_id'   => $post->ID,
                'object_name' => $post->post_title,
            ),
            'warning'
        );
    }

    /**
     * Log plugin activation
     *
     * @param string $plugin Plugin path.
     */
    public function log_plugin_activated( $plugin ) {
        $plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin );

        $this->log(
            'plugin',
            'activated',
            sprintf(
                /* translators: %s: Plugin name */
                __( 'Plugin activated: %s', 'vigilante' ),
                $plugin_data['Name']
            ),
            array(
                'object_type' => 'plugin',
                'object_name' => $plugin_data['Name'],
                'plugin_path' => $plugin,
                'version'     => $plugin_data['Version'],
            ),
            'info'
        );
    }

    /**
     * Log plugin deactivation
     *
     * @param string $plugin Plugin path.
     */
    public function log_plugin_deactivated( $plugin ) {
        $plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin );

        $this->log(
            'plugin',
            'deactivated',
            sprintf(
                /* translators: %s: Plugin name */
                __( 'Plugin deactivated: %s', 'vigilante' ),
                $plugin_data['Name']
            ),
            array(
                'object_type' => 'plugin',
                'object_name' => $plugin_data['Name'],
                'plugin_path' => $plugin,
            ),
            'warning'
        );
    }

    /**
     * Log plugin update
     *
     * @param WP_Upgrader $upgrader Upgrader instance.
     * @param array       $options  Update options.
     */
    public function log_plugin_update( $upgrader, $options ) {
        if ( 'update' !== $options['action'] || 'plugin' !== $options['type'] ) {
            return;
        }

        if ( isset( $options['plugins'] ) ) {
            foreach ( $options['plugins'] as $plugin ) {
                $plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin );

                $this->log(
                    'plugin',
                    'updated',
                    sprintf(
                        /* translators: 1: Plugin name, 2: Version */
                        __( 'Plugin updated: %1$s to version %2$s', 'vigilante' ),
                        $plugin_data['Name'],
                        $plugin_data['Version']
                    ),
                    array(
                        'object_type' => 'plugin',
                        'object_name' => $plugin_data['Name'],
                        'version'     => $plugin_data['Version'],
                    ),
                    'info'
                );
            }
        }
    }

    /**
     * Log plugin deletion
     *
     * @param string $plugin Plugin path.
     * @param bool   $deleted Whether deletion was successful.
     */
    public function log_plugin_deleted( $plugin, $deleted ) {
        if ( ! $deleted ) {
            return;
        }

        $this->log(
            'plugin',
            'deleted',
            sprintf(
                /* translators: %s: Plugin path */
                __( 'Plugin deleted: %s', 'vigilante' ),
                $plugin
            ),
            array(
                'object_type' => 'plugin',
                'plugin_path' => $plugin,
            ),
            'warning'
        );
    }

    /**
     * Log theme switch
     *
     * @param string   $new_name  New theme name.
     * @param WP_Theme $new_theme New theme object.
     * @param WP_Theme $old_theme Old theme object.
     */
    public function log_theme_switch( $new_name, $new_theme, $old_theme ) {
        $this->log(
            'theme',
            'switched',
            sprintf(
                /* translators: 1: Old theme name, 2: New theme name */
                __( 'Theme switched from %1$s to %2$s', 'vigilante' ),
                $old_theme->get( 'Name' ),
                $new_name
            ),
            array(
                'object_type' => 'theme',
                'object_name' => $new_name,
                'old_theme'   => $old_theme->get( 'Name' ),
                'new_theme'   => $new_name,
            ),
            'warning'
        );
    }

    /**
     * Log option update
     *
     * @param string $option    Option name.
     * @param mixed  $old_value Old value.
     * @param mixed  $new_value New value.
     */
    public function log_option_update( $option, $old_value, $new_value ) {
        // Skip transients and certain options
        $skip_patterns = array(
            '_transient_',
            '_site_transient_',
            'cron',
            'auto_core_update',
            'action_scheduler_',
            'wc_admin_',
        );

        foreach ( $skip_patterns as $pattern ) {
            if ( strpos( $option, $pattern ) !== false ) {
                return;
            }
        }

        // Only log certain important options
        $important_options = array(
            'siteurl',
            'home',
            'blogname',
            'admin_email',
            'users_can_register',
            'default_role',
            'permalink_structure',
            'active_plugins',
            'template',
            'stylesheet',
        );

        if ( ! in_array( $option, $important_options, true ) ) {
            return;
        }

        $this->log(
            'settings',
            'option_updated',
            sprintf(
                /* translators: %s: Option name */
                __( 'Option updated: %s', 'vigilante' ),
                $option
            ),
            array(
                'option_name' => $option,
            ),
            'info'
        );
    }

    /**
     * Log comment insert
     *
     * @param int        $comment_id Comment ID.
     * @param WP_Comment $comment    Comment object.
     */
    public function log_comment_insert( $comment_id, $comment ) {
        $this->log(
            'comment',
            'created',
            sprintf(
                /* translators: 1: Comment author, 2: Post ID */
                __( 'New comment by %1$s on post #%2$d', 'vigilante' ),
                $comment->comment_author,
                $comment->comment_post_ID
            ),
            array(
                'object_type'    => 'comment',
                'object_id'      => $comment_id,
                'comment_author' => $comment->comment_author,
                'post_id'        => $comment->comment_post_ID,
            ),
            'info'
        );
    }

    /**
     * Log comment marked as spam
     *
     * @param int $comment_id Comment ID.
     */
    public function log_comment_spam( $comment_id ) {
        $comment = get_comment( $comment_id );

        $this->log(
            'comment',
            'spam',
            sprintf(
                /* translators: 1: Comment author, 2: Comment ID */
                __( 'Comment by %1$s marked as spam (ID: %2$d)', 'vigilante' ),
                $comment->comment_author,
                $comment_id
            ),
            array(
                'object_type' => 'comment',
                'object_id'   => $comment_id,
            ),
            'info'
        );
    }

    /**
     * Log comment trashed
     *
     * @param int $comment_id Comment ID.
     */
    public function log_comment_trash( $comment_id ) {
        $comment = get_comment( $comment_id );

        $this->log(
            'comment',
            'trashed',
            sprintf(
                /* translators: %d: Comment ID */
                __( 'Comment trashed (ID: %d)', 'vigilante' ),
                $comment_id
            ),
            array(
                'object_type' => 'comment',
                'object_id'   => $comment_id,
            ),
            'info'
        );
    }

    /**
     * Log comment deleted
     *
     * @param int $comment_id Comment ID.
     */
    public function log_comment_delete( $comment_id ) {
        $this->log(
            'comment',
            'deleted',
            sprintf(
                /* translators: %d: Comment ID */
                __( 'Comment permanently deleted (ID: %d)', 'vigilante' ),
                $comment_id
            ),
            array(
                'object_type' => 'comment',
                'object_id'   => $comment_id,
            ),
            'warning'
        );
    }

    /**
     * Log media upload
     *
     * @param int $attachment_id Attachment ID.
     */
    public function log_media_upload( $attachment_id ) {
        $attachment = get_post( $attachment_id );

        $this->log(
            'media',
            'uploaded',
            sprintf(
                /* translators: %s: File name */
                __( 'Media uploaded: %s', 'vigilante' ),
                $attachment->post_title
            ),
            array(
                'object_type' => 'attachment',
                'object_id'   => $attachment_id,
                'object_name' => $attachment->post_title,
                'mime_type'   => $attachment->post_mime_type,
            ),
            'info'
        );
    }

    /**
     * Log media deletion
     *
     * @param int $attachment_id Attachment ID.
     */
    public function log_media_delete( $attachment_id ) {
        $attachment = get_post( $attachment_id );

        if ( $attachment ) {
            $this->log(
                'media',
                'deleted',
                sprintf(
                    /* translators: %s: File name */
                    __( 'Media deleted: %s', 'vigilante' ),
                    $attachment->post_title
                ),
                array(
                    'object_type' => 'attachment',
                    'object_id'   => $attachment_id,
                    'object_name' => $attachment->post_title,
                ),
                'warning'
            );
        }
    }

    /**
     * Check if user is excluded from logging
     *
     * @param int $user_id User ID.
     * @return bool
     */
    private function is_user_excluded( $user_id ) {
        $excluded = $this->options['excluded_users'] ?? array();
        return in_array( $user_id, array_map( 'absint', $excluded ), true );
    }

    /**
     * Check if IP is excluded from logging
     *
     * @param string $ip IP address.
     * @return bool
     */
    private function is_ip_excluded( $ip ) {
        $excluded = $this->options['excluded_ips'] ?? array();
        return in_array( $ip, $excluded, true );
    }

    /**
     * Get logs with pagination
     *
     * @param array $args Query arguments.
     * @return array
     */
    public function get_logs( $args = array() ) {
        return $this->database->get_activity_logs( $args );
    }

    /**
     * Get total logs count
     *
     * @param array $args Query arguments.
     * @return int
     */
    public function get_logs_count( $args = array() ) {
        return $this->database->get_activity_logs_count( $args );
    }

    /**
     * Cleanup old logs based on retention settings
     */
    public function cleanup_old_logs() {
        $retention_days = absint( $this->options['retention_days'] ?? 30 );
        $max_entries = absint( $this->options['max_entries'] ?? 10000 );

        // Delete by age
        $this->database->cleanup_old_activity_logs( $retention_days );

        // Delete by count if needed
        $count = $this->database->get_activity_logs_count();
        if ( $count > $max_entries ) {
            $to_delete = $count - $max_entries;
            global $wpdb;
            $table = $this->database->get_activity_log_table();

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i ORDER BY created_at ASC LIMIT %d',
                    $table,
                    $to_delete
                )
            );
        }
    }

    /**
     * Clear all logs
     *
     * @return bool
     */
    public function clear_all_logs() {
        return $this->database->truncate_activity_log();
    }

    /**
     * Export logs to array
     *
     * @param array $args Query arguments.
     * @return array
     */
    public function export_logs( $args = array() ) {
        $args['per_page'] = 9999;
        return $this->get_logs( $args );
    }

    /**
     * Get available event types
     *
     * @return array
     */
    public static function get_event_types() {
        return array(
            'login'    => __( 'Login Events', 'vigilante' ),
            'user'     => __( 'User Events', 'vigilante' ),
            'content'  => __( 'Content Events', 'vigilante' ),
            'plugin'   => __( 'Plugin Events', 'vigilante' ),
            'theme'    => __( 'Theme Events', 'vigilante' ),
            'settings' => __( 'Settings Events', 'vigilante' ),
            'comment'  => __( 'Comment Events', 'vigilante' ),
            'media'    => __( 'Media Events', 'vigilante' ),
            'firewall' => __( 'Firewall Events', 'vigilante' ),
            'file'     => __( 'File Events', 'vigilante' ),
            'system'   => __( 'System Events', 'vigilante' ),
        );
    }

    /**
     * Get severity levels
     *
     * @return array
     */
    public static function get_severity_levels() {
        return array(
            'info'     => __( 'Info', 'vigilante' ),
            'warning'  => __( 'Warning', 'vigilante' ),
            'critical' => __( 'Critical', 'vigilante' ),
        );
    }
}