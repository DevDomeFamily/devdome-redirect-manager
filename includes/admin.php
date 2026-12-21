<?php
/**
 * Admin: settings page (UI + save handler + Statistics), menu registration,
 * admin styles, and the cache-purge handler.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/devdome-tools-menu.php';

function devdredi_menu()
{
    // Attach under the shared "DevDome Tools" menu (devdome-tools-menu.php). Position 4
    // (after Overview 0 / Analytics 1 / Product Importer 2 / Affiliate Manager 3).
    add_submenu_page(
        defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdcorev1-tools',
        'DevDome Redirect Manager',
        'Redirect Manager',
        'manage_options',
        'devdome-redirect-manager',
        'devdredi_settings_page',
        4
    );
}
add_action('admin_menu', 'devdredi_menu');

// Best-effort persist of the active rule when the user switches client-side (no reload), so a
// later manual refresh shows the rule they were on. Save still carries rm_editing_rule for safety.
add_action('wp_ajax_devdredi_set_active', function () {
    if (!current_user_can('manage_options')) { wp_send_json_error('forbidden', 403); }
    check_ajax_referer('devdredi_rule_action', '_n');
    devdredi_db_guard_begin(); // DESIGN.md 24: the handler answers through devdredi_json_success()
    $id = isset($_POST['rule']) ? sanitize_text_field(wp_unslash($_POST['rule'])) : '';
    $ids = array_map(function ($r) { return $r['id']; }, devdredi_get_rules());
    if (devdredi_rules_index_unreadable()) { wp_send_json_error('the rule list could not be read (database error); nothing was changed'); }
    if (in_array($id, $ids, true)) {
        if (devdredi_raw_update_setting('active_rule', $id) === false) {
            wp_send_json_error('the active rule could not be saved (database error)');
        }
        devdredi_json_success();
    }
    wp_send_json_error('bad id');
});

/** Default values for every editable setting (mirrors the form's get_setting() defaults). */
function devdredi_rule_editable_defaults()
{
    return array(
        'what_to_redirect' => 'entire_website', 'outside_only' => 0, 'redirect_source' => 'provided', 'redirect_type' => 'js',
        'links_mode' => 'sequential', 'links_repeat' => 1, 'descending_spread' => 0.5, 'descending_seed' => 0,
        'open_mode' => 'same_tab', 'same_tab_delay_min' => 0, 'same_tab_delay_max' => 0, 'new_tab_delay_min' => 0, 'new_tab_delay_max' => 0,
        'after_click_enabled' => 0, 'after_click_min' => 0, 'after_click_max' => 0, 'same_tab_require_click' => 0,
        'same_tab_after_click_enabled' => 0, 'same_tab_after_click_min' => 0, 'same_tab_after_click_max' => 0,
        'run_once' => 'ip', 'open_on_every' => 1, 'revisit_delay' => 0, 'revisit_delay_unit' => 'minutes', 'skip_bots' => 1, 'skip_old_browsers' => 0, 'never_ips_enabled' => 0, 'never_ips' => '', 'never_uas_enabled' => 0, 'never_uas' => '', 'never_roles_enabled' => 0, 'never_roles' => '', 'visitor_check' => 0, 'daily_limit_enabled' => 0, 'daily_limit_min' => 0, 'daily_limit_max' => 0, 'referrer_utm_scan' => 0, 'search_noindex' => 0, 'search_disallow' => 0, 'analytics_report' => 0, 'runtime_minutes' => 0,
        'run_mode' => 'unlimited', 'schedule_timezone' => '', 'geo_filter_enabled' => 0, 'geo_filter_mode' => 'whitelist',
        'geo_filter_whitelist' => '', 'geo_filter_blacklist' => '', 'trust_proxy' => 0,
        'device_desktop' => 1, 'device_mobile' => 1, 'device_tablet' => 1, 'purge_cache_on_save' => 1,
        'fallback_mode' => 'leave',
        'links_list' => '', 'custom_links_list' => '', 'selected_links_list' => '', 'selected_links_meta' => '', 'referrer_list' => '', 'referrer_only_selected' => 0,
        'page_links_contains' => '', 'transit_domain' => '', 'fallback_url' => '', 'plugin_state' => 'stopped',
        'run_weekdays' => array(), 'specific_times' => array(),
        'schedule_start_date' => '', 'schedule_end_date' => '', 'kept_numbers' => array(),
    );
}

/** A rule's editable settings with form-accurate defaults applied (for the no-reload switcher). */
function devdredi_rule_editable_settings($rid)
{
    $prev = isset($GLOBALS['devdredi_rule']) ? $GLOBALS['devdredi_rule'] : null;
    $GLOBALS['devdredi_rule'] = $rid;
    unset($GLOBALS['devdredi_read_failed']); // a form filled from defaults would overwrite the real settings on Save
    $out = array();
    foreach (devdredi_rule_editable_defaults() as $k => $def) {
        $out[$k] = devdredi_get_setting($k, $def);
    }
    $GLOBALS['devdredi_rule'] = $prev;
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        if (wp_doing_ajax()) {
            wp_send_json_error('the rule settings could not be read (database error); reload the page');
        }
        wp_die(esc_html__('The rule settings could not be read (database error). Reload the page and try again; nothing was changed.', 'devdome-redirect-manager'));
    }
    // A mark of what the form was filled with: Save compares it, so an older form never undoes a newer change in silence.
    $out['nickname'] = '';
    foreach (devdredi_get_rules() as $r) {
        if ($r['id'] === $rid) { $out['nickname'] = isset($r['nickname']) ? (string) $r['nickname'] : ''; }
    }
    if (devdredi_rules_index_unreadable()) {
        if (wp_doing_ajax()) { wp_send_json_error('the rule list could not be read (database error); reload the page'); }
        wp_die(esc_html__('The rule list could not be read (database error). Reload the page and try again; nothing was changed.', 'devdome-redirect-manager'));
    }
    $marked = $out;
    unset($marked['plugin_state']); // starting or stopping a rule changes no setting
    $out['_mark'] = md5((string) wp_json_encode($marked));
    $out['_show'] = devdredi_shown_numbers($out);
    return $out;
}

/**
 * What the number fields show. A number whose option is not in use (Instant, Every visit, a server redirect) is stored
 * as 0 for the redirect and kept beside it, so choosing the option again brings it back.
 */
function devdredi_shown_numbers(array $s)
{
    $kept = is_array($s['kept_numbers']) ? $s['kept_numbers'] : array();
    $num  = function ($k, $least = 0) use ($kept) { return isset($kept[$k]) && is_numeric($kept[$k]) ? max($least, $kept[$k] + 0) : $least; };
    $out  = array();
    foreach (array('same_tab_delay', 'new_tab_delay') as $pair) {
        $on = (float) $s[$pair . '_min'] > 0 || (float) $s[$pair . '_max'] > 0;
        $out[$pair . '_mode'] = $on ? 'delay' : 'instant';
        foreach (array('_min', '_max') as $end) {
            $out[$pair . $end] = $on ? (float) $s[$pair . $end] : $num($pair . $end);
        }
    }
    $out['same_tab_require_click'] = ((int) $s['same_tab_require_click'] || ($out['same_tab_delay_mode'] === 'instant' && $num('same_tab_require_click'))) ? 1 : 0;
    $never   = $s['run_once'] === 'never';
    $minutes = $never ? 0 : (int) $s['revisit_delay'];
    $unit    = in_array($s['revisit_delay_unit'], array('minutes', 'hours', 'days'), true) ? $s['revisit_delay_unit'] : 'minutes';
    $mult    = ($unit === 'days') ? 1440 : (($unit === 'hours') ? 60 : 1);
    if ($minutes % $mult) { // an agent can store 90 minutes with "hours": shown as it is, not as 1
        $unit = 'minutes';
        $mult = 1;
    }
    $out['rf_freq']            = $never ? 'always' : ($minutes > 0 ? 'window' : 'once');
    $out['rf_matchby']         = ($never ? (isset($kept['rf_matchby']) ? $kept['rf_matchby'] : 'ip') : $s['run_once']) === 'ip_ua' ? 'ip_ua' : 'ip';
    $out['open_on_every']      = $never ? (int) $num('open_on_every', 1) : max(1, (int) $s['open_on_every']);
    $out['revisit_delay']      = $minutes > 0 ? intdiv($minutes, $mult) : (int) $num('revisit_delay');
    $out['revisit_delay_unit'] = $unit;
    $open = $s['redirect_type'] === 'js' ? $s['open_mode'] : (isset($kept['open_mode']) ? $kept['open_mode'] : 'same_tab');
    $out['open_mode_kept']     = $open === 'new_tab' ? 'new_tab' : 'same_tab';
    return $out;
}

/** Where the settings form posts to. The address says it is our form, also when the post arrives cut off. */
function devdredi_form_url()
{
    return admin_url('admin.php?page=devdome-redirect-manager&rm_form=1');
}

/** The rule ids in their order, as one text. */
function devdredi_order_text(array $rules)
{
    return implode(',', array_map(function ($r) { return $r['id']; }, $rules));
}

/** True when every field that is always on the form arrived, as one value, and every choice is one the form offers. */
function devdredi_form_is_whole()
{
    // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- the caller verified the nonce; compared only, nothing is stored here
    foreach ($_POST as $key => $value) {
        if (!is_string($value) && $key !== 'never_roles') {
            return false;
        }
    }
    $choices = array(
        'what_to_redirect' => array('entire_website', 'selected_existing', 'custom_urls', 'referrer', 'all_404'),
        'redirect_source' => array('provided', 'found', 'transit'), 'redirect_type' => array('301', '302', '307', '308', '410', 'js', 'meta'),
        'links_mode' => array('sequential', 'random', 'descending', 'skip_domain'), 'open_mode' => array('same_tab', 'new_tab'),
        'run_once' => array('never', 'ip', 'ip_ua'), 'rf_freq' => array('always', 'once', 'window'), 'rf_matchby' => array('ip', 'ip_ua'),
        'revisit_delay_unit' => array('minutes', 'hours', 'days'), 'run_mode' => array('unlimited', 'set_time'), 'fallback_mode' => array('leave', 'send'),
        'geo_filter_mode' => array('whitelist', 'blacklist'), 'same_tab_delay_mode' => array('instant', 'delay'), 'new_tab_delay_mode' => array('instant', 'delay'),
        'open_mode_kept' => array('same_tab', 'new_tab'), 'devdredi_form_end' => array('1'),
    );
    foreach ($choices as $key => $allowed) {
        if (!isset($_POST[$key]) || !in_array($_POST[$key], $allowed, true)) {
            return false;
        }
    }
    $always = array('rm_rule_mark', 'rule_nickname', 'dd_nick_input', 'dd_ref_input', 'dd_custom_input', 'dd_prov_input', 'dd_transit_input', 'dd_plc_input', 'dd_bypass_input', 'rule_order', 'rm_order_was', 'links_list', 'custom_links_list', 'selected_links_list', 'selected_links_meta', 'page_links_contains', 'referrer_list',
        'transit_domain', 'fallback_url', 'never_ips', 'never_uas', 'geo_filter_whitelist', 'geo_filter_blacklist', 'schedule_timezone', 'schedule_start_date', 'schedule_end_date',
        'descending_spread', 'descending_seed', 'run_time_days', 'run_time_hours', 'run_time_minutes', 'same_tab_delay_min', 'same_tab_delay_max', 'new_tab_delay_min', 'new_tab_delay_max',
        'after_click_min', 'after_click_max', 'same_tab_after_click_min', 'same_tab_after_click_max', 'open_on_every', 'revisit_delay', 'daily_limit_min', 'daily_limit_max');
    for ($i = 1; $i <= 3; $i++) {
        $always[] = 'specific_time_' . $i . '_start';
        $always[] = 'specific_time_' . $i . '_end';
    }
    foreach ($always as $key) {
        if (!isset($_POST[$key])) {
            return false;
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
    return true;
}

/** "Saved elsewhere meanwhile": nothing was written; one button sends the typed form again, against the settings of now. */
function devdredi_print_stale_notice($mark, $order)
{
    echo '<div class="error inline" id="dd-save-stale"><p><strong>' . esc_html__('Nothing was saved: this rule was changed somewhere else (another tab, another administrator or an AI agent) after you opened this page.', 'devdome-redirect-manager') . '</strong></p><p>' . esc_html__('Below is the rule as it is stored now. To replace it with what you typed, use the button.', 'devdome-redirect-manager') . '</p><form method="post" action="' . esc_url(devdredi_form_url()) . '">';
    foreach ($_POST as $key => $value) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it; printed back escaped, never stored here
        if ('rm_rule_mark' === $key || 'rm_order_was' === $key) {
            continue;
        }
        foreach (is_array($value) ? $value : array($value) as $one) {
            if (is_string($one)) {
                echo '<input type="hidden" name="' . esc_attr($key . (is_array($value) ? '[]' : '')) . '" value="' . esc_attr(str_replace('&', '&amp;', wp_check_invalid_utf8(wp_unslash($one)))) . '">';
            }
        }
    }
    echo '<input type="hidden" name="rm_rule_mark" value="' . esc_attr($mark) . '"><input type="hidden" name="rm_order_was" value="' . esc_attr($order) . '"><p><button type="submit" class="button button-primary">' . esc_html__('Save My Version', 'devdome-redirect-manager') . '</button></p></form></div>';
}

/** The rule-list rows as a string for the AJAX "add rule" answer (the page prints them with devdredi_print_rule_rows()). */
function devdredi_render_rule_rows($rm_rules, $rm_active, $rm_base, $rm_nonce)
{
    ob_start();
    devdredi_print_rule_rows($rm_rules, $rm_active, $rm_base, $rm_nonce);
    return ob_get_clean();
}

/** Print the rule-list rows (shared by the page and the AJAX "add rule" so markup stays in one place). */
function devdredi_print_rule_rows($rm_rules, $rm_active, $rm_base, $rm_nonce)
{
    foreach ($rm_rules as $i => $r):
        $rid = $r['id'];
        $is_active = ($rid === $rm_active);
        $nick = isset($r['nickname']) ? $r['nickname'] : '';
        $running = (devdredi_raw_get_setting('rule__' . $rid . '__plugin_state', 'stopped') === 'running');
        $rcount = (int) devdredi_raw_get_setting('rule__' . $rid . '__user_redirects_count', 0);
    ?>
                        <?php
                        $su = function ($k, $d = 0) use ($rid) { return devdredi_raw_get_setting('rule__' . $rid . '__' . $k, $d); };
                        $ip_l = $su('ip_list', array());
                        $cc_map = $su('rc_by_country', array());
                        if (!is_array($cc_map)) { $cc_map = array(); }
                        arsort($cc_map);
                        $life = array(
                            'red' => (int) $su('user_redirects_count', 0), 'byp' => (int) $su('user_bypass_count', 0), 'bs' => (int) $su('user_bot_skip_count', 0),
                            'dd' => (int) $su('device_count_desktop', 0),
                            'dm' => (int) $su('device_count_mobile', 0), 'dt' => (int) $su('device_count_tablet', 0),
                            'uu' => (int) $su('unique_users_count', 0), 'ip' => (is_array($ip_l) ? count($ip_l) : 0), 'cc' => $cc_map,
                        );
                        $daily = $su('stats_daily', array()); if (!is_array($daily)) { $daily = array(); }
                        $stats_json = wp_json_encode(array('life' => $life, 'daily' => $daily));
                        $pm = 'color:#4f46e5;font-size:15px;';
                        ?>
                        <div class="dd-rule-row<?php echo $is_active ? ' is-active' : ''; ?>" draggable="true" data-rule="<?php echo esc_attr($rid); ?>" data-stats="<?php echo esc_attr($stats_json); ?>" style="cursor:pointer;">
                            <button type="button" class="dd-rule-iconbtn dd-rule-runstop" title="<?php echo $running ? 'Running — click to stop' : 'Stopped — click to run'; ?>" style="<?php echo $running ? 'color:#dc2626;' : 'color:#16a34a;'; ?>"><?php if ($running): ?><span style="display:inline-block;width:11px;height:11px;background:#dc2626;border-radius:2px;"></span><?php else: ?><span class="dashicons dashicons-controls-play"></span><?php endif; ?></button>
                            <span class="dashicons dashicons-menu dd-rule-handle" title="Drag to reorder" style="cursor:grab;"></span>
                            <a class="dd-rule-id" draggable="false" href="<?php echo esc_url($rm_base . '&rule=' . $rid . '&_rmn=' . $rm_nonce); ?>" style="text-decoration:none;color:inherit;">Rule #<?php echo (int) ( $i + 1 ); ?></a>
                            <span class="dd-rule-pri">Priority <?php echo (int) ( $i + 1 ); ?></span>
                            <input type="text" class="dd-rule-name"<?php echo $is_active ? ' name="dd_nick_input"' : ''; ?> placeholder="Add rule nickname…" value="<?php echo devdredi_attr($nick); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() inside ?>"<?php echo $is_active ? '' : ' readonly'; ?> style="border:1px solid #d1d5db;border-radius:6px;padding:5px 9px;font-size:13px;min-width:220px;background:<?php echo $is_active ? '#fff' : '#f9fafb'; ?>;color:#374151;">
                            <span class="dd-rule-count">Total Redirects: <strong class="dd-rr-total"><?php echo (int) $life['red']; ?></strong></span>
                            <select class="dd-range" title="Stats time range" style="height:28px;border:1px solid #d1d5db;border-radius:6px;font-size:12px;font-weight:600;color:#374151;background:#fff;padding:0 6px;">
                                <option value="all">All Time</option>
                                <option value="1">24h</option>
                                <option value="7">7 Days</option>
                                <option value="30">30 Days</option>
                                <option value="90">90 Days</option>
                                <option value="180">180 Days</option>
                                <option value="365">365 Days</option>
                            </select>
                            <span class="dd-rule-actions">
                                <button type="button" class="dd-rule-iconbtn" data-act="expand" title="Show stats"><span class="dashicons dashicons-chart-bar"></span></button>
                                <a class="dd-rule-iconbtn" href="<?php echo esc_url($rm_base . '&rm_rule_action=duplicate&rm_rule_id=' . $rid . '&_rmn=' . $rm_nonce); ?>" title="Duplicate"><span class="dashicons dashicons-admin-page"></span></a>
                                <?php if (count($rm_rules) > 1): ?>
                                <button type="button" class="dd-rule-iconbtn is-del" data-act="delete" title="Delete"><span class="dashicons dashicons-trash"></span></button>
                                <span class="dd-rule-confirm">Delete? <a class="yes" href="<?php echo esc_url($rm_base . '&rm_rule_action=delete&rm_rule_id=' . $rid . '&_rmn=' . $rm_nonce); ?>">Yes</a><span class="text-gray-300">/</span><a class="no" data-act="confirm-no">No</a></span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="dd-rule-stats" id="dd-rule-stats-<?php echo esc_attr($rid); ?>" style="display:none;background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:12px;margin:4px 0 8px;font-size:13px;font-weight:600;color:#374151;line-height:1.4;">
                            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px 22px;">
                                <span class="dd-pm-uniq">Unique Users: <span class="dd-pm" data-m="uu" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['uu']; ?></span></span>
                                <span class="dd-pm-uniq">Unique IPs: <span class="dd-pm" data-m="ip" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['ip']; ?></span></span>
                                <span>Bypassed: <span class="dd-pm" data-m="byp" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['byp']; ?></span></span>
                                <span>Bots Skipped: <span class="dd-pm" data-m="bs" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['bs']; ?></span></span>
                                <span>Desktop: <span class="dd-pm" data-m="dd" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['dd']; ?></span></span>
                                <span>Mobile: <span class="dd-pm" data-m="dm" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['dm']; ?></span></span>
                                <span>Tablet: <span class="dd-pm" data-m="dt" style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $life['dt']; ?></span></span>
                                <a class="dd-removeall-btn" href="<?php echo esc_url($rm_base . '&rm_rule_action=resetstats&rm_rule_id=' . $rid . '&_rmn=' . $rm_nonce); ?>" onclick="return confirm('Reset this rule\'s statistics?');" style="margin-left:auto;">Reset this rule&rsquo;s stats</a>
                            </div>
                            <div class="dd-bycountry" style="margin-top:10px;padding-top:10px;border-top:1px solid #e5e7eb;display:<?php echo $cc_map ? 'flex' : 'none'; ?>;flex-wrap:wrap;align-items:center;gap:6px 22px;">
                                <span>By Country:</span>
                                <?php foreach ($cc_map as $code => $cnt): ?>
                                <span><?php echo esc_html($code); ?>: <span style="<?php echo esc_attr( $pm ); ?>"><?php echo (int) $cnt; ?></span></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
    <?php
    endforeach;
}

// Create a rule and return the re-rendered rule list + the new rule's settings, so the admin can
// add a rule with no full page reload (mirrors the ?rm_rule_action=add path).
add_action('wp_ajax_devdredi_add_rule', function () {
    if (!current_user_can('manage_options')) { wp_send_json_error('forbidden', 403); }
    check_ajax_referer('devdredi_rule_action', '_n');
    devdredi_db_guard_begin(); // DESIGN.md 24: the handler answers through devdredi_json_success()
    if (!devdredi_rules_lock(true)) { wp_send_json_error('another change of the rules is running; nothing was changed, try again'); }
    $rules = devdredi_get_rules();
    $ids = array_map(function ($r) { return $r['id']; }, $rules);
    if (devdredi_rules_index_unreadable()) {
        if (wp_doing_ajax()) { wp_send_json_error('the rule list could not be read (database error); nothing was changed'); }
        wp_die(esc_html__('The rule list could not be read (database error); nothing was changed.', 'devdome-redirect-manager'));
    }
    $newid = devdredi_new_rule_id($ids);
    $nick = '';
    $rules_before = $rules;
    $rules[] = array('id' => $newid, 'nickname' => $nick, 'priority' => count($rules) + 1);
    if (!devdredi_save_rules($rules)) {
        wp_send_json_error('the new rule could not be saved (database error); nothing was added');
    }
    if (devdredi_raw_update_setting('active_rule', $newid) === false) {
        devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure
        wp_send_json_error(devdredi_save_rules($rules_before) ? 'the new rule could not be saved (database error); nothing was added' : 'the new rule was listed but could not be made active AND could not be removed again (database error); check the rule list');
    }
    $rm_base = admin_url('admin.php?page=devdome-redirect-manager');
    $rm_nonce = wp_create_nonce('devdredi_rule_action');
    $settings = devdredi_rule_editable_settings($newid);
    $settings['nickname'] = $nick;
    devdredi_json_success(array(
        'id' => $newid,
        'listHtml' => devdredi_render_rule_rows($rules, $newid, $rm_base, $rm_nonce),
        'settings' => $settings,
    ));
});

// Toggle / duplicate / delete a rule with no full reload (mirrors the ?rm_rule_action= handler).
// Returns the re-rendered list + all rules' settings + which rule is active afterward.
add_action('wp_ajax_devdredi_rule_action', function () {
    if (!current_user_can('manage_options')) { wp_send_json_error('forbidden', 403); }
    check_ajax_referer('devdredi_rule_action', '_n');
    devdredi_db_guard_begin(); // DESIGN.md 24: the handler answers through devdredi_json_success()
    if (!devdredi_rules_lock(true)) { wp_send_json_error('another change of the rules is running; nothing was changed, try again'); }
    $action  = isset($_POST['rm_action']) ? sanitize_text_field(wp_unslash($_POST['rm_action'])) : '';
    $target  = isset($_POST['rule']) ? sanitize_text_field(wp_unslash($_POST['rule'])) : '';
    $editing = isset($_POST['editing']) ? sanitize_text_field(wp_unslash($_POST['editing'])) : '';

    $rules = devdredi_get_rules();
    $ids   = array_map(function ($r) { return $r['id']; }, $rules);
    if (devdredi_rules_index_unreadable()) {
        wp_send_json_error('the rule list could not be read (database error); nothing was changed');
    }

    // The rule the user is currently viewing is the source of truth for "active".
    $active = in_array($editing, $ids, true) ? $editing : devdredi_raw_get_setting('active_rule', $rules[0]['id']);
    if (devdredi_raw_update_setting('active_rule', $active) === false) {
        wp_send_json_error('the active rule could not be switched (database error); nothing was changed');
    }

    if ($action === 'duplicate' && in_array($target, $ids, true)) {
        $newid = devdredi_new_rule_id($ids);
        $nick = 'Rule';
        foreach ($rules as $r) { if ($r['id'] === $target) { $nick = (!empty($r['nickname']) ? $r['nickname'] : 'Rule') . ' copy'; } }
        $rules[] = array('id' => $newid, 'nickname' => $nick, 'priority' => count($rules) + 1);
        // Every write checked: a half-copied rule is removed again, never listed.
        if (!devdredi_copy_rule_stopped($target, $newid) || !devdredi_save_rules($rules)) {
            devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure
            $undone = devdredi_delete_rule_settings($newid);
            $undone = devdredi_save_rules(array_values(array_filter($rules, function ($r) use ($newid) { return $r['id'] !== $newid; }))) && $undone;
            wp_send_json_error($undone ? 'the copy could not be written completely (database error); nothing was created' : 'the copy could not be written completely AND could not be removed again (database error); check the rule list');
        }
        $active = $newid;
        if (devdredi_raw_update_setting('active_rule', $newid) === false) { wp_send_json_error('the copy was created but could not be made active (database error); reload the page'); }
    } elseif ($action === 'delete' && in_array($target, $ids, true) && count($rules) > 1) {
        $before = $rules;
        $rules = array_values(array_filter($rules, function ($r) use ($target) { return $r['id'] !== $target; }));
        foreach ($rules as $i => &$r) { $r['priority'] = $i + 1; }
        unset($r);
        // Index first, rows second; a failure at either step leaves the rule whole and listed.
        if (!devdredi_save_rules($rules)) { wp_send_json_error('the rule list could not be written (database error); nothing was deleted'); }
        if (!devdredi_delete_rule_settings($target)) { devdredi_db_guard_rebase(); wp_send_json_error(devdredi_save_rules($before) ? 'the rule settings could not be deleted (database error); the rule was kept' : 'the rule settings could not be deleted AND the rule list could not be put back (database error); reload and check the rule list'); }
        if ($active === $target) { $active = $rules[0]['id']; if (devdredi_raw_update_setting('active_rule', $active) === false) { wp_send_json_error('the rule was deleted, but the active-rule pointer could not be moved (database error); reload the page'); } }
    } else {
        wp_send_json_error('bad action');
    }

    $rm_base = admin_url('admin.php?page=devdome-redirect-manager');
    $rm_nonce = wp_create_nonce('devdredi_rule_action');
    $fresh = devdredi_get_rules();
    $settings = array();
    foreach ($fresh as $rr) { $s = devdredi_rule_editable_settings($rr['id']); $s['nickname'] = isset($rr['nickname']) ? $rr['nickname'] : ''; $settings[$rr['id']] = $s; }
    devdredi_json_success(array(
        'listHtml' => devdredi_render_rule_rows($fresh, $active, $rm_base, $rm_nonce),
        'settings' => $settings,
        'active'   => $active,
    ));
});

// Stat/runtime keys that are per-site usage data, NOT portable config. Excluded from import/export.
function devdredi_io_excluded_suffixes_admin_unused()
{
    // Moved to settings.php (1.5.0): export runs outside wp-admin too. Kept only so nothing here references a missing name.
    return array(
        'visitor_count', 'page_view_count', 'ip_list', 'ua_list', 'ip_link_index', 'ip_redirected_once',
        'last_redirects', 'user_redirects_count', 'user_bypass_count', 'unique_visitor_count',
        'unique_users_count', 'rc_by_source', 'rc_by_dest', 'rc_by_referrer', 'rc_by_country', 'rc_by_found',
        'device_count_desktop', 'device_count_mobile', 'device_count_tablet',
        'reset_count', 'plugin_state', 'start_time', 'stats_daily',
    );
}

// Export: download every rule + its config (no stats, no run-state) as a JSON file.
add_action('admin_init', function () {
    if (!isset($_GET['rm_export']) || !current_user_can('manage_options')) {
        return;
    }
    if (!isset($_GET['_rmx']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_rmx'])), 'devdredi_io')) {
        return;
    }
    if (sanitize_key(wp_unslash($_GET['rm_export'])) === 'csv') {
        devdredi_export_csv(); // exits
    }
    global $wpdb;
    $t = $wpdb->prefix . 'devdredi_settings';
    $excluded = devdredi_io_excluded_suffixes();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- export read of the plugin's own table; $t from $wpdb->prefix; static LIKE literal.
    $rows = $wpdb->get_results("SELECT setting_name, setting_value FROM {$t} WHERE setting_name LIKE 'rule\\_\\_%'", ARRAY_A);
    $rows_failed = ($wpdb->last_error !== ''); // captured NOW: the next query resets last_error
    $rules_for_export = devdredi_get_rules();
    if ($rows_failed || devdredi_rules_index_unreadable()) {
        wp_die(esc_html__('The rules could not be read (database error); no export was produced. Try again.', 'devdome-redirect-manager'));
    }
    $settings = array();
    foreach ((array) $rows as $r) {
        $parts = explode('__', $r['setting_name'], 3); // rule | <id> | <suffix>
        if (count($parts) < 3 || $parts[0] !== 'rule') { continue; }
        if ($parts[2] === '' || in_array($parts[2], $excluded, true)) { continue; }
        $settings[$r['setting_name']] = $r['setting_value'];
    }
    $payload = array(
        'plugin'    => 'devdome-redirect-manager',
        'version'   => 1,
        'rules'     => $rules_for_export,
        'settings'  => $settings,
    );
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="devdome-redirect-manager-' . gmdate('Ymd-His') . '.json"');
    echo wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
});


/**
 * CSV export (1.5.10): one row per rule with name, state, what it redirects, source list, destination list and
 * method; lists are joined with " | ". A summary for spreadsheets, not a full backup (that is the JSON export).
 */
function devdredi_export_csv()
{
    $rules = devdredi_get_rules();
    if (devdredi_rules_index_unreadable()) {
        wp_die(esc_html__('The rules could not be read (database error); no export was produced. Try again.', 'devdome-redirect-manager'));
    }
    $lines = function ($text) { return implode(' | ', array_filter(array_map('trim', explode("\n", (string) $text)))); };
    $out   = devdredi_csv_line(array('name', 'state', 'what', 'source', 'destination', 'method'));
    unset($GLOBALS['devdredi_read_failed']);
    foreach ($rules as $r) {
        $rid    = (string) $r['id'];
        $what   = (string) devdredi_ability_rs($rid, 'what_to_redirect', 'entire_website');
        $source = '';
        if ($what === 'custom_urls') {
            $source = $lines(devdredi_ability_rs($rid, 'custom_links_list', ''));
        } elseif ($what === 'selected_existing') {
            $source = $lines(devdredi_ability_rs($rid, 'selected_links_list', ''));
        } elseif ($what === 'referrer') {
            $source = $lines(devdredi_ability_rs($rid, 'referrer_list', ''));
        }
        $mode = (string) devdredi_ability_rs($rid, 'redirect_source', 'provided');
        if ($mode === 'transit') {
            $dest = (string) devdredi_ability_rs($rid, 'transit_domain', '');
        } elseif ($mode === 'found') {
            $dest = 'found: ' . $lines(devdredi_ability_rs($rid, 'page_links_contains', ''));
        } else {
            $dest = $lines(devdredi_ability_rs($rid, 'links_list', ''));
        }
        $out .= devdredi_csv_line(array(
            isset($r['nickname']) ? (string) $r['nickname'] : '',
            (string) devdredi_ability_rs($rid, 'plugin_state', 'stopped'),
            $what,
            $source,
            $dest,
            (string) devdredi_ability_rs($rid, 'redirect_type', 'js'),
        ));
    }
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        wp_die(esc_html__('The rules could not be read (database error); no export was produced. Try again.', 'devdome-redirect-manager'));
    }
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="devdome-redirect-manager-' . gmdate('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF" . $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, every cell quoted by devdredi_csv_line()
    exit;
}

// CSV import (1.5.10): ADDS one rule per row (source,destination,method,name), stopped; never touches existing rules.
// A source already on the site (a custom-URL rule) or earlier in the file is skipped as a duplicate.
add_action('wp_ajax_devdredi_import_csv', function () {
    if (!current_user_can('manage_options')) { wp_send_json_error('forbidden', 403); }
    check_ajax_referer('devdredi_io', '_n');
    devdredi_db_guard_begin(); // DESIGN.md 24: the handler answers through devdredi_json_success()
    if (!devdredi_rules_lock(true)) { wp_send_json_error('another change of the rules is running; nothing was changed, try again'); }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw CSV payload; every cell is sanitized below before storage.
    $raw = (isset($_POST['payload']) && is_string($_POST['payload'])) ? wp_unslash($_POST['payload']) : '';
    if (strlen($raw) > 2 * MB_IN_BYTES) { wp_send_json_error('the file is larger than 2 MB; not a redirect list'); }
    $rows = devdredi_csv_rows($raw);
    if (empty($rows)) { wp_send_json_error('the file has no rows; expected source,destination,method,name'); }
    if (count($rows) > 2001) { wp_send_json_error('more than 2000 rows; split the file'); }
    $rules = devdredi_get_rules();
    if (devdredi_rules_index_unreadable()) { wp_send_json_error('the rule list could not be read (database error); nothing was changed'); }
    unset($GLOBALS['devdredi_read_failed']);
    $existing = array();
    foreach ($rules as $r) {
        if ((string) devdredi_ability_rs((string) $r['id'], 'what_to_redirect', 'entire_website') === 'custom_urls') {
            foreach (explode("\n", (string) devdredi_ability_rs((string) $r['id'], 'custom_links_list', '')) as $src) {
                if (trim($src) !== '') { $existing[] = trim($src); }
            }
        }
    }
    if (!empty($GLOBALS['devdredi_read_failed'])) { wp_send_json_error('the rules could not be read (database error); nothing was changed'); }
    $plan = devdredi_csv_import_plan($rows, $existing);
    $report = array('added' => 0, 'skipped' => count($plan['skipped']), 'invalid' => array_map(function ($i) { return 'line ' . $i['line'] . ': ' . $i['why']; }, $plan['invalid']));
    if (empty($plan['add'])) {
        devdredi_json_success($report);
    }
    $ids = array_map(function ($r) { return $r['id']; }, $rules);
    $rules_before = $rules;
    $new_ids = array();
    $GLOBALS['devdredi_write_failed'] = false;
    foreach ($plan['add'] as $row) {
        $rid = devdredi_new_rule_id($ids);
        $ids[] = $rid;
        $new_ids[] = $rid;
        $rules[] = array('id' => $rid, 'nickname' => devdredi_clean_line($row['name']), 'priority' => count($rules) + 1);
        $ok = devdredi_ability_ws($rid, 'plugin_state', 'stopped');
        $ok = devdredi_ability_ws($rid, 'start_time', 0) && $ok;
        $ok = devdredi_ability_ws($rid, 'what_to_redirect', 'custom_urls') && $ok;
        $ok = devdredi_ability_ws($rid, 'custom_links_list', devdredi_clean_text($row['source'])) && $ok;
        $ok = devdredi_ability_ws($rid, 'old_entries', '') && $ok; // matched exactly, see devdredi_is_old_entry()
        $ok = devdredi_ability_ws($rid, 'redirect_source', 'provided') && $ok;
        $ok = devdredi_ability_ws($rid, 'links_list', $row['destination'] !== '' ? esc_url_raw($row['destination']) : '') && $ok;
        $ok = devdredi_ability_ws($rid, 'redirect_type', $row['method']) && $ok;
        // Every visit, like the engine's default: without the row the form shows "Once per visitor" and saves it.
        $ok = devdredi_ability_ws($rid, 'run_once', 'never') && $ok;
        if (!$ok) { $GLOBALS['devdredi_write_failed'] = true; break; }
    }
    $saved = empty($GLOBALS['devdredi_write_failed']) && devdredi_save_rules($rules);
    if (!$saved) {
        devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure (DESIGN.md 24)
        $gone = true;
        foreach ($new_ids as $rid) { $gone = devdredi_delete_rule_settings($rid) && $gone; }
        $gone = devdredi_save_rules($rules_before) && $gone;
        wp_send_json_error($gone ? 'import failed: a database write failed, nothing was changed' : 'import failed: a database write failed AND the half-added rules could not be removed; check the rule list');
    }
    $report['added'] = count($plan['add']);
    devdredi_json_success($report);
});

// Import (replace-all): wipe this site's rules + config, load the file's rules. Rules arrive stopped
// (plugin_state is never imported). Object-injection guard: serialized-object values are skipped.
add_action('wp_ajax_devdredi_import', function () {
    if (!current_user_can('manage_options')) { wp_send_json_error('forbidden', 403); }
    check_ajax_referer('devdredi_io', '_n');
    devdredi_db_guard_begin(); // DESIGN.md 24: the handler answers through devdredi_json_success()
    if (!devdredi_rules_lock(true)) { wp_send_json_error('another change of the rules is running; nothing was changed, try again'); }
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw JSON import payload; validated + each value sanitized below.
    $raw = (isset($_POST['payload']) && is_string($_POST['payload'])) ? wp_unslash($_POST['payload']) : '';
    if (strlen($raw) > 8 * MB_IN_BYTES) { wp_send_json_error('the file is larger than 8 MB; not a settings export'); }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['rules']) || !is_array($data['rules']) || !isset($data['settings']) || !is_array($data['settings'])) {
        wp_send_json_error('not a valid settings file');
    }

    $rules = array();
    $valid_ids = array();
    foreach ($data['rules'] as $r) {
        if (!is_array($r) || empty($r['id'])) { continue; }
        $id = sanitize_key($r['id']);
        if ($id === '') { continue; }
        if (isset($valid_ids[$id])) { wp_send_json_error('duplicate rule id in file: ' . $id); } // two rows would share one rule's settings
        $rules[] = array(
            'id'       => $id,
            'nickname' => isset($r['nickname']) ? devdredi_clean_line($r['nickname']) : '',
            'priority' => isset($r['priority']) ? (int) $r['priority'] : (count($rules) + 1),
        );
        $valid_ids[$id] = true;
    }
    if (empty($rules)) { wp_send_json_error('no rules in file'); }
    // The stored order IS the priority: sort by the file's priority, then number 1..n so both agree.
    usort($rules, function ($a, $b) { return $a['priority'] <=> $b['priority']; });
    foreach ($rules as $i => &$rr) { $rr['priority'] = $i + 1; }
    unset($rr);

    global $wpdb;
    $t = $wpdb->prefix . 'devdredi_settings';

    // Validate and clean EVERYTHING first; nothing is deleted before the whole file is known to be usable.
    $excluded = devdredi_io_excluded_suffixes();
    $allowed  = devdredi_rule_editable_defaults(); // the only setting names an import may write
    $allowed['custom_domains'] = array(); // portable too (a serialized list, accepted only as such)
    $allowed['old_entries'] = ''; // absent in a file from a version before 1.6.1, and that says something
    $writes   = array();
    foreach ($data['settings'] as $name => $val) {
        if (!is_string($name) || !is_scalar($val)) { continue; }
        $val = (string) $val;
        if (preg_match('/(^|;)[OC]:\d+:"/i', $val)) { continue; } // block serialized objects: O: AND C: (Serializable) tokens
        $parts = explode('__', $name, 3);
        if (count($parts) < 3 || $parts[0] !== 'rule') { continue; }
        $rid = sanitize_key($parts[1]);
        $key = $parts[2];
        if (!isset($valid_ids[$rid]) || $key === '' || in_array($key, $excluded, true)) { continue; }
        // Allowlist + per-setting sanitization: the file only gets to write settings this
        // version actually has, and each value is cleaned for the type that setting stores.
        if (!array_key_exists($key, $allowed)) { continue; }
        $clean = devdredi_sanitize_imported_setting($key, $val, $allowed[$key]);
        if ($clean === null) { continue; }
        // The same ranges and choices the settings screen and the abilities enforce (1.5.7): a value outside them refuses the whole file.
        $why = devdredi_import_value_problem($key, $clean, $val);
        if ($why !== '') { wp_send_json_error('the file holds a value the plugin does not accept (' . $name . ': ' . $why . '); nothing was changed'); }
        $writes['rule__' . $rid . '__' . $key] = $clean;
    }
    foreach (array_keys($valid_ids) as $rid) {
        $why = devdredi_import_rule_problem($rid, $writes);
        if ($why !== '') { wp_send_json_error('the file holds values the plugin does not accept for rule ' . $rid . ' (' . $why . '); nothing was changed'); }
    }
    // Picked categories and archives cover their posts on THIS site: resolve the groups here, never trust the file's.
    foreach (array_keys($valid_ids) as $rid) {
        $sel = isset($writes['rule__' . $rid . '__selected_links_list']) ? (string) $writes['rule__' . $rid . '__selected_links_list'] : '';
        $picks = array_values(array_filter(array_map('trim', explode("\n", $sel))));
        $writes['rule__' . $rid . '__selected_links_groups'] = ($picks && function_exists('devdredi_resolve_selected_groups')) ? wp_json_encode(devdredi_resolve_selected_groups($picks)) : '';
    }

    // Replace inside one transaction: the old rules survive any failure in the middle.
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix; fixed LIKE; values prepared by the setting writer.
    // A copy of the old rows is kept in memory: if the storage engine cannot roll back, they are put back by hand.
    $old_rows = $wpdb->get_results("SELECT setting_name, setting_value FROM {$t} WHERE setting_name LIKE 'rule\\_\\_%'", ARRAY_A);
    if ($wpdb->last_error !== '' || devdredi_rules_index_unreadable()) {
        wp_send_json_error('the current rules could not be read (database error); nothing was changed');
    }
    unset($GLOBALS['devdredi_read_failed']);
    $old_index  = devdredi_raw_get_setting('rm_rules', array());
    $old_active = devdredi_raw_get_setting('active_rule', '');
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        wp_send_json_error('the current rule list could not be read (database error); nothing was changed'); // a restore must never put a guess back
    }
    if ($wpdb->query('START TRANSACTION') === false) {
        wp_send_json_error('import failed: the database refused a transaction; nothing was changed');
    }
    $GLOBALS['devdredi_in_txn'] = true;
    $ok = devdredi_lock_hold() && $wpdb->query("DELETE FROM {$t} WHERE setting_name LIKE 'rule\\_\\_%'") !== false; // wipe all per-rule data (config + stats)
    $ok = $ok && devdredi_raw_update_setting('rm_rules', array_values($rules)) !== false;
    $ok = $ok && devdredi_raw_update_setting('active_rule', $rules[0]['id']) !== false;
    foreach ($writes as $name => $clean) {
        if (!$ok) { break; }
        $ok = devdredi_raw_update_setting($name, $clean) !== false;
    }
    unset($GLOBALS['devdredi_in_txn']);
    if ($ok && $wpdb->query('COMMIT') === false) {
        $ok = false;
    }
    if (!$ok) {
        $wpdb->query('ROLLBACK');
        devdredi_db_guard_rebase(); // the undo of the failed import is not refused by its failure
        // Non-transactional storage rolls nothing back: put the old rows back by hand and say what happened.
        // The exact old row SET (names and values), not a count: an equal-sized replacement is not "unchanged".
        $old_map = array();
        foreach ((array) $old_rows as $row) { $old_map[$row['setting_name']] = $row['setting_value']; }
        $read_now = function () use ($wpdb, $t) {
            $rows = $wpdb->get_results("SELECT setting_name, setting_value FROM {$t} WHERE setting_name LIKE 'rule\\_\\_%'", ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { return null; }
            $map = array();
            foreach ($rows as $row) { $map[$row['setting_name']] = $row['setting_value']; }
            ksort($map);
            return $map;
        };
        ksort($old_map);
        $now_map = $read_now();
        $restored = true;
        if (!devdredi_lock_hold()) {
            $restored = $now_map === $old_map; // another change runs by now: nothing is put back over it
        } elseif ($now_map !== $old_map || devdredi_raw_get_setting('rm_rules', array()) !== $old_index || devdredi_raw_get_setting('active_rule', '') !== $old_active) {
            // Anything but the exact old row set: wipe whatever landed and put every old row, the index and the pointer back.
            $restored = $wpdb->query("DELETE FROM {$t} WHERE setting_name LIKE 'rule\\_\\_%'") !== false;
            foreach ((array) $old_rows as $row) {
                $restored = $wpdb->insert($t, array('setting_name' => $row['setting_name'], 'setting_value' => $row['setting_value']), array('%s', '%s')) !== false && $restored;
            }
            $restored = devdredi_raw_update_setting('rm_rules', $old_index) !== false && $restored;
            $restored = devdredi_raw_update_setting('active_rule', $old_active) !== false && $restored;
            $restored = $restored && $read_now() === $old_map && devdredi_raw_get_setting('rm_rules', array()) === $old_index && devdredi_raw_get_setting('active_rule', '') === $old_active;
        }
        // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
        wp_send_json_error($restored ? 'import failed: a database write failed, nothing was changed' : 'import failed: a database write failed AND the previous rules could not be fully put back; export your rules from a backup and check the rule list');
    }
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB

    devdredi_json_success(array('rules' => count($rules)));
});

