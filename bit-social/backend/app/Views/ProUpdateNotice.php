<?php

namespace BitApps\Social\Views;

use BitApps\Social\Config;
use BitApps\Social\Deps\BitApps\WPKit\Hooks\Hooks;

/**
 * Asks the user to update Bit Social Pro when it is too old for this Free build.
 *
 * See Config::isProOutdated(). The notice shows on every admin screen, and also
 * on the plugin's own screen, where Layout removes all other notices.
 */
class ProUpdateNotice
{
    public function register()
    {
        Hooks::addAction('admin_notices', [$this, 'render']);
    }

    public function render()
    {
        if (!Config::isProOutdated()) {
            return;
        }

        $canUpdate = current_user_can('update_plugins');

        // On multisite, only a network admin can update plugins. A site admin
        // still needs to know why a Pro screen fails.
        if (!$canUpdate && !current_user_can('manage_options')) {
            return;
        }

        if ($canUpdate) {
            printf(
                '<div class="notice notice-warning"><p><strong>%1$s</strong></p><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
                esc_html__('Update Bit Social Pro', 'bit-social'),
                esc_html__('This version of Bit Social needs a newer version of Bit Social Pro. Until you update Bit Social Pro, some Pro features do not work. For example, the calendar does not load.', 'bit-social'),
                esc_url(is_multisite() ? network_admin_url('plugins.php') : admin_url('plugins.php')),
                esc_html__('Go to Plugins', 'bit-social')
            );

            return;
        }

        printf(
            '<div class="notice notice-warning"><p><strong>%1$s</strong></p><p>%2$s</p><p>%3$s</p></div>',
            esc_html__('Update Bit Social Pro', 'bit-social'),
            esc_html__('This version of Bit Social needs a newer version of Bit Social Pro. Until you update Bit Social Pro, some Pro features do not work. For example, the calendar does not load.', 'bit-social'),
            esc_html__('Ask your network administrator to update Bit Social Pro.', 'bit-social')
        );
    }
}
