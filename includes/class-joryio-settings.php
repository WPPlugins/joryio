<?php
/**
 * Joryio Settings Class
 *
 * Handles admin settings page and plugin configuration.
 *
 * @package Joryio
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// The plugin keeps abandoned carts and recovery-link restores in its own
// tables ({$wpdb->prefix}joryio_carts, {$wpdb->prefix}joryio_restore_links),
// which have no WordPress API or object cache to go through. Table and column
// names come from $wpdb->prefix and constants in this file, never from a
// request; every value goes through $wpdb->prepare().
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Settings Class
 */
class Joryio_Settings {

    /** Per-user transient: the "Joryio could not be told" disconnect notice (1.6.19). */
    const DISCONNECT_NOTICE_TRANSIENT = 'joryio_disconnect_notice_';

    /**
     * Settings group of each tab with an options.php form (1.6.32). The option
     * names are unchanged; only the group (never stored) is per tab.
     */
    const SETTINGS_GROUPS = array(
        'tracking' => 'joryio_settings_tracking',
        'store' => 'joryio_settings_store',
        'consent' => 'joryio_settings_consent',
        'in-app' => 'joryio_settings_in_app',
    );

    /**
     * Constructor
     */
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('wp_ajax_joryio_connect', array($this, 'ajax_connect'));
        add_action('wp_ajax_joryio_disconnect', array($this, 'ajax_disconnect'));
        // 1.6.49 (D190): "Retry now" for the event queue.
        add_action('admin_post_joryio_retry_event_queue', array($this, 'retry_event_queue'));
        add_action('wp_ajax_joryio_test_connection', array($this, 'ajax_test_connection'));
        // 1.6.35: wp-admin/options.php asks for manage_options on every
        // settings group unless told otherwise; the page itself is for
        // admin_capability() (manage_woocommerce on a store), so saving a tab
        // needs exactly the capability that opens the page.
        foreach (self::SETTINGS_GROUPS as $group) {
            add_filter('option_page_capability_' . $group, array($this, 'settings_capability'));
        }
    }

    /**
     * The capability options.php checks before saving a Joryio settings tab.
     *
     * @return string
     */
    public function settings_capability() {
        return joryio()->admin_capability();
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        if (joryio()->has_woocommerce()) {
            add_submenu_page(
                'woocommerce',
                __('Joryio', 'joryio'),
                __('Joryio', 'joryio'),
                'manage_woocommerce',
                'joryio',
                array($this, 'render_settings_page')
            );
            return;
        }
        // A site without WooCommerce: Settings > Joryio.
        add_options_page(
            __('Joryio', 'joryio'),
            __('Joryio', 'joryio'),
            'manage_options',
            'joryio',
            array($this, 'render_settings_page')
        );
    }

    /**
     * The settings page's tabs (1.6.32), in order: slug => label. Not
     * connected: the Connection tab only - nothing else works before the
     * site is connected. The store tabs exist only with WooCommerce.
     *
     * @param bool $has_store WooCommerce is active.
     * @param bool $is_connected The site is connected to Joryio.
     * @return array<string, string>
     */
    public static function tabs($has_store, $is_connected) {
        $tabs = array('connection' => __('Connection', 'joryio'));
        if (!$is_connected) {
            return $tabs;
        }
        $tabs['tracking'] = __('Tracking & identity', 'joryio');
        if ($has_store) {
            $tabs['store'] = __('Store', 'joryio');
            $tabs['consent'] = __('Consent', 'joryio');
        }
        $tabs['in-app'] = __('In-app & web push', 'joryio');
        $tabs['forms'] = __('Forms', 'joryio');
        return $tabs;
    }

    /**
     * The tab to show: the requested one when it is a tab of this page, else
     * the first (Connection).
     *
     * @param mixed $requested The `tab` query arg.
     * @param array $tabs self::tabs().
     * @return string
     */
    public static function resolve_tab($requested, array $tabs) {
        $requested = is_string($requested) ? sanitize_key($requested) : '';
        return isset($tabs[$requested]) ? $requested : (string) key($tabs);
    }

    /**
     * The settings group a tab's options.php form saves (1.6.32). One group
     * per tab: wp-admin/options.php writes EVERY option of the posted group,
     * one missing from the post as empty - with one group for the whole page,
     * saving one tab would switch off every checkbox of the others.
     *
     * @param string $tab
     * @return string '' for a tab without an options.php form.
     */
    public static function settings_group($tab) {
        return isset(self::SETTINGS_GROUPS[$tab]) ? self::SETTINGS_GROUPS[$tab] : '';
    }

    /**
     * The settings page URL, on a tab.
     *
     * @param string $tab
     * @return string
     */
    public static function tab_url($tab) {
        return joryio()->settings_url($tab);
    }

    /**
     * Register settings
     */
    public function register_settings() {
        // 1.6.19: the connection options (joryio_api_key, joryio_api_endpoint,
        // joryio_workspace_id) are NOT registered here. They are written by the
        // Connect / Disconnect AJAX calls, never by the Settings form, and
        // WordPress's options.php writes every registered option of the group
        // that is missing from the posted form as empty: every "Save Changes"
        // since 1.0 erased the API key, the Server URL and the Workspace ID.
        // The page still said "Connected", but nothing reached Joryio any more
        // (events, the opt-in report, the Disconnect call).
        // 1.6.32: the same rule per tab - every option registered for a tab's
        // group is a field of that tab's form, and of no other tab's
        // (tests/settings-tabs-test.php renders every tab and checks it).
        $tracking = self::settings_group('tracking');
        register_setting($tracking, 'joryio_inject_tracking', array(
            'sanitize_callback' => 'rest_sanitize_boolean',
            'default' => true,
        ));
        // 1.6.22: applies to forms too, so registered on every site.
        register_setting($tracking, Joryio_Visitor_Identity_Report::OPTION, array(
            'sanitize_callback' => array('Joryio_Visitor_Identity_Report', 'sanitize'),
            'default' => Joryio_Visitor_Identity_Report::DEFAULT_VALUE,
        ));
        // 1.6.51: "Record AI visits" (on by default, any site).
        register_setting($tracking, Joryio_Ai_Visits_Recorder::OPTION_ENABLED, array(
            'sanitize_callback' => 'rest_sanitize_boolean',
            'default' => true,
        ));

        // Web SDK: in-app messages and web push (1.5.0). The default is applied
        // on read (Joryio_Web_Sdk::settings), so an upgraded install that never
        // saved this form gets in-app + HTML on and web push off.
        foreach (Joryio_Web_Sdk::DEFAULTS as $option => $default) {
            register_setting(self::settings_group('in-app'), $option, array(
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => $default,
            ));
        }

        // 1.6.48: "Don't apply web personalization on the server" (off by default).
        register_setting(self::settings_group('in-app'), Joryio_Page_Edits_Buffer::OPTION_SERVER_OFF, array(
            'sanitize_callback' => 'rest_sanitize_boolean',
            'default' => false,
        ));

        // Store settings exist only on a store. Registered settings missing from
        // a saved form are written as empty by WordPress, so a site without
        // WooCommerce (whose page has no store tabs) must not register them.
        if (!joryio()->has_woocommerce()) {
            return;
        }
        $store = self::settings_group('store');
        register_setting($store, 'joryio_abandonment_time', array(
            'sanitize_callback' => 'absint',
            'default' => 30,
        ));
        register_setting($store, 'joryio_restore_reuse_days', array(
            'sanitize_callback' => array('Joryio_Restore_Link_Rule', 'reuse_days'),
            'default' => Joryio_Restore_Link_Rule::REUSE_DAYS_DEFAULT,
        ));
        register_setting($store, 'joryio_track_guests', array(
            'sanitize_callback' => 'rest_sanitize_boolean',
            'default' => true,
        ));

        // Marketing consent checkbox
        $consent = self::settings_group('consent');
        foreach (array('joryio_consent_checkout', 'joryio_consent_block_checkout', 'joryio_consent_registration', 'joryio_consent_default_checked', 'joryio_consent_sms') as $option) {
            register_setting($consent, $option, array(
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false,
            ));
        }
        // 1.6.27: "An unticked opt-in box ... unsubscribes the person" (off).
        foreach (Joryio_Untick_Optout_Report::OPTIONS as $option) {
            register_setting($consent, $option, array(
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false,
            ));
        }
        register_setting($consent, 'joryio_consent_record_mode', array(
            'sanitize_callback' => array('Joryio_Checkout_Consent_State', 'mode'),
            'default' => 'order',
        ));
        register_setting($consent, 'joryio_consent_tick_limit', array(
            'sanitize_callback' => array('Joryio_Consent_Limiter', 'limit_of'),
            'default' => Joryio_Consent_Limiter::DEFAULT_LIMIT,
        ));
        register_setting($consent, 'joryio_consent_label', array(
            'sanitize_callback' => array($this, 'sanitize_consent_label'),
            'default' => '',
        ));
        register_setting($consent, 'joryio_consent_sms_label', array(
            'sanitize_callback' => array($this, 'sanitize_consent_label'),
            'default' => '',
        ));
    }

    /**
     * Enqueue admin scripts
     *
     * @param string $hook Current admin page hook
     */
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'woocommerce_page_joryio' && $hook !== 'settings_page_joryio') {
            return;
        }

        wp_enqueue_style(
            'joryio-admin',
            JORYIO_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            JORYIO_VERSION
        );

        wp_enqueue_script(
            'joryio-admin',
            JORYIO_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery'),
            JORYIO_VERSION,
            true
        );

        wp_localize_script('joryio-admin', 'joryioAdmin', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('joryio_admin'),
            'strings' => array(
                'connecting' => __('Connecting...', 'joryio'),
                'disconnecting' => __('Disconnecting...', 'joryio'),
                'testing' => __('Testing...', 'joryio'),
                'connect' => __('Connect', 'joryio'),
                'disconnect' => __('Disconnect', 'joryio'),
                'testConnection' => __('Test connection', 'joryio'),
                'connected' => __('Connected', 'joryio'),
                'disconnected' => __('Disconnected', 'joryio'),
                'error' => __('An error occurred. Please try again.', 'joryio'),
                'confirmDisconnect' => __('Are you sure you want to disconnect from Joryio?', 'joryio'),
                // Forms tab (1.6.37).
                'suggested' => __('Suggested fields filled in. Check them, then click Save form settings.', 'joryio'),
                'nothingToSuggest' => __('No field left to suggest for.', 'joryio'),
            ),
        ));
    }

    /**
     * Render settings page.
     *
     * 1.6.32: one tab at a time (WordPress's nav-tab markup, a `tab` query
     * arg), rendered on the server: it works without JavaScript, a tab can be
     * linked to, and a save returns to the tab it was made on. Each tab with
     * settings has its own form and its own settings group, so saving one tab
     * never touches another tab's options.
     */
    public function render_settings_page() {
        $is_connected = joryio()->is_connected();
        $has_store = joryio()->has_woocommerce();
        $tabs = self::tabs($has_store, $is_connected);
        $tab = self::resolve_tab(isset($_GET['tab']) ? wp_unslash($_GET['tab']) : '', $tabs); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only picks the tab to show; resolve_tab() sanitizes it and accepts a known tab only
        ?>
        <div class="wrap joryio-settings">
            <h1>
                <img src="<?php echo esc_url(JORYIO_PLUGIN_URL . 'assets/images/logo.svg'); ?>" alt="Joryio" class="joryio-logo" onerror="this.style.display='none'">
                <?php esc_html_e('Joryio', 'joryio'); ?>
            </h1>

            <?php
            // "Settings saved." after a save. WordPress prints it by itself only
            // on pages under Settings (wp-admin/options-head.php); WooCommerce >
            // Joryio is not one, so until 1.6.32 a store never saw it.
            if (self::needs_own_settings_notice(isset($GLOBALS['parent_file']) ? $GLOBALS['parent_file'] : '')) {
                settings_errors();
            }
            $disconnect_notice = get_transient(self::DISCONNECT_NOTICE_TRANSIENT . get_current_user_id());
            if ($disconnect_notice) {
                delete_transient(self::DISCONNECT_NOTICE_TRANSIENT . get_current_user_id());
                echo '<div class="notice notice-warning"><p>' . esc_html($disconnect_notice) . '</p></div>';
            }
            // Test switch (1.6.46): JORYIO_SDK_URL in wp-config.php (Joryio_Web_Sdk::SDK_URL_OVERRIDE_PATTERN).
            $sdk_override = Joryio_Web_Sdk::configured_override();
            if ($sdk_override !== null) {
                $sdk_allowed = Joryio_Web_Sdk::sdk_url_override($sdk_override);
                if ($sdk_allowed !== null) {
                    echo '<div class="notice notice-info"><p>';
                    printf(
                        /* translators: %s: the Joryio web SDK address set in wp-config.php */
                        esc_html__('Loading Joryio SDK from %s (JORYIO_SDK_URL)', 'joryio'),
                        '<code>' . esc_html($sdk_allowed) . '</code>'
                    );
                    echo '</p></div>';
                } else {
                    echo '<div class="notice notice-warning"><p>';
                    printf(
                        /* translators: %s: the address pattern JORYIO_SDK_URL must match */
                        esc_html__('JORYIO_SDK_URL in wp-config.php is ignored: it must be an address like %s. The standard Joryio SDK is loaded.', 'joryio'),
                        '<code>https://sdk.joryio.com/web/&lt;version&gt;/joryio.min.js</code>'
                    );
                    echo '</p></div>';
                }
            }
            ?>
            <nav class="nav-tab-wrapper joryio-tabs" aria-label="<?php esc_attr_e('Joryio settings', 'joryio'); ?>">
                <?php foreach ($tabs as $slug => $label): ?>
                    <a href="<?php echo esc_url(self::tab_url($slug)); ?>" class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $slug === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="joryio-settings-content" id="joryio-tab-<?php echo esc_attr($tab); ?>">
                <?php
                switch ($tab) {
                    case 'tracking':
                        $this->render_tracking_tab();
                        break;
                    case 'store':
                        $this->render_store_tab();
                        break;
                    case 'consent':
                        $this->render_consent_tab();
                        break;
                    case 'in-app':
                        $this->render_in_app_tab();
                        break;
                    case 'forms':
                        joryio()->forms->render_settings_section();
                        break;
                    default:
                        $this->render_connection_tab($is_connected, $has_store);
                }
                ?>
            </div>
        </div>

        <?php
    }

    /**
     * Whether the page prints the "Settings saved." notice itself: WordPress
     * prints it (wp-admin/options-head.php) only on pages under Settings, and
     * printing it there too would show it twice.
     *
     * @param string $parent_file The admin page's parent menu ($parent_file).
     * @return bool
     */
    public static function needs_own_settings_notice($parent_file) {
        return $parent_file !== 'options-general.php';
    }

    /**
     * Open a tab's options.php form: the fields settings_fields() prints, with
     * the tab's own URL as the page to return to, so a save comes back to
     * that tab (with settings-updated=true) whatever URL the page was opened at.
     *
     * @param string $tab
     */
    private function open_settings_form($tab) {
        $group = self::settings_group($tab);
        ?>
        <form method="post" action="options.php">
            <input type="hidden" name="option_page" value="<?php echo esc_attr($group); ?>">
            <input type="hidden" name="action" value="update">
            <?php wp_nonce_field($group . '-options', '_wpnonce', false); ?>
            <input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr(wp_make_link_relative(self::tab_url($tab))); ?>">
        <?php
    }

    /**
     * Close a tab's options.php form.
     */
    private function close_settings_form() {
        submit_button();
        echo '</form>';
    }

    /**
     * Connection tab: the connection (connect form, or the connected site
     * with Test connection and Disconnect) and, on a store, the sync status.
     *
     * @param bool $is_connected
     * @param bool $has_store
     */
    private function render_connection_tab($is_connected, $has_store) {
        $api_key = joryio()->get_api_key();
        $workspace_id = joryio()->get_workspace_id();
        $store_name = get_option('joryio_store_name', get_bloginfo('name'));
        $store_url = get_option('joryio_store_url', get_site_url());
        ?>
        <div class="joryio-card">
            <h2><?php esc_html_e('Connection Status', 'joryio'); ?></h2>

            <div id="joryio-connection-status" class="joryio-status <?php echo $is_connected ? 'connected' : 'disconnected'; ?>">
                <span class="status-indicator"></span>
                <span class="status-text">
                    <?php echo $is_connected
                        ? esc_html__('Connected to Joryio', 'joryio')
                        : esc_html__('Not connected', 'joryio');
                    ?>
                </span>
            </div>

            <?php if ($is_connected): ?>
                <div class="joryio-store-info">
                    <p><strong><?php $has_store ? esc_html_e('Store:', 'joryio') : esc_html_e('Site:', 'joryio'); ?></strong> <?php echo esc_html($store_name); ?></p>
                    <p><strong><?php esc_html_e('URL:', 'joryio'); ?></strong> <?php echo esc_html($store_url); ?></p>
                    <p><strong><?php esc_html_e('Workspace ID:', 'joryio'); ?></strong> <?php echo esc_html($workspace_id); ?></p>
                </div>
                <?php if ($api_key === ''): ?>
                    <p class="description joryio-warning" id="joryio-missing-key">
                        <?php esc_html_e('This site has no API key saved, so nothing reaches Joryio. A settings save in an earlier version of the plugin cleared it. Click Disconnect, then connect again with your API key from Joryio.', 'joryio'); ?>
                    </p>
                <?php endif; ?>
                <?php self::render_event_queue_status(); ?>
                <p class="joryio-actions">
                    <button type="button" id="joryio-test-connection" class="button button-secondary">
                        <?php esc_html_e('Test connection', 'joryio'); ?>
                    </button>
                    <button type="button" id="joryio-disconnect" class="button button-secondary">
                        <?php esc_html_e('Disconnect', 'joryio'); ?>
                    </button>
                </p>
            <?php else: ?>
                <form id="joryio-connect-form" class="joryio-connect-form">
                    <p class="description">
                        <?php if ($has_store) {
                            esc_html_e('Enter your API key from the Joryio dashboard to connect your store.', 'joryio');
                        } else {
                            esc_html_e('Enter your API key from the Joryio dashboard to connect your site. Without WooCommerce, Joryio receives your forms and runs the tracking script, in-app messages and web push; store sync starts when you connect with WooCommerce active.', 'joryio');
                        } ?>
                    </p>
                    <p class="description">
                        <a id="joryio-get-api-key" href="<?php echo esc_url(self::integration_page_url(joryio()->get_api_endpoint())); ?>" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('Get your API key', 'joryio'); ?> &rarr;
                        </a>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="joryio_api_endpoint"><?php esc_html_e('Server URL', 'joryio'); ?></label>
                            </th>
                            <td>
                                <input type="url"
                                       id="joryio_api_endpoint"
                                       name="joryio_api_endpoint"
                                       value="<?php echo esc_attr(joryio()->get_api_endpoint()); ?>"
                                       class="regular-text"
                                       placeholder="https://api-eu1.joryio.com"
                                       autocomplete="off">
                                <p class="description"><?php esc_html_e('Your Joryio API server URL. Keep the default unless your account is on a different region or a self-hosted/test server.', 'joryio'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="joryio_api_key"><?php esc_html_e('API Key', 'joryio'); ?></label>
                            </th>
                            <td>
                                <input type="text"
                                       id="joryio_api_key"
                                       name="joryio_api_key"
                                       value="<?php echo esc_attr($api_key); ?>"
                                       class="regular-text"
                                       placeholder="jry_wc_..."
                                       autocomplete="off">
                            </td>
                        </tr>
                    </table>
                    <button type="submit" class="button button-primary">
                        <?php esc_html_e('Connect', 'joryio'); ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($is_connected && $has_store): ?>
        <div class="joryio-card">
            <h2><?php esc_html_e('Sync Status', 'joryio'); ?></h2>

            <table class="joryio-sync-table">
                <tr>
                    <td><?php esc_html_e('Products', 'joryio'); ?></td>
                    <td>
                        <?php
                        $product_count = wp_count_posts('product');
                        echo esc_html($product_count->publish);
                        ?> <?php esc_html_e('products', 'joryio'); ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Orders', 'joryio'); ?></td>
                    <td>
                        <?php
                        $order_count = wc_orders_count('completed') + wc_orders_count('processing');
                        echo esc_html($order_count);
                        ?> <?php esc_html_e('orders', 'joryio'); ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Customers', 'joryio'); ?></td>
                    <td>
                        <?php
                        $customer_count = count(get_users(array('role' => 'customer')));
                        echo esc_html($customer_count);
                        ?> <?php esc_html_e('customers', 'joryio'); ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e('Tracked Carts', 'joryio'); ?></td>
                    <td>
                        <?php
                        global $wpdb;
                        $table_name = $wpdb->prefix . 'joryio_carts';
                        $cart_count = $wpdb->get_var("SELECT COUNT(*) FROM $table_name WHERE status = 'active'");
                        echo esc_html($cart_count ?: 0);
                        ?> <?php esc_html_e('active carts', 'joryio'); ?>
                    </td>
                </tr>
            </table>

            <p class="description">
                <?php esc_html_e('Data is synced automatically to Joryio via webhooks and the plugin events.', 'joryio'); ?>
            </p>
        </div>
        <?php endif; ?>
        <?php
    }

    /**
     * Tracking & identity tab.
     */
    private function render_tracking_tab() {
        ?>
        <div class="joryio-card">
            <h2><?php esc_html_e('Tracking & identity', 'joryio'); ?></h2>
            <?php $this->open_settings_form('tracking'); ?>
            <table class="form-table">
            <tr>
                <th scope="row">
                    <?php esc_html_e('Inject Tracking Script', 'joryio'); ?>
                </th>
                <td>
                    <label>
                        <input type="checkbox"
                               name="joryio_inject_tracking"
                               value="1"
                               <?php checked(get_option('joryio_inject_tracking', true)); ?>>
                        <?php esc_html_e('Add tracking script to capture customer identity', 'joryio'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('The tracking script captures email addresses and page views for personalized marketing.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <?php esc_html_e('Recognise visitors by the email they type', 'joryio'); ?>
                </th>
                <td>
                    <label>
                        <input type="checkbox"
                               name="<?php echo esc_attr(Joryio_Visitor_Identity_Report::OPTION); ?>"
                               value="1"
                               <?php checked(Joryio_Visitor_Identity_Report::enabled(get_option(Joryio_Visitor_Identity_Report::OPTION, Joryio_Visitor_Identity_Report::DEFAULT_VALUE))); ?>>
                        <?php esc_html_e('Recognise visitors by the email they type', 'joryio'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Recognise visitors by the email they type at checkout or in a form. Turn off for strict identity: only signed-in customers are recognised; anyone can type someone else\'s email.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <?php esc_html_e('Record AI visits', 'joryio'); ?>
                </th>
                <td>
                    <label>
                        <input type="checkbox"
                               name="<?php echo esc_attr(Joryio_Ai_Visits_Recorder::OPTION_ENABLED); ?>"
                               value="1"
                               <?php checked(Joryio_Ai_Visits_Recorder::enabled(get_option(Joryio_Ai_Visits_Recorder::OPTION_ENABLED, true))); ?>>
                        <?php esc_html_e('Count the pages AI assistants fetch from your site', 'joryio'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('AI assistants (ChatGPT, Claude, Perplexity, Google, Meta AI and others) fetch your pages to answer their users, for search and for training. They run no JavaScript, so only your server sees them. The plugin counts their visits per day, assistant and page (and product) and sends the counts to Joryio every 15 minutes for the AI visits report - no IP address or other visitor data. A page served by a page cache before WordPress runs is not counted.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            </table>
            <?php $this->close_settings_form(); ?>
        </div>
        <?php
    }

    /**
     * Store tab (WooCommerce only): abandoned carts, recovery links, guest carts.
     */
    private function render_store_tab() {
        ?>
        <div class="joryio-card">
            <h2><?php esc_html_e('Carts and recovery links', 'joryio'); ?></h2>
            <?php $this->open_settings_form('store'); ?>
            <table class="form-table">
            <tr>
                <th scope="row">
                    <label for="joryio_abandonment_time">
                        <?php esc_html_e('Cart Abandonment Time', 'joryio'); ?>
                    </label>
                </th>
                <td>
                    <input type="number"
                           id="joryio_abandonment_time"
                           name="joryio_abandonment_time"
                           value="<?php echo esc_attr(get_option('joryio_abandonment_time', 30)); ?>"
                           min="5"
                           max="1440"
                           class="small-text">
                    <?php esc_html_e('minutes', 'joryio'); ?>
                    <p class="description">
                        <?php esc_html_e('Time after which a cart is considered abandoned.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <label for="joryio_restore_reuse_days">
                        <?php esc_html_e('Recovery Link Reuses Its Cart For', 'joryio'); ?>
                    </label>
                </th>
                <td>
                    <input type="number"
                           id="joryio_restore_reuse_days"
                           name="joryio_restore_reuse_days"
                           value="<?php echo esc_attr(Joryio_Restore_Link_Rule::reuse_days(get_option('joryio_restore_reuse_days', Joryio_Restore_Link_Rule::REUSE_DAYS_DEFAULT))); ?>"
                           min="1"
                           max="30"
                           class="small-text">
                    <?php esc_html_e('days', 'joryio'); ?>
                    <p class="description">
                        <?php esc_html_e('Opening a cart recovery link again within this time returns to the cart it already restored instead of making another copy - unless that cart was ordered, emptied or has the shopper\'s details. Default 7.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row">
                    <?php esc_html_e('Track Guest Carts', 'joryio'); ?>
                </th>
                <td>
                    <label>
                        <input type="checkbox"
                               name="joryio_track_guests"
                               value="1"
                               <?php checked(get_option('joryio_track_guests', true)); ?>>
                        <?php esc_html_e('Track cart activity for guest users', 'joryio'); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e('Off: guest carts are not sent to Joryio and are never marked abandoned (by this plugin or by Joryio). Page views, product views, add to cart and checkout started are still recorded for guests.', 'joryio'); ?>
                    </p>
                </td>
            </tr>
            </table>
            <?php $this->close_settings_form(); ?>
        </div>
        <?php
    }

    /**
     * Consent tab (WooCommerce only): the marketing consent checkbox.
     */
    private function render_consent_tab() {
        ?>
        <div class="joryio-card">
            <?php $this->open_settings_form('consent'); ?>
                <h2><?php esc_html_e('Marketing consent checkbox', 'joryio'); ?></h2>
                <p class="description">
                    <?php esc_html_e('Ask shoppers whether they want your marketing. A tick subscribes the contact in Joryio; an unticked box changes nothing (it never unsubscribes anyone, unless you turn on "An unticked box unsubscribes" below), and someone who unsubscribed is never re-subscribed by a tick.', 'joryio'); ?>
                </p>
                <?php $block_supported = Joryio_Consent::block_checkout_supported(); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e('Show the checkbox on', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="joryio_consent_checkout" value="1" <?php checked(get_option('joryio_consent_checkout', false)); ?>>
                                <?php esc_html_e('Checkout (classic shortcode checkout)', 'joryio'); ?>
                            </label><br>
                            <label>
                                <input type="checkbox" name="joryio_consent_block_checkout" value="1" <?php checked(get_option('joryio_consent_block_checkout', false)); ?>>
                                <?php esc_html_e('Checkout (block checkout)', 'joryio'); ?>
                            </label>
                            <?php if (!$block_supported): ?>
                                <p class="description joryio-warning"><?php esc_html_e('Your WooCommerce version cannot add fields to the block checkout (WooCommerce 8.9 or later is needed). The box will not show there until you update.', 'joryio'); ?></p>
                            <?php endif; ?>
                            <br>
                            <label>
                                <input type="checkbox" name="joryio_consent_registration" value="1" <?php checked(get_option('joryio_consent_registration', false)); ?>>
                                <?php esc_html_e('My Account registration form', 'joryio'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('A tick on the registration form reaches Joryio when the account is created, before any order. Like a new guest\'s checkout tick, it counts at once only for a known buyer or subscriber; anyone else is kept as pending ("Awaiting confirmation") and gets no marketing until their first order or until they confirm by email (if you turn on the confirmation email in Joryio). WooCommerce does not verify the email address at registration.', 'joryio'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('When a shopper ticks the checkout opt-in', 'joryio'); ?></th>
                        <td>
                            <?php $record_mode = Joryio_Checkout_Consent_State::mode(get_option('joryio_consent_record_mode', 'order')); ?>
                            <label>
                                <input type="radio" name="joryio_consent_record_mode" value="order" <?php checked($record_mode, 'order'); ?>>
                                <?php esc_html_e('Only when the order is placed (default)', 'joryio'); ?>
                            </label><br>
                            <label>
                                <input type="radio" name="joryio_consent_record_mode" value="immediate" <?php checked($record_mode, 'immediate'); ?>>
                                <?php esc_html_e('Record consent immediately', 'joryio'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('Only when the order is placed: the choice reaches Joryio with the order. Immediately: the tick reaches Joryio as soon as the shopper makes it. Known buyers and subscribers count at once, so they can get your abandoned-cart reminder. A new guest counts after their order or after they confirm by email (if you turn on the confirmation email in Joryio) - until then Joryio keeps the tick as pending and sends them no marketing, because at a guest checkout anyone can type anyone\'s email. A tick on the registration form waits the same way, in either mode. Unticking it again in the same checkout withdraws it. Only a tick the shopper makes counts - a box that is ticked by default and left untouched is never consent, in either mode.', 'joryio'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('An unticked box unsubscribes', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Untick_Optout_Report::OPTION_ENABLED); ?>" value="1" <?php checked(Joryio_Untick_Optout_Report::is_on(get_option(Joryio_Untick_Optout_Report::OPTION_ENABLED, false))); ?>>
                                <?php esc_html_e('An unticked opt-in box at checkout or registration unsubscribes the person', 'joryio'); ?>
                            </label>
                            <p class="description"><?php esc_html_e('For stores with a strict consent policy. Off: an unticked box never changes anything. On: a box that was shown and submitted unticked records an unsubscribe for that channel (email or SMS) - only for signed-in customers unless the option below is on. It never re-subscribes anyone and never touches bounces or complaints. It also unsubscribes someone who never opted in (Not Set becomes Unsubscribed), and like every unsubscribe it applies to every contact with the same email or phone in the workspace; undoing it needs a new opt-in.', 'joryio'); ?></p>
                            <label style="display:inline-block;margin-top:6px">
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Untick_Optout_Report::OPTION_GUESTS); ?>" value="1" <?php checked(Joryio_Untick_Optout_Report::is_on(get_option(Joryio_Untick_Optout_Report::OPTION_GUESTS, false))); ?>>
                                <?php esc_html_e('Also for guest checkouts', 'joryio'); ?>
                            </label>
                            <p class="description joryio-warning"><?php esc_html_e('Anyone can type someone else\'s email at a guest checkout - a guest could unsubscribe another person. A new account registration counts as a guest: the store does not verify the email address.', 'joryio'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="joryio_consent_tick_limit"><?php esc_html_e('Opt-in ticks per shopper per hour', 'joryio'); ?></label></th>
                        <td>
                            <input type="number" id="joryio_consent_tick_limit" name="joryio_consent_tick_limit" min="1" max="100" step="1" class="small-text"
                                   value="<?php echo esc_attr(Joryio_Consent_Limiter::limit_of(get_option('joryio_consent_tick_limit', Joryio_Consent_Limiter::DEFAULT_LIMIT))); ?>">
                            <p class="description"><?php esc_html_e('Record consent immediately only. Counted per IP address, per checkout and per email address. A tick over the limit is not sent to Joryio, and that checkout\'s abandoned-cart event carries no consent; the order still records the shopper\'s choice. Joryio applies its own limit too (set in Joryio, on the store\'s page).', 'joryio'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="joryio_consent_label"><?php esc_html_e('Checkbox text', 'joryio'); ?></label></th>
                        <td>
                            <input type="text" id="joryio_consent_label" name="joryio_consent_label" class="large-text"
                                   value="<?php echo esc_attr(get_option('joryio_consent_label', '')); ?>"
                                   placeholder="<?php echo esc_attr(Joryio_Consent::default_label()); ?>">
                            <p class="description"><?php esc_html_e('Leave empty to use the default. The exact text the shopper saw is recorded with their choice.', 'joryio'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Ticked by default', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="joryio_consent_default_checked" value="1" <?php checked(get_option('joryio_consent_default_checked', false)); ?>>
                                <?php esc_html_e('Show the checkbox already ticked', 'joryio'); ?>
                            </label>
                            <p class="description joryio-warning">
                                <?php esc_html_e('Not recommended. Under the GDPR (EU and UK) a pre-ticked box is not valid consent - the shopper has to tick it themselves. A pre-ticked box only counts after the shopper interacts with it: left untouched, it is not sent as consent, not even with the order. The block checkout always shows the box unticked.', 'joryio'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMS consent', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="joryio_consent_sms" value="1" <?php checked(get_option('joryio_consent_sms', false)); ?>>
                                <?php esc_html_e('Add a second checkbox for text messages (checkout only)', 'joryio'); ?>
                            </label>
                            <input type="text" name="joryio_consent_sms_label" class="large-text" style="margin-top:6px"
                                   value="<?php echo esc_attr(get_option('joryio_consent_sms_label', '')); ?>"
                                   placeholder="<?php echo esc_attr(Joryio_Consent::default_sms_label()); ?>">
                            <p class="description"><?php esc_html_e('The SMS consent is for the billing phone number.', 'joryio'); ?></p>
                        </td>
                    </tr>
                </table>
            <?php $this->close_settings_form(); ?>
        </div>
        <?php
    }

    /**
     * In-app & web push tab.
     */
    private function render_in_app_tab() {
        $web_sdk = Joryio_Web_Sdk::current_settings();
        // 1.6.34: a WordPress site without WooCommerce is a site, not a store (D69).
        $has_store = joryio()->has_woocommerce();
        ?>
        <div class="joryio-card">
            <?php $this->open_settings_form('in-app'); ?>
                <h2><?php esc_html_e('In-app messages and web push', 'joryio'); ?></h2>
                <p class="description">
                    <?php
                    if ($has_store) {
                        esc_html_e('Loads the Joryio web SDK on your store, through the tracking script (keep "Inject Tracking Script" on, in the Tracking & identity tab). Your page, product and cart events are still sent once, by the tracking script.', 'joryio');
                    } else {
                        esc_html_e('Loads the Joryio web SDK on your site, through the tracking script (keep "Inject Tracking Script" on, in the Tracking & identity tab). Your page events are still sent once, by the tracking script.', 'joryio');
                    }
                    ?>
                </p>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e('In-app messages', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Web_Sdk::OPTION_IN_APP); ?>" value="1" <?php checked($web_sdk['in_app']); ?>>
                                <?php $has_store ? esc_html_e('Show Joryio in-app messages on your store', 'joryio') : esc_html_e('Show Joryio in-app messages on your site', 'joryio'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Allow HTML in-app messages', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Web_Sdk::OPTION_ALLOW_HTML); ?>" value="1" <?php checked($web_sdk['allow_html']); ?>>
                                <?php esc_html_e('Also show messages built with the HTML editor', 'joryio'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e('Messages built with the HTML editor are shown in a separate frame whose Content Security Policy blocks every script written into them; they can show images, fonts and video loaded over HTTPS, but cannot run code on your pages, fetch data or submit forms themselves. Turn this off to show only messages built with the standard editor.', 'joryio'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Web personalization', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Page_Edits_Buffer::OPTION_SERVER_OFF); ?>" value="1" <?php checked(!Joryio_Server_Page_Edits::runs_on_server(get_option(Joryio_Page_Edits_Buffer::OPTION_SERVER_OFF, false))); ?>>
                                <?php esc_html_e("Don't apply web personalization on the server", 'joryio'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e("Use this if a page cache or another plugin clashes with changes made on the server. Joryio's script still applies them in the browser.", 'joryio'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Page cache', 'joryio'); ?></th>
                        <td>
                            <?php self::render_page_cache_status(); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Web push', 'joryio'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Joryio_Web_Sdk::OPTION_WEB_PUSH); ?>" value="1" <?php checked($web_sdk['web_push']); ?>>
                                <?php $has_store ? esc_html_e('Let shoppers subscribe to browser notifications', 'joryio') : esc_html_e('Let visitors subscribe to browser notifications', 'joryio'); ?>
                            </label>
                            <p class="description">
                                <?php
                                printf(
                                    $has_store
                                        /* translators: %s: the service worker URL on this store */
                                        ? esc_html__('The plugin serves the notification service worker from your own site, at %s. Turn on web push for this app in Joryio too. Shoppers are asked through a push opt-in in-app message, so keep in-app messages on.', 'joryio')
                                        /* translators: %s: the service worker URL on this site */
                                        : esc_html__('The plugin serves the notification service worker from your own site, at %s. Turn on web push for this app in Joryio too. Visitors are asked through a push opt-in in-app message, so keep in-app messages on.', 'joryio'),
                                    '<code>' . esc_html(home_url(Joryio_Web_Sdk::SW_PATH)) . '</code>'
                                );
                                ?>
                            </p>
                            <?php
                            if (!Joryio_Web_Sdk::home_is_domain_root(Joryio_Web_Sdk::home_path())):
                            ?>
                                <p class="description joryio-warning"><?php $has_store ? esc_html_e('Web push needs your store at the root of its domain (for example https://shop.example/, not https://example.com/shop/): the Joryio web SDK registers the service worker at /joryio-sw.js on the domain root.', 'joryio') : esc_html_e('Web push needs your site at the root of its domain (for example https://example.com/, not https://example.com/blog/): the Joryio web SDK registers the service worker at /joryio-sw.js on the domain root.', 'joryio'); ?></p>
                            <?php elseif ($web_sdk['web_push'] && Joryio_Web_Sdk::worker_check() === false): ?>
                                <p class="description joryio-warning"><?php esc_html_e('The service worker address above does not answer with the Joryio worker. Your web server answers .js addresses itself and does not pass a missing file to WordPress. Ask your host to pass /joryio-sw.js to WordPress (index.php), as it does for pages.', 'joryio'); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            <?php $this->close_settings_form(); ?>
        </div>
        <?php
    }

    /**
     * The WooCommerce & WordPress page in the Joryio dashboard, where the API
     * key is issued (1.6.19: the link opened /settings/integrations, which
     * lands on the Shopify page). The dashboard is in the same region as the
     * Server URL: https://api-<region>.joryio.com -> https://app-<region>.joryio.com;
     * any other server (self-hosted, test) gets the default region's dashboard.
     *
     * @param string $api_endpoint The Server URL.
     * @return string
     */
    public static function integration_page_url($api_endpoint) {
        $host = strtolower((string) wp_parse_url((string) $api_endpoint, PHP_URL_HOST));
        $region = preg_match('/^api-([a-z0-9]+)\.joryio\.com$/', $host, $m) ? $m[1] : 'eu1';
        return 'https://app-' . $region . '.joryio.com/integrations/woocommerce';
    }

    /**
     * Sanitize a consent checkbox label: plain text, capped at 500 characters
     * (the length Joryio stores as consent evidence).
     *
     * @param mixed $value
     * @return string
     */
    public function sanitize_consent_label($value) {
        $value = sanitize_text_field((string) $value);
        return function_exists('mb_substr') ? mb_substr($value, 0, 500) : substr($value, 0, 500);
    }

    /**
     * AJAX: Connect to Joryio
     */
    public function ajax_connect() {
        check_ajax_referer('joryio_admin', 'nonce');

        if (!current_user_can(joryio()->admin_capability())) {
            wp_send_json_error(array('message' => __('Permission denied.', 'joryio')));
        }

        $api_key = sanitize_text_field(wp_unslash($_POST['api_key'] ?? ''));

        if (empty($api_key)) {
            wp_send_json_error(array('message' => __('API key is required.', 'joryio')));
        }

        // Validate API key format
        if (strpos($api_key, 'jry_wc_') !== 0) {
            wp_send_json_error(array('message' => __('Invalid API key format. It should start with jry_wc_', 'joryio')));
        }

        // Persist the server URL (if provided) BEFORE connecting, so connect_to_joryio() targets it.
        $api_endpoint = esc_url_raw(wp_unslash($_POST['api_endpoint'] ?? ''));
        if (!empty($api_endpoint)) {
            update_option('joryio_api_endpoint', untrailingslashit($api_endpoint));
        }

        // Connect to Joryio API
        $result = $this->connect_to_joryio($api_key);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Save settings
        update_option('joryio_api_key', $api_key);
        // Remembered so a site that adds WooCommerce later is told to reconnect.
        update_option('joryio_connected_with_woocommerce', joryio()->has_woocommerce() ? 'yes' : 'no');
        update_option('joryio_workspace_id', $result['workspaceId']);
        update_option('joryio_connected', true);
        update_option('joryio_store_url', get_site_url());
        update_option('joryio_store_name', get_bloginfo('name'));

        // Persist the store's SDK key + app id from the connect response —
        // the storefront tracking snippet authenticates events with it.
        // (Older installs without it self-heal via joryio()->get_sdk_key().)
        if (!empty($result['sdkKey'])) {
            update_option('joryio_sdk_key', sanitize_text_field($result['sdkKey']));
        }
        if (!empty($result['appId'])) {
            update_option('joryio_app_id', sanitize_text_field($result['appId']));
        }

        // The snippet appears on every page now: cached pages built without it must go.
        joryio()->purge_page_caches();
        // 1.6.49 (D190): a refused-key stop or an outage pause ends; waiting events go next.
        Joryio_Event_Delivery::instance()->resume();

        wp_send_json_success(array(
            'message' => __('Successfully connected to Joryio!', 'joryio'),
            'workspaceId' => $result['workspaceId'],
        ));
    }

    /**
     * Connect to Joryio API
     *
     * @param string $api_key API key
     * @return array|WP_Error
     */
    private function connect_to_joryio($api_key) {
        $endpoint = joryio()->get_api_endpoint() . '/api/woocommerce/plugin/connect';

        // A site without WooCommerce: no REST keys to create and no store to
        // describe. The backend connects it for forms and the web SDK only.
        if (!joryio()->has_woocommerce()) {
            return $this->post_connect($endpoint, $api_key, array(
                'storeUrl' => get_site_url(),
                'storeName' => get_bloginfo('name'),
                'hasWooCommerce' => false,
                'timezone' => wp_timezone_string(),
                'wpVersion' => get_bloginfo('version'),
                'pluginVersion' => JORYIO_VERSION,
            ));
        }

        // Get WooCommerce API credentials
        $consumer_key = '';
        $consumer_secret = '';

        // Create WooCommerce REST API keys for Joryio
        $key_data = $this->create_woocommerce_api_keys();
        if (is_wp_error($key_data)) {
            return $key_data;
        }

        $consumer_key = $key_data['consumer_key'];
        $consumer_secret = $key_data['consumer_secret'];

        $result = $this->post_connect($endpoint, $api_key, array(
            'storeUrl' => get_site_url(),
            'storeName' => get_bloginfo('name'),
            'hasWooCommerce' => true,
            'currency' => get_woocommerce_currency(),
            'currencySymbol' => get_woocommerce_currency_symbol(),
            'timezone' => wp_timezone_string(),
            'wooVersion' => WC()->version,
            'wpVersion' => get_bloginfo('version'),
            'pluginVersion' => JORYIO_VERSION,
            'consumerKey' => $consumer_key,
            'consumerSecret' => $consumer_secret,
        ));

        // 1.6.5: a refused connect leaves nothing behind. The read/write REST
        // key created above would otherwise stay under WooCommerce > Settings >
        // Advanced > REST API with no store using it (same rule as the
        // Magento extension and the PrestaShop module).
        if (is_wp_error($result)) {
            $this->delete_woocommerce_api_key($consumer_key);
        }

        return $result;
    }

    /**
     * Delete the "Joryio Integration" REST key with this consumer key.
     *
     * @param string $consumer_key The unhashed ck_ value.
     */
    private function delete_woocommerce_api_key($consumer_key) {
        global $wpdb;
        $wpdb->delete(
            $wpdb->prefix . 'woocommerce_api_keys',
            array(
                'consumer_key' => wc_api_hash($consumer_key),
                'description' => 'Joryio Integration',
            )
        );
    }

    /**
     * POST the connect request.
     *
     * @param string $endpoint
     * @param string $api_key
     * @param array $body
     * @return array|WP_Error
     */
    private function post_connect($endpoint, $api_key, array $body) {
        $response = wp_remote_post($endpoint, array(
            'timeout' => 30,
            'headers' => joryio()->api_headers($api_key, array('Content-Type' => 'application/json')),
            'body' => wp_json_encode($body),
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code !== 200 && $status_code !== 201) {
            // Joryio's `message` is merchant-readable (a reason and what to do);
            // `code` is a stable value (store-connect-errors.ts), kept for support.
            $message = is_array($body) && isset($body['message']) ? $body['message'] : '';
            if (is_array($message)) {
                $message = implode('; ', array_filter(array_map('strval', array_filter($message, 'is_scalar'))));
            }
            if (!is_string($message) || $message === '') {
                /* translators: %d: HTTP status code */
                $message = sprintf(__('Failed to connect to Joryio (HTTP %d).', 'joryio'), (int) $status_code);
            }
            $code = is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : '';
            return new WP_Error('connection_failed', $message, array('code' => $code, 'status' => (int) $status_code));
        }

        return $body;
    }

    /**
     * Create WooCommerce REST API keys
     *
     * @return array|WP_Error
     */
    private function create_woocommerce_api_keys() {
        global $wpdb;

        // Check if we already have keys
        $existing_key = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT consumer_key, consumer_secret FROM {$wpdb->prefix}woocommerce_api_keys WHERE description = %s",
                'Joryio Integration'
            )
        );

        if ($existing_key) {
            // Keys exist but we can't retrieve the unhashed secret
            // Delete and recreate
            $wpdb->delete(
                $wpdb->prefix . 'woocommerce_api_keys',
                array('description' => 'Joryio Integration')
            );
        }

        // Create new keys
        $user_id = get_current_user_id();
        $consumer_key = 'ck_' . wc_rand_hash();
        $consumer_secret = 'cs_' . wc_rand_hash();

        $data = array(
            'user_id' => $user_id,
            'description' => 'Joryio Integration',
            'permissions' => 'read_write',
            'consumer_key' => wc_api_hash($consumer_key),
            'consumer_secret' => $consumer_secret,
            'truncated_key' => substr($consumer_key, -7),
        );

        $wpdb->insert(
            $wpdb->prefix . 'woocommerce_api_keys',
            $data,
            array('%d', '%s', '%s', '%s', '%s', '%s')
        );

        if ($wpdb->insert_id === 0) {
            return new WP_Error('key_creation_failed', __('Failed to create WooCommerce API keys.', 'joryio'));
        }

        return array(
            'consumer_key' => $consumer_key,
            'consumer_secret' => $consumer_secret,
        );
    }

    /**
     * AJAX: Disconnect from Joryio
     *
     * 1.6.19: the store's own side is cleaned up first, here, whatever Joryio
     * answers - the Joryio webhooks in WooCommerce and the "Joryio Integration"
     * REST key are deleted - and then Joryio is told (POST
     * /api/woocommerce/plugin/disconnect, the same route and rule as the
     * Magento extension and the PrestaShop module: the connection ends, the
     * key stays, so the same key connects again). `storeCleanedUp` tells Joryio
     * not to call back into this site to delete the webhooks: this request is
     * still waiting, and a host with one PHP worker could not answer it.
     * Joryio unreachable (or no key saved): this site disconnects anyway and
     * the merchant is told Joryio may still show the store as connected.
     */
    public function ajax_disconnect() {
        check_ajax_referer('joryio_admin', 'nonce');

        if (!current_user_can(joryio()->admin_capability())) {
            wp_send_json_error(array('message' => __('Permission denied.', 'joryio')));
        }

        // Store side first (a site without WooCommerce has neither).
        if (joryio()->has_woocommerce()) {
            $this->delete_joryio_webhooks();
            global $wpdb;
            $wpdb->delete(
                $wpdb->prefix . 'woocommerce_api_keys',
                array('description' => 'Joryio Integration')
            );
        }

        $reached = $this->notify_joryio_disconnect(joryio()->get_api_key());
        // 1.6.49 (D190): events still waiting are set aside, never sent to
        // the next workspace; Retry now after reconnecting sends them.
        Joryio_Event_Delivery::instance()->set_aside_on_disconnect();

        // Clear settings
        delete_option('joryio_api_key');
        delete_option('joryio_workspace_id');
        delete_option('joryio_connected');
        delete_option('joryio_sdk_key');
        delete_option('joryio_app_id');
        delete_option('joryio_connected_with_woocommerce');
        delete_transient('joryio_sdk_key_retry');
        delete_transient(Joryio_Forms::LISTS_TRANSIENT);
        joryio()->purge_page_caches();

        if ($reached === true) {
            wp_send_json_success(array(
                'message' => __('Successfully disconnected from Joryio.', 'joryio'),
                'notified' => true,
            ));
        }
        // Shown again on the reloaded page, which is where the merchant reads it.
        $message = self::disconnect_unreached_message($reached);
        set_transient(self::DISCONNECT_NOTICE_TRANSIENT . get_current_user_id(), $message, 10 * MINUTE_IN_SECONDS);
        wp_send_json_success(array(
            'message' => $message,
            'notified' => false,
        ));
    }

    /**
     * Tell Joryio this store disconnected.
     *
     * @param string $api_key
     * @return true|string True when Joryio has the store disconnected now (or
     *                     does not know this key as a live one: 401), else why not.
     */
    private function notify_joryio_disconnect($api_key) {
        if ($api_key === '' || $api_key === null) {
            return __('this site had no API key saved', 'joryio');
        }
        $response = wp_remote_post(joryio()->get_api_endpoint() . '/api/woocommerce/plugin/disconnect', array(
            'timeout' => 15,
            'headers' => joryio()->api_headers($api_key, array('Content-Type' => 'application/json')),
            'body' => wp_json_encode(array('reason' => 'disconnect', 'storeCleanedUp' => true)),
        ));
        if (is_wp_error($response)) {
            joryio()->log('Disconnect: Joryio not reached: ' . $response->get_error_message(), 'warning');
            return $response->get_error_message();
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        // 401: Joryio has no live connection for this key (revoked, or never
        // connected) - nothing left to disconnect there.
        if (($status >= 200 && $status < 300) || $status === 401) {
            return true;
        }
        /* translators: %d: HTTP status code */
        return sprintf(__('HTTP %d', 'joryio'), $status);
    }

    /**
     * What the merchant is told when Joryio was not told of the disconnect.
     *
     * @param string $why
     * @return string
     */
    public static function disconnect_unreached_message($why) {
        return sprintf(
            /* translators: %s: why Joryio was not reached (an error message, "HTTP 503", ...) */
            __('Disconnected on this site, but Joryio could not be told (%s), so Joryio may still show this store as connected. Disconnect it in Joryio too, under Integrations > WooCommerce & WordPress.', 'joryio'),
            $why
        );
    }

    /**
     * Delete the webhooks Joryio registered in WooCommerce (named "Joryio ...").
     *
     * @return int How many were deleted.
     */
    private function delete_joryio_webhooks() {
        if (!class_exists('WC_Data_Store') || !function_exists('wc_get_webhook')) {
            return 0;
        }
        $deleted = 0;
        try {
            $ids = WC_Data_Store::load('webhook')->search_webhooks(array('search' => 'Joryio', 'limit' => -1));
            foreach ((array) $ids as $id) {
                $webhook = wc_get_webhook($id);
                if ($webhook && strpos((string) $webhook->get_name(), 'Joryio') === 0) {
                    $webhook->delete(true);
                    $deleted++;
                }
            }
        } catch (Exception $e) {
            joryio()->log('Disconnect: deleting the Joryio webhooks failed: ' . $e->getMessage(), 'warning');
        }
        return $deleted;
    }

    /**
     * AJAX: Test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('joryio_admin', 'nonce');

        if (!current_user_can(joryio()->admin_capability())) {
            wp_send_json_error(array('message' => __('Permission denied.', 'joryio')));
        }

        $api_key = joryio()->get_api_key();
        if (empty($api_key)) {
            wp_send_json_error(array('message' => sprintf(
                /* translators: %s: why the test failed */
                __('Connection failed: %s', 'joryio'),
                __('this site has no API key saved. Click Disconnect, then connect again with the key from Joryio.', 'joryio')
            )));
        }

        $endpoint = joryio()->get_api_endpoint() . '/api/woocommerce/plugin/validate';
        $response = wp_remote_get($endpoint, array(
            'timeout' => 10,
            'headers' => joryio()->api_headers($api_key),
        ));

        if (is_wp_error($response)) {
            /* translators: %s: why the test failed */
            wp_send_json_error(array('message' => sprintf(__('Connection failed: %s', 'joryio'), $response->get_error_message())));
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        // 1.6.19: the key alone is not the connection - validate answers 200
        // for a key whose store Joryio has disconnected too.
        if ($status_code === 200 && (!is_array($body) || !array_key_exists('connected', $body) || $body['connected'])) {
            // 1.6.49 (D190): a passing test ends the queue's pause or refused-key stop.
            Joryio_Event_Delivery::instance()->resume();
            wp_send_json_success(array('message' => __('Connection is working.', 'joryio')));
        }
        if ($status_code === 200) {
            $reason = __('Joryio shows this store as disconnected. Click Disconnect, then connect again.', 'joryio');
        } elseif ($status_code === 401) {
            $reason = __('Joryio does not accept this API key. Click Disconnect, then connect again with the key from Joryio.', 'joryio');
        } else {
            /* translators: %d: HTTP status code */
            $reason = sprintf(__('HTTP %d', 'joryio'), $status_code);
        }
        /* translators: %s: why the test failed */
        wp_send_json_error(array('message' => sprintf(__('Connection failed: %s', 'joryio'), $reason)));
    }

    /**
     * 1.6.49 (D190): "Retry now" - every waiting and undelivered event is sent again.
     */
    public function retry_event_queue() {
        if (!current_user_can(joryio()->admin_capability())) {
            wp_die(esc_html__('Permission denied.', 'joryio'));
        }
        check_admin_referer('joryio_retry_event_queue');
        Joryio_Event_Delivery::instance()->retry_now();
        wp_safe_redirect(add_query_arg('joryio_queue_retried', '1', joryio()->settings_url()));
        exit;
    }

    /**
     * 1.6.49 (D190): the event queue on the Connection tab - events waiting,
     * retrying and not delivered, the last error, and "Retry now". Nothing
     * shows while every event is delivered.
     */
    public static function render_event_queue_status() {
        $queue = new Joryio_Event_Queue();
        $stats = $queue->stats();
        $blocked = $queue->get_state(Joryio_Event_Queue::STATE_AUTH_BLOCKED);
        $paused_until = (int) $queue->get_state(Joryio_Event_Queue::STATE_PAUSED_UNTIL);
        if ($stats['pending'] === 0 && $stats['dead'] === 0 && $blocked === null) {
            return;
        }
        echo '<div class="joryio-event-queue" id="joryio-event-queue">';
        echo '<p><strong>' . esc_html__('Event delivery:', 'joryio') . '</strong> ';
        echo esc_html(sprintf(
            /* translators: 1: events waiting, 2: of those, events being retried, 3: events not delivered */
            __('%1$d waiting (%2$d retrying), %3$d not delivered.', 'joryio'),
            $stats['pending'],
            $stats['retrying'],
            $stats['dead']
        ));
        echo '</p>';
        if ($blocked !== null) {
            echo '<p class="description joryio-warning">' . esc_html__('Joryio refused the API key, so events are kept and not sent. Click Disconnect, then connect again with the key from Joryio.', 'joryio') . '</p>';
        } elseif ($paused_until > time()) {
            echo '<p class="description">' . esc_html__('Joryio could not be reached. Waiting events are sent again automatically, for up to 7 days.', 'joryio') . '</p>';
        }
        $last_error = $queue->get_state(Joryio_Event_Queue::STATE_LAST_ERROR);
        if ($last_error === null) {
            $last_error = $stats['last_dead_error'];
        }
        if ($last_error !== null) {
            echo '<p class="description">' . esc_html__('Last error:', 'joryio') . ' ' . esc_html($last_error) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="joryio_retry_event_queue">';
        wp_nonce_field('joryio_retry_event_queue');
        echo '<button type="submit" class="button button-secondary" id="joryio-retry-event-queue">' . esc_html__('Retry now', 'joryio') . '</button>';
        echo '</form>';
        echo '</div>';
    }

    /**
     * 1.6.48 (D468): the page cache found on this site, the last purge Joryio
     * asked for, and the notice when the cache cannot be cleared automatically.
     */
    public static function render_page_cache_status() {
        $status = Joryio_Page_Cache_Sync::status(Joryio_Page_Cache::detect(), get_option(Joryio_Page_Cache_Sync::OPTION_LAST, null));
        echo '<p>';
        if ($status['caches']) {
            /* translators: %s: names of the page-cache plugins found, comma separated */
            echo esc_html(sprintf(__('Detected: %s', 'joryio'), implode(', ', $status['caches'])));
        } else {
            esc_html_e('No page cache detected.', 'joryio');
        }
        echo '</p>';
        if ($status['notice'] !== null) {
            echo '<p class="notice notice-warning inline" style="padding:6px 12px;">' . esc_html(__("Your page cache can't be cleared automatically - clear it after publishing", 'joryio')) . '</p>';
        }
        $last = $status['last'];
        echo '<p class="description">';
        if ($last === null) {
            esc_html_e('Joryio has not cleared the page cache yet. It does so when a Web personalization or placement change affects the pages this site writes on the server.', 'joryio');
        } else {
            $results = array(
                'all' => __('the whole page cache was cleared', 'joryio'),
                'urls' => __('the changed pages were cleared', 'joryio'),
                'none' => __('nothing on this site needed clearing', 'joryio'),
                'stale' => __('an outdated request was ignored', 'joryio'),
            );
            $purged = isset($last['purged'], $results[$last['purged']]) ? $results[$last['purged']] : $results['none'];
            if (!empty($last['caches']) && empty($last['autoClear']) && $last['purged'] !== 'none' && $last['purged'] !== 'stale') {
                $purged .= ' ' . __('(partly - see above)', 'joryio');
            }
            echo esc_html(sprintf(
                /* translators: 1: date and time, 2: what was cleared */
                __('Last cleared by Joryio: %1$s - %2$s.', 'joryio'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last['at']),
                $purged
            ));
        }
        echo '</p>';
    }
}