/**
 * The choices and ranges one imported value must respect (1.5.7, Codex 1.5.4 r1 admin.php:441): the settings screen and
 * the abilities clamp or refuse these on every save, so a file may not smuggle a value past them. '' = fine, else why not.
 */
function devdredi_import_value_problem($key, $value, $raw = null)
{
    // The file's own text first (Codex 1.5.7 r1): "1garbage" cast to 1 and "garbage" cast to 0 are not values the screen
    // would ever store. A number must look like a number before its range is judged.
    $defaults = devdredi_rule_editable_defaults();
    if (null !== $raw && isset($defaults[$key]) && (is_int($defaults[$key]) || is_float($defaults[$key]))) {
        $raw_s = trim((string) $raw);
        if (!is_numeric($raw_s)) {
            return 'must be a number';
        }
        if (is_int($defaults[$key]) && !preg_match('/^-?\d+$/', $raw_s)) {
            return 'must be a whole number'; // "1.9" is not a switch value and "-0.5" is not a count (Codex r2)
        }
        $value = $raw_s + 0; // judge the file's own number below, not the cast
    }
    $enums = array(
        'what_to_redirect' => array('entire_website', 'selected_existing', 'custom_urls', 'all_404', 'referrer'),
        'redirect_type' => array('js', '301', '302', '307', '308', '410', 'meta'), 'redirect_source' => array('provided', 'found', 'transit'),
        'links_mode' => array('sequential', 'random', 'descending', 'skip_domain'), 'open_mode' => array('same_tab', 'new_tab'),
        'run_once' => array('never', 'ip', 'ip_ua'), 'revisit_delay_unit' => array('minutes', 'hours', 'days'),
        'run_mode' => array('unlimited', 'set_time'), 'fallback_mode' => array('leave', 'send'), 'geo_filter_mode' => array('whitelist', 'blacklist'),
        'plugin_state' => array('stopped'),
    );
    if (isset($enums[$key])) {
        return in_array((string) $value, $enums[$key], true) ? '' : 'must be one of ' . implode(', ', $enums[$key]);
    }
    $flags = array('outside_only', 'links_repeat', 'after_click_enabled', 'same_tab_require_click', 'same_tab_after_click_enabled', 'skip_bots', 'skip_old_browsers',
        'never_ips_enabled', 'never_uas_enabled', 'never_roles_enabled', 'visitor_check', 'daily_limit_enabled', 'referrer_utm_scan', 'search_noindex', 'search_disallow',
        'analytics_report', 'geo_filter_enabled', 'trust_proxy', 'device_desktop', 'device_mobile', 'device_tablet', 'purge_cache_on_save', 'referrer_only_selected');
    if (in_array($key, $flags, true)) {
        return ((int) $value === 0 || (int) $value === 1) ? '' : 'must be 0 or 1';
    }
    $ranges = array( // key => array(min, max)
        'open_on_every' => array(1, PHP_INT_MAX), 'revisit_delay' => array(0, PHP_INT_MAX), 'runtime_minutes' => array(0, PHP_INT_MAX),
        'daily_limit_min' => array(0, 100000000), 'daily_limit_max' => array(0, 100000000), 'descending_spread' => array(0, 1),
        'same_tab_delay_min' => array(0, PHP_INT_MAX), 'same_tab_delay_max' => array(0, PHP_INT_MAX), 'new_tab_delay_min' => array(0, PHP_INT_MAX), 'new_tab_delay_max' => array(0, PHP_INT_MAX),
        'after_click_min' => array(0, 4), 'after_click_max' => array(0, 4), 'same_tab_after_click_min' => array(0, 4), 'same_tab_after_click_max' => array(0, 4),
    );
    if (isset($ranges[$key])) {
        return (is_numeric($value) && $value >= $ranges[$key][0] && $value <= $ranges[$key][1]) ? '' : 'must be a number from ' . $ranges[$key][0] . ' to ' . ($ranges[$key][1] === PHP_INT_MAX ? 'any' : $ranges[$key][1]);
    }
    if ($key === 'schedule_timezone') {
        return ((string) $value === '' || in_array((string) $value, timezone_identifiers_list(), true)) ? '' : 'must be a timezone name such as Europe/Berlin';
    }
    if ($key === 'schedule_start_date' || $key === 'schedule_end_date') {
        if ((string) $value === '') { return ''; }
        return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $value, $dm) && checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) ? '' : 'must be a real date as YYYY-MM-DD';
    }
    if ($key === 'run_weekdays') {
        foreach ((array) $value as $d) { if (!is_numeric($d) || (int) $d < 1 || (int) $d > 7) { return 'weekdays are 1 to 7'; } }
        return '';
    }
    if ($key === 'specific_times') {
        if (count((array) $value) > 3) { return 'at most 3 time windows'; }
        foreach ((array) $value as $w) {
            $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
            if (!is_array($w) || !preg_match($hhmm, (string) (isset($w['start']) ? $w['start'] : '')) || !preg_match($hhmm, (string) (isset($w['end']) ? $w['end'] : ''))) { return 'time windows need start and end as HH:MM (00:00 to 23:59)'; }
            if (isset($w['enable']) && (int) $w['enable'] !== 0 && (int) $w['enable'] !== 1) { return 'a time window switch is 0 or 1'; }
        }
        return '';
    }
    if (in_array($key, array('geo_filter_whitelist', 'geo_filter_blacklist', 'geo_filter_country_codes'), true)) {
        return ((string) $value === '' || preg_match('/^[A-Za-z]{2}(,[A-Za-z]{2})*$/', str_replace(' ', '', (string) $value))) ? '' : 'must be two-letter country codes separated by commas';
    }
    if ($key === 'transit_domain') {
        return ((string) $value === '' || preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))+$/', (string) $value)) ? '' : 'must be a domain name';
    }
    if ($key === 'fallback_url') {
        return ((string) $value === '' || preg_match('#^https?://#i', (string) $value)) ? '' : 'must be an http or https address';
    }
    return '';
}

/** Cross-setting rules for one imported rule (a lower bound above its upper bound, a delay range upside down). */
function devdredi_import_rule_problem($rid, $writes)
{
    $v = function ($k, $d = 0) use ($rid, $writes) { return isset($writes['rule__' . $rid . '__' . $k]) ? $writes['rule__' . $rid . '__' . $k] : $d; };
    if ((float) $v('daily_limit_max') > 0 && (float) $v('daily_limit_min') > (float) $v('daily_limit_max')) { return 'daily_limit_min is above daily_limit_max'; }
    foreach (array('same_tab_delay', 'new_tab_delay', 'after_click', 'same_tab_after_click') as $pair) {
        if ((float) $v($pair . '_min') > (float) $v($pair . '_max')) { return $pair . '_min is above ' . $pair . '_max'; }
    }
    return '';
}

/**
 * Clean one imported setting value against the canonical default for that key. The default's
 * TYPE decides the treatment, so a setting added to devdredi_rule_editable_defaults() later is
 * covered automatically. Returns null when the value cannot be trusted (caller skips it).
 */
function devdredi_sanitize_imported_setting($key, $raw, $default)
{
    // Array settings (run_weekdays, specific_times) round-trip through the table as a
    // serialized array. Accept ONLY a serialized array, and never instantiate a class from it.
    if (is_array($default)) {
        if (!is_string($raw)) { return null; }
        $arr = @unserialize($raw, array('allowed_classes' => false));
        return is_array($arr) ? devdredi_sanitize_scalar_tree($arr) : null;
    }
    if (in_array($key, array('never_ips_enabled', 'never_uas_enabled', 'never_roles_enabled'), true)) { return ((int) $raw === 1) ? 1 : 0; } // a switch is 0 or 1, nothing else
    if (is_int($default))   { return (int) $raw; }
    if (is_float($default)) { return (float) $raw; }

    $raw = (string) $raw;
    if ($key === 'fallback_url') {
        return esc_url_raw($raw, array('http', 'https'));
    }
    if ($key === 'selected_links_meta') {
        // Per-item metadata travels as a JSON blob: decode, clean every scalar, re-encode.
        $meta = json_decode($raw, true);
        return is_array($meta) ? (string) wp_json_encode(devdredi_sanitize_scalar_tree($meta)) : '';
    }
    if ($key === 'never_ips')   { return devdredi_never_clean_ips($raw); }
    if ($key === 'never_uas')   { return devdredi_never_clean_uas($raw); }
    if ($key === 'never_roles') { return devdredi_never_clean_roles($raw); }
    // Multi-line lists must keep their newlines; every other setting is a single-line value.
    $multiline = array('links_list', 'custom_links_list', 'selected_links_list', 'page_links_contains', 'referrer_list', 'old_entries');
    return in_array($key, $multiline, true) ? devdredi_clean_text($raw) : sanitize_text_field($raw);
}

/** Recursively clean an imported array down to sanitized scalars. Anything else is dropped. */
function devdredi_sanitize_scalar_tree($value, $depth = 0)
{
    if (is_array($value)) {
        if ($depth > 4) { return array(); } // imported settings are shallow; stop runaway nesting
        $out = array();
        foreach ($value as $k => $v) {
            $clean = devdredi_sanitize_scalar_tree($v, $depth + 1);
            if ($clean === null) { continue; }
            $out[is_int($k) ? $k : sanitize_key($k)] = $clean;
        }
        return $out;
    }
    if (is_bool($value) || is_int($value) || is_float($value)) { return $value; }
    if (is_string($value)) { return sanitize_text_field($value); }
    return null; // objects, resources and null are never stored
}


function devdredi_enqueue_assets($hook)
{
    if (strpos($hook, 'devdome-redirect-manager') === false) {
        return;
    }
    $css_path = DEVDREDI_DIR . 'assets/devdome-tools-tw.css';
    $ver = file_exists($css_path) ? filemtime($css_path) : DEVDREDI_VERSION;
    wp_enqueue_style('devdredi-tools-ui', DEVDREDI_URL . 'assets/devdome-tools-tw.css', array(), $ver);
    wp_add_inline_style('devdredi-tools-ui', '.dd-save-btn:hover{background:#4338ca !important;}'
        . ' .dd-app .dd-list-wrap{overflow-x:auto;border-radius:12px;} .dd-app .dd-list{width:100%;min-width:560px;border-collapse:separate;border-spacing:0;}'
        . ' .dd-app .dd-list thead th{background:#f9fafb;padding:8px 12px;text-align:left;font-size:12px;line-height:16px;font-weight:500;color:#374151;letter-spacing:.05em;white-space:nowrap;border-bottom:1px solid #e5e7eb;border-right:1px solid #e5e7eb;}'
        . ' .dd-app .dd-list tbody td{padding:10px 12px;font-size:13px;line-height:18px;color:#374151;vertical-align:middle;border-bottom:1px solid #e5e7eb;border-right:1px solid #e5e7eb;}'
        . ' .dd-app .dd-list th:last-child,.dd-app .dd-list td:last-child{border-right:0;} .dd-app .dd-list tbody tr:last-child td{border-bottom:0;} .dd-app .dd-list tbody tr:hover td{background:#f8fbff;}'); // was a literal <style> in the footer (zip audit 2026-10-19)

    $admin_css = DEVDREDI_DIR . 'assets/admin.css';
    wp_enqueue_style(
        'devdredi-admin',
        DEVDREDI_URL . 'assets/admin.css',
        array('devdredi-tools-ui'),
        file_exists($admin_css) ? filemtime($admin_css) : DEVDREDI_VERSION
    );

    // Handle that carries the settings screen's JavaScript. It has no file of its own: the
    // page builds its script from the rule being edited, so every piece is attached with
    // wp_add_inline_script() (see devdredi_admin_inline_js) instead of being written into
    // the markup as a <script> block. Registered for the footer so the DOM exists first.
    wp_register_script('devdredi-admin', false, array(), DEVDREDI_VERSION, true);
    wp_enqueue_script('devdredi-admin');
}
add_action('admin_enqueue_scripts', 'devdredi_enqueue_assets');

/**
 * Attach a piece of the settings screen's JavaScript to the enqueued admin handle.
 * Call sites buffer their JS (ob_start / ob_get_clean) so the surrounding PHP that builds
 * it is untouched; the pieces print together, in order, in the admin footer.
 */
function devdredi_admin_inline_js($js)
{
    $js = trim((string) $js);
    if ($js === '') {
        return;
    }
    // Registered here as well as in devdredi_enqueue_assets(): wp_add_inline_script() silently
    // drops the script if the handle is unknown, and losing the settings screen's JavaScript
    // that way would be invisible. This makes the attach self-sufficient.
    if (!wp_script_is('devdredi-admin', 'registered')) {
        wp_register_script('devdredi-admin', false, array(), DEVDREDI_VERSION, true);
    }
    wp_enqueue_script('devdredi-admin');
    wp_add_inline_script('devdredi-admin', $js);
}

/**
 * Buffer the JavaScript printed by $print and attach it to the admin handle.
 * ob_start() and ob_get_clean() are paired inside this one function scope, in a
 * try/finally, so the buffer is always closed here and can never be left open.
 */
function devdredi_admin_js_capture($print)
{
    ob_start();
    try {
        $print();
    } finally {
        devdredi_admin_inline_js(ob_get_clean());
    }
}
add_action('admin_init', 'devdredi_handle_rule_actions');

