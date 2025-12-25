<?php
if (!defined('ABSPATH')) exit;

$semust_api_key = get_option('semust_api_key', '');
$semust_is_configured = !empty($semust_api_key);

// Mask API key for display (show only last 4 characters)
$semust_masked_key = '';
if ($semust_is_configured) {
    $semust_key_length = strlen($semust_api_key);
    if ($semust_key_length > 4) {
        $semust_masked_key = str_repeat('*', $semust_key_length - 4) . substr($semust_api_key, -4);
    } else {
        $semust_masked_key = $semust_api_key;
    }
}
?>
<div class="wrap semust-settings">
    <!-- Header with Logo -->
    <div class="semust-header">
        <div class="semust-logo">
            <img src="<?php echo esc_url(SEMUST_PLUGIN_URL . 'assets/semust-logo.svg'); ?>" alt="SEMUST" />
        </div>
        <div>
            <h1 class="semust-settings-title"><?php esc_html_e('SEMUST SEO Plugin', 'semust'); ?></h1>
            <p class="semust-settings-subtitle">
                <?php esc_html_e('Connect your WordPress site to SEMUST SEO platform', 'semust'); ?>
            </p>
        </div>
    </div>

    <!-- Connection Status -->
    <div class="semust-card">
        <h2><?php esc_html_e('Connection Status', 'semust'); ?></h2>
        <?php if ($semust_is_configured): ?>
            <div class="semust-status semust-status--connected">
                <?php esc_html_e('Connected - Your API key is saved. Test the connection from your SEMUST dashboard.', 'semust'); ?>
            </div>
        <?php else: ?>
            <div class="semust-status semust-status--disconnected">
                <?php esc_html_e('Not connected - Enter your SEMUST API key below', 'semust'); ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Settings Form -->
    <div class="semust-card">
        <h2><?php esc_html_e('API Configuration', 'semust'); ?></h2>
        <form method="post" action="options.php">
            <?php
            settings_fields('semust_settings');
            wp_nonce_field('semust_settings_save', 'semust_nonce');
            ?>

            <table class="form-table">
                <tr>
                    <th scope="row">
                        <label for="semust_api_key">
                            <?php esc_html_e('SEMUST API Key', 'semust'); ?>
                        </label>
                    </th>
                    <td>
                        <div class="semust-api-key-group">
                            <input type="password"
                                   id="semust_api_key"
                                   name="semust_api_key"
                                   value="<?php echo esc_attr($semust_api_key); ?>"
                                   class="regular-text"
                                   placeholder="sk_live_..."
                                   autocomplete="off">
                            <button type="button" id="semust_toggle_key" class="button button-secondary semust-toggle-btn">
                                <?php esc_html_e('Show', 'semust'); ?>
                            </button>
                        </div>
                        <?php if ($semust_is_configured): ?>
                            <p class="description semust-helper-text">
                                <?php
                                echo wp_kses(
                                    sprintf(
                                        /* translators: %s: masked API key */
                                        __('Current key: %s', 'semust'),
                                        '<code>' . esc_html($semust_masked_key) . '</code>'
                                    ),
                                    array( 'code' => array() )
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                        <p class="description">
                            <?php
                            echo wp_kses(
                                sprintf(
                                    /* translators: %1$s: opening link tag, %2$s: closing link tag */
                                    __('Find your API key in your %1$sSEMUST Account Settings%2$s under Profile', 'semust'),
                                    '<a href="https://app.semust.com/settings" target="_blank">',
                                    '</a>'
                                ),
                                array(
                                    'a' => array(
                                        'href'   => array(),
                                        'target' => array(),
                                    ),
                                )
                            );
                            ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Settings', 'semust')); ?>
        </form>
    </div>

    <!-- How it Works -->
    <div class="semust-card">
        <h2><?php esc_html_e('How it works', 'semust'); ?></h2>
        <ol>
            <li><?php esc_html_e('Copy your API key from the SEMUST dashboard', 'semust'); ?></li>
            <li><?php esc_html_e('Paste it in the field above and save', 'semust'); ?></li>
            <li><?php esc_html_e('Run an internal link analysis in SEMUST', 'semust'); ?></li>
            <li><?php esc_html_e('When you approve link suggestions, they\'ll be automatically applied to your posts', 'semust'); ?></li>
        </ol>

        <div class="semust-info">
            <p>
                <strong><?php esc_html_e('Note:', 'semust'); ?></strong>
                <?php esc_html_e('SEMUST only modifies posts when you explicitly approve a link suggestion. Your content remains unchanged until you take action.', 'semust'); ?>
            </p>
        </div>
    </div>

    <!-- API Endpoints -->
    <div class="semust-card">
        <h2><?php esc_html_e('Technical Details', 'semust'); ?></h2>
        <p><?php esc_html_e('Your WordPress site exposes these REST API endpoints for SEMUST:', 'semust'); ?></p>
        <code>GET <?php echo esc_url(rest_url('semust/v1/post')); ?></code>
        <code>POST <?php echo esc_url(rest_url('semust/v1/update-post')); ?></code>
        <code>GET <?php echo esc_url(rest_url('semust/v1/info')); ?></code>
        <p class="semust-footer-text">
            <?php
            echo wp_kses(
                sprintf(
                    /* translators: %s: plugin version number */
                    __('Plugin version: %s', 'semust'),
                    '<strong>' . esc_html( SEMUST_VERSION ) . '</strong>'
                ),
                array( 'strong' => array() )
            );
            ?>
        </p>
    </div>
</div>
