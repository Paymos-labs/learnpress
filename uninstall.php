<?php

declare(strict_types=1);

defined('ABSPATH') && defined('WP_UNINSTALL_PLUGIN') || exit;

$paymosLpCleanupSite = static function (): void {
    $options = [
        'learn_press_paymos',
        'paymos_learnpress_secret_live',
        'paymos_learnpress_secret_sandbox',
        'paymos_learnpress_db_version',
    ];

    if (function_exists('delete_option')) {
        foreach ($options as $option) {
            delete_option($option);
        }
    }

    if (function_exists('wp_clear_scheduled_hook')) {
        wp_clear_scheduled_hook('paymos_learnpress_reconcile');
    }
};

if (function_exists('is_multisite') && is_multisite() && function_exists('get_sites') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
    $paymosLpOffset = 0;
    do {
        $paymosLpSites = get_sites([
            'fields' => 'ids',
            'number' => 100,
            'offset' => $paymosLpOffset,
            'network_id' => null,
        ]);
        if (!is_array($paymosLpSites)) {
            break;
        }
        foreach ($paymosLpSites as $paymosLpSiteId) {
            switch_to_blog((int) $paymosLpSiteId);
            try {
                $paymosLpCleanupSite();
            } finally {
                restore_current_blog();
            }
        }
        $paymosLpCount = count($paymosLpSites);
        $paymosLpOffset += $paymosLpCount;
    } while ($paymosLpCount === 100);
} else {
    $paymosLpCleanupSite();
}
unset($paymosLpCleanupSite, $paymosLpOffset, $paymosLpSites, $paymosLpSiteId, $paymosLpCount);