/** Remove one automatic redirect (1.5.10): nonce-checked GET from the list, then back to the page (PRG). */
function devdredi_handle_auto_remove()
{
    if (!isset($_GET['rm_auto_remove'], $_GET['page']) || $_GET['page'] !== 'devdome-redirect-manager' || !current_user_can('manage_options')) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked right below
        return;
    }
    check_admin_referer('devdredi_auto_remove', '_rman');
    $path = devdredi_auto_norm_path(rawurldecode(sanitize_text_field(wp_unslash($_GET['rm_auto_remove']))));
    $map  = devdredi_auto_map();
    if (isset($map[$path])) {
        unset($map[$path]);
        update_option('devdredi_auto_redirects', $map, false);
    }
    wp_safe_redirect(admin_url('admin.php?page=devdome-redirect-manager'));
    exit;
}
add_action('admin_init', 'devdredi_handle_auto_remove');
function devdredi_handle_rule_actions()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    if (!isset($_GET['page']) || $_GET['page'] !== 'devdome-redirect-manager') {
        return;
    }

    $rules = devdredi_get_rules();
    $ids = array_map(function ($r) { return $r['id']; }, $rules);
    if (devdredi_rules_index_unreadable()) {
        if (wp_doing_ajax()) { wp_send_json_error('the rule list could not be read (database error); nothing was changed'); }
        wp_die(esc_html__('The rule list could not be read (database error); nothing was changed.', 'devdome-redirect-manager'));
    }

    // Every branch below writes to the settings table, so the nonce is required up front.
    $nonce_ok = isset($_GET['_rmn'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_rmn'])), 'devdredi_rule_action');

    // Switch which rule is being edited. It only moves a pointer, but it IS a write, so it
    // is nonce-checked like the rest (the no-JS fallback for the rule switcher).
    if (isset($_GET['rule'])) {
        if (!$nonce_ok) {
            return;
        }
        $rid = sanitize_text_field(wp_unslash($_GET['rule']));
        if (in_array($rid, $ids, true)) {
            if (devdredi_raw_update_setting('active_rule', $rid) === false) {
                wp_die(esc_html__('The active rule could not be switched (database error); nothing was changed.', 'devdome-redirect-manager'));
            }
        }
    }

    if (!isset($_GET['rm_rule_action'])) {
        return;
    }
    if (!$nonce_ok) {
        return;
    }
    $action = sanitize_text_field(wp_unslash($_GET['rm_rule_action']));
    $target = isset($_GET['rm_rule_id']) ? sanitize_text_field(wp_unslash($_GET['rm_rule_id'])) : '';
    devdredi_db_guard_begin(); // DESIGN.md 24: the redirect below means done only when no query failed
    if (!devdredi_rules_lock(true)) {
        wp_die(esc_html__('Another change of the rules is running. Nothing was changed; try again.', 'devdome-redirect-manager'));
    }
    $rules = devdredi_get_rules(); // again, now alone: the list read above may be older than the change that just ended
    $ids = array_map(function ($r) { return $r['id']; }, $rules);
    if (devdredi_rules_index_unreadable()) {
        wp_die(esc_html__('The rule list could not be read (database error); nothing was changed.', 'devdome-redirect-manager'));
    }

    if ($action === 'add') {
        $newid = devdredi_new_rule_id($ids);
        $rules_before = $rules;
        $rules[] = array('id' => $newid, 'nickname' => '', 'priority' => count($rules) + 1);
        if (!devdredi_save_rules($rules)) {
            wp_die(esc_html__('The new rule could not be saved (database error); nothing was added.', 'devdome-redirect-manager'));
        }
        if (devdredi_raw_update_setting('active_rule', $newid) === false) {
            devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure
            wp_die(devdredi_save_rules($rules_before) ? esc_html__('The new rule could not be saved (database error); nothing was added.', 'devdome-redirect-manager') : esc_html__('The new rule was listed but could not be made active AND could not be removed again (database error); check the rule list.', 'devdome-redirect-manager'));
        }
        } elseif ($action === 'duplicate' && in_array($target, $ids, true)) {
        $newid = devdredi_new_rule_id($ids);
        $nick = 'Rule ' . (count($rules) + 1);
        foreach ($rules as $r) {
            if ($r['id'] === $target) {
                $nick = (!empty($r['nickname']) ? $r['nickname'] : 'Rule') . ' copy';
            }
        }
        $rules[] = array('id' => $newid, 'nickname' => $nick, 'priority' => count($rules) + 1);
        // Every write checked: a half-copied rule is removed again, never listed.
        if (!devdredi_copy_rule_stopped($target, $newid) || !devdredi_save_rules($rules)) {
            devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure
            $undone = devdredi_delete_rule_settings($newid);
            $undone = devdredi_save_rules(array_values(array_filter($rules, function ($r) use ($newid) { return $r['id'] !== $newid; }))) && $undone;
            wp_die($undone ? esc_html__('The copy could not be written completely (database error); nothing was created.', 'devdome-redirect-manager') : esc_html__('The copy could not be written completely AND could not be removed again (database error); check the rule list.', 'devdome-redirect-manager'));
        }
        if (devdredi_raw_update_setting('active_rule', $newid) === false) {
            wp_die(esc_html__('The copy was created but could not be made active (database error); open the rule list again.', 'devdome-redirect-manager'));
        }
    } elseif ($action === 'delete' && in_array($target, $ids, true) && count($rules) > 1) {
        $before = $rules;
        $rules = array_values(array_filter($rules, function ($r) use ($target) { return $r['id'] !== $target; }));
        foreach ($rules as $i => &$r) {
            $r['priority'] = $i + 1;
        }
        unset($r);
        // Index first, rows second; a failure at either step leaves the rule whole and listed.
        if (!devdredi_save_rules($rules)) {
            wp_die(esc_html__('The rule list could not be written (database error); nothing was deleted.', 'devdome-redirect-manager'));
        }
        if (!devdredi_delete_rule_settings($target)) {
            devdredi_db_guard_rebase(); // the undo of the failed step is not refused by that failure
            wp_die(devdredi_save_rules($before) ? esc_html__('The rule settings could not be deleted (database error); the rule was kept.', 'devdome-redirect-manager') : esc_html__('The rule settings could not be deleted AND the rule list could not be put back (database error); reload and check the rule list.', 'devdome-redirect-manager'));
        }
        if (devdredi_raw_get_setting('active_rule', '') === $target) {
            if (devdredi_raw_update_setting('active_rule', $rules[0]['id']) === false) {
                wp_die(esc_html__('The rule was deleted, but the active-rule pointer could not be moved (database error); open the rule list again.', 'devdome-redirect-manager'));
            }
        }
    } elseif ($action === 'resetstats' && in_array($target, $ids, true)) {
        $prev = isset($GLOBALS['devdredi_rule']) ? $GLOBALS['devdredi_rule'] : null;
        $GLOBALS['devdredi_rule'] = $target;
        $reset_ok = devdredi_reset_stats();
        $GLOBALS['devdredi_rule'] = $prev;
        if ($reset_ok === false) {
            wp_die(esc_html__('Not every counter could be cleared (database error); the statistics were not reset.', 'devdome-redirect-manager'));
        }
    }

    if (devdredi_db_guard_failed()) {
        wp_die(esc_html(devdredi_db_guard_message())); // DESIGN.md 24: a query failed and no step above reported it
    }
    devdredi_db_guard_end();
    // Clean URL so the action doesn't re-run on refresh.
    wp_safe_redirect(admin_url('admin.php?page=devdome-redirect-manager'));
    exit;
}

/** The rule index must be readable before the save block writes anything: settings are scoped to the active rule id. */
function devdredi_admin_index_readable()
{
    if (!empty($GLOBALS['devdredi_write_failed'])) {
        echo '<div class="error"><p>' . esc_html__('The active rule could not be switched (database error); nothing was saved. Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
        return false;
    }
    $rules = devdredi_get_rules();
    if (devdredi_rules_index_unreadable()) {
        $GLOBALS['devdredi_read_failed'] = true;
        echo '<div class="error"><p>' . esc_html__('The rule list could not be read (database error); nothing was saved. Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
        return false;
    }
    return $rules; // the verified index: the save block writes THIS, never a second read
}

function devdredi_settings_page()
{
    devdredi_db_guard_begin(); // DESIGN.md 24: a page built over a failed query says so (banner printed at the end, lifted to the top)
    devdredi_check_status_and_schedule();

    // Every button posts the rule it was pressed for. That rule is checked and then pinned for the whole request: the
    // shared "rule being edited" pointer can move at any time (another tab), and a deleted rule must not turn into another one.
    $rm_wants = false;
    foreach (array('devdredi_save', 'devdredi_run', 'devdredi_stop', 'devdredi_reset_stats', 'devdredi_return') as $rm_button) {
        $rm_wants = $rm_wants || !empty($_POST[$rm_button]);
    }
    $rm_refuse = '';
    $rm_posted = isset($_SERVER['REQUEST_METHOD']) && 'POST' === $_SERVER['REQUEST_METHOD'];
    if (empty($_POST) && $rm_posted) {
        $rm_refuse = __('Nothing was saved: the server received an empty form. It is larger than the server accepts (post_max_size); ask your host to raise the limit.', 'devdome-redirect-manager');
    } elseif ($rm_wants) {
        check_admin_referer('devdredi_save_settings', 'devdredi_nonce');
        $edit_id = isset($_POST['rm_editing_rule']) ? sanitize_text_field(wp_unslash($_POST['rm_editing_rule'])) : '';
        if (!devdredi_rules_lock(true)) {
            $rm_refuse = __('Nothing was changed: another change of the rules is running. Go back and try again.', 'devdome-redirect-manager');
        } else {
            $rm_rules_now = devdredi_get_rules();
            $valid_ids = array_map(function ($r) { return $r['id']; }, $rm_rules_now);
            if (devdredi_rules_index_unreadable()) {
                $rm_refuse = __('The rule list could not be read (database error); nothing was changed. Reload and try again.', 'devdome-redirect-manager');
            } elseif (!in_array($edit_id, $valid_ids, true)) {
                $rm_refuse = __('Nothing was changed: the rule you were editing does not exist any more. It was deleted after you opened this page. To copy what you typed, go back in your browser.', 'devdome-redirect-manager');
            } else {
                $GLOBALS['devdredi_rule'] = $edit_id;
                if (devdredi_raw_update_setting('active_rule', $edit_id) === false) {
                    $GLOBALS['devdredi_write_failed'] = true; // the save block refuses
                    $GLOBALS['devdredi_switch_failed'] = true; // Stop and Reset refuse as well
                }
            }
        }
    } elseif ($rm_posted && isset($_GET['rm_form']) && empty($_POST['devdredi_purge_cache'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- our form without its button: nothing is done, the screen says so
        $rm_refuse = __('Nothing was saved: the server received only a part of this form. Reload the page and try again. If it keeps happening, a security plugin or a server limit (max_input_vars) cuts the request: ask your host.', 'devdome-redirect-manager');
    }
    if ($rm_refuse === '' && (!empty($_POST['devdredi_save']) || !empty($_POST['devdredi_run']))) {
        // Only a COMPLETE form is saved: a cut-off one looks like emptied lists and switched-off options.
        if (!devdredi_form_is_whole()) {
            $rm_refuse = __('Nothing was saved: the server received only a part of this form. Reload the page and try again. If it keeps happening, a security plugin or a server limit (max_input_vars) cuts the request: ask your host.', 'devdome-redirect-manager');
        } elseif (empty($GLOBALS['devdredi_switch_failed'])) {
            $rm_mark = devdredi_rule_editable_settings($edit_id);
            $GLOBALS['devdredi_rule'] = $edit_id;
            if (!isset($_POST['rm_rule_mark']) || !hash_equals($rm_mark['_mark'], sanitize_text_field(wp_unslash($_POST['rm_rule_mark'])))
                // the order is sent only after a drag, and then it was dragged from the order the page showed
                || (devdredi_posted('rule_order') !== '' && devdredi_posted('rm_order_was') !== devdredi_order_text($rm_rules_now))) {
                $rm_refuse = 'stale';
            }
        }
    }
    if ($rm_refuse === 'stale') {
        devdredi_print_stale_notice($rm_mark['_mark'], devdredi_order_text($rm_rules_now));
    } elseif ($rm_refuse !== '') {
        echo '<div class="error inline" id="dd-save-refused"><p>' . esc_html($rm_refuse) . '</p></div>';
    }
    if ($rm_refuse !== '') {
        $rm_wants = false;
    }

    $Post = false;
    
    // A purge-only POST (devdredi_purge_cache) never enters the save block: with the form fields absent it would reset the rule.
    if ($rm_wants && (isset($_POST['devdredi_save']) || isset($_POST['devdredi_run']))) {
        
        if (isset($_POST['devdredi_nonce'])) {
            $nonce_check = check_admin_referer('devdredi_save_settings', 'devdredi_nonce');
            if (!$nonce_check) {
                echo '<div class="error"><p><strong>Security Error:</strong> Invalid request. Please try again.</p></div>';
                $Post = false;
            } else {
                $Post = true;
            }
        } else {
            echo '<div class="error"><p><strong>Security Error:</strong> Missing security token. Please try again.</p></div>';
            $Post = false;
        }
    }


    if ($Post && !empty($GLOBALS['devdredi_switch_failed'])) {
        // The rule to edit could not be selected: scoped writes would land on the stale rule (1.5.7, Codex 1.5.4 r1).
        $GLOBALS['devdredi_write_failed'] = true;
        echo '<div class="error"><p>' . esc_html__('The rule to edit could not be selected (database write failed); nothing was saved. Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
        $Post = false;
    }
    if ($Post && ($rm_rules_verified = devdredi_admin_index_readable()) !== false) {

        // Rule metadata: nickname of the active rule + drag order (priorities).
        $rm_rules_save = $rm_rules_verified;
        unset($GLOBALS['devdredi_read_failed']);
        $rm_active_save = $edit_id;
        $rm_old_lists = devdredi_old_entry_lists($rm_active_save);
        if (!empty($GLOBALS['devdredi_read_failed'])) {
            $GLOBALS['devdredi_write_failed'] = true;
            echo '<div class="error"><p>' . esc_html__('The rule could not be read (database error); nothing was saved. Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
        } else {
        // Atomic save: everything below is collected and published in one go, so visitors never meet a half-changed running rule.
        devdredi_buffer_begin();
        if (isset($_POST['rule_nickname'])) {
            $nick_typed = isset($_POST['dd_nick_input']) ? devdredi_posted('dd_nick_input') : devdredi_posted('rule_nickname'); // the visible field, also without the page's script
            $nick = trim(devdredi_clean_line($nick_typed));
            foreach ($rm_rules_save as &$r) {
                if ($r['id'] === $rm_active_save) { $r['nickname'] = $nick; }
            }
            unset($r);
        }
        if (!empty($_POST['rule_order'])) {
            $rule_order_raw = sanitize_text_field(wp_unslash($_POST['rule_order']));
            $order = array_filter(array_map('trim', explode(',', $rule_order_raw)));
            if (!empty($order)) {
                $by_id = array();
                foreach ($rm_rules_save as $r) { $by_id[$r['id']] = $r; }
                $reordered = array();
                foreach ($order as $oid) {
                    if (isset($by_id[$oid])) { $reordered[] = $by_id[$oid]; unset($by_id[$oid]); }
                }
                foreach ($by_id as $r) { $reordered[] = $r; }
                foreach ($reordered as $i => &$r) { $r['priority'] = $i + 1; }
                unset($r);
                $rm_rules_save = $reordered;
            }
        }
        do { // one pass: a failed index write leaves this block before any scoped setting is written
        if (!devdredi_save_rules($rm_rules_save)) {
            $GLOBALS['devdredi_write_failed'] = true; // the notice below reports it; Run stays blocked
            break;
        }

        $adjusted = array(); // what is stored differently from what was typed: said next to "Settings saved!", never silent
        $old_run_mode = devdredi_get_setting('run_mode', 'unlimited');
        $run_mode = isset($_POST['run_mode']) ? sanitize_text_field(wp_unslash($_POST['run_mode'])) : 'unlimited';
        if (!in_array($run_mode, array('unlimited', 'set_time'), true)) {
            $run_mode = 'unlimited';
        }
        devdredi_update_setting('run_mode', $run_mode);

        $schedule_timezone = isset($_POST['schedule_timezone']) ? sanitize_text_field(wp_unslash($_POST['schedule_timezone'])) : '';
        if ($schedule_timezone !== '' && !in_array($schedule_timezone, timezone_identifiers_list(), true)) {
            $schedule_timezone = '';
        }
        devdredi_update_setting('schedule_timezone', $schedule_timezone);

        // Campaign date range (optional). Keep only valid YYYY-MM-DD, else blank.
        foreach (array('schedule_start_date', 'schedule_end_date') as $dk) {
            $dv = isset($_POST[$dk]) ? sanitize_text_field(wp_unslash($_POST[$dk])) : '';
            if ($dv !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dv, $ymd) || !checkdate((int) $ymd[2], (int) $ymd[3], (int) $ymd[1]))) { $dv = ''; }
            devdredi_update_setting($dk, $dv);
        }

        $plugin_state = devdredi_get_setting('plugin_state', 'stopped');
        $start_time = (int) devdredi_get_setting('start_time', 0);
        if ($plugin_state === 'running' && $start_time === 0) {
            devdredi_update_setting('start_time', current_time('timestamp'));
        }


        $geo_filter_enabled = isset($_POST['geo_filter_enabled']) ? 1 : 0;
        devdredi_update_setting('geo_filter_enabled', $geo_filter_enabled);

        $geo_filter_mode = (isset($_POST['geo_filter_mode']) && $_POST['geo_filter_mode'] === 'blacklist') ? 'blacklist' : 'whitelist';
        devdredi_update_setting('geo_filter_mode', $geo_filter_mode);

        $geo_filter_whitelist = isset($_POST['geo_filter_whitelist']) ? sanitize_text_field(wp_unslash($_POST['geo_filter_whitelist'])) : '';
        devdredi_update_setting('geo_filter_whitelist', $geo_filter_whitelist);
        $geo_filter_blacklist = isset($_POST['geo_filter_blacklist']) ? sanitize_text_field(wp_unslash($_POST['geo_filter_blacklist'])) : '';
        devdredi_update_setting('geo_filter_blacklist', $geo_filter_blacklist);

        $trust_proxy = isset($_POST['trust_proxy']) ? 1 : 0;
        devdredi_update_setting('trust_proxy', $trust_proxy);

        $links_mode = isset($_POST['links_mode']) ? sanitize_text_field(wp_unslash($_POST['links_mode'])) : 'sequential';
        if (!in_array($links_mode, ['sequential', 'random', 'descending', 'skip_domain'], true)) {
            $links_mode = 'sequential';
        }
        devdredi_update_setting('links_mode', $links_mode);

        $links_repeat = isset($_POST['links_repeat']) ? 1 : 0;
        devdredi_update_setting('links_repeat', $links_repeat);

        $descending_spread = isset($_POST['descending_spread']) ? floatval($_POST['descending_spread']) : 0.5;
        if ($descending_spread < 0) { $descending_spread = 0.0; }
        if ($descending_spread > 1) { $descending_spread = 1.0; }
        devdredi_update_setting('descending_spread', $descending_spread);

        $descending_seed = isset($_POST['descending_seed']) ? intval($_POST['descending_seed']) : 0;
        devdredi_update_setting('descending_seed', $descending_seed);

        $what_to_redirect = isset($_POST['what_to_redirect']) ? sanitize_text_field(wp_unslash($_POST['what_to_redirect'])) : 'entire_website';
        if (!in_array($what_to_redirect, array('entire_website', 'selected_existing', 'custom_urls', 'referrer', 'all_404'), true)) {
            $what_to_redirect = 'entire_website';
        }
        devdredi_update_setting('what_to_redirect', $what_to_redirect);

        // Referring websites (1.5.0): one entry per line, cleaned to a host or a word (engine devdredi_referrer_list).
        $referrer_lines = devdredi_posted_lines('referrer_list', 'dd_ref_input');
        $referrer_ok = function ($line) { // the same cleaning as devdredi_referrer_list(); a line that would lose a letter in it is no address
            $e = preg_replace(array('#^[a-z][a-z0-9+.-]*://#', '#[/?\#].*$#', '#^www\.#'), '', strtolower(trim($line)));
            return trim($e, '.') !== '' && !preg_match('/[^a-z0-9._\-]/', $e);
        };
        devdredi_update_setting('referrer_list', implode("\n", devdredi_referrer_list(implode("\n", array_filter($referrer_lines, $referrer_ok)))));
        // "Only on selected pages": the picked URLs are the URLs To Redirect picker's list (selected_links_list).
        devdredi_update_setting('referrer_only_selected', isset($_POST['referrer_only_selected']) ? 1 : 0);
        devdredi_update_setting('referrer_utm_scan', isset($_POST['referrer_utm_scan']) ? 1 : 0);
        devdredi_update_setting('outside_only', isset($_POST['outside_only']) ? 1 : 0);

        $redirect_type = isset($_POST['redirect_type']) ? sanitize_text_field(wp_unslash($_POST['redirect_type'])) : 'js';
        if (!in_array($redirect_type, array('301', '302', '307', '308', '410', 'js', 'meta'), true)) {
            $redirect_type = 'js';
        }
        devdredi_update_setting('redirect_type', $redirect_type);

        if (isset($_POST['custom_domains_list'])) {
            $cd_list_raw = trim(sanitize_textarea_field(wp_unslash($_POST['custom_domains_list'])));
            devdredi_set_custom_domains($cd_list_raw);
        } else {
        }
        $links_typed = devdredi_posted_lines('links_list', 'dd_prov_input');
        $links_array = array_values(array_unique(array_filter($links_typed, function ($line) { return devdredi_is_destination($line) && devdredi_clean_line($line) === $line; })));
        $links_list = implode("\n", $links_array);
        devdredi_update_setting('links_list', $links_list);

        $selected_list_raw = trim(devdredi_clean_text(devdredi_posted('selected_links_list')));
        $selected_array = array_filter(array_map('trim', explode("\n", $selected_list_raw)));
        $selected_links_list = implode("\n", $selected_array);
        devdredi_update_setting('selected_links_list', $selected_links_list);
        // The categories and archives behind the picks, so the engine also redirects the posts and products in them.
        devdredi_update_setting('selected_links_groups', wp_json_encode(devdredi_resolve_selected_groups($selected_array)));

        // JSON blob from the picker. json_decode does NOT sanitize, so nothing from it is stored
        // directly: only the three known fields are kept, each cleaned for its own context below.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw JSON container; every field it yields is sanitized below before storage.
        $meta_raw = isset($_POST['selected_links_meta']) ? wp_unslash($_POST['selected_links_meta']) : '';
        $meta_decoded = (is_string($meta_raw) && strlen($meta_raw) <= 512000) ? json_decode($meta_raw, true) : null;
        $meta_clean = array();
        if (is_array($meta_decoded)) {
            foreach ($meta_decoded as $row) {
                if (!is_array($row)) { continue; }
                $meta_clean[] = array(
                    'label' => isset($row['label']) ? sanitize_text_field($row['label']) : '',
                    'url'   => isset($row['url']) ? esc_url_raw($row['url']) : '',
                    'type'  => isset($row['type']) ? sanitize_key($row['type']) : '',
                );
            }
        }
        devdredi_update_setting('selected_links_meta', wp_json_encode($meta_clean));

        $custom_typed = devdredi_posted_lines('custom_links_list', 'dd_custom_input');
        $custom_bad = 0;
        $custom_stored = array_map('trim', explode("\n", (string) devdredi_get_setting('custom_links_list', ''))); // with its host, as a CSV import stored it: a save of something else never widens the rule
        // Pattern items (1.5.10: ^regex, * wildcard) are kept as typed when they compile; a plain line is normalised as before.
        $custom_array = array();
        $GLOBALS['devdredi_bad_patterns'] = 0;
        foreach ($custom_typed as $custom_line) {
            if (in_array($custom_line, $custom_stored, true)) {
                $custom_array[] = $custom_line;
                continue;
            }
            if (devdredi_pattern_kind($custom_line) !== 'plain') {
                if (devdredi_pattern_valid($custom_line) && !preg_match('/\s/', $custom_line) && devdredi_clean_line($custom_line) === $custom_line) {
                    $custom_array[] = $custom_line;
                } else {
                    $GLOBALS['devdredi_bad_patterns']++;
                }
                continue;
            }
            $custom_norm = devdredi_normalize_path($custom_line);
            if ($custom_norm !== '' && devdredi_clean_line($custom_norm) === $custom_norm) {
                $custom_array[] = $custom_norm;
            } else {
                $custom_bad++;
            }
        }
        $custom_links_list = implode("\n", array_unique($custom_array));
        devdredi_update_setting('custom_links_list', $custom_links_list);

        // What is typed wins over what was stored; when it is not valid the stored one stays.
        $transit_clean = function ($typed) {
            $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', strtolower($typed));
            $host = preg_replace('#^www\.#i', '', $host);
            $host = preg_replace('~[/?\#].*$~', '', $host);
            // The site's own domain as the transit domain sends every visitor back to the same address, without end.
            return preg_match('/^([a-z0-9](-?[a-z0-9])*\.)+[a-z]{2,}$/', $host) && $host !== preg_replace('#^www\.#i', '', strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) ? $host : '';
        };
        $transit_typed = trim(devdredi_posted('dd_transit_input')) !== '' ? trim(devdredi_posted('dd_transit_input')) : trim(devdredi_posted('transit_domain'));
        $transit_ok = $transit_clean($transit_typed);
        $transit_domain = $transit_ok !== '' ? $transit_ok : $transit_clean(trim(devdredi_posted('transit_domain')));
        devdredi_update_setting('transit_domain', $transit_domain);

        $redirect_source = isset($_POST['redirect_source']) ? sanitize_text_field(wp_unslash($_POST['redirect_source'])) : 'provided';
        if (!in_array($redirect_source, array('provided', 'found', 'transit'), true)) { $redirect_source = 'provided'; }
        devdredi_update_setting('redirect_source', $redirect_source);
        // "part of a link|2": the part, and which matching link on the page. A part with a space or a | cannot be stored.
        $found_list = array();
        $found_bad = 0;
        foreach (devdredi_posted_lines('page_links_contains', 'dd_plc_input') as $line) {
            if (!preg_match('/^([^\s|]+)(?:\|(-?[\d.]*))?$/', $line, $bits) || devdredi_clean_line($line) !== $line) {
                $found_bad++;
                continue;
            }
            $nth = isset($bits[2]) ? (int) $bits[2] : 1;
            if ($nth < 1 || (isset($bits[2]) && (string) $nth !== $bits[2])) {
                $adjusted[] = sprintf('Find Links/Buttons Containing, %1$s: "%2$s" is not a link number, saved as %3$d.', $bits[1], isset($bits[2]) ? $bits[2] : '', max(1, $nth));
            }
            if (!isset($found_list[$bits[1]])) {
                $found_list[$bits[1]] = $bits[1] . '|' . max(1, $nth);
            }
        }
        devdredi_update_setting('page_links_contains', implode("\n", $found_list));



        $open_mode = (isset($_POST['open_mode']) && $_POST['open_mode'] === 'new_tab') ? 'new_tab' : 'same_tab';

        // Only JS redirects can open a new tab; every server/meta method (301/302/307/308/meta) is
        // forced to same-tab by the engine. Store that here too (was only 301/302) so the saved
        // value matches reality instead of leaving a "New Tab" that silently reverts on the next load.
        if ($redirect_type !== 'js') {
            $open_mode = 'same_tab';
        }

        devdredi_update_setting('open_mode', $open_mode);

        $same_tab_delay_min = isset($_POST['same_tab_delay_min']) ? max(0, floatval($_POST['same_tab_delay_min'])) : 0;
        $same_tab_delay_max = isset($_POST['same_tab_delay_max']) ? max(0, floatval($_POST['same_tab_delay_max'])) : 0;
        // "Instant" counts, whatever the hidden fields still hold: the screen keeps them, so switching back loses nothing.
        $same_tab_instant = isset($_POST['same_tab_delay_mode']) && 'instant' === $_POST['same_tab_delay_mode'];
        $kept = array( // see devdredi_shown_numbers()
            'same_tab_delay_min' => $same_tab_delay_min, 'same_tab_delay_max' => $same_tab_delay_max, 'same_tab_require_click' => isset($_POST['same_tab_require_click']) ? 1 : 0,
            'open_mode' => ($redirect_type === 'js' ? $open_mode : devdredi_posted('open_mode_kept')) === 'new_tab' ? 'new_tab' : 'same_tab',
        );
        if ($same_tab_instant) { $same_tab_delay_min = 0; $same_tab_delay_max = 0; }
        devdredi_update_setting('same_tab_delay_min', $same_tab_delay_min);
        devdredi_update_setting('same_tab_delay_max', $same_tab_delay_max);

        $new_tab_delay_min = isset($_POST['new_tab_delay_min']) ? max(0, floatval($_POST['new_tab_delay_min'])) : 0;
        $new_tab_delay_max = isset($_POST['new_tab_delay_max']) ? max(0, floatval($_POST['new_tab_delay_max'])) : 0;
        $new_tab_instant = isset($_POST['new_tab_delay_mode']) && 'instant' === $_POST['new_tab_delay_mode'];
        $kept += array('new_tab_delay_min' => $new_tab_delay_min, 'new_tab_delay_max' => $new_tab_delay_max);
        if ($new_tab_instant) { $new_tab_delay_min = 0; $new_tab_delay_max = 0; }
        devdredi_update_setting('new_tab_delay_min', $new_tab_delay_min);
        devdredi_update_setting('new_tab_delay_max', $new_tab_delay_max);

        // After Click Delay (new tab): optional, random range, each value capped at 4s
        // (longer delays get blocked by the browser pop-up blocker).
        $after_click_enabled = isset($_POST['after_click_enabled']) ? 1 : 0;
        $after_click_min = isset($_POST['after_click_min']) ? max(0, floatval($_POST['after_click_min'])) : 0;
        $after_click_max = isset($_POST['after_click_max']) ? max(0, floatval($_POST['after_click_max'])) : 0;
        $after_click_min = max(0, min(4, $after_click_min));
        $after_click_max = max(0, min(4, $after_click_max));
        if ($after_click_max < $after_click_min) $after_click_max = $after_click_min;
        devdredi_update_setting('after_click_enabled', $after_click_enabled);
        devdredi_update_setting('after_click_min', $after_click_min);
        devdredi_update_setting('after_click_max', $after_click_max);


        
        $same_tab_require_click = isset($_POST['same_tab_require_click']) && !$same_tab_instant ? 1 : 0;
        devdredi_update_setting('same_tab_require_click', $same_tab_require_click);

        // After Click Delay (same tab): optional, random range, each value capped at 4s
        // (kept consistent with the new-tab cap).
        $same_tab_after_click_enabled = isset($_POST['same_tab_after_click_enabled']) ? 1 : 0;
        $same_tab_after_click_min = isset($_POST['same_tab_after_click_min']) ? max(0, floatval($_POST['same_tab_after_click_min'])) : 0;
        $same_tab_after_click_max = isset($_POST['same_tab_after_click_max']) ? max(0, floatval($_POST['same_tab_after_click_max'])) : 0;
        $same_tab_after_click_min = max(0, min(4, $same_tab_after_click_min));
        $same_tab_after_click_max = max(0, min(4, $same_tab_after_click_max));
        if ($same_tab_after_click_max < $same_tab_after_click_min) $same_tab_after_click_max = $same_tab_after_click_min;
        devdredi_update_setting('same_tab_after_click_enabled', $same_tab_after_click_enabled);
        devdredi_update_setting('same_tab_after_click_min', $same_tab_after_click_min);
        devdredi_update_setting('same_tab_after_click_max', $same_tab_after_click_max);


        $old_runtime_minutes = (int) devdredi_get_setting('runtime_minutes', 0);
        $run_time_days = isset($_POST['run_time_days']) ? max(0, intval($_POST['run_time_days'])) : 0;
        $run_time_hours = isset($_POST['run_time_hours']) ? max(0, intval($_POST['run_time_hours'])) : 0;
        $run_time_minutes = isset($_POST['run_time_minutes']) ? max(0, intval($_POST['run_time_minutes'])) : 0;
        $total_minutes = ($run_time_days * 24 * 60) + ($run_time_hours * 60) + $run_time_minutes;
        devdredi_update_setting('runtime_minutes', $total_minutes);

        if ($total_minutes !== $old_runtime_minutes || $run_mode !== $old_run_mode) {
            devdredi_update_setting('start_time', current_time('timestamp'));
        }

        $weekdays = [];
        for ($i = 1; $i <= 7; $i++) {
            if (!empty($_POST['weekday_' . $i])) {
                $weekdays[] = $i;
            }
        }
        devdredi_update_setting('run_weekdays', maybe_serialize($weekdays));

        $specific_times = [];
        for ($i = 1; $i <= 3; $i++) {
            $enabled = !empty($_POST["specific_time_{$i}_enable"]);
            $start = isset($_POST["specific_time_{$i}_start"]) ? sanitize_text_field(wp_unslash($_POST["specific_time_{$i}_start"])) : '00:00';
            $end = isset($_POST["specific_time_{$i}_end"]) ? sanitize_text_field(wp_unslash($_POST["specific_time_{$i}_end"])) : '23:59';
            // An empty or half-typed time used to be stored empty and ran as 00:00 without a word.
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $start)) {
                $adjusted[] = sprintf('Interval %1$d start time: not a complete time, saved as %2$s.', $i, '00:00');
                $start = '00:00';
            }
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $end)) {
                $adjusted[] = sprintf('Interval %1$d end time: not a complete time, saved as %2$s.', $i, '23:59');
                $end = '23:59';
            }
            $specific_times[] = [
                'enable' => $enabled ? 1 : 0,
                'start' => $start,
                'end' => $end,
            ];
        }
        devdredi_update_setting('specific_times', maybe_serialize($specific_times));

        $run_once = isset($_POST['run_once']) ? sanitize_text_field(wp_unslash($_POST['run_once'])) : 'never';
        if (!in_array($run_once, array('never', 'ip', 'ip_ua'), true)) {
            $run_once = 'never';
        }

        $open_on_every = isset($_POST['open_on_every']) ? intval($_POST['open_on_every']) : 1;
        if ($open_on_every < 1) $open_on_every = 1;

        $revisit_delay_raw = isset($_POST['revisit_delay']) ? intval($_POST['revisit_delay']) : 0;
        if ($revisit_delay_raw < 0) $revisit_delay_raw = 0;
        $revisit_delay_unit = isset($_POST['revisit_delay_unit']) ? sanitize_text_field(wp_unslash($_POST['revisit_delay_unit'])) : 'minutes';
        if (!in_array($revisit_delay_unit, array('minutes', 'hours', 'days'), true)) {
            $revisit_delay_unit = 'minutes';
        }
        $revisit_unit_mult = ($revisit_delay_unit === 'days') ? 1440 : (($revisit_delay_unit === 'hours') ? 60 : 1);
        $revisit_delay = $revisit_delay_raw * $revisit_unit_mult; // stored in minutes for the engine

        $kept += array('open_on_every' => $open_on_every, 'revisit_delay' => $revisit_delay_raw, 'rf_matchby' => devdredi_posted('rf_matchby') === 'ip_ua' ? 'ip_ua' : 'ip');
        devdredi_update_setting('kept_numbers', $kept);

        // "Once" has no second time; its number is kept beside the setting.
        $rf_freq_typed = isset($_POST['rf_freq']) ? sanitize_key(wp_unslash($_POST['rf_freq'])) : '';
        if ($rf_freq_typed === 'once') {
            $revisit_delay = 0;
        } elseif ($rf_freq_typed === 'window' && $run_once !== 'never' && $revisit_delay === 0) {
            $adjusted[] = 'Delay Before Redirecting Again: without a delay of 1 or more each visitor is redirected once only, so it was saved that way.';
        }
        if ($run_once === 'never') {
            $open_on_every = 1;
            $revisit_delay = 0;
        }

        devdredi_update_setting('run_once', $run_once);
        devdredi_update_setting('open_on_every', $open_on_every);
        devdredi_update_setting('revisit_delay', $revisit_delay);
        devdredi_update_setting('revisit_delay_unit', $revisit_delay_unit);
        devdredi_update_setting('skip_bots', isset($_POST['skip_bots']) ? 1 : 0);
        devdredi_update_setting('skip_old_browsers', isset($_POST['skip_old_browsers']) ? 1 : 0);
        // Never Redirect lists (1.5.5): only valid addresses / ranges, usable browser strings and roles that exist are kept.
        // Each list has its own Enable checkbox; a list that is switched off keeps its entries.
        foreach (array('never_ips_enabled', 'never_uas_enabled', 'never_roles_enabled') as $never_flag) {
            devdredi_update_setting($never_flag, isset($_POST[$never_flag]) ? 1 : 0);
        }
        // Hide From Search (1.5.7): two separate switches, each doing one thing.
        devdredi_update_setting('search_noindex', isset($_POST['search_noindex']) ? 1 : 0);
        devdredi_update_setting('search_disallow', isset($_POST['search_disallow']) ? 1 : 0);
        // DevDome Analytics click reports (1.5.7): the consent switch. Off drops the cached hop token; on fetches it here, off the visitor path.
        $analytics_report_new = isset($_POST['analytics_report']) ? 1 : 0;
        devdredi_update_setting('analytics_report', $analytics_report_new);
        devdredi_update_setting('never_ips', devdredi_never_clean_ips(isset($_POST['never_ips']) ? sanitize_textarea_field(wp_unslash($_POST['never_ips'])) : ''));
        devdredi_update_setting('never_uas', devdredi_never_clean_uas(devdredi_posted('never_uas')));
        devdredi_update_setting('never_roles', devdredi_never_clean_roles(isset($_POST['never_roles']) && is_array($_POST['never_roles']) ? array_map('sanitize_key', wp_unslash($_POST['never_roles'])) : array()));
        devdredi_update_setting('visitor_check', isset($_POST['visitor_check']) ? 1 : 0);
        // Daily Redirect Limit (1.5.4): two whole numbers, capped, lower never above upper; a changed range re-picks today's limit.
        $daily_limit_min = isset($_POST['daily_limit_min']) ? min(100000000, max(0, absint(wp_unslash($_POST['daily_limit_min'])))) : 0;
        $daily_limit_max = isset($_POST['daily_limit_max']) ? min(100000000, max(0, absint(wp_unslash($_POST['daily_limit_max'])))) : 0;
        if ($daily_limit_max > 0 && $daily_limit_min > $daily_limit_max) {
            $daily_limit_min = $daily_limit_max;
        }
        // A changed range re-picks today's limit and keeps today's count; the same numbers change nothing.
        devdredi_daily_limit_range_changed((int) devdredi_get_setting('daily_limit_min', 0), (int) devdredi_get_setting('daily_limit_max', 0), $daily_limit_min, $daily_limit_max);
        devdredi_update_setting('daily_limit_enabled', isset($_POST['daily_limit_enabled']) ? 1 : 0);
        devdredi_update_setting('daily_limit_min', $daily_limit_min);
        devdredi_update_setting('daily_limit_max', $daily_limit_max);

        foreach (array('device_desktop', 'device_mobile', 'device_tablet') as $dk) {
            devdredi_update_setting($dk, isset($_POST[$dk]) ? 1 : 0);
        }

        devdredi_update_setting('purge_cache_on_save', isset($_POST['purge_cache_on_save']) ? 1 : 0);

        $fallback_mode = isset($_POST['fallback_mode']) ? sanitize_text_field(wp_unslash($_POST['fallback_mode'])) : 'leave';
        if (!in_array($fallback_mode, array('leave', 'send'), true)) {
            $fallback_mode = 'leave';
        }
        devdredi_update_setting('fallback_mode', $fallback_mode);

        $fallback_clean = function ($typed) {
            if ($typed !== '' && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $typed)) {
                $typed = 'https://' . ltrim($typed, '/'); // what the Add button does too
            }
            $url = esc_url_raw($typed, array('http', 'https'));
            return array($typed, $url !== '' && devdredi_is_destination($typed, true) && devdredi_is_destination($url, true) ? $url : '');
        };
        list($fallback_typed, $fallback_ok) = $fallback_clean(trim(devdredi_posted('dd_bypass_input')) !== '' ? trim(devdredi_posted('dd_bypass_input')) : trim(devdredi_posted('fallback_url')));
        $fallback_url = $fallback_ok;
        if ($fallback_url === '') { // what was stored stays when the typed one is not valid
            list(, $fallback_url) = $fallback_clean(trim(devdredi_posted('fallback_url')));
        }
        devdredi_update_setting('fallback_url', $fallback_url);

        // Numbers: typed value against the stored one. A field of an option that is not chosen can hold a wrong value too.
        $number_fields = array(
            'same_tab_delay_min' => array('Same tab delay, from', $same_tab_delay_min),
            'same_tab_delay_max' => array('Same tab delay, to', $same_tab_delay_max),
            'new_tab_delay_min' => array('New tab delay, from', $new_tab_delay_min),
            'new_tab_delay_max' => array('New tab delay, to', $new_tab_delay_max),
            'same_tab_after_click_min' => array('Same tab delay after the click, from', $same_tab_after_click_min),
            'same_tab_after_click_max' => array('Same tab delay after the click, to', $same_tab_after_click_max),
            'after_click_min' => array('New tab delay after the click, from', $after_click_min),
            'after_click_max' => array('New tab delay after the click, to', $after_click_max),
            'run_time_days' => array('Run Time, days', $run_time_days),
            'run_time_hours' => array('Run Time, hours', $run_time_hours),
            'run_time_minutes' => array('Run Time, minutes', $run_time_minutes),
            'daily_limit_min' => array('Daily Redirect Limit, from', $daily_limit_min),
            'daily_limit_max' => array('Daily Redirect Limit, to', $daily_limit_max),
        );
        foreach (array('open_on_every' => 'Redirect On N-th User', 'revisit_delay' => 'Delay Before Redirecting Again', 'same_tab_delay_min' => 'Same tab delay, from', 'same_tab_delay_max' => 'Same tab delay, to', 'new_tab_delay_min' => 'New tab delay, from', 'new_tab_delay_max' => 'New tab delay, to') as $field => $about) {
            $number_fields[$field] = array($about, $kept[$field]); // the number of an option that is not in use is kept as typed too
        }
        foreach ($number_fields as $field => $about) {
            $typed = isset($_POST[$field]) ? trim(sanitize_text_field(wp_unslash($_POST[$field]))) : (string) $about[1];
            if (abs((float) $typed - (float) $about[1]) > 0.0000001) {
                $adjusted[] = sprintf('%1$s: "%2$s" is not possible here, saved as %3$s.', $about[0], $typed, (string) $about[1]);
            }
        }
        foreach (array(
            'schedule_timezone' => array('Timezone', devdredi_posted('schedule_timezone'), $schedule_timezone),
            'schedule_start_date' => array('Campaign start date', devdredi_posted('schedule_start_date'), devdredi_get_setting('schedule_start_date', '')),
            'schedule_end_date' => array('Campaign end date', devdredi_posted('schedule_end_date'), devdredi_get_setting('schedule_end_date', '')),
            'transit_domain' => array('Transit domain', $transit_typed, $transit_ok),
            'fallback_url' => array('Bypass link', $fallback_typed, $fallback_ok),
        ) as $field => $about) {
            $typed = trim((string) $about[1]);
            if ($typed !== '' && (string) $about[2] === '') {
                $adjusted[] = sprintf('%1$s: "%2$s" is not valid here and was not saved.', $about[0], $typed);
            } elseif ($field === 'fallback_url' && $typed !== '' && $typed !== $fallback_url) {
                $adjusted[] = sprintf('%1$s: "%2$s" holds characters a web address cannot have, saved as %3$s.', $about[0], $typed, $fallback_url);
            }
        }
        if (isset($nick) && $nick !== $nick_typed) {
            $adjusted[] = 'Rule nickname: saved as plain text, without its HTML, double spaces or spaces at the ends.';
        }
        $run_time_shown = array(intdiv($total_minutes, 1440), intdiv($total_minutes, 60) % 24, $total_minutes % 60);
        if (array($run_time_days, $run_time_hours, $run_time_minutes) !== $run_time_shown) {
            $adjusted[] = vsprintf('Run Time: the same length is shown as %1$d days, %2$d hours, %3$d minutes.', $run_time_shown);
        }
        $bad_lines = array(
            'Custom URLs' => $custom_bad + (int) $GLOBALS['devdredi_bad_patterns'],
            'Destination URLs (a full web address, not a path)' => count(array_filter($links_typed, function ($line) { return !devdredi_is_destination($line) || devdredi_clean_line($line) !== $line; })),
            'Find Links/Buttons Containing' => $found_bad,
            'Referring Websites' => count($referrer_lines) - count(array_filter($referrer_lines, $referrer_ok)),
        );
        $split = function ($text) { return array_filter(array_map('trim', (array) preg_split('/[\n,]+/', $text)), 'strlen'); };
        $ips_typed = $split(devdredi_posted('never_ips'));
        $bad_lines['Excluded IP Addresses'] = count($ips_typed) - count(array_filter($ips_typed, function ($line) { return devdredi_never_clean_ip_entry($line) !== ''; }));
        $uas_typed = array_filter(array_map('trim', explode("\n", devdredi_posted('never_uas'))), 'strlen');
        $bad_lines['Excluded Browser Strings (5 to 300 characters each)'] = count($uas_typed) - count(array_filter($uas_typed, function ($line) { return devdredi_never_clean_uas($line) !== ''; }));
        foreach ($bad_lines as $about => $wrong) {
            if ($wrong > 0) {
                $adjusted[] = sprintf('%1$s: lines that are not valid and were not saved: %2$d.', $about, $wrong);
            }
        }
        // The two lists have a limit: what is past it is said too.
        $over = count(array_unique(array_filter(array_map('devdredi_never_clean_ip_entry', $ips_typed), 'strlen'))) - 500;
        if ($over > 0) {
            $adjusted[] = sprintf('Excluded IP Addresses: the list holds 500 entries. The last %d were not saved.', $over);
        }
        $over = count(array_unique(array_filter(array_map('devdredi_never_clean_uas', $uas_typed), 'strlen'))) - 200;
        if ($over > 0) {
            $adjusted[] = sprintf('Excluded Browser Strings: the list holds 200 entries. The last %d were not saved.', $over);
        }
        foreach ($uas_typed as $line) {
            $kept = devdredi_never_clean_uas($line);
            if ($kept !== '' && $kept !== $line) {
                $adjusted[] = sprintf('Excluded Browser Strings: "%1$s" was saved as "%2$s".', $line, $kept);
            }
        }

        devdredi_keep_old_entries($rm_active_save, $rm_old_lists);
        } while (false);
        $rm_stored = devdredi_buffer_commit();
        if (!$rm_stored) {
            $GLOBALS['devdredi_write_failed'] = true; // Run stays blocked either way
            echo '<div class="error"><p>' . esc_html($rm_stored === false
                ? __('The settings could not be saved (database error); the rule was put back as it was and nothing changed.', 'devdome-redirect-manager')
                : __('The settings could not be saved (database error) AND the rule could not be put back exactly as it was; reload the rule and check its settings before running it.', 'devdome-redirect-manager')) . '</p></div>';
        } else {
            if ($analytics_report_new) {
                // The fetch carries the site identity: only after the consent row really landed, with the account connected and
                // the Analytics plugin's outbound switch not off (Codex r2).
                if (devdredi_analytics_identity() !== null && !devdredi_analytics_outbound_blocked()) {
                    devdredi_hop_config(true);
                }
            } else {
                devdredi_hop_config_clear();
            }
            echo '<div class="updated"><p>Settings saved!</p></div>';
            if (!empty($adjusted)) {
                echo '<div class="error" id="dd-save-adjusted"><p><strong>Saved, but not everything as you typed it:</strong></p><ul style="list-style:disc;margin:0 0 10px 22px;">';
                foreach ($adjusted as $line) {
                    echo '<li>' . esc_html($line) . '</li>';
                }
                echo '</ul></div>';
            }
        }
        } // the rule was readable and copied before the first write

        devdredi_check_status_and_schedule();

        // Purge third-party page caches so the saved rule isn't masked by a frozen cached copy
        // (also runs when Run posts through this block — starting a rule is exactly the moment
        // a previously rule-free page may still sit in a cache).
        if (devdredi_get_setting('purge_cache_on_save', 1)) {
            $purge_urls = devdredi_rule_target_urls();
            if ($purge_urls === null || !empty($purge_urls)) {
                devdredi_purge_page_caches($purge_urls);
            }
        }
    }

    if ($rm_wants && !empty($_POST['devdredi_run'])) {
        check_admin_referer('devdredi_save_settings', 'devdredi_nonce');
        if (!empty($GLOBALS['devdredi_write_failed']) || !empty($GLOBALS['devdredi_read_failed'])) {
            // A half-saved rule must not go live: the error notice above says what to check.
            echo '<div class="error"><p>' . esc_html__('The rule was NOT started because its settings could not be saved completely.', 'devdome-redirect-manager') . '</p></div>';
        } else {
            // The rule id is fixed BEFORE any write: the recovery below must reach the same rule even if a later pointer read fails.
            unset($GLOBALS['devdredi_read_failed']);
            $run_rid = devdredi_active_rule_id();
            if (!empty($GLOBALS['devdredi_read_failed'])) {
                echo '<div class="error"><p>' . esc_html__('The rule was NOT started: the active rule could not be read (database error). Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
            } else {
            $timer_ok = devdredi_raw_update_setting('rule__' . $run_rid . '__start_time', current_time('timestamp')) !== false;
            $state_ok = $timer_ok && devdredi_raw_update_setting('rule__' . $run_rid . '__plugin_state', 'running') !== false;
            $is_running = (string) devdredi_raw_get_setting('rule__' . $run_rid . '__plugin_state', 'stopped') === 'running';
            $has_start  = (int) devdredi_raw_get_setting('rule__' . $run_rid . '__start_time', 0) > 0;
            if (!$state_ok || !$is_running || !$has_start) {
                // Do not leave it half started: a checked, explicit-rule stop, and the notice says what really happened.
                devdredi_db_guard_rebase(); // the stop undoes the failed start; it is not refused by that failure (DESIGN.md 24)
                $recovered = devdredi_raw_update_setting('rule__' . $run_rid . '__plugin_state', 'stopped') !== false
                    && (string) devdredi_raw_get_setting('rule__' . $run_rid . '__plugin_state', 'running') === 'stopped';
                echo '<div class="error"><p>' . esc_html($recovered
                    ? __('The rule could NOT be started (database write failed); it is stopped.', 'devdome-redirect-manager')
                    : __('The rule could NOT be started cleanly (database write failed) and its state could not be reset; reload and check whether it shows as running.', 'devdome-redirect-manager')) . '</p></div>';
            }
            }
        }
    }

    if ($rm_wants && !empty($_POST['devdredi_stop'])) {
        check_admin_referer('devdredi_save_settings', 'devdredi_nonce');
        if (!empty($GLOBALS['devdredi_switch_failed']) || devdredi_update_setting('plugin_state', 'stopped') === false || (string) devdredi_get_setting('plugin_state', 'running') !== 'stopped') {
            echo '<div class="error"><p>' . esc_html__('The rule could NOT be stopped (database write failed); it is still running.', 'devdome-redirect-manager') . '</p></div>';
        } else {
            // Only a rule that really stopped keeps its remaining run time and loses its start time.
            $start_time = (int) devdredi_get_setting('start_time', 0);
            $runtime_minutes = (int) devdredi_get_setting('runtime_minutes', 0);

            $timer_ok = true;
            if ($start_time > 0 && $runtime_minutes > 0) {
                $now = current_time('timestamp');
                $end_time = $start_time + ($runtime_minutes * 60);
                $time_left_seconds = max($end_time - $now, 0);
                $timer_ok = devdredi_update_setting('runtime_minutes', ceil($time_left_seconds / 60)) !== false;
            }

            $timer_ok = devdredi_update_setting('start_time', 0) !== false && $timer_ok;
            if (!$timer_ok) {
                echo '<div class="error"><p>' . esc_html__('The rule stopped, but its remaining run time could not be saved (database error); check the run time before starting it again.', 'devdome-redirect-manager') . '</p></div>';
            }
        }
    }

    if ($rm_wants && !empty($_POST['devdredi_reset_stats'])) {
        check_admin_referer('devdredi_save_settings', 'devdredi_nonce');

        if (!empty($GLOBALS['devdredi_switch_failed']) || devdredi_reset_stats() === false) {
            $GLOBALS['devdredi_write_failed'] = true;
            echo '<div class="error"><p>' . esc_html__('Not every counter could be cleared (database error); the statistics were not reset.', 'devdome-redirect-manager') . '</p></div>';
        }
        // (Rotation options are cleared per-rule inside devdredi_reset_stats(); the old global
        // delete_option() calls here wiped every rule's rotation state.)

        devdredi_purge_plugin_cache();

        if (empty($GLOBALS['devdredi_write_failed'])) {
            echo '<div class="updated"><p>All statistics and history have been reset!</p></div>';
        }
    }

    if ($rm_wants && !empty($_POST['devdredi_return'])) {
        check_admin_referer('devdredi_save_settings', 'devdredi_nonce');
        // The reset is bound to the rule the screen asked for (1.5.7, Codex 1.5.4 r1): a failed switch or an unreadable
        // pointer used to reset whichever rule the stale pointer named.
        unset($GLOBALS['devdredi_read_failed']);
        $return_rid = (string) devdredi_active_rule_id();
        $return_req = isset($_POST['rm_editing_rule']) ? sanitize_text_field(wp_unslash($_POST['rm_editing_rule'])) : $return_rid;
        if (!empty($GLOBALS['devdredi_switch_failed']) || !empty($GLOBALS['devdredi_read_failed']) || $return_rid !== $return_req) {
            $GLOBALS['devdredi_write_failed'] = true;
            echo '<div class="error"><p>' . esc_html__('The rule was NOT reset: the rule to edit could not be selected (database error). Reload and try again.', 'devdome-redirect-manager') . '</p></div>';
        } else {
        $return_prev_rule = isset($GLOBALS['devdredi_rule']) ? $GLOBALS['devdredi_rule'] : null;
        $GLOBALS['devdredi_rule'] = $return_rid; // every write below lands on this verified rule, whatever a later pointer read answers

        devdredi_update_setting('links_list', '');
        devdredi_update_setting('selected_links_list', '');
        devdredi_update_setting('selected_links_meta', '');
        devdredi_update_setting('selected_links_groups', '');
        devdredi_update_setting('custom_links_list', '');
        devdredi_update_setting('referrer_list', '');
        devdredi_update_setting('referrer_only_selected', 0);

        $default_settings = array(
            'run_mode' => 'unlimited',
            'schedule_timezone' => '',
            'runtime_minutes' => 0,
            'run_once' => 'never',
            'start_time' => 0,
            'visitor_count' => 0,
            'page_view_count' => 0,
            'ip_list' => array(),
            'ua_list' => array(),
            'ip_redirected_once' => array(),
            'last_redirects' => array(),
            'links_mode' => 'sequential',
            'links_repeat' => 1,
            'open_mode' => 'same_tab',
            'same_tab_delay_min' => 0,
            'same_tab_delay_max' => 0,
            'same_tab_after_click_enabled' => 0,
            'same_tab_after_click_min' => 0,
            'same_tab_after_click_max' => 0,
            'new_tab_delay_min' => 0,
            'new_tab_delay_max' => 0,
            'after_click_enabled' => 0,
            'after_click_min' => 0,
            'after_click_max' => 0,
            'open_on_every' => 1,
            'run_weekdays' => array(1, 2, 3, 4, 5, 6, 7),
            'what_to_redirect' => 'entire_website',
            'outside_only' => 0,
            'redirect_type' => 'js',
            'device_desktop' => 1,
            'device_mobile' => 1,
            'device_tablet' => 1,
            'purge_cache_on_save' => 1,
            'revisit_delay' => 0,
            'skip_bots' => 1,
            'skip_old_browsers' => 0,
            'never_ips_enabled' => 0,
            'never_ips' => '',
            'never_uas_enabled' => 0,
            'never_uas' => '',
            'never_roles_enabled' => 0,
            'never_roles' => '',
            'visitor_check' => 0,
            'daily_limit_enabled' => 0,
            'daily_limit_min' => 0,
            'daily_limit_max' => 0,
            'referrer_utm_scan' => 0,
            'search_noindex' => 0,
            'search_disallow' => 0,
            'analytics_report' => 0,
            'geo_filter_country_codes' => '',
            'geo_filter_mode' => 'whitelist',
            'geo_filter_whitelist' => '',
            'geo_filter_blacklist' => '',
            'fallback_mode' => 'leave',
            'fallback_url' => '',
            'track_redirect_chains' => 0,
            'descending_spread' => 0.5,
            'descending_seed' => 0,
            'user_redirects_count' => 0,
            'specific_times' => array(
                array('enable' => 0, 'start' => '00:00', 'end' => '23:59'),
                array('enable' => 0, 'start' => '00:00', 'end' => '23:59'),
                array('enable' => 0, 'start' => '00:00', 'end' => '23:59'),
            )
        );

        foreach ($default_settings as $name => $value) {
            devdredi_update_setting($name, $value);
        }
        devdredi_hop_config_clear(); // the reports are off again
        $GLOBALS['devdredi_rule'] = $return_prev_rule;
        }
    }
    unset($GLOBALS['devdredi_rule']); // the pin of the change ends here
    devdredi_rules_lock(false);

    // The page shows one rule as it is at one moment: the fields, the rule id and the mark Save compares. The shared
    // "rule being edited" pointer can move while the page is built, so it is read once.
    devdredi_page_rows(true);
    $rm_rules = devdredi_get_rules();
    $rm_ids = array_map(function ($r) { return $r['id']; }, $rm_rules);
    $rm_active = isset($edit_id) && in_array($edit_id, $rm_ids, true) ? $edit_id : devdredi_raw_get_setting('active_rule', $rm_ids[0]);
    if (!in_array($rm_active, $rm_ids, true)) {
        $rm_active = $rm_ids[0];
    }
    $GLOBALS['devdredi_rule'] = $rm_active;
    $rm_now = devdredi_rule_editable_settings($rm_active);
    $rm_show = $rm_now['_show'];




    $what_to_redirect = devdredi_get_setting('what_to_redirect', 'entire_website');
    $redirect_type = devdredi_get_setting('redirect_type', 'js');
    
    $links_mode = devdredi_get_setting('links_mode', 'sequential');
    $links_repeat = devdredi_get_setting('links_repeat', 1);
    $links_list = devdredi_get_setting('links_list', '');
    $selected_links_list = devdredi_get_setting('selected_links_list', '');
    $selected_links_meta = devdredi_get_setting('selected_links_meta', '');
    $custom_links_list = devdredi_get_setting('custom_links_list', '');
    $allowed_countries = devdredi_get_setting('geo_filter_country_codes', '');
    $geo_filter_mode = devdredi_get_setting('geo_filter_mode', 'whitelist');
    // Each mode keeps its own list. Migrate the old shared value into the whitelist on first load.
    $geo_whitelist = devdredi_get_setting('geo_filter_whitelist', $allowed_countries);
    $geo_blacklist = devdredi_get_setting('geo_filter_blacklist', '');
    $descending_spread = (float) devdredi_get_setting('descending_spread', 0.5);
    $descending_seed = (int) devdredi_get_setting('descending_seed', 0);

    $open_mode = devdredi_get_setting('open_mode', 'same_tab');
    $after_click_enabled = (int) devdredi_get_setting('after_click_enabled', 0);
    $after_click_min = (float) devdredi_get_setting('after_click_min', 0);
    $after_click_max = (float) devdredi_get_setting('after_click_max', 0);
    $same_tab_after_click_enabled = (int) devdredi_get_setting('same_tab_after_click_enabled', 0);
    $same_tab_after_click_min = (float) devdredi_get_setting('same_tab_after_click_min', 0);
    $same_tab_after_click_max = (float) devdredi_get_setting('same_tab_after_click_max', 0);
    $run_once = devdredi_get_setting('run_once', 'ip');
    $skip_bots = (int) devdredi_get_setting('skip_bots', 1);
    $skip_old_browsers = (int) devdredi_get_setting('skip_old_browsers', 0);
    $never_ips_enabled = (int) devdredi_get_setting('never_ips_enabled', 0);
    $never_uas_enabled = (int) devdredi_get_setting('never_uas_enabled', 0);
    $never_roles_enabled = (int) devdredi_get_setting('never_roles_enabled', 0);
    $search_noindex = (int) devdredi_get_setting('search_noindex', 0);
    $search_disallow = (int) devdredi_get_setting('search_disallow', 0);
    $analytics_report = (int) devdredi_get_setting('analytics_report', 0);
    $never_ips = (string) devdredi_get_setting('never_ips', '');
    $never_uas = (string) devdredi_get_setting('never_uas', '');
    $never_roles = array_filter(explode(',', (string) devdredi_get_setting('never_roles', '')));
    $visitor_check = (int) devdredi_get_setting('visitor_check', 0);
    $daily_limit_enabled = (int) devdredi_get_setting('daily_limit_enabled', 0);
    $daily_limit_min = (int) devdredi_get_setting('daily_limit_min', 0);
    $daily_limit_max = (int) devdredi_get_setting('daily_limit_max', 0);
    $plugin_state = devdredi_get_setting('plugin_state', 'stopped');

    list($same_tab_delay_min, $same_tab_delay_max) = array($rm_show['same_tab_delay_min'], $rm_show['same_tab_delay_max']);
    list($new_tab_delay_min, $new_tab_delay_max) = array($rm_show['new_tab_delay_min'], $rm_show['new_tab_delay_max']);
    $same_tab_require_click = $rm_show['same_tab_require_click'];
    $open_on_every = $rm_show['open_on_every'];
    $revisit_delay_unit = $rm_show['revisit_delay_unit'];
    $revisit_delay_value = $rm_show['revisit_delay'];

    $total_minutes = (int) devdredi_get_setting('runtime_minutes', 0);
    $run_time_days = intdiv($total_minutes, 60 * 24);
    $run_time_hours = intdiv($total_minutes, 60) % 24; // intdiv avoids the PHP 8.1 implicit float->int modulo deprecation
    $run_time_mins = $total_minutes % 60;

    $run_weekdays = devdredi_get_setting('run_weekdays', ''); // review #5: no second unserialize
    if (!is_array($run_weekdays)) {
        $run_weekdays = [];
    }
    $specific_times = devdredi_get_setting('specific_times', '');
    if (!is_array($specific_times)) {
        $specific_times = [
            ['enable' => 0, 'start' => '00:00', 'end' => '23:59'],
            ['enable' => 0, 'start' => '00:00', 'end' => '23:59'],
            ['enable' => 0, 'start' => '00:00', 'end' => '23:59']
        ];
    }

    $visitor_count = (int) devdredi_get_setting('visitor_count', 0);
    $ip_list = devdredi_get_setting('ip_list', []);
    if (!is_array($ip_list)) {
        $ip_list = [];
    }
    $unique_ips = count($ip_list);

    $plugin_state = devdredi_get_setting('plugin_state', 'stopped');
    $run_mode = devdredi_get_setting('run_mode', 'unlimited');
    $start_time = (int) devdredi_get_setting('start_time', 0);
    $time_left_seconds = 0;
    
    if ($plugin_state === 'running' && $run_mode === 'set_time') {
        if ($start_time > 0 && $total_minutes > 0) {
            $end_time = $start_time + ($total_minutes * 60);
            $time_left_seconds = max($end_time - current_time('timestamp'), 0);
        }
    }

    $links_count = $links_list ? count(array_filter(explode("\n", $links_list))) : 0;
    $selected_links_count = $selected_links_list ? count(array_filter(explode("\n", $selected_links_list))) : 0;
    $custom_links_count = $custom_links_list ? count(array_filter(explode("\n", $custom_links_list))) : 0;

    ?>
    <div class="dd-app min-h-screen bg-gray-50 text-[#3c434a] font-sans text-[13px]">
        <?php if (function_exists('devdcorev1_analytics_card')) { devdcorev1_analytics_card(); } ?>
        <div class="bg-white border-b border-gray-200 shadow-sm">
            <div class="max-w-5xl px-6 py-4 flex items-center gap-3">
            <div class="p-1.5 rounded text-white inline-flex items-center justify-center" style="background:linear-gradient(135deg,#2563eb,#1d4ed8);">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="6" cy="19" r="3"/><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15"/><circle cx="18" cy="5" r="3"/></svg>
            </div>
            <div>
                <h1 class="text-xl font-bold text-gray-800" style="margin:0;padding:0;line-height:1.25;">DevDome Redirect Manager</h1>
            </div>
            <div style="margin-left:auto;display:flex;align-items:center;gap:4px;">
                <a href="<?php echo esc_url(admin_url('admin.php?page=devdome-redirect-manager&rm_export=1&_rmx=' . wp_create_nonce('devdredi_io'))); ?>" class="dd-io-btn" title="Export settings (download all rules to a file)"><span class="dashicons dashicons-download"></span></a>
                <button type="button" id="dd-import-btn" class="dd-io-btn" title="Import settings (replace all rules from a file)"><span class="dashicons dashicons-upload"></span></button>
                <input type="file" id="dd-import-file" accept="application/json,.json" style="display:none;">
                <a href="<?php echo esc_url(admin_url('admin.php?page=devdome-redirect-manager&rm_export=csv&_rmx=' . wp_create_nonce('devdredi_io'))); ?>" class="dd-io-btn" title="Export CSV (one row per rule: name, state, what, source, destination, method)"><span class="dashicons dashicons-media-spreadsheet"></span></a>
                <button type="button" id="dd-import-csv-btn" class="dd-io-btn" title="Import CSV (adds one rule per row: source, destination, method, name; duplicates skipped; rules arrive stopped)"><span class="dashicons dashicons-insert"></span></button>
                <input type="file" id="dd-import-csv-file" accept="text/csv,.csv,.txt" style="display:none;">
                <a class="rm-bug-btn" href="<?php echo esc_url('https://devdome.com/report-bug?plugin=devdome-redirect-manager&v=' . (defined('DEVDREDI_VERSION') ? DEVDREDI_VERSION : '')); ?>" target="_blank" rel="noopener noreferrer" title="Report a bug" style="width:36px;height:36px;border-radius:50px;border:1px solid #dadce0;background:#fff;display:grid;place-items:center;color:#5f6368;text-decoration:none;margin-left:6px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8 2 1.88 1.88"/><path d="M14.12 3.88 16 2"/><path d="M9 7.13v-1a3.003 3.003 0 1 1 6 0v1"/><path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6"/><path d="M12 20v-9"/><path d="M6.53 9C4.6 8.8 3 7.1 3 5"/><path d="M6 13H2"/><path d="M3 21c0-2.1 1.7-3.9 3.8-4"/><path d="M20.97 5c0 2.1-1.6 3.8-3.5 4"/><path d="M22 13h-4"/><path d="M17.2 17c2.1.1 3.8 1.9 3.8 4"/></svg>
                </a>
            </div>
            </div>
        </div>
        <?php devdredi_admin_js_capture(function () { ?>
        (function(){
            var btn=document.getElementById('dd-import-btn'), inp=document.getElementById('dd-import-file');
            if(!btn||!inp) return;
            var NONCE=<?php echo wp_json_encode(wp_create_nonce('devdredi_io')); ?>;
            var AJAX=<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            var BACK=<?php echo wp_json_encode(admin_url('admin.php?page=devdome-redirect-manager')); ?>;
            btn.addEventListener('click',function(){ inp.value=''; inp.click(); });
            inp.addEventListener('change',function(){
                var f=inp.files&&inp.files[0]; if(!f) return;
                var rd=new FileReader();
                rd.onload=function(){
                    if(!confirm('Import settings? This REPLACES every rule on this site with the rules in the file, and deletes the statistics and history of the current rules. Imported rules arrive stopped.')) return;
                    var fd=new FormData(); fd.append('action','devdredi_import'); fd.append('_n',NONCE); fd.append('payload',rd.result);
                    btn.style.opacity='.5';
                    fetch(AJAX,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){return r.json();}).then(function(res){
                        if(res&&res.success){ alert('Imported '+((res.data&&res.data.rules)||0)+' rule(s).'); window.location.href=BACK; }
                        else { alert('Import failed: '+((res&&res.data)||'invalid file')); btn.style.opacity=''; }
                    }).catch(function(){ alert('Import failed.'); btn.style.opacity=''; });
                };
                rd.readAsText(f);
            });
            var cbtn=document.getElementById('dd-import-csv-btn'), cinp=document.getElementById('dd-import-csv-file');
            if(!cbtn||!cinp) return;
            cbtn.addEventListener('click',function(){ cinp.value=''; cinp.click(); });
            cinp.addEventListener('change',function(){
                var f=cinp.files&&cinp.files[0]; if(!f) return;
                var rd=new FileReader();
                rd.onload=function(){
                    if(!confirm('Import CSV? This ADDS one rule per row (source, destination, method, name). Existing rules are not changed; a source already on the site is skipped. Imported rules arrive stopped.')) return;
                    var fd=new FormData(); fd.append('action','devdredi_import_csv'); fd.append('_n',NONCE); fd.append('payload',rd.result);
                    cbtn.style.opacity='.5';
                    fetch(AJAX,{method:'POST',credentials:'same-origin',body:fd}).then(function(r){return r.json();}).then(function(res){
                        if(res&&res.success){ var d=res.data||{}; var inv=(d.invalid||[]); alert('Added '+(d.added||0)+' rule(s), skipped '+(d.skipped||0)+' duplicate(s)'+(inv.length?', '+inv.length+' invalid row(s):\n'+inv.slice(0,20).join('\n'):'')+'.'); if(d.added) window.location.href=BACK; else cbtn.style.opacity=''; }
                        else { alert('Import failed: '+((res&&res.data)||'invalid file')); cbtn.style.opacity=''; }
                    }).catch(function(){ alert('Import failed.'); cbtn.style.opacity=''; });
                };
                rd.readAsText(f);
            });
        })();
        <?php }); ?>
        <main>
<form method="post" action="<?php echo esc_url(devdredi_form_url()); ?>" id="devdredi-form" novalidate>
        <?php devdredi_admin_js_capture(function () { ?>
        window.DEVDREDI_COUNTS = {
            source: <?php echo wp_json_encode((object) devdredi_get_setting('rc_by_source', array())); ?>,
            dest: <?php echo wp_json_encode((object) devdredi_get_setting('rc_by_dest', array())); ?>,
            referrer: <?php echo wp_json_encode((object) devdredi_get_setting('rc_by_referrer', array())); ?>,
            country: <?php echo wp_json_encode((object) devdredi_get_setting('rc_by_country', array())); ?>,
            found: <?php echo wp_json_encode((object) devdredi_get_setting('rc_by_found', array())); ?>
        };
        // Sum referrer counts for a domain: exact host + any subdomain of it.
        window.ddRefCount = function (domain) {
            var m = (window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.referrer) || {}, t = 0, suffix = '.' + domain;
            for (var h in m) { if (h === domain || h.slice(-suffix.length) === suffix) { t += (parseInt(m[h], 10) || 0); } }
            return t;
        };
        // Source-page count: normalize a URL/slug to a path (mirrors devdredi_normalize_path) and look it up.
        window.ddSourceCount = function (u) {
            var m = (window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.source) || {};
            u = (u || '').trim();
            if (u === '') return 0;
            u = u.replace(/^[a-z][a-z0-9+.-]*:\/\//i, '').replace(/^\/\//, '').replace(/^www\./i, '');
            if (/^[^\/]*\.[^\/]*\//.test(u) || /^[^\/]*\.[^\/]+$/.test(u)) { var s = u.indexOf('/'); u = (s === -1) ? '' : u.slice(s); }
            u = '/' + u.replace(/^\/+/, ''); if (u === '/') u = '';
            return (m[u] || 0);
        };
        <?php }); ?>
        <?php
        // Per-rule editable settings, preloaded so the rule switcher can repopulate the form
        // client-side with no page reload (form-accurate defaults for new/under-seeded rules).
        $ddrm_rules_data = array();
        foreach (devdredi_get_rules() as $rr2) {
            $vals = devdredi_rule_editable_settings($rr2['id']);
            $vals['nickname'] = isset($rr2['nickname']) ? $rr2['nickname'] : '';
            $ddrm_rules_data[$rr2['id']] = $vals;
        }
        ?>
        <?php devdredi_admin_js_capture(function () use ($ddrm_rules_data) { ?>
        window.DEVDREDI_REINIT = [];
        window.DEVDREDI_RULES = <?php echo wp_json_encode($ddrm_rules_data); ?>;
        <?php }); ?>
        <div class="max-w-5xl px-6 pt-3 pb-6 space-y-8">
            <?php wp_nonce_field('devdredi_save_settings', 'devdredi_nonce'); ?>
            <?php // Enter in a field presses the FIRST submit button of the form. That has to be Save, never Stop or Run. ?>
            <button type="submit" name="devdredi_save" value="1" tabindex="-1" aria-hidden="true" style="position:absolute;width:1px;height:1px;padding:0;border:0;overflow:hidden;clip:rect(0 0 0 0);margin:-1px;"></button>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-randomize dd-ico"></span>
                    <h2 class="dd-h2">Redirect Rules</h2>
                    <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Rules run from top to bottom. The first matching rule is used, so place your most important rule first. Drag rules to change priority.</span></span>
                </div>
                <div class="dd-card">
                    <?php
                    $rm_nonce = wp_create_nonce('devdredi_rule_action');
                    $rm_base = admin_url('admin.php?page=devdome-redirect-manager');
                    $rm_active_nick = '';
                    $rm_active_pos = 0;
                    foreach ($rm_rules as $idx => $r) { if ($r['id'] === $rm_active) { $rm_active_nick = isset($r['nickname']) ? $r['nickname'] : ''; $rm_active_pos = $idx + 1; } }
                    ?>
                    <input type="hidden" name="rule_nickname" id="dd-rule-nickname" value="<?php echo devdredi_attr($rm_active_nick); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() inside ?>">
                    <input type="hidden" name="rm_rule_mark" id="dd-rule-mark" value="<?php echo esc_attr(isset($ddrm_rules_data[$rm_active]['_mark']) ? $ddrm_rules_data[$rm_active]['_mark'] : ''); ?>">
                    <input type="hidden" name="rm_editing_rule" id="dd-editing-rule" value="<?php echo esc_attr($rm_active); ?>">
                    <input type="hidden" name="rule_order" id="dd-rule-order" value="">
                    <input type="hidden" name="rm_order_was" id="dd-rule-order-was" value="<?php echo esc_attr(devdredi_order_text($rm_rules)); ?>">
                    <div class="dd-rule-list" id="dd-rule-list">
                        <?php devdredi_print_rule_rows($rm_rules, $rm_active, $rm_base, $rm_nonce); ?>
                    </div>
                    <a class="dd-rule-add" id="dd-rule-add" href="<?php echo esc_url($rm_base . '&rm_rule_action=add&_rmn=' . $rm_nonce); ?>"><span class="dashicons dashicons-plus-alt2" style="font-size:16px;width:16px;height:16px;line-height:16px;"></span> Add Rule</a>
                </div>
            </section>
            <?php $devdredi_auto = devdredi_auto_map(); if ($devdredi_auto) : ?>
            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-migrate dd-ico"></span>
                    <h2 class="dd-h2">Automatic Redirects</h2>
                    <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">When a published post or page gets a new address, or is moved to the trash, its old address is answered with a 301 to the new place (the parent page, the first category or the home page for a trashed item). Only an address that would otherwise be a 404 is redirected. Remove an entry to stop that redirect.</span></span>
                </div>
                <div class="dd-card" style="padding:0;">
                    <div class="dd-list-wrap">
                        <table class="dd-list">
                            <thead><tr><th scope="col">Old Address</th><th scope="col">Goes To</th><th scope="col">Why</th><th scope="col">Since</th><th scope="col"></th></tr></thead>
                            <tbody>
                            <?php foreach ($devdredi_auto as $devdredi_auto_path => $devdredi_auto_e) :
                                if (!is_array($devdredi_auto_e)) { continue; }
                                $devdredi_auto_to = isset($devdredi_auto_e['kind']) && $devdredi_auto_e['kind'] === 'post' ? (string) get_permalink((int) $devdredi_auto_e['to']) : (string) (isset($devdredi_auto_e['to']) ? $devdredi_auto_e['to'] : '');
                                $devdredi_auto_rm = wp_nonce_url(add_query_arg(array('page' => 'devdome-redirect-manager', 'rm_auto_remove' => rawurlencode($devdredi_auto_path)), admin_url('admin.php')), 'devdredi_auto_remove', '_rman');
                                ?>
                                <tr>
                                    <td><code><?php echo esc_html($devdredi_auto_path); ?></code><?php if (!empty($devdredi_auto_e['title'])) : ?><br><span class="dd-hint" style="margin:0;"><?php echo esc_html($devdredi_auto_e['title']); ?></span><?php endif; ?></td>
                                    <td><?php echo $devdredi_auto_to !== '' ? '<a href="' . esc_url($devdredi_auto_to) . '" target="_blank" rel="noopener noreferrer">' . esc_html((string) wp_parse_url($devdredi_auto_to, PHP_URL_PATH)) . '</a>' : esc_html__('(not published)', 'devdome-redirect-manager'); ?></td>
                                    <td><?php echo esc_html(isset($devdredi_auto_e['why']) && $devdredi_auto_e['why'] === 'trash' ? __('Moved to the trash', 'devdome-redirect-manager') : __('Address changed', 'devdome-redirect-manager')); ?></td>
                                    <td><?php echo !empty($devdredi_auto_e['at']) ? esc_html(sprintf(/* translators: %s: time difference */ __('%s ago', 'devdome-redirect-manager'), human_time_diff((int) $devdredi_auto_e['at'], time()))) : ''; ?></td>
                                    <td style="text-align:right;white-space:nowrap;"><a class="dd-removeall-btn" href="<?php echo esc_url($devdredi_auto_rm); ?>">Remove</a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
            <?php endif; ?>
            <?php devdredi_admin_js_capture(function () { ?>
            (function(){
                var list = document.getElementById('dd-rule-list');
                if (!list) return;
                var nickStore = document.getElementById('dd-rule-nickname');
                var orderStore = document.getElementById('dd-rule-order');

                var wasStore = document.getElementById('dd-rule-order-was');
                function shownOrder(){ return [].map.call(list.querySelectorAll('.dd-rule-row'), function(r){ return r.getAttribute('data-rule'); }); }
                // Only a changed order is sent: a form that just saves settings never puts an older order back.
                function syncOrder(){ if (orderStore) { var now = shownOrder().join(','); orderStore.value = (now === wasStore.value) ? '' : now; } }
                function renumber(){
                    list.querySelectorAll('.dd-rule-row').forEach(function(row, i){
                        var pri = row.querySelector('.dd-rule-pri'); if (pri) pri.textContent = 'Priority ' + (i + 1);
                    });
                }
                syncOrder();
                // A new list from the server: an order dragged before and a nickname typed before stay on the screen.
                window.ddRelist = function(html){
                    var dragged = orderStore.value ? orderStore.value.split(',') : [], typed = nickStore ? nickStore.value : '';
                    var was = wasStore.value ? wasStore.value.split(',') : [];
                    list.innerHTML = html;
                    var now = shownOrder(), both = function(a, b){ return a.filter(function(id){ return b.indexOf(id) !== -1; }).join(','); };
                    wasStore.value = now.join(',');
                    // Added and deleted rules are no new order. Two orders at once: the person here decides, nothing is put back silently.
                    if (dragged.length && both(was, now) !== both(now, was) && !window.confirm('The order of the rules was changed somewhere else meanwhile. Keep the order you dragged here? Cancel shows the new order.')) { dragged = []; }
                    if (dragged.length) {
                        var known = dragged.filter(function(id){ return now.indexOf(id) !== -1; }); // a rule added elsewhere keeps its place
                        now.map(function(id){ return dragged.indexOf(id) === -1 ? id : known.shift(); }).forEach(function(id){
                            var row = list.querySelector('.dd-rule-row[data-rule="' + id + '"]'), panel = document.getElementById('dd-rule-stats-' + id);
                            if (row) { list.appendChild(row); if (panel) list.appendChild(panel); }
                        });
                        renumber();
                    }
                    syncOrder();
                    var on = list.querySelector('.dd-rule-row.is-active'), ed = document.getElementById('dd-editing-rule');
                    if (on && ed && on.getAttribute('data-rule') === ed.value) { on.querySelector('.dd-rule-name').value = typed; }
                };

                // Nickname input of the ACTIVE rule -> mirrored to the hidden field, persisted on Save.
                list.addEventListener('focusin', function(e){
                    var nameEl = e.target.closest ? e.target.closest('.dd-rule-name') : null;
                    if (!nameEl) return;
                    var row = nameEl.closest('.dd-rule-row'); if (row) row.draggable = false;
                });
                list.addEventListener('input', function(e){
                    var nameEl = e.target.closest ? e.target.closest('.dd-rule-name') : null;
                    if (nameEl && nickStore) nickStore.value = nameEl.value;
                });
                list.addEventListener('focusout', function(e){
                    var nameEl = e.target.closest ? e.target.closest('.dd-rule-name') : null;
                    if (!nameEl) return;
                    var row = nameEl.closest('.dd-rule-row'); if (row) row.draggable = true;
                    if (nickStore) nickStore.value = nameEl.value;
                });
                list.addEventListener('keydown', function(e){
                    var nameEl = e.target.closest ? e.target.closest('.dd-rule-name') : null;
                    if (nameEl && e.key === 'Enter') { e.preventDefault(); nameEl.blur(); }
                });

                // Only the JS actions (rename / delete-confirm) are handled here; switch / add /
                // duplicate / delete-Yes are real links the server handles.
                list.addEventListener('click', function(e){
                    var act = e.target.closest('[data-act]'); if (!act) return;
                    var a = act.getAttribute('data-act'); var row = act.closest('.dd-rule-row');
                    if (a === 'delete') { if (row) row.classList.add('is-confirming'); }
                    else if (a === 'confirm-no') { if (row) row.classList.remove('is-confirming'); }
                    else if (a === 'expand') {
                        var p = document.getElementById('dd-rule-stats-' + row.getAttribute('data-rule'));
                        if (p) p.style.display = (p.style.display === 'none' ? '' : 'none');
                    }
                });

                // Drag reorder (priority = position). Persisted on Save via #dd-rule-order.
                // Each row's stats panel is a sibling right after it; keep them glued together so an
                // open panel never jumps above its row when reordering.
                var dragEl = null, dragPanel = null;
                function gluePanel(){ if (dragEl && dragPanel) list.insertBefore(dragPanel, dragEl.nextSibling); }
                list.addEventListener('dragstart', function(e){
                    var row = e.target.closest('.dd-rule-row'); if (!row) return;
                    dragEl = row; dragPanel = document.getElementById('dd-rule-stats-' + row.getAttribute('data-rule'));
                    row.classList.add('dragging');
                    if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move';
                });
                list.addEventListener('dragend', function(){
                    if (dragEl) dragEl.classList.remove('dragging');
                    gluePanel();
                    dragEl = null; dragPanel = null; renumber(); syncOrder();
                });
                list.addEventListener('dragover', function(e){
                    e.preventDefault(); if (!dragEl) return;
                    var els = [].slice.call(list.querySelectorAll('.dd-rule-row:not(.dragging)'));
                    var after = null, closest = -Infinity;
                    els.forEach(function(child){
                        var box = child.getBoundingClientRect();
                        var offset = e.clientY - box.top - box.height / 2;
                        if (offset < 0 && offset > closest) { closest = offset; after = child; }
                    });
                    if (after == null) list.appendChild(dragEl); else list.insertBefore(dragEl, after);
                    gluePanel(); // move the panel to stay directly below its row
                });
            })();
            <?php }); ?>
            <?php devdredi_admin_js_capture(function () { ?>
            // Per-rule time-range stats + footer "Running For" clock.
            (function(){
                var TODAY = <?php echo wp_json_encode(current_time('Y-m-d')); ?>;
                var RUNINFO = <?php
                    $ri = array();
                    foreach (devdredi_get_rules() as $rr) {
                        $rid2 = $rr['id'];
                        if (devdredi_raw_get_setting('rule__' . $rid2 . '__plugin_state', 'stopped') === 'running') {
                            $st = (int) devdredi_raw_get_setting('rule__' . $rid2 . '__start_time', 0);
                            $ri[$rid2] = $st > 0 ? max(0, (int) current_time('timestamp') - $st) : 0;
                        }
                    }
                    echo wp_json_encode($ri);
                ?>;
                // date string N days back from TODAY (inclusive window of N days)
                function cutoff(n){ var d=new Date(TODAY+'T00:00:00Z'); d.setUTCDate(d.getUTCDate()-(n-1)); return d.toISOString().slice(0,10); }
                function computeRange(stats, range){
                    if (range==='all' || !stats.daily) return Object.assign({}, stats.life);
                    var from=cutoff(parseInt(range,10)||1), o={red:0,byp:0,bs:0,dd:0,dm:0,dt:0,cc:{}};
                    Object.keys(stats.daily).forEach(function(day){
                        if (day < from) return;
                        var b=stats.daily[day]||{};
                        ['red','byp','bs','dd','dm','dt'].forEach(function(k){ o[k]+=(parseInt(b[k],10)||0); });
                        var cc=b.cc||{}; for (var c in cc){ o.cc[c]=(o.cc[c]||0)+(parseInt(cc[c],10)||0); }
                    });
                    o.uu=stats.life.uu; o.ip=stats.life.ip; // uniques are all-time only
                    return o;
                }
                function applyRange(row){
                    var stats; try{ stats=JSON.parse(row.getAttribute('data-stats')||'{}'); }catch(e){ return; }
                    if(!stats.life) return;
                    var sel=row.querySelector('.dd-range'), range=sel?sel.value:'all', isAll=(range==='all');
                    var o=computeRange(stats, range);
                    var tot=row.querySelector('.dd-rr-total'); if(tot) tot.textContent=o.red;
                    var panel=document.getElementById('dd-rule-stats-'+row.getAttribute('data-rule'));
                    if(!panel) return;
                    panel.querySelectorAll('.dd-pm').forEach(function(el){ var m=el.getAttribute('data-m'); el.textContent=(o[m]!=null?o[m]:0); });
                    // grey uniques when a range (not all-time) is selected
                    panel.querySelectorAll('.dd-pm-uniq').forEach(function(el){ el.style.opacity=isAll?'':'0.45'; el.title=isAll?'':'Unique IPs/Users are all-time only'; });
                    var bc=panel.querySelector('.dd-bycountry'); if(bc){
                        var codes=Object.keys(o.cc||{}).sort(function(a,b){return o.cc[b]-o.cc[a];});
                        if(!codes.length){ bc.style.display='none'; }
                        else { bc.style.display='flex'; bc.textContent=''; var part=function(text){ var s=document.createElement('span'); s.textContent=text; return s; }; bc.appendChild(part('By Country:')); codes.forEach(function(c){ var one=part(c+': '), n=part(o.cc[c]); n.style.cssText='color:#4f46e5;font-size:15px;'; one.appendChild(n); bc.appendChild(document.createTextNode(' ')); bc.appendChild(one); }); }
                    }
                }
                document.addEventListener('change', function(e){ var s=e.target.closest && e.target.closest('.dd-range'); if(!s) return; var row=s.closest('.dd-rule-row'); if(row) applyRange(row); });
                // prevent the range select from triggering a rule switch
                document.addEventListener('click', function(e){ if(e.target.closest && e.target.closest('.dd-range')) e.stopPropagation(); }, true);

                // Footer "Running For" clock — ticks for the currently active/edited rule.
                var loadMs=Date.now();
                function fmt(s){ s=Math.max(0,Math.floor(s)); var d=Math.floor(s/86400); s-=d*86400; var h=Math.floor(s/3600); s-=h*3600; var m=Math.floor(s/60); return d+'d '+h+'h '+m+'m'; }
                function tickClock(){
                    var el=document.getElementById('dd-running-for'); if(!el) return;
                    var ed=document.getElementById('dd-editing-rule'); var rid=ed?ed.value:'';
                    var base=(rid && RUNINFO[rid]!=null)?RUNINFO[rid]:null;
                    var val=el.querySelector('#dd-running-for-val');
                    if(base==null){ el.style.display='none'; }
                    else { el.style.display=''; if(val) val.textContent=fmt(base+(Date.now()-loadMs)/1000); }
                }
                setInterval(tickClock, 1000); tickClock();
            })();
            <?php }); ?>
            <?php devdredi_admin_js_capture(function () { ?>
            document.addEventListener('DOMContentLoaded', function () {
                var chips = document.getElementById('dd-pick-chips');
                if (chips) {
                    chips.addEventListener('click', function (e) {
                        var x = e.target.closest('.dd-chip-x');
                        if (x) { var chip = x.closest('.dd-chip'); if (chip) chip.remove(); }
                    });
                }

                /* Redirect Source radios: "Links found on page" -> Page Link Rules; otherwise -> Destination Links */
                var rsRadios = document.querySelectorAll('#devdredi-form input[name="redirect_source"]');
                var rowDest = document.getElementById('dd-row-destlinks');
                var rowPage = document.getElementById('dd-row-pagelinks');
                var rsLabel = document.getElementById('dd-destlinks-label');
                var rsProvided = document.getElementById('rm-provided-block');
                var rsTransit = document.getElementById('rm-transit-block');
                function rsValue() { var v = 'provided'; rsRadios.forEach(function (r) { if (r.checked) v = r.value; }); return v; }
                function syncRedirectSource() {
                    var v = rsValue();
                    var found = (v === 'found');
                    var transit = (v === 'transit');
                    if (rowDest) rowDest.style.display = found ? 'none' : '';
                    if (rowPage) rowPage.style.display = found ? '' : 'none';
                    if (rsLabel) rsLabel.textContent = transit ? 'Domain URL' : 'Destination URLs';
                    var rsTip = document.getElementById('dd-destlinks-tip');
                    if (rsTip) rsTip.style.display = transit ? '' : 'none';
                    if (rsProvided) rsProvided.style.display = transit ? 'none' : '';
                    if (rsTransit) rsTransit.style.display = transit ? '' : 'none';
                    // Link Order + Repeat List only apply to a rotated list of provided URLs.
                    var rowOrder = document.getElementById('dd-row-linkorder');
                    var rowRepeat = document.getElementById('dd-row-repeat');
                    if (rowOrder) rowOrder.style.display = (v === 'provided') ? '' : 'none';
                    if (rowRepeat) rowRepeat.style.display = (v === 'provided') ? '' : 'none';
                }
                rsRadios.forEach(function (r) { r.addEventListener('change', syncRedirectSource); });
                syncRedirectSource();

                /* Pages To Redirect radios: "Selected pages or URL paths" -> show Target Pages row */
                var wtrRadios = document.querySelectorAll('#devdredi-form input[name="what_to_redirect"]');
                var rowTarget = document.getElementById('dd-row-targetpages');
                function syncWhatToRedirect() {
                    var v = '';
                    wtrRadios.forEach(function (r) { if (r.checked) v = r.value; });
                    // Referring websites with "Only on selected pages" ticked opens the same URLs To Redirect picker (1.5.0).
                    var refOnly = document.getElementById('dd-ref-only-selected');
                    var refPick = (v === 'referrer') && !!(refOnly && refOnly.checked);
                    var showRow = (v === 'selected_existing' || v === 'custom_urls' || refPick);
                    if (rowTarget) rowTarget.style.display = showRow ? '' : 'none';
                    var rowRef = document.getElementById('dd-row-referrer');
                    if (rowRef) rowRef.style.display = (v === 'referrer') ? '' : 'none';
                    var rowOutside = document.getElementById('dd-row-outside');
                    if (rowOutside) rowOutside.style.display = (v === 'referrer') ? 'none' : '';
                    var picker = document.getElementById('rm-picker-block');
                    var custom = document.getElementById('devdredi-custom-block');
                    if (picker) picker.style.display = (v === 'selected_existing' || refPick) ? '' : 'none';
                    if (custom) custom.style.display = (v === 'custom_urls') ? '' : 'none';
                    var rsFound = document.querySelector('[data-rs="found"]');
                    if (rsFound) {
                        if (v === 'all_404') {
                            rsFound.style.display = 'none';
                            var f = rsFound.querySelector('input[name="redirect_source"]');
                            if (f && f.checked) {
                                var prov = document.querySelector('#devdredi-form input[name="redirect_source"][value="provided"]');
                                if (prov) { prov.checked = true; prov.dispatchEvent(new Event('change', { bubbles: true })); }
                            }
                        } else {
                            rsFound.style.display = '';
                        }
                    }
                }
                wtrRadios.forEach(function (r) { r.addEventListener('change', syncWhatToRedirect); });
                var refOnlyBox = document.getElementById('dd-ref-only-selected');
                if (refOnlyBox) refOnlyBox.addEventListener('change', syncWhatToRedirect);
                syncWhatToRedirect();

                /* Live link-count: count only lines that look like a real path/URL (no spaces / free text) */
                var isLink = function (l) {
                    l = l.trim();
                    if (l === '' || /\s/.test(l)) return false;          // no blanks, no spaces
                    if (/^\^/.test(l) || l.indexOf('*') !== -1) return true;                // a pattern (1.5.10): ^regex or * wildcard
                    return /^\//.test(l) || /^https?:\/\//i.test(l) || /^[^\/]+\.[^\/]/.test(l); // path, URL, or domain
                };
                /* A destination is a web address: a path alone (/landing) never redirects (same test as devdredi_is_destination) */
                var isDest = function (l) {
                    l = l.trim();
                    if (!isLink(l) || /^[\/^]/.test(l) || l.indexOf('*') !== -1) return false;
                    if (!/^https?:\/\//i.test(l)) { if (l.indexOf(':') !== -1) return false; l = 'https://' + l; }
                    try { var u = new URL(l), h = u.hostname; return !u.username && !u.password && (/[^.]\.[^.]/.test(h) || h === window.location.hostname); } catch (e) { return false; }
                };
                window.ddIsDest = isDest;
                window.ddIsLink = isLink; // shared with the legacy Destination/Selected counter below

                /* Shared "Remove All" control (inline Yes/No confirm). onClear() empties the list. */
                var ddWireRemoveAll = function (wrapId, onClear) {
                    var wrap = document.getElementById(wrapId);
                    if (!wrap || wrap.dataset.wired) return;
                    wrap.dataset.wired = '1';
                    var btn = wrap.querySelector('[data-act="ask"]');
                    var confirm = wrap.querySelector('[data-act="confirm"]');
                    var reset = function () { btn.style.display = ''; confirm.style.display = 'none'; };
                    wrap.addEventListener('click', function (e) {
                        var a = e.target.getAttribute('data-act');
                        if (a === 'ask') { btn.style.display = 'none'; confirm.style.display = ''; }
                        else if (a === 'no') { reset(); }
                        else if (a === 'yes') { reset(); onClear(); }
                    });
                };
                var ddToggleRemoveAll = function (wrapId, show) {
                    var wrap = document.getElementById(wrapId);
                    if (!wrap) return;
                    wrap.style.display = show ? '' : 'none';
                    if (!show) { var b = wrap.querySelector('[data-act="ask"]'), c = wrap.querySelector('[data-act="confirm"]'); if (b) b.style.display = ''; if (c) c.style.display = 'none'; }
                };

                /* What could not be added stays in its field, with the reason under it. No lines = all added, the note goes. */
                var ddLeft = function (input, lines, why) {
                    input.value = lines.join('\n');
                    var note = document.getElementById(input.id + '-left');
                    if (!note) {
                        note = document.createElement('small'); note.id = input.id + '-left';
                        note.style.cssText = 'display:block;margin-top:6px;color:#ef4444;font-size:12px;';
                        input.parentNode.parentNode.insertBefore(note, input.parentNode.nextSibling);
                    }
                    note.textContent = lines.length ? why : '';
                    note.style.display = lines.length ? 'block' : 'none';
                };

                /* Custom URLs: input + Add -> list rows (same look/logic as the picker's selected list) */
                var cuInput = document.getElementById('dd-custom-input');
                var cuAdd = document.getElementById('dd-custom-add');
                var cuList = document.getElementById('dd-custom-selected');
                var cuStore = document.getElementById('dd-custom-store');
                var cuCount = document.getElementById('dd-custom-count');
                if (cuInput && cuAdd && cuList && cuStore) {
                    var cuItems = cuStore.value.split('\n').map(function (l) { return l.trim(); }).filter(Boolean); // what is stored is shown, all of it
                    var cuNormalize = function (raw) {
                        var v = (raw || '').trim();
                        if (v === '' || /\s/.test(v)) return '';
                        if (/^\^/.test(v) || v.indexOf('*') !== -1) return v;                 // a pattern stays as typed (1.5.10)
                        v = v.replace(/^[a-z][a-z0-9+.-]*:\/\//i, '').replace(/^\/\//, '').replace(/^www\./i, '');
                        if (/^[^\/]*\.[^\/]*\//.test(v) || /^[^\/]*\.[^\/]+$/.test(v)) {
                            var s = v.indexOf('/'); v = (s === -1) ? '' : v.slice(s);
                        }
                        v = '/' + v.replace(/^\/+/, '');
                        return v === '/' ? '' : v;
                    };
                    var cuSync = function () {
                        cuStore.value = cuItems.join('\n');
                    };
                    var cuUpdateEntered = function () {
                        if (cuCount) cuCount.textContent = cuInput.value.split('\n').filter(isLink).length;
                    };
                    var cuRender = function () {
                        cuList.innerHTML = '';
                        if (!cuItems.length) { cuSync(); return; }
                        var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                        var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = 'Custom URLs (' + cuItems.length + ')';
                        wrap.appendChild(head);
                        cuItems.forEach(function (url) {
                            var row = document.createElement('div'); row.className = 'dd-sel-row';
                            var info = document.createElement('span'); info.textContent = url; info.style.minWidth = '0';
                            var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                            var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                            var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String(window.ddSourceCount ? window.ddSourceCount(url) : 0); hits.appendChild(hitsNum);
                            var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                            x.addEventListener('click', function () { cuItems = cuItems.filter(function (u) { return u !== url; }); cuRender(); });
                            actions.appendChild(hits); actions.appendChild(x);
                            row.appendChild(info); row.appendChild(actions);
                            wrap.appendChild(row);
                        });
                        cuList.appendChild(wrap);
                        cuSync();
                        ddToggleRemoveAll('dd-custom-removeall', cuItems.length > 0);
                    };
                    ddWireRemoveAll('dd-custom-removeall', function () { cuItems = []; cuRender(); });
                    var cuAddNow = function () {
                        var added = false, left = [];
                        cuInput.value.split('\n').forEach(function (line) {
                            var v = cuNormalize(line);
                            if (!v && line.trim()) { left.push(line); }
                            if (v && cuItems.indexOf(v) === -1) { cuItems.push(v); added = true; }
                        });
                        if (added) cuRender();
                        ddLeft(cuInput, left, 'Not added: use a path such as /blog/ on its own line, without spaces.');
                        cuUpdateEntered();
                        cuInput.focus();
                    };
                    cuAdd.addEventListener('click', cuAddNow);
                    cuInput.addEventListener('input', cuUpdateEntered);
                    cuRender();
                    cuUpdateEntered();
                    window.DEVDREDI_REINIT.push(function(){ cuItems = cuStore.value.split('\n').map(function(l){return l.trim();}).filter(Boolean); ddLeft(cuInput, [], ''); cuRender(); cuUpdateEntered(); });
                }

                /* Referring websites: input + Add -> list rows (DESIGN.md 10, same look/logic as Custom URLs), store = referrer_list */
                var rfInput = document.getElementById('dd-ref-input');
                var rfAdd = document.getElementById('dd-ref-add');
                var rfList = document.getElementById('dd-ref-selected');
                var rfStore = document.getElementById('dd-referrer-list');
                var rfEntered = document.getElementById('dd-ref-entered');
                if (rfInput && rfAdd && rfList && rfStore) {
                    // Mirrors devdredi_referrer_list(): lower case, no scheme, no path or query, no www., letters digits dots hyphens and underscores (app names have them).
                    var rfNormalize = function (raw) {
                        var v = (raw || '').trim().toLowerCase();
                        v = v.replace(/^[a-z][a-z0-9+.-]*:\/\//, '').replace(/[\/?#].*$/, '').replace(/^www\./, '');
                        return /[^a-z0-9._\-]/.test(v) ? '' : v.replace(/^\.+|\.+$/g, ''); // a line that would lose a letter is no address
                    };
                    var rfParse = function (text) {
                        var out = [];
                        (text || '').split('\n').forEach(function (l) { var v = rfNormalize(l); if (v && out.indexOf(v) === -1) out.push(v); });
                        return out;
                    };
                    var rfItems = rfParse(rfStore.value);
                    // Redirects per entry: a domain sums its host and subdomains, a word every referring host containing it.
                    var rfHits = function (entry) {
                        if (entry.indexOf('.') !== -1) return window.ddRefCount ? window.ddRefCount(entry) : 0;
                        var m = (window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.referrer) || {}, t = 0;
                        for (var h in m) { if (h.indexOf(entry) !== -1) { t += (parseInt(m[h], 10) || 0); } }
                        return t;
                    };
                    var rfUpdateEntered = function () { if (rfEntered) rfEntered.textContent = rfParse(rfInput.value).length; };
                    var rfRender = function () {
                        rfList.innerHTML = '';
                        rfStore.value = rfItems.join('\n');
                        ddToggleRemoveAll('dd-ref-removeall', rfItems.length > 0);
                        if (!rfItems.length) return;
                        var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                        var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = 'Referring Websites (' + rfItems.length + ')';
                        wrap.appendChild(head);
                        rfItems.forEach(function (entry) {
                            var row = document.createElement('div'); row.className = 'dd-sel-row';
                            var info = document.createElement('span'); info.textContent = entry; info.style.minWidth = '0';
                            var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                            var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                            var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String(rfHits(entry)); hits.appendChild(hitsNum);
                            var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                            x.addEventListener('click', function () { rfItems = rfItems.filter(function (e) { return e !== entry; }); rfRender(); });
                            actions.appendChild(hits); actions.appendChild(x);
                            row.appendChild(info); row.appendChild(actions);
                            wrap.appendChild(row);
                        });
                        rfList.appendChild(wrap);
                    };
                    ddWireRemoveAll('dd-ref-removeall', function () { rfItems = []; rfRender(); });
                    var rfAddNow = function () {
                        rfParse(rfInput.value).forEach(function (v) { if (rfItems.indexOf(v) === -1) rfItems.push(v); });
                        rfRender();
                        ddLeft(rfInput, rfInput.value.split('\n').filter(function (l) { return l.trim() && !rfNormalize(l); }), 'Not added: use a domain (reddit.com) or a word (reddit), one per line, letters, digits, dots and hyphens only.');
                        rfUpdateEntered();
                    };
                    rfAdd.addEventListener('click', function () { rfAddNow(); rfInput.focus(); });
                    rfInput.addEventListener('input', rfUpdateEntered);
                    // Typed but not added yet: Save keeps it instead of dropping it.
                    if (rfInput.form) { rfInput.form.addEventListener('submit', function () { if (rfInput.value.trim()) { rfAddNow(); } }); }
                    rfRender();
                    rfUpdateEntered();
                    window.DEVDREDI_REINIT.push(function () { rfItems = rfParse(rfStore.value); ddLeft(rfInput, [], ''); rfRender(); rfUpdateEntered(); });
                }

                /* Provided links: input + Add -> list rows (same look/logic as Custom URLs), store = links_list */
                var pvInput = document.getElementById('dd-prov-input');
                var pvAdd = document.getElementById('dd-prov-add');
                var pvList = document.getElementById('dd-prov-selected');
                var pvStore = document.getElementById('dd-destlinks-field');
                var pvEntered = document.getElementById('dd-prov-entered');
                if (pvInput && pvAdd && pvList && pvStore) {
                    var pvItems = pvStore.value.split('\n').map(function (l) { return l.trim(); }).filter(isLink);
                    var pvSync = function () { pvStore.value = pvItems.join('\n'); };
                    var pvUpdateEntered = function () { if (pvEntered) pvEntered.textContent = pvInput.value.split('\n').filter(isDest).length; };
                    var pvRender = function () {
                        pvList.innerHTML = '';
                        if (pvItems.length) {
                            var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                            var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = 'Destination URLs (' + pvItems.length + ')';
                            wrap.appendChild(head);
                            pvItems.forEach(function (url, idx) {
                                var row = document.createElement('div'); row.className = 'dd-sel-row'; row.setAttribute('draggable', 'true'); row.dataset.idx = idx;
                                var handle = document.createElement('span'); handle.className = 'dashicons dashicons-menu dd-sel-drag'; handle.title = 'Drag to reorder';
                                var info = document.createElement('span'); info.textContent = url; info.style.minWidth = '0'; info.style.flex = '1';
                                var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                                var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                                var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String((window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.dest && window.DEVDREDI_COUNTS.dest[url]) || 0); hits.appendChild(hitsNum);
                                var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                                x.addEventListener('click', function () { pvItems = pvItems.filter(function (u) { return u !== url; }); pvRender(); });
                                actions.appendChild(hits); actions.appendChild(x);
                                row.appendChild(handle); row.appendChild(info); row.appendChild(actions);
                                wrap.appendChild(row);
                            });
                            // HTML5 drag-drop reorder (reorders pvItems by row position).
                            var pvDrag = null;
                            wrap.addEventListener('dragstart', function (e) { var r = e.target.closest('.dd-sel-row'); if (!r) return; pvDrag = r; r.style.opacity = '0.5'; if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move'; });
                            wrap.addEventListener('dragend', function () { if (pvDrag) pvDrag.style.opacity = ''; pvDrag = null; });
                            wrap.addEventListener('dragover', function (e) {
                                e.preventDefault(); if (!pvDrag) return;
                                var rows = [].slice.call(wrap.querySelectorAll('.dd-sel-row:not([style*="opacity"])'));
                                var after = null, closest = -Infinity;
                                rows.forEach(function (c) { var b = c.getBoundingClientRect(); var off = e.clientY - b.top - b.height / 2; if (off < 0 && off > closest) { closest = off; after = c; } });
                                if (after == null) wrap.appendChild(pvDrag); else wrap.insertBefore(pvDrag, after);
                            });
                            wrap.addEventListener('drop', function (e) {
                                e.preventDefault();
                                var order = [].slice.call(wrap.querySelectorAll('.dd-sel-row')).map(function (r) { return pvItems[parseInt(r.dataset.idx, 10)]; });
                                pvItems = order; pvRender();
                            });
                            pvList.appendChild(wrap);
                        }
                        pvSync();
                        ddToggleRemoveAll('dd-prov-removeall', pvItems.length > 0);
                    };
                    ddWireRemoveAll('dd-prov-removeall', function () { pvItems = []; pvRender(); });
                    pvAdd.addEventListener('click', function () {
                        var added = false, left = [];
                        pvInput.value.split('\n').forEach(function (line) {
                            var v = line.trim();
                            if (v && !isDest(v)) { left.push(line); }
                            if (isDest(v) && pvItems.indexOf(v) === -1) { pvItems.push(v); added = true; }
                        });
                        if (added) pvRender();
                        ddLeft(pvInput, left, 'Not added: use a web address such as https://example.com/landing on its own line, without spaces. A path alone (/landing) is not enough.');
                        pvUpdateEntered();
                        pvInput.focus();
                    });
                    pvInput.addEventListener('input', pvUpdateEntered);
                    pvRender();
                    pvUpdateEntered();
                    window.DEVDREDI_REINIT.push(function(){ pvItems = pvStore.value.split('\n').map(function(l){return l.trim();}).filter(isLink); ddLeft(pvInput, [], ''); pvRender(); pvUpdateEntered(); });
                }

                /* Link/Button Contains: input + Add -> list rows (same look/logic as Destination URLs). Entries are URL fragments. */
                var plcInput = document.getElementById('dd-plc-input');
                var plcAdd = document.getElementById('dd-plc-add');
                var plcList = document.getElementById('dd-plc-selected');
                var plcStore = document.getElementById('dd-plc-store');
                var plcEntered = document.getElementById('dd-plc-entered');
                if (plcInput && plcAdd && plcList && plcStore) {
                    var plcOk = function (s) { s = s.trim(); return s !== '' && !/[\s|]/.test(s); };
                    // Each item = { frag, nth } stored per line as "frag|nth" (nth = which matching link on the page).
                    var plcParse = function (line) {
                        var parts = line.split('|');
                        var frag = (parts[0] || '').trim();
                        var nth = parseInt(parts[1], 10); if (!(nth >= 1)) nth = 1; // a stored line always has a number
                        return { frag: frag, nth: nth };
                    };
                    var plcItems = plcStore.value.split('\n').map(plcParse).filter(function (i) { return plcOk(i.frag); });
                    var plcSync = function () { plcStore.value = plcItems.map(function (i) { return i.frag + '|' + i.nth; }).join('\n'); };
                    var plcUpdateEntered = function () { if (plcEntered) plcEntered.textContent = plcInput.value.split('\n').filter(plcOk).length; };
                    var plcRender = function () {
                        plcList.innerHTML = '';
                        if (plcItems.length) {
                            var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                            var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = 'Selected Link/Button Patterns (' + plcItems.length + ')';
                            wrap.appendChild(head);
                            plcItems.forEach(function (item, idx) {
                                var row = document.createElement('div'); row.className = 'dd-sel-row'; row.setAttribute('draggable', 'true'); row.dataset.idx = idx;
                                var handle = document.createElement('span'); handle.className = 'dashicons dashicons-menu dd-sel-drag'; handle.title = 'Drag to set priority';
                                var pri = document.createElement('span'); pri.className = 'dd-sel-pri'; pri.textContent = 'Priority #' + (idx + 1);
                                var info = document.createElement('span'); info.textContent = item.frag; info.style.minWidth = '0'; info.style.flex = '1';
                                var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                                var nthWrap = document.createElement('span'); nthWrap.className = 'dd-sel-nth';
                                nthWrap.appendChild(document.createTextNode('link #'));
                                var nthInput = document.createElement('input'); nthInput.type = 'number'; nthInput.min = '1'; nthInput.step = '1'; nthInput.required = true; nthInput.value = item.nth; nthInput.title = 'Which matching link/button on the page to use (1 = first)';
                                nthInput.addEventListener('change', function () { item.nth = nthInput.value; plcSync(); }); // as typed: Save points at a wrong number, the server corrects one that is hidden
                                nthInput.addEventListener('mousedown', function (e) { e.stopPropagation(); });
                                nthInput.setAttribute('draggable', 'false');
                                nthWrap.appendChild(nthInput);
                                nthWrap.appendChild(document.createTextNode(' on the page'));
                                var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                                var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String((window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.found && window.DEVDREDI_COUNTS.found[item.frag]) || 0); hits.appendChild(hitsNum);
                                var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                                x.addEventListener('click', function () { plcItems.splice(idx, 1); plcRender(); });
                                actions.appendChild(nthWrap); actions.appendChild(hits); actions.appendChild(x);
                                row.appendChild(handle); row.appendChild(pri); row.appendChild(info); row.appendChild(actions);
                                wrap.appendChild(row);
                            });
                            // HTML5 drag-drop reorder = priority (top = #1, opened first).
                            var plcDrag = null;
                            wrap.addEventListener('dragstart', function (e) { var r = e.target.closest('.dd-sel-row'); if (!r) return; plcDrag = r; r.style.opacity = '0.5'; if (e.dataTransfer) e.dataTransfer.effectAllowed = 'move'; });
                            wrap.addEventListener('dragend', function () { if (plcDrag) plcDrag.style.opacity = ''; plcDrag = null; });
                            wrap.addEventListener('dragover', function (e) {
                                e.preventDefault(); if (!plcDrag) return;
                                var rows = [].slice.call(wrap.querySelectorAll('.dd-sel-row:not([style*="opacity"])'));
                                var after = null, closest = -Infinity;
                                rows.forEach(function (c) { var b = c.getBoundingClientRect(); var off = e.clientY - b.top - b.height / 2; if (off < 0 && off > closest) { closest = off; after = c; } });
                                if (after == null) wrap.appendChild(plcDrag); else wrap.insertBefore(plcDrag, after);
                            });
                            wrap.addEventListener('drop', function (e) {
                                e.preventDefault();
                                plcItems = [].slice.call(wrap.querySelectorAll('.dd-sel-row')).map(function (r) { return plcItems[parseInt(r.dataset.idx, 10)]; });
                                plcRender();
                            });
                            plcList.appendChild(wrap);
                        }
                        plcSync();
                        ddToggleRemoveAll('dd-plc-removeall', plcItems.length > 0);
                    };
                    ddWireRemoveAll('dd-plc-removeall', function () { plcItems = []; plcRender(); });
                    plcAdd.addEventListener('click', function () {
                        var added = false, left = [];
                        plcInput.value.split('\n').forEach(function (line) {
                            var v = line.trim();
                            if (v && !plcOk(v)) { left.push(line); }
                            if (plcOk(v) && !plcItems.some(function (i) { return i.frag === v; })) { plcItems.push({ frag: v, nth: 1 }); added = true; }
                        });
                        if (added) plcRender();
                        ddLeft(plcInput, left, 'Not added: use a part of a link such as amazon.com, one per line, without spaces and without the | sign.');
                        plcUpdateEntered();
                        plcInput.focus();
                    });
                    plcInput.addEventListener('input', plcUpdateEntered);
                    plcRender();
                    plcUpdateEntered();
                    window.DEVDREDI_REINIT.push(function(){ plcItems = plcStore.value.split('\n').map(plcParse).filter(function(i){return plcOk(i.frag);}); ddLeft(plcInput, [], ''); plcRender(); plcUpdateEntered(); });
                }

                /* Transit: one domain only. Add validates the domain, then shows Edit/Remove. Store = transit_domain */
                var trInput = document.getElementById('dd-transit-input');
                var trAdd = document.getElementById('dd-transit-add');
                var trEntry = document.getElementById('dd-transit-entry');
                var trSelected = document.getElementById('dd-transit-selected');
                var trStore = document.getElementById('dd-transit-store');
                var trError = document.getElementById('dd-transit-error');
                var trRedirects = <?php echo intval(devdredi_get_setting('user_redirects_count', 0)); ?>;
                if (trInput && trAdd && trEntry && trSelected && trStore) {
                    var trNormalize = function (raw) {
                        var v = (raw || '').trim().toLowerCase();
                        v = v.replace(/^[a-z][a-z0-9+.-]*:\/\//i, '').replace(/^\/\//, '').replace(/^www\./i, '');
                        v = v.split('/')[0].split('?')[0].split('#')[0];
                        return v;
                    };
                    var trValid = function (host) { return /^([a-z0-9](-?[a-z0-9])*\.)+[a-z]{2,}$/.test(host); };
                    // Locked state = a styled card (domain + Redirects count + Edit + Remove); entry row hidden.
                    var trLock = function (domain) {
                        trEntry.style.display = 'none';
                        trSelected.innerHTML = '';
                        var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                        var row = document.createElement('div'); row.className = 'dd-sel-row';
                        var info = document.createElement('span'); info.textContent = domain; info.style.minWidth = '0'; info.style.fontWeight = '600';
                        var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '10px'; actions.style.flexShrink = '0';
                        var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                        var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = trRedirects; hits.appendChild(hitsNum);
                        var edit = document.createElement('span'); edit.className = 'dd-sel-edit'; edit.textContent = 'Edit';
                        edit.addEventListener('click', function () { trStore.value = ''; trUnlock(true); });
                        var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                        x.addEventListener('click', function () { trStore.value = ''; trInput.value = ''; trUnlock(true); });
                        actions.appendChild(hits); actions.appendChild(edit); actions.appendChild(x);
                        row.appendChild(info); row.appendChild(actions);
                        wrap.appendChild(row); trSelected.appendChild(wrap);
                    };
                    var trUnlock = function (focus) {
                        trSelected.innerHTML = '';
                        trEntry.style.display = 'flex';
                        if (focus) trInput.focus();
                    };
                    var trAddNow = function () {
                        var host = trNormalize(trInput.value);
                        if (!trValid(host)) {
                            if (trError) { trError.textContent = 'Enter a valid domain, e.g. otherdomain.com'; trError.style.display = 'block'; }
                            return;
                        }
                        if (trError) trError.style.display = 'none';
                        trInput.value = host;
                        trStore.value = host;
                        trLock(host);
                    };
                    trAdd.addEventListener('click', trAddNow);
                    trInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); trAddNow(); } });
                    if (trStore.value.trim()) { trInput.value = trStore.value.trim(); trLock(trStore.value.trim()); }
                    window.DEVDREDI_REINIT.push(function(){ var v = trStore.value.trim(); if (v) { trInput.value = v; trLock(v); } else { trInput.value = ''; trUnlock(false); } });
                }

                /* Bypass link: one URL only. Add validates it, then shows Edit/Remove — same as the transit Domain URL. Store = fallback_url */
                var byInput = document.getElementById('dd-bypass-input');
                var byAdd = document.getElementById('dd-bypass-add');
                var byEntry = document.getElementById('dd-bypass-entry');
                var bySelected = document.getElementById('dd-bypass-selected');
                var byStore = document.getElementById('dd-bypass-store');
                var byError = document.getElementById('dd-bypass-error');
                var byBypassed = <?php echo intval(devdredi_get_setting('user_bypass_count', 0)); ?>;
                if (byInput && byAdd && byEntry && bySelected && byStore) {
                    var byNormalize = function (raw) {
                        var v = (raw || '').trim();
                        if (v === '') return '';
                        if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(v)) v = 'https://' + v;
                        return v;
                    };
                    var byValid = function (u) {
                        try { var x = new URL(u); return (x.protocol === 'http:' || x.protocol === 'https:') && x.hostname.indexOf('.') !== -1; }
                        catch (e) { return false; }
                    };
                    var byLock = function (url) {
                        byEntry.style.display = 'none';
                        bySelected.innerHTML = '';
                        var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                        var row = document.createElement('div'); row.className = 'dd-sel-row';
                        var info = document.createElement('span'); info.textContent = url; info.style.minWidth = '0'; info.style.fontWeight = '600'; info.style.wordBreak = 'break-all';
                        var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '10px'; actions.style.flexShrink = '0';
                        var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Bypassed: '));
                        var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = byBypassed; hits.appendChild(hitsNum);
                        var edit = document.createElement('span'); edit.className = 'dd-sel-edit'; edit.textContent = 'Edit';
                        edit.addEventListener('click', function () { byStore.value = ''; byUnlock(true); });
                        var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                        x.addEventListener('click', function () { byStore.value = ''; byInput.value = ''; byUnlock(true); });
                        actions.appendChild(hits); actions.appendChild(edit); actions.appendChild(x);
                        row.appendChild(info); row.appendChild(actions);
                        wrap.appendChild(row); bySelected.appendChild(wrap);
                    };
                    var byUnlock = function (focus) {
                        bySelected.innerHTML = '';
                        byEntry.style.display = 'flex';
                        if (focus) byInput.focus();
                    };
                    var byAddNow = function () {
                        var u = byNormalize(byInput.value);
                        if (!byValid(u)) {
                            if (byError) { byError.textContent = 'Enter a valid URL, e.g. https://google.com'; byError.style.display = 'block'; }
                            return;
                        }
                        if (byError) byError.style.display = 'none';
                        byInput.value = u;
                        byStore.value = u;
                        byLock(u);
                    };
                    byAdd.addEventListener('click', byAddNow);
                    byInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); byAddNow(); } });
                    if (byStore.value.trim()) { byInput.value = byStore.value.trim(); byLock(byStore.value.trim()); }
                    window.DEVDREDI_REINIT.push(function(){ var v = byStore.value.trim(); if (v) { byInput.value = v; byLock(v); } else { byInput.value = ''; byUnlock(false); } });
                }

                /* Selected existing URLs: live search picker (tabs + REST + grouped selection) */
                var DDRM = { url: <?php echo wp_json_encode(rest_url('devdredi/v1/search-content')); ?>, nonce: <?php echo wp_json_encode(wp_create_nonce('wp_rest')); ?> };
                var pkSearch = document.getElementById('dd-pick-search');
                var pkResults = document.getElementById('dd-pick-results');
                var pkSelected = document.getElementById('dd-pick-selected');
                var pkStore = document.getElementById('dd-pick-store');
                var pkMeta = document.getElementById('dd-pick-meta');
                var pkTabs = document.querySelectorAll('.dd-pick-tab');
                if (pkSearch && pkResults && pkSelected && pkStore && pkMeta) {
                    var pkType = 'category';
                    var pkTimer = null;
                    var pkLast = [];
                    var pkTotal = null; // how many pages/posts the open tab matches in all; the list shows at most 100 (1.5.8)
                    var items = [];
                    try { items = JSON.parse(pkMeta.value || '[]') || []; } catch (e) { items = []; }
                    var GROUPS = [{ type: 'category', title: 'Selected Categories' }, { type: 'page', title: 'Selected Pages' }, { type: 'post', title: 'Selected Posts' }];

                    function pkSync() {
                        pkStore.value = items.map(function (i) { return i.url; }).join('\n');
                        pkMeta.value = JSON.stringify(items);
                    }
                    function pkHas(url) { return items.some(function (i) { return i.url === url; }); }
                    function pkAdd(label, url, type) { if (!url || pkHas(url)) return; items.push({ label: label, url: url, type: type }); pkSync(); pkRenderSelected(); }
                    function pkRemove(url) { items = items.filter(function (i) { return i.url !== url; }); pkSync(); pkRenderSelected(); }

                    function pkRenderSelected() {
                        pkSelected.innerHTML = '';
                        GROUPS.forEach(function (g) {
                            var rows = items.filter(function (i) { return i.type === g.type; });
                            if (!rows.length) return;
                            var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                            var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = g.title + ' (' + rows.length + ')';
                            wrap.appendChild(head);
                            rows.forEach(function (i) {
                                var row = document.createElement('div'); row.className = 'dd-sel-row';
                                var info = document.createElement('span'); info.style.display = 'flex'; info.style.flexDirection = 'column'; info.style.minWidth = '0';
                                var title = document.createElement('span'); title.textContent = i.label; title.style.fontWeight = '600';
                                var slug = document.createElement('span'); slug.textContent = i.url; slug.style.color = '#4b5563'; slug.style.fontSize = '12px';
                                info.appendChild(title); info.appendChild(slug);
                                var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                                var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                                var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String(window.ddSourceCount ? window.ddSourceCount(i.url) : (i.redirects || 0)); hits.appendChild(hitsNum);
                                var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                                x.addEventListener('click', function () { pkRemove(i.url); pkRenderResults(pkLast, pkTotal); });
                                actions.appendChild(hits); actions.appendChild(x);
                                row.appendChild(info); row.appendChild(actions);
                                wrap.appendChild(row);
                            });
                            pkSelected.appendChild(wrap);
                        });
                        ddToggleRemoveAll('dd-pick-removeall', items.length > 0);
                    }
                    ddWireRemoveAll('dd-pick-removeall', function () { items = []; pkSync(); pkRenderSelected(); pkRenderResults(pkLast, pkTotal); });
                    pkRenderSelected();

                    function pkResultsHead() {
                        var hdr = document.createElement('div');
                        hdr.className = 'dd-pick-head';
                        var label = document.createElement('span'); label.textContent = 'Click items to add — close when done';
                        var close = document.createElement('span'); close.className = 'dd-pick-close'; close.title = 'Close'; close.textContent = '×';
                        close.addEventListener('click', function (e) { e.stopPropagation(); pkResults.style.display = 'none'; });
                        hdr.appendChild(label); hdr.appendChild(close);
                        return hdr;
                    }
                    function pkMark(container, text, q) {
                        container.textContent = '';
                        if (!q) { container.textContent = text; return; }
                        var lower = text.toLowerCase(), ql = q.toLowerCase(), idx = 0, pos;
                        while ((pos = lower.indexOf(ql, idx)) !== -1) {
                            if (pos > idx) container.appendChild(document.createTextNode(text.slice(idx, pos)));
                            var m = document.createElement('mark'); m.className = 'dd-hl'; m.textContent = text.slice(pos, pos + q.length);
                            container.appendChild(m);
                            idx = pos + q.length;
                        }
                        if (idx < text.length) container.appendChild(document.createTextNode(text.slice(idx)));
                    }
                    function pkRenderResults(list, total) {
                        var q = pkSearch.value.trim();
                        pkResults.innerHTML = '';
                        pkResults.appendChild(pkResultsHead());
                        if (!list || !list.length) {
                            var empty = document.createElement('div'); empty.className = 'dd-pick-empty'; empty.textContent = 'No matches.';
                            pkResults.appendChild(empty); pkResults.style.display = 'block'; return;
                        }
                        list.forEach(function (it) {
                            var row = document.createElement('div');
                            row.className = 'dd-dd-opt';
                            var chosen = pkHas(it.value);
                            if (chosen) row.classList.add('is-chosen');
                            var left = document.createElement('span');
                            left.style.display = 'flex'; left.style.flexDirection = 'column'; left.style.minWidth = '0';
                            var title = document.createElement('span'); title.style.fontWeight = '600';
                            pkMark(title, it.label, q);
                            var path = document.createElement('span'); path.style.color = '#4b5563'; path.style.fontSize = '12px';
                            pkMark(path, it.value, q);
                            // A match from another tab says which one it belongs to (the shop page shows up while Categories is open).
                            if (it.other) { path.appendChild(document.createTextNode(' \u00b7 ' + (it.type === 'post' ? 'Post' : (it.type === 'page' ? 'Page' : 'Category')))); }
                            left.appendChild(title); left.appendChild(path);
                            var add = document.createElement('span'); add.className = 'dd-pick-add'; add.textContent = chosen ? 'Added ✓' : 'Add';
                            row.appendChild(left); row.appendChild(add);
                            row.addEventListener('click', function (e) {
                                e.stopPropagation();
                                if (pkHas(it.value)) { pkRemove(it.value); } else { pkAdd(it.label, it.value, it.type || pkType); }
                                pkRenderResults(list, total);
                            });
                            pkResults.appendChild(row);
                        });
                        // More matches than the list holds: say so, or a user with 53 pages thinks page 38 does not exist.
                        var shown = list.filter(function (it) { return !it.other; }).length;
                        if (typeof total === 'number' && total > shown) {
                            var more = document.createElement('div'); more.className = 'dd-pick-empty dd-pick-more';
                            more.textContent = 'Showing ' + shown + ' of ' + total + '. Type to find more.';
                            pkResults.appendChild(more);
                        }
                        pkResults.style.display = 'block';
                    }
                    var pkSeq = 0;
                    function pkFetch() {
                        var q = pkSearch.value.trim();
                        // Only the newest search may fill the list: a slower reply to an older query must not replace it.
                        var seq = ++pkSeq;
                        // Plain permalinks give rest_url() as index.php?rest_route=..., so the query joins with & (a second ? made a 404, 1.4.2).
                        fetch(DDRM.url + (DDRM.url.indexOf('?') === -1 ? '?' : '&') + 'type=' + encodeURIComponent(pkType) + '&q=' + encodeURIComponent(q), { headers: { 'X-WP-Nonce': DDRM.nonce } })
                            .then(function (r) { return r.json(); })
                            .then(function (d) { if (seq !== pkSeq) { return; } pkLast = (d && d.items) ? d.items : []; pkTotal = (d && typeof d.total === 'number') ? d.total : null; pkRenderResults(pkLast, pkTotal); })
                            .catch(function () { pkResults.innerHTML = '<div class="dd-pick-empty">Search failed.</div>'; pkResults.style.display = 'block'; });
                    }
                    pkSearch.addEventListener('input', function () { clearTimeout(pkTimer); pkTimer = setTimeout(pkFetch, 250); });
                    pkSearch.addEventListener('focus', function () { if (pkLast.length) { pkResults.style.display = 'block'; } else { pkFetch(); } });
                    var pkBlock = document.getElementById('rm-picker-block');
                    document.addEventListener('mousedown', function (e) {
                        if (!pkBlock) return;
                        var path = typeof e.composedPath === 'function' ? e.composedPath() : [];
                        if (path.includes(pkBlock) || pkBlock.contains(e.target)) return;
                        pkResults.style.display = 'none';
                    });
                    var selectTab = function (t) {
                        pkTabs.forEach(function (x) { x.classList.remove('is-active'); });
                        t.classList.add('is-active');
                        pkType = t.getAttribute('data-type');
                        pkSearch.placeholder = 'Search ' + (pkType === 'post' ? 'Posts' : pkType === 'category' ? 'Categories' : 'Pages') + '…';
                        // Only refetch/show if the results panel is already open (search field focused).
                        if (pkResults.style.display !== 'none') { pkFetch(); }
                    };
                    pkTabs.forEach(function (t) {
                        // Switch on mousedown and preventDefault so the search field keeps focus
                        // (cursor + typed value) — a plain click handler would blur the input first.
                        t.addEventListener('mousedown', function (e) { e.preventDefault(); selectTab(t); });
                    });
                    window.DEVDREDI_REINIT.push(function(){ try { items = JSON.parse(pkMeta.value || '[]') || []; } catch (e) { items = []; } pkRenderSelected(); if (pkResults) pkResults.style.display = 'none'; });
                }
            });
            <?php }); ?>
            <?php devdredi_admin_js_capture(function () { ?>
            /* Shared DevDome custom dropdown (mirrors PI DumpStyledSelect). Works for any .dd-dd. */
            document.addEventListener('DOMContentLoaded', function () {
                var dds = document.querySelectorAll('.dd-dd');
                function closeAll(except) { dds.forEach(function (d) { if (d !== except) d.classList.remove('is-open'); }); }
                function applyValue(dd, value, fire) {
                    var input = dd.querySelector('input[type="hidden"]');
                    var label = dd.querySelector('.dd-dd-label');
                    var chosen = null;
                    dd.querySelectorAll('.dd-dd-opt').forEach(function (o) {
                        var sel = (o.getAttribute('data-value') === value);
                        o.classList.toggle('is-selected', sel);
                        if (sel) chosen = o;
                    });
                    if (input) input.value = value;
                    if (label && chosen) label.textContent = chosen.textContent;
                    if (fire && input) input.dispatchEvent(new Event('change', { bubbles: true }));
                }
                dds.forEach(function (dd) {
                    var trigger = dd.querySelector('.dd-dd-trigger');
                    if (!trigger) return;
                    trigger.addEventListener('click', function (e) {
                        e.stopPropagation();
                        var willOpen = !dd.classList.contains('is-open');
                        closeAll(dd);
                        dd.classList.toggle('is-open', willOpen);
                    });
                    dd.querySelectorAll('.dd-dd-opt').forEach(function (opt) {
                        opt.addEventListener('click', function (e) {
                            e.stopPropagation();
                            applyValue(dd, opt.getAttribute('data-value'), true);
                            dd.classList.remove('is-open');
                        });
                    });
                });
                document.addEventListener('click', function () { closeAll(null); });
                /* Programmatic setter so other scripts can drive a dropdown (e.g. force redirect_type = js). */
                window.ddSetSelect = function (name, value) {
                    var dd = document.querySelector('.dd-dd[data-name="' + name + '"]');
                    if (dd) applyValue(dd, value, true);
                };
            });
            <?php }); ?>
            

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-randomize dd-ico"></span>
                    <h2 class="dd-h2">Redirect Setup</h2>
                </div>
                <div class="dd-card">
            <table class="form-table" style="margin-top:8px;">
                <tr>
                    <th>What To Redirect</th>
                    <td>
                        <div class="flex flex-col gap-2.5 items-start" role="radiogroup" aria-label="What to redirect">
                            <div>
                                <label class="dd-opt"><input type="radio" name="what_to_redirect" value="entire_website" <?php checked(!in_array($what_to_redirect, array('selected_existing', 'custom_urls', 'all_404', 'referrer'), true)); ?>> Entire website</label>
                                <p class="dd-hint">Run this rule on every public page of your site.</p>
                            </div>
                            <div>
                                <label class="dd-opt"><input type="radio" name="what_to_redirect" value="selected_existing" <?php checked($what_to_redirect === 'selected_existing'); ?>> Selected existing URLs</label>
                                <p class="dd-hint">Search and add pages, posts, or categories that already exist on your site.</p>
                            </div>
                            <div>
                                <label class="dd-opt"><input type="radio" name="what_to_redirect" value="custom_urls" <?php checked($what_to_redirect === 'custom_urls'); ?>> Custom URLs</label>
                                <p class="dd-hint">Use this for exact URL paths, whether the page exists or not.</p>
                            </div>
                            <div>
                                <label class="dd-opt"><input type="radio" name="what_to_redirect" value="referrer" <?php checked($what_to_redirect === 'referrer'); ?>> Referring websites</label>
                                <p class="dd-hint">Redirect only visitors who arrive from the websites you list. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">A domain (reddit.com) covers that site and its subdomains; a word (reddit) covers every referring site whose address contains it. Works on cached pages too.</span></span></p>
                            </div>
                            <div>
                                <label class="dd-opt"><input type="radio" name="what_to_redirect" value="all_404" <?php checked($what_to_redirect === 'all_404'); ?>> All 404's</label>
                                <p class="dd-hint">Use this when you want to redirect every not-found page on your site.</p>
                            </div>
                        </div>
                    </td>
                </tr>
                <tr id="dd-row-outside"<?php echo ($what_to_redirect === 'referrer') ? ' style="display:none;"' : ''; ?>>
                    <th>Arriving From Outside</th>
                    <td>
                        <label>
                            <input type="checkbox" name="outside_only" id="dd-outside-only" value="1" <?php checked((int) devdredi_get_setting('outside_only', 0), 1); ?>>
                            Only visitors arriving from outside
                        </label>
                        <p class="dd-hint">Redirect a visitor who lands here from another website or with no referrer; a visitor moving between pages of this site stays. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Arriving from outside means the referrer is another site, or there is none at all (typed address, bookmark, a browser that hides the referrer). Coming from a page of this site never counts. Works on cached pages through a small footer script that reloads the landing once. Referring websites rules already work this way.</span></span></p>
                    </td>
                </tr>
                <?php $ref_pick = ($what_to_redirect === 'referrer' && (int) devdredi_get_setting('referrer_only_selected', 0) === 1); ?>
                <tr id="dd-row-referrer"<?php echo ($what_to_redirect === 'referrer') ? '' : ' style="display:none;"'; ?>>
                    <th>Referring Websites</th>
                    <td>
                        <div style="display:flex; gap:8px; align-items:flex-start;">
                            <textarea name="dd_ref_input" id="dd-ref-input" rows="3" class="dd-textarea" placeholder="e.g. reddit or facebook.com, one per line" autocomplete="off" style="flex:1;"></textarea>
                            <button type="button" id="dd-ref-add" class="dd-list-addbtn">Add</button>
                        </div>
                        <small style="display:block;margin-top:8px;"><span id="dd-ref-entered">0</span> website(s) entered</small>
                        <div id="dd-ref-selected" style="margin-top:10px;"></div>
                        <div class="dd-removeall" id="dd-ref-removeall" style="display:none;">
                            <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                            <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                        </div>
                        <textarea name="referrer_list" id="dd-referrer-list" style="display:none;"><?php echo esc_textarea((string) devdredi_get_setting('referrer_list', '')); ?></textarea>
                        <p class="dd-hint">A domain (facebook.com) matches that site and its subdomains. A word (reddit) matches any referring site whose address contains it. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">The referrer is what the visitor's browser reports. Some sites and apps send none, and those visitors are never redirected by this rule. Visitors coming from your own site never count.</span></span></p>
                        <label style="display:block; margin-top:12px;">
                            <input type="checkbox" name="referrer_only_selected" id="dd-ref-only-selected" value="1" <?php checked((int) devdredi_get_setting('referrer_only_selected', 0), 1); ?>>
                            Only on selected pages
                        </label>
                        <p class="dd-hint">Pick the categories, pages or posts under URLs To Redirect. Visitors from these websites are redirected only there. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Unticked, the rule redirects these visitors on every page. A picked category covers every post in it and in its subcategories, a picked product category or shop archive every product in it.</span></span></p>
                        <label style="display:block; margin-top:12px;">
                            <input type="checkbox" name="referrer_utm_scan" value="1" <?php checked((int) devdredi_get_setting('referrer_utm_scan', 0), 1); ?>>
                            Also match the link's UTM source
                        </label>
                        <p class="dd-hint">For sources that send no referrer, such as apps. Tag your own link, for example ?utm_source=reddit.com. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">The rule also fires when the address carries a utm_source equal to one of the websites above: reddit.com is matched by ?utm_source=reddit.com and by ?utm_source=reddit. A UTM source is a label anyone can put on a link, so it is not proof of where the visitor came from.</span></span></p>
                    </td>
                </tr>
                <tr id="dd-row-targetpages"<?php echo (in_array($what_to_redirect, array('selected_existing', 'custom_urls'), true) || $ref_pick) ? '' : ' style="display:none;"'; ?>>
                    <th>URLs To Redirect</th>
                    <td>
                        <!-- Selected existing URLs: live search picker (tabs + REST + chips) -->
                        <div id="rm-picker-block" style="<?php echo ($what_to_redirect === 'selected_existing' || $ref_pick) ? '' : 'display:none;'; ?>">
                            <div style="display:flex; gap:6px; margin-bottom:8px;">
                                <button type="button" class="dd-pick-tab is-active" data-type="category">Categories</button>
                                <button type="button" class="dd-pick-tab" data-type="page">Pages</button>
                                <button type="button" class="dd-pick-tab" data-type="post">Posts</button>
                            </div>
                            <div style="position:relative;">
                                <input type="text" id="dd-pick-search" placeholder="Search Categories&hellip;" autocomplete="off" style="width:100%;">
                                <div class="dd-dd-panel" id="dd-pick-results" style="display:none; position:absolute; left:0; right:0; top:calc(100% + 4px); z-index:20; max-height:274px; overflow:auto;"></div>
                            </div>
                            <div id="dd-pick-selected" style="margin-top:10px;"></div>
                            <div class="dd-removeall" id="dd-pick-removeall" style="display:none;">
                                <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                                <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                            </div>
                            <textarea name="selected_links_list" id="dd-pick-store" style="display:none;"><?php echo esc_textarea($selected_links_list); ?></textarea>
                            <textarea name="selected_links_meta" id="dd-pick-meta" style="display:none;"><?php echo esc_textarea($selected_links_meta); ?></textarea>
                        </div>
                        <!-- Custom URLs: input + Add -> list (same logic/style as the picker) -->
                        <div id="devdredi-custom-block" style="<?php echo ($what_to_redirect === 'custom_urls') ? '' : 'display:none;'; ?>">
                            <div style="display:flex; gap:8px; align-items:flex-start;">
                                <textarea name="dd_custom_input" id="dd-custom-input" rows="3" class="dd-textarea" placeholder="e.g. /blog/ or /blog/best-headphones/ — one per line" autocomplete="off" style="flex:1;"></textarea>
                                <button type="button" id="dd-custom-add">Add</button>
                            </div>
                            <small id="devdredi-custom-count" style="display:block;margin-top:8px;"><span id="dd-custom-count">0</span> link(s) entered</small>
                            <?php if (!empty($GLOBALS['devdredi_bad_patterns'])) : ?><p class="dd-hint" style="color:#b91c1c;font-weight:600;"><?php
                            /* translators: %d: number of custom URL patterns that were not valid regular expressions. */
                            echo esc_html(sprintf(_n('%d pattern was not a valid regular expression and was not saved.', '%d patterns were not valid regular expressions and were not saved.', (int) $GLOBALS['devdredi_bad_patterns'], 'devdome-redirect-manager'), (int) $GLOBALS['devdredi_bad_patterns'])); ?></p><?php endif; ?>
                            <p class="dd-hint">A path ending with / also covers everything under it: /blog/ redirects /blog/ and every /blog/... page. Without the slash only that exact path redirects. Patterns: start a line with ^ for a regular expression (matched against the path and query, for example ^/blog/(\d+)$), or use * as a wildcard (/docs/*). In a Provided Link, $1 inserts what the first group or * matched.</p>
                            <div id="dd-custom-selected" style="margin-top:10px;"></div>
                            <div class="dd-removeall" id="dd-custom-removeall" style="display:none;">
                                <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                                <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                            </div>
                            <textarea name="custom_links_list" id="dd-custom-store" style="display:none;"><?php echo esc_textarea($custom_links_list); ?></textarea>
                        </div>
                    </td>
                </tr>
                <tr>
                    <th>Redirect Method</th>
                    <td>
                        <?php
                        $rt_labels = array(
                            'js'   => 'JavaScript Redirect',
                            '301'  => '301 Permanent Redirect',
                            '302'  => '302 Temporary Redirect',
                            '307'  => '307 Temporary Redirect',
                            '308'  => '308 Permanent Redirect',
                            '410'  => '410 Gone (page removed)',
                            'meta' => 'Meta Refresh Redirect',
                        );
                        $rt = isset($rt_labels[$redirect_type]) ? $redirect_type : 'js';
                        $rt_sel = function ($v) use ($rt) { return $rt === $v ? ' is-selected' : ''; };
                        ?>
                        <div class="dd-dd w-64" data-name="redirect_type">
                            <input type="hidden" name="redirect_type" value="<?php echo esc_attr($rt); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo esc_html($rt_labels[$rt]); ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-group">Basic</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('js') ); ?>" data-value="js">JavaScript Redirect</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('301') ); ?>" data-value="301">301 Permanent Redirect</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('302') ); ?>" data-value="302">302 Temporary Redirect</div>
                                <div class="dd-dd-group">Advanced</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('307') ); ?>" data-value="307">307 Temporary Redirect</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('308') ); ?>" data-value="308">308 Permanent Redirect</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('410') ); ?>" data-value="410">410 Gone (page removed)</div>
                                <div class="dd-dd-opt<?php echo esc_attr( $rt_sel('meta') ); ?>" data-value="meta">Meta Refresh Redirect</div>
                            </div>
                        </div>
                    </td>
                </tr>
            </table>


            <table class="form-table">

                <?php
                /* Redirect To — decides where the destination URLs come from (UI mockup; not yet wired). */
                $rs_labels = array(
                    'provided' => 'To provided links',
                    'found'    => 'To links or buttons on the page',
                    'transit'  => 'To same path on another domain',
                );
                $rs_hints = array(
                    'provided' => 'Send traffic to the destination URLs you enter below.',
                    'found'    => 'Finds your entered link or button already on the page and sends traffic there. Example: enter amazon.com to use the first Amazon link/button found on that page.',
                    'transit'  => 'Keep the same URL path, but send it to another domain. Example: yoursite.com/post/123 → otherdomain.com/post/123.',
                );
                $redirect_source = devdredi_get_setting('redirect_source', 'provided');
                if (!isset($rs_labels[$redirect_source])) { $redirect_source = 'provided'; }
                $rs_opt = function ($v) use ($redirect_source) { return $redirect_source === $v ? ' is-selected' : ''; };
                ?>
                <tr>
                    <th>Where To Send Traffic</th>
                    <td>
                        <div class="flex flex-col gap-2.5 items-start">
                            <?php foreach ($rs_labels as $rsv => $rslabel): ?>
                            <div data-rs="<?php echo esc_attr($rsv); ?>"<?php echo ($rsv === 'found' && $what_to_redirect === 'all_404') ? ' style="display:none;"' : ''; ?>>
                                <label class="dd-opt"><input type="radio" name="redirect_source" value="<?php echo esc_attr($rsv); ?>" <?php checked($redirect_source, $rsv); ?>> <?php echo esc_html($rslabel); ?></label>
                                <p class="dd-hint"><?php echo esc_html($rs_hints[$rsv]); ?></p>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </td>
                </tr>

                <tr id="dd-row-destlinks"<?php echo ($redirect_source === 'found') ? ' style="display:none;"' : ''; ?>>
                    <th>
                        <span id="dd-destlinks-label"><?php echo ($redirect_source === 'transit') ? 'Domain URL' : 'Destination URLs'; ?></span>
                        <span id="dd-destlinks-tip" class="dd-tip"<?php echo ($redirect_source === 'transit') ? '' : ' style="display:none;"'; ?>><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Keep the same URL path, but send it to this domain (e.g. yoursite.com/post/123 → otherdomain.com/post/123).</span></span>
                    </th>
                    <td>
                        <!-- Provided links: input + Add -> list (same logic/style as Custom URLs) -->
                        <div id="rm-provided-block" style="<?php echo ($redirect_source === 'transit') ? 'display:none;' : ''; ?>">
                            <div style="display:flex; gap:8px; align-items:flex-start;">
                                <textarea name="dd_prov_input" id="dd-prov-input" rows="3" class="dd-textarea" placeholder="e.g. example.com or https://example.com/landing — one per line" autocomplete="off" style="flex:1;"></textarea>
                                <button type="button" id="dd-prov-add" class="dd-list-addbtn">Add</button>
                            </div>
                            <small id="dd-prov-count" style="display:block;margin-top:8px;"><span id="dd-prov-entered">0</span> link(s) entered</small>
                            <div id="dd-prov-selected" style="margin-top:10px;"></div>
                            <div class="dd-removeall" id="dd-prov-removeall" style="display:none;">
                                <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                                <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                            </div>
                        </div>
                        <!-- Transit: one domain only, add + validate, then edit/remove -->
                        <div id="rm-transit-block" style="<?php echo ($redirect_source === 'transit') ? '' : 'display:none;'; ?>">
                            <div id="dd-transit-entry" style="display:flex; gap:8px; align-items:center;">
                                <input type="text" name="dd_transit_input" id="dd-transit-input" placeholder="otherdomain.com" autocomplete="off" style="flex:1;">
                                <button type="button" id="dd-transit-add" class="dd-list-addbtn">Add</button>
                            </div>
                            <small id="dd-transit-error" style="display:none;margin-top:6px;color:#ef4444;font-size:12px;"></small>
                            <div id="dd-transit-selected"></div>
                        </div>
                        <textarea name="links_list" id="dd-destlinks-field" style="display:none;"><?php echo esc_textarea($links_list); ?></textarea>
                        <input type="hidden" name="transit_domain" id="dd-transit-store" value="<?php echo esc_attr(devdredi_get_setting('transit_domain', '')); ?>">
                    </td>
                </tr>

                <tr id="dd-row-pagelinks"<?php echo ($redirect_source === 'found') ? '' : ' style="display:none;"'; ?>>
                    <th>Find Links/Buttons Containing</th>
                    <td>
                        <div style="display:flex; gap:8px; align-items:flex-start;">
                            <textarea name="dd_plc_input" id="dd-plc-input" rows="3" class="dd-textarea" placeholder="e.g. amazon.com or ebay.com — one per line" autocomplete="off" style="flex:1;"></textarea>
                            <button type="button" id="dd-plc-add" class="dd-list-addbtn">Add</button>
                        </div>
                        <small id="dd-plc-count" style="display:block;margin-top:8px;"><span id="dd-plc-entered">0</span> link(s) entered</small>
                        <div id="dd-plc-selected" style="margin-top:10px;"></div>
                        <div class="dd-removeall" id="dd-plc-removeall" style="display:none;">
                            <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                            <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                        </div>
                        <textarea name="page_links_contains" id="dd-plc-store" style="display:none;"><?php echo esc_textarea(devdredi_get_setting('page_links_contains', '')); ?></textarea>
                        <p class="dd-hint">A domain such as amazon.com. Only links pointing there are used. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Enter a domain (e.g. amazon.com or ebay.com). Only external links/buttons pointing to that domain are used — internal links on your own site are ignored.</span></span></p>
                    </td>
                </tr>

                <tr id="dd-row-linkorder"<?php echo ($redirect_source === 'provided') ? '' : ' style="display:none;"'; ?>>
                    <th>
                        Link Order
                        </th>
                    <td>
                        <?php
                        $lm_labels = array('sequential' => 'First to last', 'random' => 'Random', 'descending' => 'Weighted distribution');
                        $lm = isset($lm_labels[$links_mode]) ? $links_mode : 'sequential';
                        ?>
                        <div class="dd-dd w-64" data-name="links_mode">
                            <input type="hidden" name="links_mode" value="<?php echo esc_attr($lm); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo esc_html($lm_labels[$lm]); ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-opt<?php echo ($lm === 'sequential') ? ' is-selected' : ''; ?>" data-value="sequential">First to last</div>
                                <div class="dd-dd-opt<?php echo ($lm === 'random') ? ' is-selected' : ''; ?>" data-value="random">Random</div>
                                <div class="dd-dd-opt<?php echo ($lm === 'descending') ? ' is-selected' : ''; ?>" data-value="descending">Weighted distribution</div>
                            </div>
                        </div>
                        <div id="wp-descending-settings" style="display:none;margin-top:14px;">
                            <div style="font-size:12px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.04em;margin-bottom:10px;">Click Distribution</div>
                            <div class="dd-spread">
                                <div class="dd-spread-ends">
                                    <span>First link gets most</span>
                                    <span>Even split</span>
                                    <span>Last link gets most</span>
                                </div>
                                <div class="dd-spread-track">
                                    <span class="dd-spread-tick" style="left:25%;"></span>
                                    <span class="dd-spread-tick" style="left:50%;"></span>
                                    <span class="dd-spread-tick" style="left:75%;"></span>
                                    <input type="range" name="descending_spread" min="0" max="1" step="any" value="<?php echo esc_attr($descending_spread); ?>">
                                </div>
                            </div>
                            <input type="hidden" name="descending_seed" id="wp-descending-seed" value="<?php echo esc_attr($descending_seed); ?>">
                            <div id="wp-descending-preview" style="margin-top:14px;"></div>
                        </div>
                        <p class="dd-hint">How the destinations are used when the rule has more than one URL. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Choose how destination URLs are used when this rule has more than one URL.</span></span></p>
                    </td>
                </tr>
                <tr id="dd-row-repeat"<?php echo ($redirect_source === 'provided') ? '' : ' style="display:none;"'; ?>>
                    <th>
                        Repeat List
                        </th>
                    <td>
                        <label>
                            <input type="checkbox" name="links_repeat" value="1" <?php checked($links_repeat, 1); ?>>
                            Start again when the list ends
                        </label>
                        <p class="dd-hint">Start again from the first URL once the list is used up. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">When all destination URLs have been used, start again from the first URL.</span></span></p>
                    </td>
                </tr>
                <?php
                // Split UI -> existing backend: run_once (never/ip/ip_ua) + revisit_delay.
                //   always  = never           | once = ip/ip_ua, no delay | window = ip/ip_ua + delay
                $rf_freq    = $rm_show['rf_freq'];
                $rf_matchby = $rm_show['rf_matchby'];
                $freq_labels = array('always' => 'Every visit', 'once' => 'Once per visitor', 'window' => 'After a delay');
                $match_labels = array('ip' => 'IP address', 'ip_ua' => 'IP + Browser/Device');
                ?>
                <tr>
                    <th>How often to redirect</th>
                    <td>
                        <input type="hidden" name="run_once" id="dd-run-once" value="<?php echo esc_attr($run_once); ?>">
                        <div class="flex items-center gap-2">
                            <div class="dd-dd w-64" data-name="rf_freq">
                                <input type="hidden" name="rf_freq" value="<?php echo esc_attr($rf_freq); ?>">
                                <div class="dd-dd-trigger" tabindex="0">
                                    <span class="dd-dd-label"><?php echo esc_html($freq_labels[$rf_freq]); ?></span>
                                    <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                                </div>
                                <div class="dd-dd-panel">
                                    <div class="dd-dd-opt<?php echo ($rf_freq === 'always') ? ' is-selected' : ''; ?>" data-value="always">Every visit</div>
                                    <div class="dd-dd-opt<?php echo ($rf_freq === 'once') ? ' is-selected' : ''; ?>" data-value="once">Once per visitor</div>
                                    <div class="dd-dd-opt<?php echo ($rf_freq === 'window') ? ' is-selected' : ''; ?>" data-value="window">After a delay</div>
                                </div>
                            </div>
                            <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box" id="rf-freq-tip"></span></span>
                        </div>
                    </td>
                </tr>
                <tr id="dd-row-matchby"<?php echo ($rf_freq !== 'always') ? '' : ' style="display:none;"'; ?>>
                    <th>
                        Identify visitor using
                        </th>
                    <td>
                        <div class="dd-dd w-64" data-name="rf_matchby">
                            <input type="hidden" name="rf_matchby" value="<?php echo esc_attr($rf_matchby); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo esc_html($match_labels[$rf_matchby]); ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-opt<?php echo ($rf_matchby === 'ip') ? ' is-selected' : ''; ?>" data-value="ip">IP address</div>
                                <div class="dd-dd-opt<?php echo ($rf_matchby === 'ip_ua') ? ' is-selected' : ''; ?>" data-value="ip_ua">IP + Browser/Device</div>
                            </div>
                        </div>
                        <p class="dd-hint">IP alone is looser, IP plus browser and device is stricter. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">How a returning visitor is recognized. IP + Browser/Device is stricter (separate phones, browsers, and computers on the same network count as different visitors).</span></span></p>
                    </td>
                </tr>
                <tr id="dd-row-northuser"<?php echo ($rf_freq !== 'always') ? '' : ' style="display:none;"'; ?>>
                    <th>
                        Redirect On N-th User
                        </th>
                    <td>
                        <input type="number" name="open_on_every" id="wp-open-on-every" value="<?php echo esc_attr($open_on_every); ?>"
                            style="width:60px;" min="1">
                        <p class="dd-hint">Redirect only every N-th unique visitor. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Redirect only every N-th unique visitor. Example: set 3 to redirect every 3rd unique visitor.</span></span></p>
                    </td>
                </tr>
                <tr id="dd-row-repeatdelay"<?php echo ($rf_freq === 'window') ? '' : ' style="display:none;"'; ?>>
                    <th>
                        Delay Before Redirecting Again
                        </th>
                    <td>
                        <div class="flex items-center gap-2">
                            <input type="number" name="revisit_delay" id="wp-revisit-delay" value="<?php echo esc_attr($revisit_delay_value); ?>"
                                style="width:60px;" min="0">
                            <div class="dd-dd w-32" data-name="revisit_delay_unit">
                                <input type="hidden" name="revisit_delay_unit" value="<?php echo esc_attr($revisit_delay_unit); ?>">
                                <div class="dd-dd-trigger" tabindex="0">
                                    <span class="dd-dd-label"><?php echo esc_html( ucfirst( $revisit_delay_unit ) ); ?></span>
                                    <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                                </div>
                                <div class="dd-dd-panel">
                                    <div class="dd-dd-opt<?php echo ($revisit_delay_unit === 'minutes') ? ' is-selected' : ''; ?>" data-value="minutes">Minutes</div>
                                    <div class="dd-dd-opt<?php echo ($revisit_delay_unit === 'hours') ? ' is-selected' : ''; ?>" data-value="hours">Hours</div>
                                    <div class="dd-dd-opt<?php echo ($revisit_delay_unit === 'days') ? ' is-selected' : ''; ?>" data-value="days">Days</div>
                                </div>
                            </div>
                        </div>
                        <p class="dd-hint">Time before the same visitor can be redirected again. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Time gap before the same visitor can be redirected again.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Known Bots</th>
                    <td>
                        <label>
                            <input type="checkbox" name="skip_bots" value="1" <?php checked($skip_bots, 1); ?>>
                            Don't redirect known bots
                        </label>
                        <p class="dd-hint">Recognised crawlers, monitors and scrapers see the page as usual and are not counted as visitors. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Recognised by a built-in list of user-agent tokens (search engine crawlers, uptime monitors, scrapers, headless browsers), plus Spamhaus DROP addresses where the shared DevDome bot data is present on the site. A skipped bot is not redirected, not sent to the bypass link and not counted as a visitor. Keep it on so automated traffic does not inflate your redirect statistics.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Outdated Browsers</th>
                    <td>
                        <label>
                            <input type="checkbox" name="skip_old_browsers" value="1" <?php checked($skip_old_browsers, 1); ?>>
                            Don't redirect outdated browsers
                        </label>
                        <p class="dd-hint">Desktop browsers that are years behind see the page as usual and are counted with the skipped bots. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Desktop Chrome, Edge and Firefox update themselves, and automated traffic often reports an old version. Older versions can still belong to real visitors, so switch this on only if it suits your audience. Applies to desktop Chrome and Edge below version 125 and Firefox below version 125. Chrome 109, Edge 109 and Firefox 115 stay allowed because they are the last versions for older computers. Phones and tablets are never judged.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Visitor Check</th>
                    <td>
                        <label>
                            <input type="checkbox" name="visitor_check" value="1" <?php checked($visitor_check, 1); ?>>
                            Require the same IP address to continue
                        </label>
                        <p class="dd-hint">The redirect continues only from the IP address and browser that opened the page. Real visitors notice nothing. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">The page carries a single-use pass instead of the destination. The browser hands the pass back to this site, and only a matching, unused pass is sent on. A hidden bot that opens the page on one address and continues from another is not redirected and is counted with the skipped bots. Works with JavaScript redirects to a provided or transit destination. A visitor whose network changes between the two steps sees a short message and can open the page again. This check cannot stop someone from opening the destination address directly.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Daily Redirect Limit</th>
                    <td>
                        <label>
                            <input type="checkbox" name="daily_limit_enabled" id="dd-daily-limit-enabled" value="1" <?php checked($daily_limit_enabled, 1); ?>>
                            Limit redirects per day
                        </label>
                        <div id="dd-daily-limit-fields" style="margin-top:10px;<?php echo $daily_limit_enabled ? '' : 'display:none;'; ?>">
                            Between <input type="number" step="1" min="0" name="daily_limit_min" value="<?php echo esc_attr($daily_limit_min); ?>" style="width:90px;">
                            and <input type="number" step="1" min="0" name="daily_limit_max" value="<?php echo esc_attr($daily_limit_max); ?>" style="width:90px;"> redirects
                            <?php $daily_limit_now = devdredi_daily_limit_today(); if (is_array($daily_limit_now)) : ?>
                                <p class="dd-hint">Today: <?php echo (int) $daily_limit_now['used']; ?> of <?php echo (int) $daily_limit_now['cap']; ?> redirects.</p>
                            <?php endif; ?>
                        </div>
                        <p class="dd-hint">Once the limit is reached the rule stops redirecting until midnight, site time. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Each day the limit is picked between the two numbers; enter the same number twice for a fixed limit. Visitors over the limit get what the rule does with visitors it does not redirect: they stay on the page or go to the bypass link. A redirect is counted the moment the rule makes it. With Visitor Check on, that is when the visitor's pass is accepted, so a page that is only loaded costs nothing. Resetting the statistics does not reset today's count.</span></span></p>
                    </td>
                </tr>

            </table>



                </div>
            </section>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-external dd-ico"></span>
                    <h2 class="dd-h2">Open Link Settings</h2>
                </div>
                <div class="dd-card">
            <table class="form-table">
                <tr>
                    <th>Open Link In</th>
                    <td>
                        <div class="dd-dd w-64" data-name="open_mode">
                            <input type="hidden" name="open_mode" value="<?php echo esc_attr($open_mode); ?>">
                            <input type="hidden" name="open_mode_kept" id="dd-open-mode-kept" value="<?php echo esc_attr($rm_show['open_mode_kept']); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo ($open_mode === 'new_tab') ? 'New Tab' : 'Same Tab'; ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-opt<?php echo ($open_mode !== 'new_tab') ? ' is-selected' : ''; ?>" data-value="same_tab">Same Tab</div>
                                <div class="dd-dd-opt<?php echo ($open_mode === 'new_tab') ? ' is-selected' : ''; ?>" data-value="new_tab">New Tab</div>
                            </div>
                        </div>
                    </td>
                </tr>

                <tr id="wp-same-tab-delay" style="display:none;">
                    <th>Same Tab Link Delay</th>
                    <td>
                        <?php $same_tab_is_delay = ($rm_show['same_tab_delay_mode'] === 'delay'); ?>
                        <div class="flex flex-col gap-2.5 items-start">
                            <label style="margin-right:20px;">
                                <input type="radio" name="same_tab_delay_mode" value="instant" <?php checked(!$same_tab_is_delay); ?>>
                                Instant
                            </label>
                            <label style="margin-right:20px;">
                                <input type="radio" name="same_tab_delay_mode" value="delay" <?php checked($same_tab_is_delay); ?>>
                                Delay (seconds)
                                <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Random delay (seconds) between these two values before redirecting.</span></span>
                            </label>
                        </div>
                        <div id="wp-same-tab-delay-fields" style="margin-top:10px;<?php echo $same_tab_is_delay ? '' : 'display:none;'; ?>">
                            <input type="number" step="any" name="same_tab_delay_min"
                                value="<?php echo esc_attr($same_tab_delay_min); ?>" style="width:60px;">
                            —
                            <input type="number" step="any" name="same_tab_delay_max"
                                value="<?php echo esc_attr($same_tab_delay_max); ?>" style="width:60px;">
                        </div>
                    </td>
                </tr>

                <tr id="wp-same-tab-click" style="display:none;">
                    <th>Redirect On Click</th>
                    <td>
                        <label>
                            <input type="checkbox" name="same_tab_require_click" value="1" <?php checked($same_tab_require_click, 1); ?>>
                            Only redirect after the visitor clicks
                        </label>
                        <p class="dd-hint">Wait for a click or tap before redirecting. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Wait for the visitor to click/tap anywhere before redirecting, instead of redirecting automatically.</span></span></p>
                    </td>
                </tr>

                <tr id="wp-same-tab-after-click" style="display:none;">
                    <th>After Click Delay</th>
                    <td>
                        <label>
                            <input type="checkbox" name="same_tab_after_click_enabled" value="1" <?php checked($same_tab_after_click_enabled, 1); ?>>
                            Wait a delay after the click
                        </label>
                        <div id="wp-same-tab-after-click-fields" style="margin-top:10px;<?php echo $same_tab_after_click_enabled ? '' : 'display:none;'; ?>">
                            <input type="number" step="any" min="0" max="4" name="same_tab_after_click_min"
                                value="<?php echo esc_attr($same_tab_after_click_min); ?>" style="width:60px;">
                            —
                            <input type="number" step="any" min="0" max="4" name="same_tab_after_click_max"
                                value="<?php echo esc_attr($same_tab_after_click_max); ?>" style="width:60px;">
                        </div>
                        <p class="dd-hint">Random wait after the click, in seconds. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">After the visitor clicks, wait a random time (seconds) between these two values before redirecting. Max 4 seconds.</span></span></p>
                    </td>
                </tr>

                <tr id="wp-new-tab-delay" style="display:none;">
                    <th>New Tab Link Delay</th>
                    <td>
                        <?php $new_tab_is_delay = ($rm_show['new_tab_delay_mode'] === 'delay'); ?>
                        <div class="flex flex-col gap-2.5 items-start">
                            <label style="margin-right:20px;">
                                <input type="radio" name="new_tab_delay_mode" value="instant" <?php checked(!$new_tab_is_delay); ?>>
                                Instant
                            </label>
                            <label style="margin-right:20px;">
                                <input type="radio" name="new_tab_delay_mode" value="delay" <?php checked($new_tab_is_delay); ?>>
                                Delay (seconds)
                                <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">How it works, in order: 1) the page loads normally; 2) a timer counts down (a random wait between the two values below, so it looks natural); 3) once the timer ends, the next time the visitor clicks anywhere on the page, the new tab opens to your destination. Clicks before the timer ends do nothing. (A new tab can only open on a real click — browsers block tabs that open by themselves.)</span></span>
                            </label>
                        </div>
                        <div id="wp-new-tab-delay-fields" style="margin-top:10px;<?php echo $new_tab_is_delay ? '' : 'display:none;'; ?>">
                            <input type="number" step="any" min="0" name="new_tab_delay_min"
                                value="<?php echo esc_attr($new_tab_delay_min); ?>" style="width:60px;">
                            —
                            <input type="number" step="any" min="0" name="new_tab_delay_max"
                                value="<?php echo esc_attr($new_tab_delay_max); ?>" style="width:60px;">
                        </div>
                    </td>
                </tr>
                <tr id="wp-after-click-delay" style="display:none;">
                    <th>After Click Delay</th>
                    <td>
                        <label>
                            <input type="checkbox" name="after_click_enabled" value="1" <?php checked($after_click_enabled, 1); ?>>
                            Wait a delay after the click
                        </label>
                        <div id="wp-after-click-delay-fields" style="margin-top:10px;<?php echo $after_click_enabled ? '' : 'display:none;'; ?>">
                            <input type="number" step="any" min="0" max="4" name="after_click_min"
                                value="<?php echo esc_attr($after_click_min); ?>" style="width:60px;">
                            —
                            <input type="number" step="any" min="0" max="4" name="after_click_max"
                                value="<?php echo esc_attr($after_click_max); ?>" style="width:60px;">
                        </div>
                        <p class="dd-hint">Random wait after the click before the new tab opens, in seconds. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">After the visitor clicks, wait a random time (seconds) between these two values before the new tab opens. Max 4 seconds — longer gets blocked by the browser's pop-up blocker.</span></span></p>
                    </td>
                </tr>
            </table>




                </div>
            </section>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-admin-site-alt3 dd-ico"></span>
                    <h2 class="dd-h2">Geo Filter Settings</h2>
                </div>
                <div class="dd-card">
                <div>
            <table class="form-table">

                <tr>
                    <th>Geo Service</th>
                    <td>
                        <button type="button" class="dd-btn" id="wp-ipgeo-health" data-label="Test geo service">Test geo service</button>
                        <p class="dd-hint">Run the test once before enabling the geo filter. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Before setting up the geo filter below, run this test to confirm the service is reachable from your server.</span></span></p>
                    </td>
                </tr>

                <tr>
                    <th>Geo Filtering</th>
                    <td>
                        <label>
                            <input type="checkbox" name="geo_filter_enabled" id="geo_filter_enabled" value="1" <?php checked(devdredi_get_setting('geo_filter_enabled', 0), 1); ?>>
                            Enable
                        </label>
                    </td>
                </tr>

                <?php $geo_on = (int) devdredi_get_setting('geo_filter_enabled', 0); ?>
                <tr class="dd-geo-row"<?php echo $geo_on ? '' : ' style="display:none;"'; ?>>
                    <th>Filter mode</th>
                    <td>
                        <div class="flex flex-col gap-2.5 items-start">
                            <label style="margin-right:20px;">
                                <input type="radio" name="geo_filter_mode" value="whitelist" <?php checked($geo_filter_mode !== 'blacklist'); ?>>
                                Redirect selected countries only
                            </label>
                            <label style="margin-right:20px;">
                                <input type="radio" name="geo_filter_mode" value="blacklist" <?php checked($geo_filter_mode === 'blacklist'); ?>>
                                Redirect everyone except these countries
                            </label>
                        </div>
                    </td>
                </tr>

                <tr class="dd-geo-row"<?php echo $geo_on ? '' : ' style="display:none;"'; ?>>
                    <th>Countries</th>
                    <td>
                        <div style="position:relative; max-width:640px;">
                            <input type="text" id="geo_country_search" placeholder="Search countries&hellip;" autocomplete="off" style="width:100%;">
                            <div class="dd-dd-panel" id="geo_country_list" style="display:none; position:absolute; left:0; right:0; top:calc(100% + 4px); z-index:20; max-height:274px; overflow:auto;"></div>
                        </div>
                        <div id="geo_selected_countries" style="margin-top:10px; max-width:640px;"></div>
                        <div class="dd-removeall" id="geo-removeall" style="display:none;">
                            <button type="button" class="dd-removeall-btn" data-act="ask">Remove All</button>
                            <span class="dd-removeall-confirm" data-act="confirm" style="display:none;">Remove all? <a class="yes" data-act="yes">Yes</a> / <a class="no" data-act="no">No</a></span>
                        </div>
                        <input type="hidden" id="geo_filter_whitelist" name="geo_filter_whitelist" value="<?php echo esc_attr($geo_whitelist); ?>">
                        <input type="hidden" id="geo_filter_blacklist" name="geo_filter_blacklist" value="<?php echo esc_attr($geo_blacklist); ?>">
                    </td>
                </tr>

                <tr class="dd-geo-row"<?php echo $geo_on ? '' : ' style="display:none;"'; ?>>
                    <th>Site Behind Proxy / CDN</th>
                    <td>
                        <label>
                            <input type="checkbox" name="trust_proxy" id="trust_proxy" value="1" <?php checked(devdredi_get_setting('trust_proxy', 0), 1); ?>>
                            Trust forwarded IP headers
                        </label>
                        <div style="margin-top:8px;">
                            <button type="button" class="dd-btn" id="wp-proxy-detect" data-label="Detect automatically">Detect automatically</button>
                        </div>
                        <p class="dd-hint">Behind Cloudflare or another CDN, tick this so real visitor IPs are used. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Not sure? Click Detect — it checks whether this site sits behind a proxy/CDN and ticks the box for you. Then Save.</span></span></p>
                    </td>
                </tr>

            </table>


                </div>
                </div>
            </section>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-smartphone dd-ico"></span>
                    <h2 class="dd-h2">Device Targeting</h2>
                </div>
                <div class="dd-card">
                <div>
            <table class="form-table">
                <tr>
                    <th>Devices to Redirect</th>
                    <td>
                        <label style="margin-right:20px;">
                            <input type="checkbox" name="device_desktop" value="1" <?php checked(devdredi_get_setting('device_desktop', 1), 1); ?>>
                            Desktop
                        </label>
                        <label style="margin-right:20px;">
                            <input type="checkbox" name="device_mobile" value="1" <?php checked(devdredi_get_setting('device_mobile', 1), 1); ?>>
                            Mobile
                        </label>
                        <label>
                            <input type="checkbox" name="device_tablet" value="1" <?php checked(devdredi_get_setting('device_tablet', 1), 1); ?>>
                            Tablet
                        </label>
                        <p class="dd-hint">Unchecked device types follow the Not Redirected Visitors setting. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Only redirect visitors on the checked device types; unchecked types pass through to your "Not Redirected Visitors" setting. Detected from the browser User-Agent.</span></span></p>
                    </td>
                </tr>
            </table>
                </div>
                </div>
            </section>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-admin-generic dd-ico"></span>
                    <h2 class="dd-h2">Optional Settings</h2>
                </div>
                <div class="dd-card">

            <table class="form-table">
                <tr>
                    <th>Purge Page Cache On Save</th>
                    <td>
                        <label>
                            <input type="checkbox" name="purge_cache_on_save" value="1" <?php checked(devdredi_get_setting('purge_cache_on_save', 1), 1); ?>>
                            Enable
                        </label>
                        <p class="description">Works with WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, WP-Optimize, Cache Enabler, Hummingbird and Breeze.</p>
                        <p class="dd-hint">Clears cached copies of the targeted pages so the redirect works at once. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Caching plugins keep serving a stored copy of a page, which can hide a new redirect until their cache expires. With this on, saving or starting a rule clears the stored copies of the pages this rule targets, so the redirect works right away. Rules that cover the entire website clear the whole page cache.</span></span></p>
                    </td>
                </tr>
                <?php $fm = devdredi_get_setting('fallback_mode', 'leave'); if ($fm !== 'send') { $fm = 'leave'; } ?>
                <tr>
                    <th>Not Redirected Visitors</th>
                    <td>
                        <div class="dd-dd w-64" data-name="fallback_mode">
                            <input type="hidden" name="fallback_mode" value="<?php echo esc_attr($fm); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo ($fm === 'send') ? 'Send To Bypass Link' : 'Leave On Page'; ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-opt<?php echo ($fm !== 'send') ? ' is-selected' : ''; ?>" data-value="leave">Leave On Page</div>
                                <div class="dd-dd-opt<?php echo ($fm === 'send') ? ' is-selected' : ''; ?>" data-value="send">Send To Bypass Link</div>
                            </div>
                        </div>
                        <p class="dd-hint">What happens to visitors the rule does not match. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">What to do with visitors who do not meet the redirect criteria.</span></span></p>
                    </td>
                </tr>
                <tr id="dd-row-bypass"<?php echo ($fm === 'send') ? '' : ' style="display:none;"'; ?>>
                    <th>Bypass Link</th>
                    <td>
                        <div id="dd-bypass-entry" style="display:flex; gap:8px; align-items:center; max-width:480px;">
                            <input type="text" name="dd_bypass_input" id="dd-bypass-input" placeholder="https://google.com" autocomplete="off" style="flex:1;">
                            <button type="button" id="dd-bypass-add" class="dd-list-addbtn">Add</button>
                        </div>
                        <small id="dd-bypass-error" style="display:none;margin-top:6px;color:#ef4444;font-size:12px;"></small>
                        <div id="dd-bypass-selected" style="max-width:480px;"></div>
                        <input type="hidden" name="fallback_url" id="dd-bypass-store" value="<?php echo devdredi_attr(devdredi_get_setting('fallback_url', '')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_attr() inside ?>">
                    </td>
                </tr>
                <tr>
                    <th>Excluded IP Addresses</th>
                    <td>
                        <label>
                            <input type="checkbox" name="never_ips_enabled" class="dd-never-toggle" data-fields="dd-never-ips-fields" value="1" <?php checked($never_ips_enabled, 1); ?>>
                            Don't redirect these IP addresses or ranges
                        </label>
                        <div id="dd-never-ips-fields" style="margin-top:10px;<?php echo $never_ips_enabled ? '' : 'display:none;'; ?>">
                            <textarea name="never_ips" id="dd-never-ips" rows="3" class="dd-textarea" placeholder="e.g. 203.0.113.7 or 203.0.113.0/24, one per line" autocomplete="off" spellcheck="false" style="display:block;width:100%;max-width:520px;"><?php echo esc_textarea($never_ips); ?></textarea>
                        </div>
                        <p class="dd-hint">Enter one IPv4 or IPv6 address or CIDR range per line to leave those visitors on the page. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Add your own public IP address, your office range or a scraper's fixed address. Matching visitors see the page as usual, are not sent to the bypass link and are counted with the skipped bots instead of visitors. Everyone sharing a listed address or range is skipped. This cannot reliably stop a bot that changes address on every visit unless its addresses stay within the listed ranges. Leave empty to skip nobody by IP address.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Excluded Browser Strings</th>
                    <td>
                        <label>
                            <input type="checkbox" name="never_uas_enabled" class="dd-never-toggle" data-fields="dd-never-uas-fields" value="1" <?php checked($never_uas_enabled, 1); ?>>
                            Don't redirect these browser strings
                        </label>
                        <div id="dd-never-uas-fields" style="margin-top:10px;<?php echo $never_uas_enabled ? '' : 'display:none;'; ?>">
                            <textarea name="never_uas" id="dd-never-uas" rows="3" class="dd-textarea" placeholder="e.g. a full User-Agent or a distinctive part of it, one per line" autocomplete="off" spellcheck="false" style="display:block;width:100%;max-width:520px;"><?php echo esc_textarea($never_uas); ?></textarea>
                        </div>
                        <p class="dd-hint">One browser string or part of it per line. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">A visitor is skipped when their browser string (User-Agent) contains any listed text, ignoring upper and lower case. Use a distinctive string for a bot that reports the same browser identifier on each visit. Matching visitors see the page as usual, are not sent to the bypass link and are counted with the skipped bots instead of visitors. Common text can also match real visitors, so entries shorter than 5 characters are not saved. The exclusion stops working when the bot changes its string so it no longer contains the listed text. Leave empty to skip nobody by browser string.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Excluded User Roles</th>
                    <td>
                        <label>
                            <input type="checkbox" name="never_roles_enabled" class="dd-never-toggle" data-fields="dd-never-roles-fields" value="1" <?php checked($never_roles_enabled, 1); ?>>
                            Don't redirect users with these roles
                        </label>
                        <div id="dd-never-roles-fields" style="margin-top:10px;<?php echo $never_roles_enabled ? '' : 'display:none;'; ?>">
                            <div style="display:flex;flex-wrap:wrap;gap:6px 18px;">
                                <?php foreach (wp_roles()->get_names() as $never_role_slug => $never_role_name) : ?>
                                    <label><input type="checkbox" name="never_roles[]" value="<?php echo esc_attr($never_role_slug); ?>" <?php checked(in_array((string) $never_role_slug, $never_roles, true)); ?>> <?php echo esc_html(translate_user_role($never_role_name)); ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <p class="dd-hint">Logged-in users with a ticked role are skipped. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Select the roles used by people working on this site, such as Administrator and Editor. A logged-in user with any selected role is not redirected, is not sent to the bypass link and is counted with the skipped bots instead of visitors. This does not apply when the user is logged out. A page cache may serve a stored page without checking the user's role, so a cached redirect may still run. Leave all roles unchecked to skip nobody by role.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Noindex Header</th>
                    <td>
                        <label>
                            <input type="checkbox" name="search_noindex" value="1" <?php checked($search_noindex, 1); ?>>
                            Tell search engines not to index the redirected addresses
                        </label>
                        <p class="dd-hint">Sends an X-Robots-Tag: noindex, nofollow header on every address this rule targets while it runs. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">The header goes out to search engines and visitors alike, before the plugin decides who is redirected, so a crawler that stays on the page still sees it. The address drops out of search results over time and links on it pass no credit. A rule for the entire website sends it on every page, so use it there only when the whole site should leave the index. Off by default. Nothing is written to any file.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Robots.txt Disallow</th>
                    <td>
                        <label>
                            <input type="checkbox" name="search_disallow" value="1" <?php checked($search_disallow, 1); ?>>
                            Ask search engines not to crawl the redirected addresses
                        </label>
                        <p class="dd-hint">Lists this rule's Custom URLs or Selected existing URLs in the site's robots.txt while the rule runs. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">WordPress serves a virtual robots.txt; this adds one Disallow line per listed path under User-agent: *. Rules for the entire website, all 404 pages or referring websites have no fixed path and add nothing. Disallow stops crawling, not indexing: an address already in the index can stay listed without a description, so combine it with the noindex header to remove it. A robots.txt file on disk replaces the virtual one and is never changed by the plugin. Off by default.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Report To DevDome Analytics</th>
                    <td>
                        <label>
                            <input type="checkbox" name="analytics_report" value="1" <?php checked($analytics_report, 1); ?>>
                            Report this rule's redirects to DevDome Analytics
                        </label>
                        <?php if (devdredi_analytics_identity() === null) : ?>
                        <p class="description">The DevDome account is not connected on this site, so nothing is sent until it is. Connect it on the DevDome screen.</p>
                        <?php endif; ?>
                        <p class="dd-hint">Each redirect this rule makes is sent to your DevDome Analytics dashboard as a redirect event. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Sent from your server to analytics.devdome.com for every redirect: the source page, the destination, the referrer, the visitor's IP address and browser string, the country when the site sits behind Cloudflare, and the DevDome Analytics visitor and session ids when its tracker set them. When the destination is another site connected to the same DevDome account, an opaque token (?d=) is added to the address so that site credits the visit to this one; the token is fetched from analytics.devdome.com, cached for six hours and dropped when the account is disconnected or this box is cleared. Off by default. Nothing is sent while the account is not connected. See External services in the readme.</span></span></p>
                    </td>
                </tr>
            </table>


                </div>
            </section>

            <section>
                <div class="dd-sec-head">
                    <span class="dashicons dashicons-clock dd-ico"></span>
                    <h2 class="dd-h2">Scheduling</h2>
                </div>
                <div class="dd-card">
                <div>
            <table class="form-table">
                <tr>
                    <th>Schedule Mode</th>
                    <td>
                        <?php $rm = devdredi_get_setting('run_mode', 'unlimited'); ?>
                        <div class="dd-dd w-64" data-name="run_mode">
                            <input type="hidden" name="run_mode" value="<?php echo esc_attr($rm); ?>">
                            <div class="dd-dd-trigger" tabindex="0">
                                <span class="dd-dd-label"><?php echo ($rm === 'set_time') ? 'Custom Schedule' : 'Always Active'; ?></span>
                                <svg class="dd-dd-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path></svg>
                            </div>
                            <div class="dd-dd-panel">
                                <div class="dd-dd-opt<?php echo ($rm !== 'set_time') ? ' is-selected' : ''; ?>" data-value="unlimited">Always Active</div>
                                <div class="dd-dd-opt<?php echo ($rm === 'set_time') ? ' is-selected' : ''; ?>" data-value="set_time">Custom Schedule</div>
                            </div>
                        </div>
                        <p class="dd-hint">Always active, or only at the days and times you set below. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Always Active runs the rule all the time. Custom Schedule lets you set exactly when it runs: timezone, campaign start/end dates, total run time, weekdays, and time-of-day windows.</span></span></p>
                    </td>
                </tr>
                <tbody id="run-settings-details"<?php echo (devdredi_get_setting('run_mode', 'unlimited') === 'set_time') ? '' : ' style="display:none;"'; ?>>
                <tr>
                    <th>Timezone</th>
                    <td>
                        <?php $sched_tz = devdredi_get_setting('schedule_timezone', ''); ?>
                        <select name="schedule_timezone" style="min-width:240px;height:34px;padding:0 12px;border:1px solid #9ca3af;border-radius:8px;box-shadow:0 1px 2px 0 rgba(0,0,0,.05);background:#fff;font-size:13px;font-weight:600;color:#374151;">
                            <option value="" <?php selected($sched_tz, ''); ?>>Site default (WordPress timezone)</option>
                            <?php foreach (timezone_identifiers_list() as $tz) : ?>
                                <option value="<?php echo esc_attr($tz); ?>" <?php selected($sched_tz, $tz); ?>><?php echo esc_html($tz); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="dd-hint">The days and times below are read in this timezone. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Weekdays and times below are evaluated in this timezone. Default uses the site's WordPress timezone.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Campaign Dates</th>
                    <td>
                        <?php $sched_start = devdredi_get_setting('schedule_start_date', ''); $sched_end = devdredi_get_setting('schedule_end_date', ''); ?>
                        <label>From <input type="date" name="schedule_start_date" value="<?php echo esc_attr($sched_start); ?>" style="height:34px;padding:0 10px;border:1px solid #9ca3af;border-radius:8px;font-size:13px;"></label>
                        <label style="margin-left:10px;">To <input type="date" name="schedule_end_date" value="<?php echo esc_attr($sched_end); ?>" style="height:34px;padding:0 10px;border:1px solid #9ca3af;border-radius:8px;font-size:13px;"></label>
                        <p class="description">Leave blank for no date limit.</p>
                        <p class="dd-hint">Optional start and end dates, inclusive. Blank means no limit. <span class="dd-tip"><span class="dashicons dashicons-info-outline"></span><span class="dd-tip-box">Optional. The rule only runs between these dates (inclusive), in the timezone above. Leave blank for no date limit.</span></span></p>
                    </td>
                </tr>
                <tr>
                    <th>Run Time</th>
                    <td>
                        <label>Days:
                            <input type="number" name="run_time_days" value="<?php echo esc_attr($run_time_days); ?>"
                                style="width:60px;">
                        </label>
                        <label>Hours:
                            <input type="number" name="run_time_hours" value="<?php echo esc_attr($run_time_hours); ?>"
                                style="width:60px;">
                        </label>
                        <label>Minutes:
                            <input type="number" name="run_time_minutes" value="<?php echo esc_attr($run_time_mins); ?>"
                                style="width:60px;">
                        </label><br>
                        <p class="description">If none set will run Unlimited time.</p>
                    </td>
                </tr>
                <tr>
                    <th>Run On Weekdays</th>
                    <td>
                        <?php
                        $days_labels = ['1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu', '5' => 'Fri', '6' => 'Sat', '7' => 'Sun'];
                        foreach ($days_labels as $num => $label) {
                            ?>
                            <label style="margin-right:10px;">
                                <input type="checkbox" name="weekday_<?php echo esc_attr( $num ); ?>" value="1" <?php checked(in_array($num, $run_weekdays), true); ?>>
                                <?php echo esc_html( $label ); ?>
                            </label>
                            <?php
                        }
                        ?>
                        <p class="description">If none selected, runs every day.</p>
                    </td>
                </tr>
                <tr>
                    <th>Run On Specific Times</th>
                    <td>
                        <?php
                        for ($i = 0; $i < 3; $i++) {
                            $enable = !empty($specific_times[$i]['enable']);
                            $start = $specific_times[$i]['start'];
                            $end = $specific_times[$i]['end'];
                            ?>
                            <div style="margin-bottom:8px;">
                                <label>
                                    <input type="checkbox" name="specific_time_<?php echo (int) ( $i + 1 ); ?>_enable" value="1" <?php checked($enable, 1); ?>>
                                    Enable Interval <?php echo (int) ( $i + 1 ); ?>
                                </label><br>
                                <label>Start:
                                    <input type="time" name="specific_time_<?php echo (int) ( $i + 1 ); ?>_start"
                                        value="<?php echo esc_attr($start); ?>">
                                </label>
                                <label>End:
                                    <input type="time" name="specific_time_<?php echo (int) ( $i + 1 ); ?>_end"
                                        value="<?php echo esc_attr($end); ?>">
                                </label>
                            </div>
                            <?php
                        }
                        ?>
                        <p class="description">If none enabled, runs all day (within selected weekdays).</p>
                    </td>
                </tr>
                </tbody>
            </table>
                </div>
                </div>
            </section>


                <?php if ($run_mode === 'set_time' && $total_minutes > 0): ?>
                    <?php devdredi_admin_js_capture(function () use ($rm_active_pos) { ?>
                        document.addEventListener('DOMContentLoaded', function () {
                            var countdownEl = document.getElementById('devdredi-countdown');
                            if (!countdownEl) return;
                            var timeLeft = parseInt(countdownEl.getAttribute('data-time-left'), 10);
                            function formatTime(d, h, m, s) {
                                var parts = [];
                                if (d > 0) parts.push(d + 'd');
                                if (d > 0 || h > 0) parts.push(h + 'h');
                                parts.push(m + 'm');
                                parts.push(s + 's');
                                return parts.join(' ');
                            }
                            function updateCountdown() {
                                if (timeLeft < 0) timeLeft = 0;
                                var days = Math.floor(timeLeft / 86400);
                                var hours = Math.floor((timeLeft % 86400) / 3600);
                                var mins = Math.floor((timeLeft % 3600) / 60);
                                var secs = timeLeft % 60;
                                countdownEl.textContent = formatTime(days, hours, mins, secs);

                                if (timeLeft < 60) {
                                    countdownEl.style.color = 'red';
                                } else {
                                    countdownEl.style.color = '#0073aa';
                                }

                                if (timeLeft > 0) {
                                    timeLeft--;
                                    setTimeout(updateCountdown, 1000);
                                } else {
                                    var timerContainer = document.getElementById('devdredi-timer-container');
                                    if (timerContainer) {
                                        timerContainer.style.display = 'none';
                                    }

                                    var statusText = document.getElementById('devdredi-status-text');
                                    if (statusText) {
                                        statusText.textContent = 'Status: STOPPED';
                                        statusText.style.color = 'red';
                                    }

                                    var mainButton = document.getElementById('devdredi-main-button');
                                    if (mainButton) {
                                        mainButton.name = 'devdredi_run';
                                        mainButton.textContent = 'Save & Run Rule #<?php echo (int) $rm_active_pos; ?>';
                                        mainButton.className = 'button button-primary';
                                        mainButton.style.background = '';
                                        mainButton.style.color = '';
                                        mainButton.style.borderColor = '';
                                    }
                                }
                            }
                            updateCountdown();
                        });
                    document.addEventListener('click',function(e){if(e.target && e.target.dataset.copy){e.target.select(); document.execCommand('copy');}});
                    <?php }); ?>
                <?php endif; ?>

            <?php devdredi_admin_js_capture(function () { ?>
                document.addEventListener('DOMContentLoaded', function () {
                    var form = document.getElementById('devdredi-form');
                    if (!form) return;
                    
                    var field_links_list = form.querySelector('textarea[name="links_list"]');
                    var field_selected_links = form.querySelector('textarea[name="selected_links_list"]');
                    var field_links_mode_radios = form.querySelectorAll('input[name="links_mode"]');
                    var field_redirect_type = form.querySelector('[name="redirect_type"]');
                    var field_same_tab_delay_min = form.querySelector('input[name="same_tab_delay_min"]');
                    var field_same_tab_delay_max = form.querySelector('input[name="same_tab_delay_max"]');
                    var field_open_mode = form.querySelector('[name="open_mode"]');
                    var field_fallback_mode = form.querySelector('[name="fallback_mode"]');
                    
                    var keptStore = document.getElementById('dd-open-mode-kept'), wasServerSide = null; // the choice waits here while the method allows only Same Tab
                    function syncRedirectType() {
                        var selectedType = 'js';
                        if (field_redirect_type) selectedType = field_redirect_type.value;
                        
                        var isServerSide = (selectedType !== 'js');

                        var openModeDd = document.querySelector('.dd-dd[data-name="open_mode"]');
                        if (isServerSide) {
                            // 301/302 can only open in the same tab — lock the dropdown to Same Tab.
                            if (wasServerSide === false && field_open_mode) keptStore.value = field_open_mode.value;
                            if (window.ddSetSelect) window.ddSetSelect('open_mode', 'same_tab');
                            if (openModeDd) openModeDd.classList.add('is-disabled');
                        } else {
                            if (openModeDd) openModeDd.classList.remove('is-disabled');
                            if (wasServerSide && window.ddSetSelect) { window.ddSetSelect('open_mode', keptStore.value); } // back to what was chosen before
                        }
                        wasServerSide = isServerSide;

                        if (field_same_tab_delay_min) {
                            field_same_tab_delay_min.readOnly = isServerSide; // a disabled field is not sent, and its number would be lost
                            field_same_tab_delay_min.style.backgroundColor = isServerSide ? '#eee' : '';
                        }
                        if (field_same_tab_delay_max) {
                            field_same_tab_delay_max.readOnly = isServerSide;
                            field_same_tab_delay_max.style.backgroundColor = isServerSide ? '#eee' : '';
                        }

                    }
                    
                    if (field_redirect_type) {
                        field_redirect_type.addEventListener('change', syncRedirectType);
                    }

                    // Same Tab Link Delay: Instant vs Delay radios -> show/hide the min/max inputs.
                    var stModeRadios = form.querySelectorAll('input[name="same_tab_delay_mode"]');
                    var stFields = document.getElementById('wp-same-tab-delay-fields');
                    var stClickCheckbox = form.querySelector('input[name="same_tab_require_click"]');
                    var stAfterEnable = form.querySelector('input[name="same_tab_after_click_enabled"]');
                    var stAfterFields = document.getElementById('wp-same-tab-after-click-fields');
                    // After Click Delay row shows only when: same-tab delay active AND "Redirect On Click" checked.
                    function syncSameTabAfterClick() {
                        var mode = 'instant';
                        stModeRadios.forEach(function (r) { if (r.checked) mode = r.value; });
                        var show = (mode === 'delay') && stClickCheckbox && stClickCheckbox.checked;
                        var afterRow = document.getElementById('wp-same-tab-after-click');
                        if (afterRow) afterRow.style.display = show ? 'table-row' : 'none';
                    }
                    // Enable checkbox reveals the from–to fields.
                    function syncSameTabAfterFields() {
                        if (stAfterFields) stAfterFields.style.display = (stAfterEnable && stAfterEnable.checked) ? '' : 'none';
                    }
                    function syncSameTabDelayMode() {
                        var mode = 'instant';
                        stModeRadios.forEach(function (r) { if (r.checked) mode = r.value; });
                        var isDelay = (mode === 'delay');
                        if (stFields) stFields.style.display = isDelay ? '' : 'none';
                        // "Redirect On Click" only makes sense with a delay (instant = immediate, no click to wait for).
                        var clickRow = document.getElementById('wp-same-tab-click');
                        if (clickRow) clickRow.style.display = isDelay ? 'table-row' : 'none';
                        syncSameTabAfterClick();
                    }
                    stModeRadios.forEach(function (r) { r.addEventListener('change', syncSameTabDelayMode); });
                    if (stClickCheckbox) stClickCheckbox.addEventListener('change', syncSameTabAfterClick);
                    if (stAfterEnable) stAfterEnable.addEventListener('change', syncSameTabAfterFields);
                    syncSameTabDelayMode();
                    syncSameTabAfterFields();

                    // New Tab Link Delay: Instant vs Delay radios -> show/hide the min/max inputs (max 4s).
                    var ntModeRadios = form.querySelectorAll('input[name="new_tab_delay_mode"]');
                    var ntFields = document.getElementById('wp-new-tab-delay-fields');
                    var field_new_tab_delay_min = form.querySelector('input[name="new_tab_delay_min"]');
                    var field_new_tab_delay_max = form.querySelector('input[name="new_tab_delay_max"]');
                    function syncNewTabDelayMode() {
                        var mode = 'instant';
                        ntModeRadios.forEach(function (r) { if (r.checked) mode = r.value; });
                        var isDelay = (mode === 'delay');
                        if (ntFields) ntFields.style.display = isDelay ? '' : 'none';
                        // After Click Delay only applies when a delay is used (Instant = open immediately on click).
                        var acRow = document.getElementById('wp-after-click-delay');
                        if (acRow) acRow.style.display = isDelay ? 'table-row' : 'none';
                    }
                    ntModeRadios.forEach(function (r) { r.addEventListener('change', syncNewTabDelayMode); });
                    syncNewTabDelayMode();

                    // New Tab After Click Delay: enable checkbox reveals the from–to fields.
                    var ntAfterEnable = form.querySelector('input[name="after_click_enabled"]');
                    var ntAfterFields = document.getElementById('wp-after-click-delay-fields');
                    function syncNewTabAfterFields() {
                        if (ntAfterFields) ntAfterFields.style.display = (ntAfterEnable && ntAfterEnable.checked) ? '' : 'none';
                    }
                    if (ntAfterEnable) ntAfterEnable.addEventListener('change', syncNewTabAfterFields);
                    syncNewTabAfterFields();

                    syncRedirectType();

                    function syncFallback() {
                        var mode = field_fallback_mode ? field_fallback_mode.value : 'leave';
                        var send = (mode === 'send');
                        var row = document.getElementById('dd-row-bypass');
                        if (row) row.style.display = send ? '' : 'none';
                    }

                    if (field_fallback_mode) field_fallback_mode.addEventListener('change', syncFallback);

                    syncFallback();

                    var field_run_mode = form.querySelector('[name="run_mode"]');
                    var runSettingsDetails = document.getElementById('run-settings-details');

                    function syncRunMode() {
                        var mode = field_run_mode ? field_run_mode.value : 'unlimited';
                        if (runSettingsDetails) {
                            runSettingsDetails.style.display = (mode === 'unlimited') ? 'none' : '';
                        }
                    }

                    if (field_run_mode) {
                        field_run_mode.addEventListener('change', syncRunMode);
                    }

                    syncRunMode();

                    // Daily Redirect Limit: the checkbox reveals the two number fields.
                    var dlEnable = document.getElementById('dd-daily-limit-enabled'), dlFields = document.getElementById('dd-daily-limit-fields');
                    function syncDailyLimit() { if (dlFields) { dlFields.style.display = (dlEnable && dlEnable.checked) ? '' : 'none'; } }
                    if (dlEnable) { dlEnable.addEventListener('change', syncDailyLimit); }
                    syncDailyLimit();

                    // Excluded IP Addresses / Browser Strings / User Roles: each checkbox reveals its own field.
                    form.querySelectorAll('.dd-never-toggle').forEach(function (t) {
                        var box = document.getElementById(t.getAttribute('data-fields'));
                        var syncNever = function () { if (box) { box.style.display = t.checked ? '' : 'none'; } };
                        t.addEventListener('change', syncNever);
                        syncNever();
                    });


                    // Redirect Frequency split: two visible dropdowns (rf_freq + rf_matchby) compute hidden run_once.
                    var field_rf_freq = form.querySelector('[name="rf_freq"]');
                    var field_rf_match = form.querySelector('[name="rf_matchby"]');
                    var field_run_once = document.getElementById('dd-run-once');
                    var rowMatchBy   = document.getElementById('dd-row-matchby');
                    var rowOpenEvery = document.getElementById('dd-row-northuser');
                    var rowRevisit   = document.getElementById('dd-row-repeatdelay');
                    var freqTip = document.getElementById('rf-freq-tip');
                    var RF_FREQ_HINTS = {
                        always: 'The visitor is redirected every time they match this rule.',
                        once:   'Redirect each visitor only once, ever.',
                        window: 'Redirect each visitor, then again only after the delay you set below.'
                    };

                    function syncFreq() {
                        var freq = field_rf_freq ? field_rf_freq.value : 'always';
                        var match = field_rf_match ? field_rf_match.value : 'ip';
                        // Map to the existing backend value.
                        if (field_run_once) field_run_once.value = (freq === 'always') ? 'never' : match;

                        var notAlways = (freq !== 'always');
                        if (rowMatchBy)   rowMatchBy.style.display   = notAlways ? '' : 'none';
                        if (rowOpenEvery) rowOpenEvery.style.display = notAlways ? '' : 'none';
                        if (rowRevisit)   rowRevisit.style.display   = (freq === 'window') ? '' : 'none';
                        if (freqTip && RF_FREQ_HINTS[freq]) freqTip.textContent = RF_FREQ_HINTS[freq];
                    }

                    if (field_rf_freq) field_rf_freq.addEventListener('change', syncFreq);
                    if (field_rf_match) field_rf_match.addEventListener('change', syncFreq);
                    syncFreq();

                    var ddLinkOk = (typeof window.ddIsLink === 'function') ? window.ddIsLink : function (l) { return l.trim().length > 0; };
                    function updateLinkCounters() {
                        var linksCountEl = document.getElementById('devdredi-count');
                        if (field_links_list && linksCountEl) {
                            var lines = field_links_list.value.split("\n").filter(ddLinkOk);
                            linksCountEl.textContent = lines.length + ' link(s) added';
                        }
                        
                        var selectedLinksCountEl = document.getElementById('wp-selected-links-count');
                        if (field_selected_links && selectedLinksCountEl) {
                            var lines = field_selected_links.value.split("\n")
                                .map(function (l) { return l.trim(); })
                                .filter(function (l) { return l.length > 0; });
                            selectedLinksCountEl.textContent = lines.length + ' link(s) added';
                        }
                    }
                    
                    if (field_links_list) field_links_list.addEventListener('input', updateLinkCounters);
                    if (field_selected_links) field_selected_links.addEventListener('input', updateLinkCounters);
                    updateLinkCounters();
                    
                    var field_links_mode = form.querySelector('[name="links_mode"]');
                    var descRow = document.getElementById('wp-descending-settings');
                    var preview = document.getElementById('wp-descending-preview');
                    var seedInput = document.getElementById('wp-descending-seed');
                    var spreadInput = form.querySelector('input[name="descending_spread"]');
                    var linksTextarea = form.querySelector('textarea[name="links_list"]');
                    var ipgeoBtn = document.getElementById('wp-ipgeo-health');

                    function currentMode() {
                        return field_links_mode ? field_links_mode.value : 'sequential';
                    }
                    function parseLinks() {
                        if (!linksTextarea) return [];
                        return linksTextarea.value.split('\n').map(function(s){return s.trim();}).filter(Boolean);
                    }
                    function renderPreview() {
                        if (!preview) return;
                        var links = parseLinks();
                        var spread = 0.5;
                        if (spreadInput) {
                            var parsedSpread = parseFloat(spreadInput.value);
                            if (!isNaN(parsedSpread)) {
                                spread = parsedSpread;
                            }
                        }
                        if (spread < 0) spread = 0;
                        if (spread > 1) spread = 1;
                        var n = links.length;
                        if (n === 0) { preview.innerHTML = ''; return; }

                        // Weighted split: total ALWAYS exactly 1000, every link >=1, and all values
                        // strictly distinct (no ties). spread 0.5 = even; <0.5 first link heaviest; >0.5 last.
                        var clicks = (function () {
                            var baseSum = n * (n + 1) / 2;                   // staircase 1+2+...+n
                            if (n < 2 || baseSum >= 1000) {                  // not enough room for distinct values -> even-ish
                                var even = [], b = Math.floor(1000 / n), r0 = 1000 - b * n, o = [];
                                for (var i = 0; i < n; i++) o.push(b + (i < r0 ? 1 : 0));
                                return o;
                            }
                            // Dead center = exactly even split (only place ties are allowed).
                            if (Math.abs(spread - 0.5) < 1e-9) {
                                var b0 = Math.floor(1000 / n), r0 = 1000 - b0 * n, eq = [];
                                for (var i = 0; i < n; i++) eq.push(b0 + (i < r0 ? 1 : 0));
                                return eq;
                            }
                            var t = Math.abs(spread - 0.5) / 0.5;           // 0 (even) .. 1 (extreme)
                            var ratio = 1 - 0.85 * t;                        // 1 even .. 0.15 steep
                            if (ratio < 0.05) ratio = 0.05;
                            var w = [], sumW = 0;
                            for (var i = 0; i < n; i++) {
                                var pwr = (spread <= 0.5) ? i : (n - 1 - i); // which end is heaviest
                                var val = Math.pow(ratio, pwr);
                                w.push(val); sumW += val;
                            }
                            if (!sumW) sumW = 1;

                            // Rank order from lightest -> heaviest; give staircase base 1,2,...,n so
                            // every value is already strictly different, then add weighted share of the rest.
                            var rank = [];
                            for (var i = 0; i < n; i++) rank.push(i);
                            rank.sort(function (a, b) { return w[a] - w[b]; }); // ascending weight
                            var out = new Array(n);
                            for (var k = 0; k < n; k++) out[rank[k]] = k + 1;  // 1..n staircase

                            var pool = 1000 - baseSum;                        // remaining clicks to distribute
                            var raw = [], floored = [], used = 0;
                            for (var i = 0; i < n; i++) {
                                var rv = (w[i] / sumW) * pool;
                                raw.push(rv);
                                var fl = Math.floor(rv);
                                floored.push(fl);
                                out[i] += fl;
                                used += fl;
                            }
                            var leftover = pool - used;
                            var order = [];
                            for (var i = 0; i < n; i++) order.push(i);
                            order.sort(function (a, b) { return (raw[b] - floored[b]) - (raw[a] - floored[a]); });
                            for (var k2 = 0; k2 < leftover; k2++) out[order[k2 % n]]++;
                            return out;
                        })();
                        var html = '<table class="widefat striped" style="width:100%; max-width:720px; border-collapse: collapse;">'+
                                   '<thead><tr>'+
                                   '<th style="text-align:left; padding: 8px 10px;">#</th>'+
                                   '<th style="text-align:left; padding: 8px 10px;">Link</th>'+
                                   '<th style="text-align:center; padding: 8px 10px;">%</th>'+
                                   '<th style="text-align:center; padding: 8px 10px;">Clicks/1000</th>'+
                                   '</tr></thead><tbody>';
                        for (var i = 0; i < n; i++) {
                            var share = clicks[i] / 1000;
                            var pct = (share * 100).toFixed(2);
                            html += '<tr>'+
                                    '<td style="text-align:left; padding: 8px 10px;">'+(i+1)+'</td>'+
                                    '<td style="text-align:left; padding: 8px 10px;">'+String(links[i]).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; })+'</td>'+
                                    '<td style="text-align:center; padding: 8px 10px;">'+pct+'%</td>'+
                                    '<td style="text-align:center; padding: 8px 10px;">'+clicks[i]+'</td>'+
                                    '</tr>';
                        }
                        html += '</tbody></table>';
                        preview.innerHTML = html;
                    }
                    function syncVisibility() {
                        if (!descRow) return;
                        descRow.style.display = currentMode() === 'descending' ? '' : 'none';
                        if (currentMode() === 'descending') renderPreview();
                    }
                    if (field_links_mode) field_links_mode.addEventListener('change', syncVisibility);
                    if (spreadInput) {
                        spreadInput.addEventListener('input', renderPreview);
                        spreadInput.addEventListener('dblclick', function(){
                            this.value = '0.5';
                            renderPreview();
                        });
                    }
                    if (linksTextarea) linksTextarea.addEventListener('input', renderPreview);
                    if (ipgeoBtn) {
                        var ipgeoBusy = false;
                        ipgeoBtn.addEventListener('click', function () {
                            if (ipgeoBusy) return;
                            ipgeoBusy = true;
                            var orig = ipgeoBtn.getAttribute('data-label') || ipgeoBtn.textContent;
                            ipgeoBtn.disabled = true;
                            ipgeoBtn.textContent = 'Checking…';
                            ipgeoBtn.style.color = '';

                            var restUrl = <?php echo wp_json_encode( rest_url('devdredi/v1/ipgeo-health') ); ?>;
                            fetch(restUrl, {
                                method: 'GET',
                                headers: { 'Accept': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce('wp_rest') ); ?> },
                                credentials: 'same-origin'
                            }).then(function (r) {
                                return r.text().then(function (t) {
                                    try { return JSON.parse(t); } catch (e) { throw new Error('Bad response'); }
                                });
                            }).then(function (res) {
                                if (res && (res.success || res.status === 'ok')) {
                                    ipgeoBtn.textContent = '✓ Geo service OK';
                                    ipgeoBtn.style.color = '#065f46';
                                } else {
                                    ipgeoBtn.textContent = '✕ Geo service down — try again later';
                                    ipgeoBtn.style.color = '#b91c1c';
                                }
                            }).catch(function () {
                                ipgeoBtn.textContent = '✕ Geo service down — try again later';
                                ipgeoBtn.style.color = '#b91c1c';
                            }).then(function () {
                                // 30s cooldown. The server also caches the health result 30s, so the
                                // upstream geo service can't be hammered even by hitting the endpoint directly.
                                var resultText = ipgeoBtn.textContent;
                                var left = 30;
                                var tick = setInterval(function () {
                                    left--;
                                    if (left <= 0) {
                                        clearInterval(tick);
                                        ipgeoBtn.textContent = orig;
                                        ipgeoBtn.style.color = '';
                                        ipgeoBtn.disabled = false;
                                        ipgeoBusy = false;
                                    } else {
                                        ipgeoBtn.textContent = resultText + ' · ' + left + 's';
                                    }
                                }, 1000);
                            });
                        });
                    }

                    // "Detect automatically" for the proxy/CDN setting: inspect this request's
                    // forwarding headers server-side, then tick the box with the recommendation.
                    var proxyBtn = document.getElementById('wp-proxy-detect');
                    var trustCb = document.getElementById('trust_proxy');
                    if (proxyBtn) {
                        var proxyBusy = false;
                        proxyBtn.addEventListener('click', function () {
                            if (proxyBusy) return;
                            proxyBusy = true;
                            var orig = proxyBtn.getAttribute('data-label') || proxyBtn.textContent;
                            proxyBtn.disabled = true;
                            proxyBtn.textContent = 'Detecting…';
                            proxyBtn.style.color = '';
                            fetch(<?php echo wp_json_encode( rest_url('devdredi/v1/proxy-detect') ); ?>, {
                                method: 'GET',
                                headers: { 'Accept': 'application/json', 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce('wp_rest') ); ?> },
                                credentials: 'same-origin'
                            }).then(function (r) { return r.json(); }).then(function (res) {
                                if (res && res.detected) {
                                    if (trustCb) trustCb.checked = true;
                                    proxyBtn.textContent = '✓ ' + res.label + ' detected — turned on (Save to keep)';
                                    proxyBtn.style.color = '#065f46';
                                } else {
                                    if (trustCb) trustCb.checked = false;
                                    proxyBtn.textContent = '• No proxy detected — leave this off';
                                    proxyBtn.style.color = '#6b7280';
                                }
                            }).catch(function () {
                                proxyBtn.textContent = '✕ Detection failed';
                                proxyBtn.style.color = '#b91c1c';
                            }).then(function () {
                                setTimeout(function () {
                                    proxyBtn.textContent = orig;
                                    proxyBtn.style.color = '';
                                    proxyBtn.disabled = false;
                                    proxyBusy = false;
                                }, 5000);
                            });
                        });
                    }

                    syncVisibility();
                });
            <?php }); ?>




            


        <?php
        $ip_list = devdredi_get_setting('ip_list', array());
        if (!is_array($ip_list)) { $ip_list = array(); }
        $ua_list = devdredi_get_setting('ua_list', array());
        if (!is_array($ua_list)) { $ua_list = array(); }
        $is_running = ($plugin_state === 'running');
        ?>
        <footer class="dd-footer">
            <div class="dd-footer-inner">

                <div class="dd-footer-actions">
                    <?php if ($is_running): ?>
                        <button type="submit" name="devdredi_stop" id="devdredi-main-button" class="dd-btn-danger" value="1">Stop Rule #<?php echo (int) $rm_active_pos; ?></button>
                    <?php else: ?>
                        <button type="submit" name="devdredi_run" id="devdredi-main-button" class="dd-btn-primary" value="1">Save &amp; Run Rule #<?php echo (int) $rm_active_pos; ?></button>
                    <?php endif; ?>
                    <button type="submit" name="devdredi_save" class="dd-save-btn" value="1" style="display:inline-flex;align-items:center;justify-content:center;gap:8px;background:#4f46e5;color:#fff;padding:10px 24px;border-radius:8px;font-size:14px;font-weight:600;border:0;cursor:pointer;box-shadow:0 10px 15px -3px rgba(99,102,241,.3),0 4px 6px -4px rgba(99,102,241,.3);transition:all .15s;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/></svg>Save Settings</button>
                    <span id="dd-running-for" class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-semibold text-gray-500" style="display:none;">Running For: <span id="dd-running-for-val" class="text-indigo-600">—</span></span>
                    <?php if ($is_running): ?>
                        <span id="devdredi-timer-container" class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-semibold text-gray-500">Time Left:
                            <?php if ($run_mode === 'unlimited' || $total_minutes == 0): ?>
                                <span id="devdredi-countdown" class="text-indigo-600">Unlimited</span>
                            <?php else: ?>
                                <span id="devdredi-countdown" class="text-indigo-600" data-time-left="<?php echo esc_attr($time_left_seconds); ?>"></span>
                            <?php endif; ?>
                        </span>
                        <span id="devdredi-status-text" class="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-600 whitespace-nowrap"><span class="w-2 h-2 rounded-full bg-emerald-500"></span>Running</span>
                    <?php else: ?>
                        <span id="devdredi-status-text" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 whitespace-nowrap"><span class="w-2 h-2 rounded-full bg-gray-400"></span>Stopped</span>
                    <?php endif; ?>
                    <button type="submit" name="devdredi_return" class="dd-btn" style="display:none;" value="1">Return to Default</button>
                </div>

            </div>
        </footer>
        </div><!-- /.max-w-5xl (page content) -->
        
    <?php devdredi_admin_js_capture(function () { ?>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.getElementById('devdredi-form');

            var selectedBlock = document.getElementById('devdredi-selected-block');
            var selectedRow = selectedBlock ? selectedBlock.closest('tr') : null;

            var whatField = form ? form.querySelector('[name="what_to_redirect"]:checked') : null;
            function updateWhatToRedirectUI() {
                if (!selectedRow || !form) return;
                var value = whatField ? whatField.value : '';
                if (value === 'selected_existing' || value === 'custom_urls') {
                    selectedRow.style.display = 'table-row';
                } else {
                    selectedRow.style.display = 'none';
                }
            }

            if (form) {
                if (whatField) whatField.addEventListener('change', updateWhatToRedirectUI);
                var whatRadios = [];
                whatRadios.forEach(function (radio) {
                    radio.addEventListener('change', updateWhatToRedirectUI);
                });
                updateWhatToRedirectUI();
            }

            var openModeInput = form ? form.querySelector('[name="open_mode"]') : null;
            var sameTabRow = document.getElementById('wp-same-tab-delay');
            var newTabRow = document.getElementById('wp-new-tab-delay');
            var afterClickRow = document.getElementById('wp-after-click-delay');

            var sameTabClickRow = document.getElementById('wp-same-tab-click');
            function updateOpenModeUI() {
                if (!form) return;
                var mode = openModeInput ? openModeInput.value : 'same_tab';
                if (mode === 'same_tab') {
                    if (sameTabRow) sameTabRow.style.display = 'table-row';
                    // Click row only when a delay is active (instant = immediate, no click to wait for).
                    var stDelayFields = document.getElementById('wp-same-tab-delay-fields');
                    var stHasDelay = stDelayFields && stDelayFields.style.display !== 'none';
                    if (sameTabClickRow) sameTabClickRow.style.display = stHasDelay ? 'table-row' : 'none';
                    // Same-tab After Click Delay: only when delay active AND "Redirect On Click" checked.
                    var stAfterRow = document.getElementById('wp-same-tab-after-click');
                    var stClick = form.querySelector('input[name="same_tab_require_click"]');
                    if (stAfterRow) stAfterRow.style.display = (stHasDelay && stClick && stClick.checked) ? 'table-row' : 'none';
                    if (newTabRow) newTabRow.style.display = 'none';
                    if (afterClickRow) afterClickRow.style.display = 'none';
                } else {
                    if (sameTabRow) sameTabRow.style.display = 'none';
                    if (sameTabClickRow) sameTabClickRow.style.display = 'none';
                    var stAfterRowHide = document.getElementById('wp-same-tab-after-click');
                    if (stAfterRowHide) stAfterRowHide.style.display = 'none';
                    if (newTabRow) newTabRow.style.display = 'table-row';
                    // After Click Delay only when a new-tab delay is active.
                    var ntDelayFields = document.getElementById('wp-new-tab-delay-fields');
                    var ntHasDelay = ntDelayFields && ntDelayFields.style.display !== 'none';
                    if (afterClickRow) afterClickRow.style.display = ntHasDelay ? 'table-row' : 'none';
                }
            }
            if (openModeInput) openModeInput.addEventListener('change', updateOpenModeUI);
            updateOpenModeUI();



            ((Form) => {

                let Selected_Links = Form.querySelector("textarea[name=selected_links_list]");

                let Counter = document.getElementById("wp-selected-links-count");

                if (!Selected_Links || !Counter) return false;


            })(form);

            (() => {
                let Checkbox = document.getElementById("geo_filter_enabled");
                if (!Checkbox) return;
                let rows = document.querySelectorAll('.dd-geo-row');
                let Toggle = () => {
                    rows.forEach(function (r) { r.style.display = Checkbox.checked ? "table-row" : "none"; });
                };
                Checkbox.addEventListener("change", Toggle);
                Toggle();
            })();

        });
    <?php }); ?>

    <?php devdredi_admin_js_capture(function () { ?>
        document.addEventListener('DOMContentLoaded', function () {
            var countries = [
                { code: "AF", name: "Afghanistan" },
                { code: "AX", name: "Åland Islands" },
                { code: "AL", name: "Albania" },
                { code: "DZ", name: "Algeria" },
                { code: "AS", name: "American Samoa" },
                { code: "AD", name: "Andorra" },
                { code: "AO", name: "Angola" },
                { code: "AI", name: "Anguilla" },
                { code: "AQ", name: "Antarctica" },
                { code: "AG", name: "Antigua and Barbuda" },
                { code: "AR", name: "Argentina" },
                { code: "AM", name: "Armenia" },
                { code: "AW", name: "Aruba" },
                { code: "AU", name: "Australia" },
                { code: "AT", name: "Austria" },
                { code: "AZ", name: "Azerbaijan" },
                { code: "BS", name: "Bahamas" },
                { code: "BH", name: "Bahrain" },
                { code: "BD", name: "Bangladesh" },
                { code: "BB", name: "Barbados" },
                { code: "BY", name: "Belarus" },
                { code: "BE", name: "Belgium" },
                { code: "BZ", name: "Belize" },
                { code: "BJ", name: "Benin" },
                { code: "BM", name: "Bermuda" },
                { code: "BT", name: "Bhutan" },
                { code: "BO", name: "Bolivia, Plurinational State of" },
                { code: "BQ", name: "Bonaire, Sint Eustatius and Saba" },
                { code: "BA", name: "Bosnia and Herzegovina" },
                { code: "BW", name: "Botswana" },
                { code: "BV", name: "Bouvet Island" },
                { code: "BR", name: "Brazil" },
                { code: "IO", name: "British Indian Ocean Territory" },
                { code: "BN", name: "Brunei Darussalam" },
                { code: "BG", name: "Bulgaria" },
                { code: "BF", name: "Burkina Faso" },
                { code: "BI", name: "Burundi" },
                { code: "KH", name: "Cambodia" },
                { code: "CM", name: "Cameroon" },
                { code: "CA", name: "Canada" },
                { code: "CV", name: "Cape Verde" },
                { code: "KY", name: "Cayman Islands" },
                { code: "CF", name: "Central African Republic" },
                { code: "TD", name: "Chad" },
                { code: "CL", name: "Chile" },
                { code: "CN", name: "China" },
                { code: "CX", name: "Christmas Island" },
                { code: "CC", name: "Cocos (Keeling) Islands" },
                { code: "CO", name: "Colombia" },
                { code: "KM", name: "Comoros" },
                { code: "CG", name: "Congo" },
                { code: "CD", name: "Congo, the Democratic Republic of the" },
                { code: "CK", name: "Cook Islands" },
                { code: "CR", name: "Costa Rica" },
                { code: "CI", name: "Côte d'Ivoire" },
                { code: "HR", name: "Croatia" },
                { code: "CU", name: "Cuba" },
                { code: "CW", name: "Curaçao" },
                { code: "CY", name: "Cyprus" },
                { code: "CZ", name: "Czech Republic" },
                { code: "DK", name: "Denmark" },
                { code: "DJ", name: "Djibouti" },
                { code: "DM", name: "Dominica" },
                { code: "DO", name: "Dominican Republic" },
                { code: "EC", name: "Ecuador" },
                { code: "EG", name: "Egypt" },
                { code: "SV", name: "El Salvador" },
                { code: "GQ", name: "Equatorial Guinea" },
                { code: "ER", name: "Eritrea" },
                { code: "EE", name: "Estonia" },
                { code: "ET", name: "Ethiopia" },
                { code: "FK", name: "Falkland Islands (Malvinas)" },
                { code: "FO", name: "Faroe Islands" },
                { code: "FJ", name: "Fiji" },
                { code: "FI", name: "Finland" },
                { code: "FR", name: "France" },
                { code: "GF", name: "French Guiana" },
                { code: "PF", name: "French Polynesia" },
                { code: "TF", name: "French Southern Territories" },
                { code: "GA", name: "Gabon" },
                { code: "GM", name: "Gambia" },
                { code: "GE", name: "Georgia" },
                { code: "DE", name: "Germany" },
                { code: "GH", name: "Ghana" },
                { code: "GI", name: "Gibraltar" },
                { code: "GR", name: "Greece" },
                { code: "GL", name: "Greenland" },
                { code: "GD", name: "Grenada" },
                { code: "GP", name: "Guadeloupe" },
                { code: "GU", name: "Guam" },
                { code: "GT", name: "Guatemala" },
                { code: "GG", name: "Guernsey" },
                { code: "GN", name: "Guinea" },
                { code: "GW", name: "Guinea-Bissau" },
                { code: "GY", name: "Guyana" },
                { code: "HT", name: "Haiti" },
                { code: "HM", name: "Heard Island and McDonald Islands" },
                { code: "VA", name: "Holy See (Vatican City State)" },
                { code: "HN", name: "Honduras" },
                { code: "HK", name: "Hong Kong" },
                { code: "HU", name: "Hungary" },
                { code: "IS", name: "Iceland" },
                { code: "IN", name: "India" },
                { code: "ID", name: "Indonesia" },
                { code: "IR", name: "Iran, Islamic Republic of" },
                { code: "IQ", name: "Iraq" },
                { code: "IE", name: "Ireland" },
                { code: "IM", name: "Isle of Man" },
                { code: "IL", name: "Israel" },
                { code: "IT", name: "Italy" },
                { code: "JM", name: "Jamaica" },
                { code: "JP", name: "Japan" },
                { code: "JE", name: "Jersey" },
                { code: "JO", name: "Jordan" },
                { code: "KZ", name: "Kazakhstan" },
                { code: "KE", name: "Kenya" },
                { code: "KI", name: "Kiribati" },
                { code: "KP", name: "Korea, Democratic People's Republic of" },
                { code: "KR", name: "Korea, Republic of" },
                { code: "KW", name: "Kuwait" },
                { code: "KG", name: "Kyrgyzstan" },
                { code: "LA", name: "Lao People's Democratic Republic" },
                { code: "LV", name: "Latvia" },
                { code: "LB", name: "Lebanon" },
                { code: "LS", name: "Lesotho" },
                { code: "LR", name: "Liberia" },
                { code: "LY", name: "Libya" },
                { code: "LI", name: "Liechtenstein" },
                { code: "LT", name: "Lithuania" },
                { code: "LU", name: "Luxembourg" },
                { code: "MO", name: "Macao" },
                { code: "MK", name: "Macedonia, The Former Yugoslav Republic of" },
                { code: "MG", name: "Madagascar" },
                { code: "MW", name: "Malawi" },
                { code: "MY", name: "Malaysia" },
                { code: "MV", name: "Maldives" },
                { code: "ML", name: "Mali" },
                { code: "MT", name: "Malta" },
                { code: "MH", name: "Marshall Islands" },
                { code: "MQ", name: "Martinique" },
                { code: "MR", name: "Mauritania" },
                { code: "MU", name: "Mauritius" },
                { code: "YT", name: "Mayotte" },
                { code: "MX", name: "Mexico" },
                { code: "FM", name: "Micronesia, Federated States of" },
                { code: "MD", name: "Moldova, Republic of" },
                { code: "MC", name: "Monaco" },
                { code: "MN", name: "Mongolia" },
                { code: "ME", name: "Montenegro" },
                { code: "MS", name: "Montserrat" },
                { code: "MA", name: "Morocco" },
                { code: "MZ", name: "Mozambique" },
                { code: "MM", name: "Myanmar" },
                { code: "NA", name: "Namibia" },
                { code: "NR", name: "Nauru" },
                { code: "NP", name: "Nepal" },
                { code: "NL", name: "Netherlands" },
                { code: "NC", name: "New Caledonia" },
                { code: "NZ", name: "New Zealand" },
                { code: "NI", name: "Nicaragua" },
                { code: "NE", name: "Niger" },
                { code: "NG", name: "Nigeria" },
                { code: "NU", name: "Niue" },
                { code: "NF", name: "Norfolk Island" },
                { code: "MP", name: "Northern Mariana Islands" },
                { code: "NO", name: "Norway" },
                { code: "OM", name: "Oman" },
                { code: "PK", name: "Pakistan" },
                { code: "PW", name: "Palau" },
                { code: "PS", name: "Palestinian Territory, Occupied" },
                { code: "PA", name: "Panama" },
                { code: "PG", name: "Papua New Guinea" },
                { code: "PY", name: "Paraguay" },
                { code: "PE", name: "Peru" },
                { code: "PH", name: "Philippines" },
                { code: "PN", name: "Pitcairn" },
                { code: "PL", name: "Poland" },
                { code: "PT", name: "Portugal" },
                { code: "PR", name: "Puerto Rico" },
                { code: "QA", name: "Qatar" },
                { code: "RE", name: "Réunion" },
                { code: "RO", name: "Romania" },
                { code: "RU", name: "Russian Federation" },
                { code: "RW", name: "Rwanda" },
                { code: "BL", name: "Saint Barthélemy" },
                { code: "SH", name: "Saint Helena, Ascension and Tristan da Cunha" },
                { code: "KN", name: "Saint Kitts and Nevis" },
                { code: "LC", name: "Saint Lucia" },
                { code: "MF", name: "Saint Martin (French part)" },
                { code: "PM", name: "Saint Pierre and Miquelon" },
                { code: "VC", name: "Saint Vincent and the Grenadines" },
                { code: "WS", name: "Samoa" },
                { code: "SM", name: "San Marino" },
                { code: "ST", name: "Sao Tome and Principe" },
                { code: "SA", name: "Saudi Arabia" },
                { code: "SN", name: "Senegal" },
                { code: "RS", name: "Serbia" },
                { code: "SC", name: "Seychelles" },
                { code: "SL", name: "Sierra Leone" },
                { code: "SG", name: "Singapore" },
                { code: "SX", name: "Sint Maarten (Dutch part)" },
                { code: "SK", name: "Slovakia" },
                { code: "SI", name: "Slovenia" },
                { code: "SB", name: "Solomon Islands" },
                { code: "SO", name: "Somalia" },
                { code: "ZA", name: "South Africa" },
                { code: "GS", name: "South Georgia and the South Sandwich Islands" },
                { code: "SS", name: "South Sudan" },
                { code: "ES", name: "Spain" },
                { code: "LK", name: "Sri Lanka" },
                { code: "SD", name: "Sudan" },
                { code: "SR", name: "Suriname" },
                { code: "SJ", name: "Svalbard and Jan Mayen" },
                { code: "SZ", name: "Swaziland" },
                { code: "SE", name: "Sweden" },
                { code: "CH", name: "Switzerland" },
                { code: "SY", name: "Syrian Arab Republic" },
                { code: "TW", name: "Taiwan, Province of China" },
                { code: "TJ", name: "Tajikistan" },
                { code: "TZ", name: "Tanzania, United Republic of" },
                { code: "TH", name: "Thailand" },
                { code: "TL", name: "Timor-Leste" },
                { code: "TG", name: "Togo" },
                { code: "TK", name: "Tokelau" },
                { code: "TO", name: "Tonga" },
                { code: "TT", name: "Trinidad and Tobago" },
                { code: "TN", name: "Tunisia" },
                { code: "TR", name: "Turkey" },
                { code: "TM", name: "Turkmenistan" },
                { code: "TC", name: "Turks and Caicos Islands" },
                { code: "TV", name: "Tuvalu" },
                { code: "UG", name: "Uganda" },
                { code: "UA", name: "Ukraine" },
                { code: "AE", name: "United Arab Emirates" },
                { code: "GB", name: "United Kingdom" },
                { code: "US", name: "United States" },
                { code: "UM", name: "United States Minor Outlying Islands" },
                { code: "UY", name: "Uruguay" },
                { code: "UZ", name: "Uzbekistan" },
                { code: "VU", name: "Vanuatu" },
                { code: "VE", name: "Venezuela, Bolivarian Republic of" },
                { code: "VN", name: "Viet Nam" },
                { code: "VG", name: "Virgin Islands, British" },
                { code: "VI", name: "Virgin Islands, U.S." },
                { code: "WF", name: "Wallis and Futuna" },
                { code: "EH", name: "Western Sahara" },
                { code: "YE", name: "Yemen" },
                { code: "ZM", name: "Zambia" },
                { code: "ZW", name: "Zimbabwe" }
            ];

            var searchInput = document.getElementById('geo_country_search');
            var countryList = document.getElementById('geo_country_list');
            var selectedList = document.getElementById('geo_selected_countries');
            var storeWhite = document.getElementById('geo_filter_whitelist');
            var storeBlack = document.getElementById('geo_filter_blacklist');
            var geoRemoveAll = document.getElementById('geo-removeall');

            if (searchInput && countryList && selectedList && storeWhite && storeBlack) {
                // Each mode keeps its own separate list; the picker operates on the active mode's store.
                var activeStore = function () {
                    var m = document.querySelector('#devdredi-form input[name="geo_filter_mode"]:checked');
                    return (m && m.value === 'blacklist') ? storeBlack : storeWhite;
                };
                var getCodes = function () {
                    return (activeStore().value || '').split(',').map(function (c) { return c.trim().toUpperCase(); }).filter(Boolean);
                };
                var setCodes = function (codes) { activeStore().value = codes.join(','); };
                var nameOf = function (code) { var c = countries.find(function (x) { return x.code === code; }); return c ? c.name : code; };

                var renderSelected = function () {
                    selectedList.innerHTML = '';
                    var codes = getCodes();
                    if (geoRemoveAll) {
                        geoRemoveAll.style.display = codes.length ? '' : 'none';
                        var ab = geoRemoveAll.querySelector('[data-act="ask"]'), cb = geoRemoveAll.querySelector('[data-act="confirm"]');
                        if (ab) ab.style.display = ''; if (cb) cb.style.display = 'none';
                    }
                    if (!codes.length) return;
                    var wrap = document.createElement('div'); wrap.className = 'dd-sel-group';
                    var head = document.createElement('div'); head.className = 'dd-sel-head'; head.textContent = 'Selected countries (' + codes.length + ')';
                    wrap.appendChild(head);
                    codes.forEach(function (code) {
                        var row = document.createElement('div'); row.className = 'dd-sel-row';
                        var info = document.createElement('span'); info.textContent = nameOf(code) + ' (' + code + ')'; info.style.minWidth = '0';
                        var actions = document.createElement('span'); actions.style.display = 'flex'; actions.style.alignItems = 'center'; actions.style.gap = '12px'; actions.style.flexShrink = '0';
                        var hits = document.createElement('span'); hits.className = 'dd-sel-hits'; hits.appendChild(document.createTextNode('Redirects: '));
                        var hitsNum = document.createElement('span'); hitsNum.className = 'dd-sel-hits-num'; hitsNum.textContent = String((window.DEVDREDI_COUNTS && window.DEVDREDI_COUNTS.country && window.DEVDREDI_COUNTS.country[code]) || 0); hits.appendChild(hitsNum);
                        var x = document.createElement('span'); x.className = 'dd-sel-x'; x.title = 'Remove'; x.textContent = 'Remove';
                        x.addEventListener('click', function () { setCodes(getCodes().filter(function (c) { return c !== code; })); renderSelected(); renderResults(); });
                        actions.appendChild(hits); actions.appendChild(x);
                        row.appendChild(info); row.appendChild(actions);
                        wrap.appendChild(row);
                    });
                    selectedList.appendChild(wrap);
                };
                window.wpRenderSelectedCountries = renderSelected;

                var addCode = function (code) {
                    var codes = getCodes();
                    if (codes.indexOf(code) !== -1) return;
                    codes.push(code); setCodes(codes); renderSelected();
                };

                var renderResults = function () {
                    var q = (searchInput.value || '').trim().toLowerCase();
                    countryList.innerHTML = '';
                    if (q === '') { countryList.style.display = 'none'; return; }
                    var codes = getCodes(), shown = 0;
                    countries.forEach(function (c) {
                        if (shown >= 50) return;
                        if (c.name.toLowerCase().indexOf(q) === -1 && c.code.toLowerCase().indexOf(q) === -1) return;
                        if (codes.indexOf(c.code) !== -1) return; // already selected
                        shown++;
                        var opt = document.createElement('div'); opt.className = 'dd-geo-opt';
                        var label = document.createElement('span'); label.textContent = c.name + ' (' + c.code + ')';
                        var add = document.createElement('span'); add.className = 'dd-geo-add'; add.textContent = '+ Add';
                        opt.appendChild(label); opt.appendChild(add);
                        opt.addEventListener('click', function () { addCode(c.code); searchInput.value = ''; renderResults(); searchInput.focus(); });
                        countryList.appendChild(opt);
                    });
                    if (!shown) {
                        var empty = document.createElement('div'); empty.className = 'dd-geo-empty'; empty.textContent = 'No matches';
                        countryList.appendChild(empty);
                    }
                    countryList.style.display = 'block';
                };

                searchInput.addEventListener('input', renderResults);
                searchInput.addEventListener('focus', renderResults);
                document.addEventListener('click', function (e) {
                    if (!searchInput.parentNode.contains(e.target)) countryList.style.display = 'none';
                });

                // Switching mode swaps the picker to that mode's own list.
                document.querySelectorAll('#devdredi-form input[name="geo_filter_mode"]').forEach(function (r) {
                    r.addEventListener('change', function () {
                        searchInput.value = '';
                        countryList.style.display = 'none';
                        renderSelected();
                    });
                });

                if (geoRemoveAll) {
                    geoRemoveAll.addEventListener('click', function (e) {
                        var a = e.target.getAttribute('data-act');
                        var ab = geoRemoveAll.querySelector('[data-act="ask"]'), cb = geoRemoveAll.querySelector('[data-act="confirm"]');
                        if (a === 'ask') { ab.style.display = 'none'; cb.style.display = ''; }
                        else if (a === 'no') { ab.style.display = ''; cb.style.display = 'none'; }
                        else if (a === 'yes') { setCodes([]); renderSelected(); renderResults(); }
                    });
                }

                renderSelected();
            }
        });

    <?php }); ?>


            <input type="hidden" name="devdredi_form_end" value="1">
        </form>
        </main>
    </div>
    <?php devdredi_admin_js_capture(function () { ?>
    /* Before a Save: what is typed but not added yet is added, and a wrong value is pointed at when it can be seen.
       The form is novalidate on purpose: the browser's own check refuses the Save without a word when the wrong value
       sits in a field that is hidden at the moment. The server corrects those and says so. */
    (function () {
        var form = document.getElementById('devdredi-form');
        if (!form) return;
        var seen = function (el) { return el.getClientRects().length > 0; };
        form.addEventListener('submit', function (e) {
            var by = e.submitter;
            var stop = function () { e.preventDefault(); e.stopImmediatePropagation(); };
            if (by && by.name !== 'devdredi_save' && by.name !== 'devdredi_run') { // Stop and Reset never wait for a field, but they do not save what is typed
                if (!window.ddMayLose(true)) stop(); // the page is loaded again: a dragged order goes too
                return;
            }
            var ids = ['custom', 'ref', 'prov', 'transit', 'plc', 'bypass'];
            for (var i = 0; i < ids.length; i++) {
                var input = document.getElementById('dd-' + ids[i] + '-input'), add = document.getElementById('dd-' + ids[i] + '-add');
                // a locked single value (transit, bypass) keeps its text in the hidden input while the store holds it
                var store = { transit: 'dd-transit-store', bypass: 'dd-bypass-store' }[ids[i]];
                if (!input || !add || !input.value.trim() || (store && document.getElementById(store).value.trim())) continue;
                add.click();
                var left = store ? !document.getElementById(store).value.trim() : !!input.value.trim();
                if (left && seen(input)) { stop(); input.focus(); input.scrollIntoView({ block: 'center' }); return; }
            }
            for (var n = 0; n < form.elements.length; n++) {
                var el = form.elements[n];
                if (el.willValidate && !el.validity.valid && seen(el)) { stop(); el.reportValidity(); return; }
            }
        }, true);
    })();
    /* Preserve scroll position across the Save (full POST reload). */
    (function () {
        var KEY = 'devdredi_scroll';
        var form = document.getElementById('devdredi-form');
        if (form) form.addEventListener('submit', function () {
            try { sessionStorage.setItem(KEY, String(window.scrollY || window.pageYOffset || 0)); } catch (e) {}
        });
        window.addEventListener('load', function () {
            try {
                var y = sessionStorage.getItem(KEY);
                if (y !== null) { sessionStorage.removeItem(KEY); window.scrollTo(0, parseInt(y, 10) || 0); }
            } catch (e) {}
        });
    })();
    <?php }); ?>
    <?php devdredi_admin_js_capture(function () { ?>
    /* Instant (no-reload) rule switching: repopulate the whole form from preloaded per-rule
       settings. Falls back to the normal ?rule= navigation if anything is unavailable. */
    (function () {
        var SWITCH_NONCE = <?php echo wp_json_encode(wp_create_nonce('devdredi_rule_action')); ?>;
        var AJAX_URL = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
        // Only the editor: the "Save My Version" form above it carries the same names with the typed values of one rule.
        function q(n){ return document.querySelector('#devdredi-form [name="'+n+'"]'); }
        function all(n){ return document.querySelectorAll('#devdredi-form [name="'+n+'"]'); }
        function fire(el){ if(el) el.dispatchEvent(new Event('change', { bubbles:true })); }
        function setVal(n,v){ var e=q(n); if(e){ e.value = (v==null?'':v); } }
        function setNum(n,v){ var e=q(n); if(e){ e.value = (v===''||v==null)?'0':v; } }
        function setCheck(n,v){ var e=q(n); if(e){ e.checked = !!(parseInt(v,10)||0); fire(e); } }
        function setRadio(n,val){ all(n).forEach(function(r){ r.checked = (r.value===val); }); fire(document.querySelector('#devdredi-form [name="'+n+'"]:checked')); }
        function setStore(id,v){ var e=document.getElementById(id); if(e){ e.value = (v==null?'':v); } }
        // What is typed in this rule and not saved yet: leaving the rule asks first.
        var cleanForm = null;
        function formText(){
            var out = [];
            new FormData(document.getElementById('devdredi-form')).forEach(function(v, k){ if (['rule_order','rm_order_was','rm_rule_mark','rm_editing_rule'].indexOf(k) === -1) out.push(k + '=' + v); });
            return out.join('\n');
        }
        var touched = false; // an edit made while the page still loads is an edit: only what the page itself fills in later moves the baseline
        ['input', 'change', 'click', 'drop'].forEach(function(n){ document.addEventListener(n, function(e){ if (e.isTrusted) touched = true; }, true); });
        setTimeout(function(){ if (!touched) cleanForm = formText(); }, 0);
        cleanForm = formText();
        // Typed before this script ran: the field no longer holds what the server sent.
        if ([].some.call(document.getElementById('devdredi-form').elements, function(el){ return /^(text|number|textarea|date|time)$/.test(el.type) && el.getClientRects().length && el.value !== el.defaultValue; })) { touched = true; cleanForm = ''; }
        window.addEventListener('load', function(){ setTimeout(function(){ if (!touched) cleanForm = formText(); }, 0); });
        window.ddMayLose = function(reload){ var order = document.getElementById('dd-rule-order'); return (formText() === cleanForm && !(reload && order && order.value)) || window.confirm('This rule has changes that are not saved. Continue and lose them?'); };
        function dd(n,v){ if(window.ddSetSelect) window.ddSetSelect(n, v==null?'':String(v)); }

        function applyRule(id, row){
            var s = window.DEVDREDI_RULES[id];
            var ro = s.run_once || 'never', show = s._show; // the same numbers the server prints

            // list-widget stores first, then reinit them
            setStore('dd-destlinks-field', s.links_list);
            setStore('dd-custom-store', s.custom_links_list);
            var refList = document.getElementById('dd-referrer-list'); if (refList) { refList.value = s.referrer_list || ''; }
            setStore('dd-pick-store', s.selected_links_list);
            setStore('dd-pick-meta', s.selected_links_meta);
            setStore('dd-plc-store', s.page_links_contains);
            setStore('dd-transit-store', s.transit_domain);
            setStore('dd-bypass-store', s.fallback_url);
            setStore('geo_filter_whitelist', s.geo_filter_whitelist);
            setStore('geo_filter_blacklist', s.geo_filter_blacklist);
            var roEl = document.getElementById('dd-run-once'); if(roEl) roEl.value = ro;

            setVal('never_ips', s.never_ips); setVal('never_uas', s.never_uas);
            var nvRoles = String(s.never_roles || '').split(',');
            all('never_roles[]').forEach(function(c){ c.checked = nvRoles.indexOf(c.value) !== -1; });

            // checkboxes
            [['links_repeat',s.links_repeat],['after_click_enabled',s.after_click_enabled],
             ['same_tab_require_click',show.same_tab_require_click],['same_tab_after_click_enabled',s.same_tab_after_click_enabled],
             ['geo_filter_enabled',s.geo_filter_enabled],['trust_proxy',s.trust_proxy],
             ['device_desktop',s.device_desktop],['device_mobile',s.device_mobile],['device_tablet',s.device_tablet],
             ['purge_cache_on_save',s.purge_cache_on_save],['referrer_only_selected',s.referrer_only_selected],['skip_bots',s.skip_bots],['skip_old_browsers',s.skip_old_browsers],['visitor_check',s.visitor_check],['daily_limit_enabled',s.daily_limit_enabled],['never_ips_enabled',s.never_ips_enabled],['never_uas_enabled',s.never_uas_enabled],['never_roles_enabled',s.never_roles_enabled],['referrer_utm_scan',s.referrer_utm_scan],['outside_only',s.outside_only],['search_noindex',s.search_noindex],['search_disallow',s.search_disallow],['analytics_report',s.analytics_report]
            ].forEach(function(p){ setCheck(p[0],p[1]); });

            // numbers
            [['same_tab_delay_min',show.same_tab_delay_min],['same_tab_delay_max',show.same_tab_delay_max],
             ['new_tab_delay_min',show.new_tab_delay_min],['new_tab_delay_max',show.new_tab_delay_max],
             ['after_click_min',s.after_click_min],['after_click_max',s.after_click_max],
             ['same_tab_after_click_min',s.same_tab_after_click_min],['same_tab_after_click_max',s.same_tab_after_click_max],
             ['descending_seed',s.descending_seed]
            ].forEach(function(p){ setNum(p[0],p[1]); });

            // derived: runtime split, revisit value, open-on-every
            var rt = parseInt(s.runtime_minutes,10) || 0;
            setNum('run_time_days', Math.floor(rt/1440));
            setNum('run_time_hours', Math.floor((rt/60)%24));
            setNum('run_time_minutes', rt%60);
            setNum('revisit_delay', show.revisit_delay);
            setNum('open_on_every', show.open_on_every);

            // range (spread) — fire input so its distribution preview refreshes
            var sp = q('descending_spread'); if(sp){ sp.value = (s.descending_spread===''||s.descending_spread==null)?0.5:s.descending_spread; sp.dispatchEvent(new Event('input',{bubbles:true})); fire(sp); }

            // timezone select
            setVal('daily_limit_min', s.daily_limit_min); setVal('daily_limit_max', s.daily_limit_max);
            setVal('schedule_timezone', s.schedule_timezone); fire(q('schedule_timezone'));
            setVal('schedule_start_date', s.schedule_start_date); setVal('schedule_end_date', s.schedule_end_date);

            // weekdays
            var wd = Array.isArray(s.run_weekdays) ? s.run_weekdays.map(Number) : [];
            for(var d=1; d<=7; d++){ var w=q('weekday_'+d); if(w) w.checked = wd.indexOf(d)!==-1; }

            // specific times (3 rows)
            var st = Array.isArray(s.specific_times) ? s.specific_times : [];
            for(var i=1;i<=3;i++){ var r=st[i-1]||{}; var en=q('specific_time_'+i+'_enable'); if(en) en.checked = !!(parseInt(r.enable,10)||0); setVal('specific_time_'+i+'_start', r.start||'00:00'); setVal('specific_time_'+i+'_end', r.end||'23:59'); }

            // radios (fire change to refresh conditional rows)
            setRadio('geo_filter_mode', (s.geo_filter_mode==='blacklist')?'blacklist':'whitelist');
            setRadio('same_tab_delay_mode', show.same_tab_delay_mode);
            setRadio('new_tab_delay_mode', show.new_tab_delay_mode);
            setRadio('what_to_redirect', s.what_to_redirect||'entire_website');
            setRadio('redirect_source', s.redirect_source||'provided');

            // custom dropdowns (each fires change -> reveals refresh; rf_* recompute run_once)
            dd('redirect_type', s.redirect_type||'js');
            dd('links_mode', s.links_mode||'sequential');
            dd('open_mode', s.open_mode||'same_tab');
            setStore('dd-open-mode-kept', show.open_mode_kept);
            dd('run_mode', s.run_mode||'unlimited');
            dd('fallback_mode', s.fallback_mode||'leave');
            dd('revisit_delay_unit', show.revisit_delay_unit);
            dd('rf_matchby', show.rf_matchby);
            dd('rf_freq', show.rf_freq);

            // rebuild stateful list widgets + geo chips
            (window.DEVDREDI_REINIT||[]).forEach(function(fn){ try{ fn(); }catch(e){} });
            if (window.wpRenderSelectedCountries) { try{ window.wpRenderSelectedCountries(); }catch(e){} }

            // footer + active row + the rule that Save/Run/Stop will target
            var ed = document.getElementById('dd-editing-rule'); if(ed) ed.value = id;
            var mk = document.getElementById('dd-rule-mark'); if(mk) mk.value = s._mark||'';
            var nk = document.getElementById('dd-rule-nickname'); if(nk) nk.value = s.nickname||'';
            var rows = [].slice.call(document.querySelectorAll('.dd-rule-row'));
            rows.forEach(function(r){ var on = (r===row); r.classList.toggle('is-active', on); var ni = r.querySelector('.dd-rule-name'); if (ni) { var own = window.DEVDREDI_RULES[r.getAttribute('data-rule')]; if (own) ni.value = own.nickname||''; if (on) ni.name = 'dd_nick_input'; else ni.removeAttribute('name'); ni.readOnly = !on; ni.style.background = on ? '#fff' : '#f9fafb'; } });
            var pos = rows.indexOf(row)+1;
            var running = (s.plugin_state==='running');
            var btn = document.getElementById('devdredi-main-button');
            if(btn){
                btn.name = running ? 'devdredi_stop' : 'devdredi_run';
                btn.textContent = running ? ('Stop Rule #'+pos) : ('Save & Run Rule #'+pos);
                btn.className = running ? 'dd-btn-danger' : 'dd-btn-primary';
            }
            var stx = document.getElementById('devdredi-status-text');
            if(stx){
                stx.innerHTML = running ? '<span class="w-2 h-2 rounded-full bg-emerald-500"></span>Running'
                                        : '<span class="w-2 h-2 rounded-full bg-gray-400"></span>Stopped';
                stx.className = 'inline-flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap ' + (running ? 'text-emerald-600' : 'text-gray-500');
            }

            // best-effort persist so a later manual refresh shows this rule
            try {
                var fd = new FormData(); fd.append('action','devdredi_set_active'); fd.append('rule', id); fd.append('_n', SWITCH_NONCE);
                fetch(AJAX_URL, { method:'POST', credentials:'same-origin', body: fd });
            } catch(e){}
            cleanForm = formText();
        }

        // Click anywhere on a rule row to switch (like tabs) — but leave the action buttons,
        // rename pencil, drag handle and delete-confirm to their own handlers.
        document.addEventListener('click', function(e){
            if (e.target.closest('.dd-rule-actions, .dd-rule-edit, .dd-rule-handle, .dd-rule-confirm, .dd-rule-runstop, .dd-range')) return;
            var row = e.target.closest('.dd-rule-row'); if (!row) return;
            // Clicking the nickname field of the already-active rule should let you type, not re-switch.
            if (e.target.closest('.dd-rule-name') && row.classList.contains('is-active')) return;
            if (row.classList.contains('is-active')) { e.preventDefault(); return; } // already open: filling it again would undo what was typed
            if (!window.ddMayLose()) { e.preventDefault(); return; }
            var id = row.getAttribute('data-rule');
            var link = row.querySelector('.dd-rule-id');
            if (!id || !window.DEVDREDI_RULES || !window.DEVDREDI_RULES[id]) { if (link) window.location.href = link.href; return; }
            e.preventDefault();
            try { applyRule(id, row); }
            catch (err) { try { console.error('DDRM instant switch failed, reloading', err); } catch(_){} if (link) window.location.href = link.href; }
        });

        // Per-row play/stop: switch the form to that rule (so rm_editing_rule travels with the POST),
        // then trigger the main Save & Run / Stop button — keeping the row icon and that button in sync.
        document.addEventListener('click', function(e){
            var b = e.target.closest('.dd-rule-runstop'); if (!b) return;
            e.preventDefault();
            var row = b.closest('.dd-rule-row'); if (!row) return;
            var id = row.getAttribute('data-rule');
            var link = row.querySelector('.dd-rule-id');
            if (!row.classList.contains('is-active')) {
                if (!window.ddMayLose()) return;
                if (!id || !window.DEVDREDI_RULES || !window.DEVDREDI_RULES[id]) { if (link) window.location.href = link.href; return; }
                try { applyRule(id, row); }
                catch (err) { if (link) window.location.href = link.href; return; }
            }
            var mb = document.getElementById('devdredi-main-button');
            if (mb) mb.click();
        });

        // While a rule is added, copied or deleted the editor waits: what is typed meanwhile would be lost in the switch.
        var ruleBusy = false;
        var ADMIN_URL = <?php echo wp_json_encode(admin_url('admin.php?page=devdome-redirect-manager')); ?>;
        function freeze(on){ ruleBusy = on; var f = document.getElementById('devdredi-form'); if (f) { f.inert = on; f.style.opacity = on ? '0.6' : ''; } }
        function openRule(id){ window.location.href = ADMIN_URL + (id ? '&rule=' + encodeURIComponent(id) : ''); }
        // No clear answer: it may have been done. The stored list is read again, the action is never sent twice.
        function unsure(editing){
            freeze(false);
            if (cleanForm !== null && formText() !== cleanForm) { window.alert('No clear answer from the server: the rule list may have changed or not. Nothing you typed was lost. Save it or copy it, then reload the page to see the rules as they are stored.'); return; }
            openRule(editing);
        }
        function refused(res){ freeze(false); var t = res && typeof res.data === 'string' ? res.data : 'The server refused this.'; window.alert(t.charAt(0).toUpperCase() + t.slice(1)); }

        // Duplicate / delete with no full reload. The form is only re-applied when the
        // active (edited) rule actually changes, so unsaved edits aren't wiped by an other-delete.
        document.addEventListener('click', function(e){
            var a = e.target.closest('a[href*="rm_rule_action="]');
            if (!a) return;
            var m = (a.getAttribute('href')||'').match(/rm_rule_action=(duplicate|delete)/);
            if (!m) return;
            var idm = (a.getAttribute('href')||'').match(/rm_rule_id=([^&]+)/);
            var rid = idm ? decodeURIComponent(idm[1]) : '';
            if (!rid) return;
            e.preventDefault();
            var editing = (document.getElementById('dd-editing-rule')||{}).value || '';
            if (ruleBusy) return;
            // the copy opens, and it is a copy of what is stored; deleting the open rule opens another one
            if ((m[1] === 'duplicate' || rid === editing) && !window.ddMayLose()) return;
            freeze(true);
            var fd = new FormData();
            fd.append('action','devdredi_rule_action'); fd.append('rm_action', m[1]);
            fd.append('rule', rid); fd.append('editing', editing); fd.append('_n', SWITCH_NONCE);
            fetch(AJAX_URL, { method:'POST', credentials:'same-origin', body: fd })
                .then(function(r){ return r.json(); })
                .then(function(res){
                    if (res && res.success === false) { refused(res); return; }
                    if (!res || !res.success || !res.data) { unsure(editing); return; }
                    freeze(false);
                    var d = res.data;
                    window.DEVDREDI_RULES = d.settings;
                    var list = document.getElementById('dd-rule-list');
                    if (list) window.ddRelist(d.listHtml);
                    if (d.active && d.active !== editing) {
                        var row = list ? list.querySelector('.dd-rule-row[data-rule="' + d.active + '"]') : null;
                        if (row) { try { applyRule(d.active, row); } catch(err){ openRule(d.active); } }
                    }
                    devdredi_refreshLimitNote();
                })
                .catch(function(){ unsure(editing); });
        });

        // Rules are unlimited; kept as a no-op because list-refresh handlers call it.
        function devdredi_refreshLimitNote(){}

        // Add Rule with no full reload: create it server-side, re-render the list in place, switch to it.
        var addLink = document.getElementById('dd-rule-add');
        if (addLink) {
            addLink.addEventListener('click', function(e){
                e.preventDefault();
                if (ruleBusy || !window.ddMayLose()) return;
                var editing = (document.getElementById('dd-editing-rule')||{}).value || '';
                freeze(true);
                var fd = new FormData(); fd.append('action','devdredi_add_rule'); fd.append('_n', SWITCH_NONCE);
                fetch(AJAX_URL, { method:'POST', credentials:'same-origin', body: fd })
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        if (res && res.success === false) { refused(res); return; }
                        if (!res || !res.success || !res.data) { unsure(editing); return; }
                        freeze(false);
                        var d = res.data;
                        window.DEVDREDI_RULES[d.id] = d.settings;
                        var list = document.getElementById('dd-rule-list');
                        if (list) { window.ddRelist(d.listHtml); }
                        var row = list ? list.querySelector('.dd-rule-row[data-rule="' + d.id + '"]') : null;
                        if (row) { try { applyRule(d.id, row); } catch(err){ openRule(d.id); return; } try { row.scrollIntoView({ block:'nearest' }); } catch(_){} }
                        devdredi_refreshLimitNote();
                    })
                    .catch(function(){ unsure(editing); });
            });
        }
    })();
    <?php }); ?>
    <?php
    if (devdredi_db_guard_failed()) {
        // DESIGN.md 24: printed after the page (nothing is buffered), lifted to the top of the app by the footer script.
        echo '<div class="dd-banner" id="devdredi-guard-banner" style="border:1px solid #fecaca;background:#fef2f2;color:#991b1b;padding:10px 14px;border-radius:8px;margin:16px 0;">'
            . esc_html__('A database query failed while this page was built, so what it shows may be incomplete or stale. Reload the page; if it keeps happening, check the database with your host.', 'devdome-redirect-manager')
            . '</div>';
        devdredi_admin_inline_js('(function(){var b=document.getElementById("devdredi-guard-banner"),a=document.querySelector(".dd-app");if(b&&a){a.insertBefore(b,a.firstChild);}})();');
    }
    devdredi_page_rows(false);
    unset($GLOBALS['devdredi_rule']);
    devdredi_db_guard_end();
}




add_action('admin_init', 'devdredi_handle_purge_cache_debug');
function devdredi_handle_purge_cache_debug()
{
    if (isset($_POST['devdredi_purge_cache']) && current_user_can('manage_options') && check_admin_referer('devdredi_save_settings', 'devdredi_nonce')) {
        devdredi_purge_plugin_cache();
        add_action('admin_notices', function () {
            echo '<div class="updated"><p>Cache purged successfully.</p></div>';
        });
    }
}
