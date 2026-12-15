<?php
/**
 * Settings store (custom key/value table) + small setting/session helpers.
 *
 * Rules: every rule keeps its OWN full copy of the settings, stored namespaced as
 * "rule__<id>__<name>". devdredi_get_setting()/update_setting() transparently read/write the
 * ACTIVE rule's copy, so all existing call sites become per-rule with no changes. A small set
 * of keys (the rules index, the editing pointer, the shared bot feed) stay global.
 */

defined('ABSPATH') || exit;

/** Keys that are NOT per-rule (shared across the whole plugin). */
function devdredi_global_setting_keys()
{
    return array('rm_rules', 'active_rule');
}

/** Effective schedule mode for the active rule. */
function devdredi_effective_run_mode()
{
    return devdredi_get_setting('run_mode', 'unlimited');
}

/** The rule whose settings get/update currently operate on (engine sets this per rule in its loop). */
function devdredi_active_rule_id()
{
    if (!empty($GLOBALS['devdredi_rule'])) {
        return $GLOBALS['devdredi_rule'];
    }
    return devdredi_raw_get_setting('active_rule', 'r1');
}

/** Map a logical setting name to its stored (rule-scoped or global) name. */
function devdredi_scoped_name($name)
{
    if (in_array($name, devdredi_global_setting_keys(), true)) {
        return $name;
    }
    if (strpos($name, 'rule__') === 0) {
        return $name; // already scoped
    }
    return 'rule__' . devdredi_active_rule_id() . '__' . $name;
}

/** The settings that hold a list of values. Everything else is text and is read as it was typed ("i:42;" is no number). */
function devdredi_is_array_setting($name)
{
    $parts = explode('__', (string) $name, 3);
    return in_array(end($parts), array('rm_rules', 'run_weekdays', 'specific_times', 'kept_numbers', 'custom_domains', 'ip_list', 'ua_list', 'uu_list',
        'ip_link_index', 'ip_redirected_once', 'last_redirects', 'stats_daily', 'rc_by_source', 'rc_by_dest', 'rc_by_referrer', 'rc_by_country', 'rc_by_found'), true);
}

/**
 * One visitor, one moment: the rules are read once, before the first decision, so a change saved meanwhile never gives
 * the old address with the new destination. The counters are not part of it, they are read and written live.
 */
function devdredi_visit_rows()
{
    global $wpdb;
    unset($GLOBALS['devdredi_visit_rows']);
    $live = array_values(array_diff(devdredi_io_excluded_suffixes(), array('plugin_state', 'start_time')));
    $t = $wpdb->prefix . 'devdredi_settings';
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix; one %s per name.
    for ($try = 0; $try < 2; $try++) {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT setting_name, setting_value FROM {$t} WHERE SUBSTRING_INDEX(setting_name, '__', -1) NOT IN (" . implode(',', array_fill(0, count($live), '%s')) . ')', $live), ARRAY_A);
        if (is_array($rows) && $wpdb->last_error === '') {
            break;
        }
        $rows = null;
    }
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    if ($rows === null) {
        return false; // read one by one, two versions of a rule could be mixed: this visitor is not redirected
    }
    $GLOBALS['devdredi_visit_rows'] = array('site' => $wpdb->prefix, 'live' => array_flip($live), 'rows' => array_column($rows, 'setting_value', 'setting_name'));
    return true;
}

/** Is this setting answered from that one read? Not the counters, and not those of another site of the network. */
function devdredi_in_visit_rows($name)
{
    global $wpdb;
    $parts = explode('__', (string) $name, 3);
    return isset($GLOBALS['devdredi_visit_rows']) && $GLOBALS['devdredi_visit_rows']['site'] === $wpdb->prefix && !isset($GLOBALS['devdredi_visit_rows']['live'][end($parts)]);
}

/** Direct (un-scoped) table read. */
function devdredi_raw_get_setting($name, $default = '')
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'devdredi_settings';
    $queried = false;

    if (isset($GLOBALS['devdredi_buffer'][$name])) {
        $value = $GLOBALS['devdredi_buffer'][$name]; // this change has written it already, the table has not got it yet
    } elseif (isset($GLOBALS['devdredi_page_rows'])) {
        $value = isset($GLOBALS['devdredi_page_rows'][$name]) ? $GLOBALS['devdredi_page_rows'][$name] : null; // one page = one moment
    } elseif (devdredi_in_visit_rows($name)) {
        $value = isset($GLOBALS['devdredi_visit_rows']['rows'][$name]) ? $GLOBALS['devdredi_visit_rows']['rows'][$name] : null;
    } else {
        $queried = true;
        // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; table name from $wpdb->prefix (no user input); values are prepared.
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT setting_value FROM $table_name WHERE setting_name = %s",
            $name
        ));
        // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    }

    if ($value === null) {
        if ($queried && $wpdb->last_error !== '') {
            $GLOBALS['devdredi_read_failed'] = true; // a failed read is not a missing row; the save screens refuse to write on it
        }
        return $default;
    }

    if (!devdredi_is_array_setting($name)) {
        return $value;
    }
    // allowed_classes=false: stored settings are only scalar arrays (run_weekdays, ip_list, …);
    // never instantiate an object from stored data, so a poisoned value can't trigger PHP object
    // injection on the front-end read path even if a bad value slipped past the import guard.
    $unserialized = @unserialize($value, array('allowed_classes' => false));
    return $unserialized === false ? $value : $unserialized;
}

/** Direct (un-scoped) table write. */
function devdredi_raw_update_setting($name, $value)
{
    global $wpdb;
    $table_name = $wpdb->prefix . 'devdredi_settings';

    // DESIGN.md 24: inside an action window (AJAX, ability, settings page) no write follows a failed query. The
    // boundary reports the database error; an undo step rebases the guard first (its failure is the one being undone).
    if (function_exists('devdredi_db_guard_active') && devdredi_db_guard_active()) {
        $GLOBALS['devdredi_write_failed'] = true;
        return false;
    }

    $stored = is_array($value) ? serialize($value) : $value;
    if (isset($GLOBALS['devdredi_buffer'])) {
        $GLOBALS['devdredi_buffer'][$name] = (string) $stored; // published together by devdredi_buffer_commit()
        return 1;
    }
    if (isset($GLOBALS['devdredi_page_rows'])) {
        $GLOBALS['devdredi_page_rows'][$name] = (string) $stored;
    }
    if (devdredi_in_visit_rows($name)) {
        $GLOBALS['devdredi_visit_rows']['rows'][$name] = (string) $stored;
    }
    // INSERT ... ON DUPLICATE KEY UPDATE rather than $wpdb->replace(): REPLACE is a DELETE+INSERT
    // that can deadlock under the concurrent writes the front-end counters generate (and it churns
    // the row's auto-increment id). The upsert updates in place on the UNIQUE setting_name key.
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $table_name from $wpdb->prefix; values prepared.
    $result = devdredi_locked(function () use ($wpdb, $table_name, $name, $stored) {
        return $wpdb->query($wpdb->prepare(
            "INSERT INTO $table_name (setting_name, setting_value) VALUES (%s, %s)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            $name,
            $stored
        ));
    });
    if ($result === false) {
        $GLOBALS['devdredi_write_failed'] = true; // the save screens report this instead of "Settings saved!"
    }
    return $result;
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
}

/**
 * A change of a rule is collected first and published in one go: a visitor meets the old rule or the new one, never the
 * new destination with the old address. Only rows that differ are written, so the counters of the rule stay out of it.
 */
function devdredi_buffer_begin()
{
    $GLOBALS['devdredi_buffer'] = array();
    $GLOBALS['devdredi_buffer_then'] = array();
}

function devdredi_buffer_drop()
{
    unset($GLOBALS['devdredi_buffer'], $GLOBALS['devdredi_buffer_then']);
}

/** Something outside the settings rows that belongs to the change: runs with it, inside the same transaction. */
function devdredi_buffer_then($do)
{
    if (!isset($GLOBALS['devdredi_buffer'])) {
        return false;
    }
    $GLOBALS['devdredi_buffer_then'][] = $do;
    return true;
}

/** The stored text of these settings (missing ones left out), or null when they cannot be read. */
function devdredi_stored_rows(array $names)
{
    global $wpdb;
    if (!$names) {
        return array();
    }
    $t = $wpdb->prefix . 'devdredi_settings';
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix; one %s per name.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT setting_name, setting_value FROM {$t} WHERE setting_name IN (" . implode(',', array_fill(0, count($names), '%s')) . ')', $names), ARRAY_A);
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    if (!is_array($rows) || $wpdb->last_error !== '') {
        return null;
    }
    $out = array();
    foreach ($rows as $row) {
        $out[$row['setting_name']] = (string) $row['setting_value'];
    }
    return $out;
}

/** Publish what was collected. True = stored; false = nothing changed; null = a part changed and could not be put back. */
function devdredi_buffer_commit()
{
    global $wpdb;
    $writes = isset($GLOBALS['devdredi_buffer']) ? $GLOBALS['devdredi_buffer'] : array();
    $then   = isset($GLOBALS['devdredi_buffer_then']) ? $GLOBALS['devdredi_buffer_then'] : array();
    devdredi_buffer_drop();
    if (!empty($GLOBALS['devdredi_write_failed']) || !empty($GLOBALS['devdredi_read_failed']) || devdredi_db_guard_active()) {
        return false;
    }
    $before = devdredi_stored_rows(array_map('strval', array_keys($writes)));
    if ($before === null) {
        return false;
    }
    foreach ($writes as $name => $value) {
        if (isset($before[$name]) && $before[$name] === $value) {
            unset($writes[$name]);
        }
    }
    $names = array_map('strval', array_keys($writes));
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- transaction control and the undo in the plugin's own settings table
    if ($wpdb->query('START TRANSACTION') === false) {
        return false;
    }
    $GLOBALS['devdredi_in_txn'] = true;
    if (!devdredi_lock_hold()) { // a save that slept longer than its lock publishes nothing, and undoes nothing: what is stored now is somebody else's
        unset($GLOBALS['devdredi_in_txn']);
        $GLOBALS['devdredi_write_failed'] = true;
        $wpdb->query('ROLLBACK');
        return false;
    }
    $ok = true;
    foreach ($writes as $name => $value) {
        $ok = $ok && devdredi_raw_update_setting($name, $value) !== false;
    }
    foreach ($then as $do) {
        if ($ok) {
            $do();
            $ok = empty($GLOBALS['devdredi_write_failed']);
        }
    }
    unset($GLOBALS['devdredi_in_txn']);
    if ($ok && $wpdb->query('COMMIT') !== false) {
        return true;
    }
    $GLOBALS['devdredi_write_failed'] = true;
    devdredi_db_guard_rebase(); // the undo is not refused by the failure it undoes
    $wpdb->query('ROLLBACK');
    $now = devdredi_stored_rows($names);
    $was = array_intersect_key($before, $writes);
    if ($now !== null) {
        ksort($now);
        ksort($was);
        if ($now === $was) {
            return false;
        }
    }
    // A table type that cannot roll back: the old values are put back by hand, as long as nobody else is writing.
    $t = $wpdb->prefix . 'devdredi_settings';
    $back = true;
    foreach ($names as $name) {
        if (!devdredi_lock_hold()) {
            return null;
        }
        $back = (isset($was[$name])
            ? devdredi_raw_update_setting($name, $was[$name]) !== false
            : $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE setting_name = %s", $name)) !== false) && $back;
    }
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    return $back ? false : null;
}

/** The settings page is built from one read of the table: every field, the rule id and its mark belong to the same moment. */
function devdredi_page_rows($hold)
{
    global $wpdb;
    unset($GLOBALS['devdredi_page_rows']);
    if (!$hold) {
        return;
    }
    $t = $wpdb->prefix . 'devdredi_settings';
    $rows = $wpdb->get_results("SELECT setting_name, setting_value FROM {$t}", ARRAY_A); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix
    if (is_array($rows) && $wpdb->last_error === '') {
        $map = array();
        foreach ($rows as $row) {
            $map[$row['setting_name']] = (string) $row['setting_value'];
        }
        $GLOBALS['devdredi_page_rows'] = $map;
    }
}

/** Entries saved by a version before 1.6.1, which deleted every %XX from them. Null = the whole rule was saved by such a version. */
function devdredi_old_entries($rid)
{
    $old = devdredi_raw_get_setting('rule__' . $rid . '__old_entries', null);
    return $old === null ? null : array_filter(explode("\n", (string) $old), 'strlen');
}

/** The lists whose entries older versions shortened. */
function devdredi_old_entry_lists($rid)
{
    $out = array();
    foreach (array('custom_links_list', 'selected_links_list', 'never_uas') as $key) {
        $out = array_merge($out, array_filter(array_map('trim', explode("\n", (string) devdredi_raw_get_setting('rule__' . $rid . '__' . $key, ''))), 'strlen'));
    }
    return $out;
}

/** Call with what devdredi_old_entry_lists() answered before the change: an entry that was there stays an old one, a new one is exact. */
function devdredi_keep_old_entries($rid, array $before)
{
    $old = devdredi_old_entries($rid);
    $keep = array_intersect($old === null ? $before : $old, devdredi_old_entry_lists($rid));
    return devdredi_raw_update_setting('rule__' . $rid . '__old_entries', implode("\n", array_unique(array_filter($keep, function ($e) { return strpos($e, '%') === false; }))));
}

/** Was this entry of the current rule saved by such a version? */
function devdredi_is_old_entry($entry)
{
    $old = devdredi_old_entries(devdredi_active_rule_id());
    return $old === null || in_array(trim((string) $entry), $old, true);
}

function devdredi_get_setting($name, $default = '')
{
    return devdredi_raw_get_setting(devdredi_scoped_name($name), $default);
}

function devdredi_update_setting($name, $value)
{
    // Resolve the scope FIRST (that read is the one that matters): a failed read of the active-rule pointer would scope
    // this write to the fallback rule, so it is refused instead.
    $explicit = !empty($GLOBALS['devdredi_rule']);
    if (!$explicit) {
        unset($GLOBALS['devdredi_read_failed']);
    }
    $scoped = devdredi_scoped_name($name);
    if (!$explicit && !empty($GLOBALS['devdredi_read_failed'])) {
        $GLOBALS['devdredi_write_failed'] = true;
        return false;
    }
    return devdredi_raw_update_setting($scoped, $value);
}

/** The rules index: list of array(id, nickname, priority). Always at least one rule. */
/** True when the last devdredi_get_rules() could not read the index (its fallback is then a guess, never a base for a write). */
function devdredi_rules_index_unreadable()
{
    return !empty($GLOBALS['devdredi_rules_read_failed']);
}

function devdredi_get_rules()
{
    global $wpdb;
    $GLOBALS['devdredi_rules_read_failed'] = false;
    $rules = devdredi_raw_get_setting('rm_rules', array());
    if ($wpdb->last_error !== '') {
        $GLOBALS['devdredi_rules_read_failed'] = true;
    }
    if (!is_array($rules) || empty($rules)) {
        $rules = array(array('id' => 'r1', 'nickname' => 'Rule 1', 'priority' => 1));
    }
    return $rules;
}

function devdredi_save_rules($rules)
{
    return devdredi_raw_update_setting('rm_rules', array_values($rules)) !== false;
}

/** Generate a rule id not already in $existing_ids. */
function devdredi_new_rule_id($existing_ids)
{
    do {
        $id = 'r' . substr(md5(uniqid('', true)), 0, 8);
    } while (in_array($id, $existing_ids, true));
    return $id;
}

/** The copy behind Duplicate: it never starts running and carries no statistics. */
function devdredi_copy_rule_stopped($from, $to)
{
    return devdredi_copy_rule_settings($from, $to)
        && devdredi_raw_update_setting('rule__' . $to . '__plugin_state', 'stopped') !== false
        && devdredi_raw_update_setting('rule__' . $to . '__start_time', 0) !== false
        && devdredi_ability_as_rule($to, 'devdredi_reset_stats') !== false;
}

/** Copy every rule__<from>__* setting row to rule__<to>__*. */
function devdredi_copy_rule_settings($from, $to)
{
    global $wpdb;
    $t = $wpdb->prefix . 'devdredi_settings';
    $prefix = 'rule__' . $from . '__';
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix; LIKE value prepared.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT setting_name, setting_value FROM $t WHERE setting_name LIKE %s",
        $wpdb->esc_like($prefix) . '%'
    ), ARRAY_A);
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    if (!is_array($rows) || $wpdb->last_error !== '') {
        return false;
    }
    $ok = devdredi_locked(function () use ($rows, $prefix, $to) {
        foreach ($rows as $row) {
            if (devdredi_raw_update_setting('rule__' . $to . '__' . substr($row['setting_name'], strlen($prefix)), $row['setting_value']) === false) {
                return false;
            }
        }
        return true;
    });
    if (!$ok) {
        devdredi_delete_rule_settings($to); // no half-copied rule left behind
    }
    return $ok;
}

/** Delete all settings rows for a rule. */
function devdredi_delete_rule_settings($id)
{
    global $wpdb;
    $t = $wpdb->prefix . 'devdredi_settings';
    // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- plugin's own settings table; $t from $wpdb->prefix; LIKE value prepared.
    $deleted = devdredi_locked(function () use ($wpdb, $t, $id) {
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM $t WHERE setting_name LIKE %s",
            $wpdb->esc_like('rule__' . $id . '__') . '%'
        ));
    });
    // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
    return $deleted !== false;
}

/**
 * One-time migration: copy the existing single config into rule "r1" and seed the rules index.
 * Generic — copies every non-global, not-yet-scoped row, so no hardcoded setting list is needed.
 */
function devdredi_maybe_migrate_rules()
{
    if (get_option('devdredi_rules_migrated')) {
        return;
    }
    global $wpdb;
    $table_name = $wpdb->prefix . 'devdredi_settings';
    $globals = devdredi_global_setting_keys();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time migration read of the plugin's own table; $table_name from $wpdb->prefix.
    $rows = $wpdb->get_results("SELECT setting_name, setting_value FROM $table_name", ARRAY_A);
    if ($wpdb->last_error !== '') {
        return; // nothing read = nothing migrated; retried next load, never marked done
    }
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $n = $row['setting_name'];
            if (in_array($n, $globals, true) || strpos($n, 'rule__') === 0) {
                continue;
            }
            // phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- one-time migration into the plugin's own table; $table_name from $wpdb->prefix; values prepared.
            $migrated_ok = ($wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO $table_name (setting_name, setting_value) VALUES (%s, %s)",
                'rule__r1__' . $n,
                $row['setting_value']
            )) !== false) && (!isset($migrated_ok) || $migrated_ok);
            // phpcs:enable WordPress.DB, PluginCheck.Security.DirectDB
        }
    }

    $migrated_ok = !isset($migrated_ok) || $migrated_ok;
    // The index and the pointer are seeded only when their reads PROVED them missing: a failed read never seeds over them.
    unset($GLOBALS['devdredi_read_failed']);
    $idx_now = devdredi_raw_get_setting('rm_rules', '');
    $act_now = devdredi_raw_get_setting('active_rule', '');
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        return; // unknown state: retried next load
    }
    if ($idx_now === '') {
        $migrated_ok = devdredi_raw_update_setting('rm_rules', array(array('id' => 'r1', 'nickname' => 'Rule 1', 'priority' => 1))) !== false && $migrated_ok;
    }
    if ($act_now === '') {
        $migrated_ok = devdredi_raw_update_setting('active_rule', 'r1') !== false && $migrated_ok;
    }
    if ($migrated_ok && $wpdb->last_error === '') {
        update_option('devdredi_rules_migrated', 1); // a partial migration is retried on the next load, never marked done
    }
}
add_action('plugins_loaded', 'devdredi_maybe_migrate_rules', 1);

/**
 * One-time migration: drop the obsolete per-rule "enabled" flag from the rules index. Run state is
 * now controlled solely by each rule's plugin_state (the row play/stop + Save & Run button).
 */
function devdredi_maybe_drop_enabled_field()
{
    if (get_option('devdredi_enabled_field_dropped')) {
        return;
    }
    unset($GLOBALS['devdredi_read_failed']);
    $rules = devdredi_raw_get_setting('rm_rules', '');
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        return; // unknown: retried next load
    }
    if (is_array($rules)) {
        foreach ($rules as &$r) {
            unset($r['enabled']);
        }
        unset($r);
        if (devdredi_raw_update_setting('rm_rules', array_values($rules)) === false) {
            return; // retried next load
        }
    }
    update_option('devdredi_enabled_field_dropped', 1);
}
add_action('plugins_loaded', 'devdredi_maybe_drop_enabled_field', 2);

function devdredi_purge_plugin_cache()
{
    global $wpdb;
    $option_table = $wpdb->options;
    $patterns = array(
        '_transient_devdredi_nth_%',
        '_transient_timeout_devdredi_nth_%',
        '_transient_devdredi_redirect_%',
        '_transient_timeout_devdredi_redirect_%',
        '_transient_devdredi_redirect_count_%',
        '_transient_timeout_devdredi_redirect_count_%',
        '_transient_devdredi_geo_error',
        '_transient_timeout_devdredi_geo_error'
    );
    foreach ($patterns as $like) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$option_table} WHERE option_name LIKE %s", $like)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- transient cleanup on the options table; value prepared.
    }
    if (function_exists('wp_cache_flush')) {
        wp_cache_flush();
    }
    do_action('litespeed_purge_all'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed Cache hook.
}

/**
 * Purge third-party PAGE caches so a just-saved rule takes effect immediately instead of being
 * masked by a frozen cached copy (page caches keep serving stored HTML until their TTL runs
 * out — see the cache-immunity notes in engine.php; no-store only protects pages the engine
 * has already rendered, not copies cached before the rule existed).
 *
 * $urls = array of absolute URLs to purge, or null to purge the whole page cache. Supported:
 * WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround
 * Optimizer, WP-Optimize, Cache Enabler, Hummingbird, Breeze. Absent plugins are no-ops
 * (function/class guards; do_action on an unregistered hook does nothing).
 */
function devdredi_purge_page_caches($urls = null)
{
    if (is_array($urls) && !count($urls)) {
        return 0; // empty list = nothing to purge; only null means "purge everything"
    }
    $all = ($urls === null);
    $n = 0; // caching plugins that received the purge (1.5.7): the caller can tell "purged" from "no cache plugin here"

    // WP Rocket
    if ($all) {
        if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); $n++; }
    } elseif (function_exists('rocket_clean_files')) {
        rocket_clean_files($urls); $n++;
    }

    // LiteSpeed Cache
    if (defined('LSCWP_V') || class_exists('LiteSpeed\Core')) {
        $n++;
    }
    if ($all) {
        do_action('litespeed_purge_all'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed Cache hook.
    } else {
        foreach ($urls as $u) { do_action('litespeed_purge_url', $u); } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed Cache hook.
    }

    // W3 Total Cache
    if ($all) {
        if (function_exists('w3tc_flush_all')) { w3tc_flush_all(); $n++; }
    } elseif (function_exists('w3tc_flush_url')) {
        foreach ($urls as $u) { w3tc_flush_url($u); }
        $n++;
    }

    // WP Super Cache
    if (!$all && function_exists('wpsc_delete_url_cache')) {
        foreach ($urls as $u) { wpsc_delete_url_cache($u); }
        $n++;
    } elseif (function_exists('wp_cache_clear_cache')) {
        wp_cache_clear_cache(); $n++;
    }

    // WP Fastest Cache (no public per-URL purge by URL: clear all)
    if (function_exists('wpfc_clear_all_cache')) {
        wpfc_clear_all_cache(); $n++;
    } elseif (isset($GLOBALS['wp_fastest_cache']) && is_object($GLOBALS['wp_fastest_cache'])
        && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
        $GLOBALS['wp_fastest_cache']->deleteCache(true); $n++;
    }

    // SiteGround Optimizer
    if (function_exists('sg_cachepress_purge_cache')) {
        if ($all) {
            sg_cachepress_purge_cache();
        } else {
            foreach ($urls as $u) { sg_cachepress_purge_cache($u); }
        }
        $n++;
    }

    // WP-Optimize
    if (class_exists('WPO_Page_Cache')) {
        if (!$all && method_exists('WPO_Page_Cache', 'delete_cache_by_url')) {
            foreach ($urls as $u) { WPO_Page_Cache::delete_cache_by_url($u, true); }
            $n++;
        } elseif (function_exists('WP_Optimize') && method_exists(WP_Optimize(), 'get_page_cache')) {
            $wpo_pc = WP_Optimize()->get_page_cache();
            if ($wpo_pc && method_exists($wpo_pc, 'purge')) { $wpo_pc->purge(); $n++; }
        }
    }

    // Cache Enabler
    if (class_exists('Cache_Enabler')) {
        if (!$all && method_exists('Cache_Enabler', 'clear_page_cache_by_url')) {
            foreach ($urls as $u) { Cache_Enabler::clear_page_cache_by_url($u); }
            $n++;
        } elseif (method_exists('Cache_Enabler', 'clear_complete_cache')) {
            Cache_Enabler::clear_complete_cache(); $n++;
        }
    }

    // Hummingbird (page cache; no public per-URL API: clear all)
    if (has_action('wphb_clear_page_cache')) { $n++; }
    do_action('wphb_clear_page_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Hummingbird cache hook.

    // Breeze (Cloudways; clear all)
    if (has_action('breeze_clear_all_cache')) { $n++; }
    do_action('breeze_clear_all_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Breeze cache hook.

    return $n;
}

/**
 * Absolute URLs the CURRENT rule targets, for cache purging. List modes (Custom URLs /
 * Selected pages) return just those URLs; every other mode (entire website, 404, referrer)
 * returns null = the whole cache. An empty list returns array() = nothing to purge.
 *
 * Pattern items also return null: devdredi_check_url_match() treats a trailing-slash item
 * as a prefix that matches every sub-page and a bare-domain item as matching the whole host,
 * so neither maps to a finite purgeable URL list. Exact items are purged in both
 * trailing-slash variants because page caches key on the exact URL.
 */
function devdredi_rule_target_urls()
{
    $what = devdredi_get_setting('what_to_redirect', 'entire_website');
    if ($what !== 'selected_existing' && $what !== 'custom_urls') {
        return null;
    }
    $list_key = ($what === 'custom_urls') ? 'custom_links_list' : 'selected_links_list';
    // A picked category or archive covers every post in it (1.5.0): no finite URL list, purge everything.
    if ($what === 'selected_existing') {
        unset($GLOBALS['devdredi_read_failed']);
        $groups = json_decode((string) devdredi_get_setting('selected_links_groups', ''), true);
        if (!empty($groups) || !empty($GLOBALS['devdredi_read_failed'])) {
            return null; // groups present, or unknown: purge everything rather than a guessed list
        }
    }
    unset($GLOBALS['devdredi_read_failed']);
    $items = array_filter(array_map('trim', explode("\n", devdredi_get_setting($list_key, ''))));
    if (!empty($GLOBALS['devdredi_read_failed'])) {
        return null; // the list could not be read: purge everything rather than nothing
    }
    $urls = array();
    foreach ($items as $item) {
        if (substr($item, -1) === '/') {
            return null;
        }
        if (preg_match('#^https?://#i', $item)) {
            $url = $item;
        } else {
            $first = explode('/', $item, 2)[0];
            $is_host = (strpos($first, '.') !== false && !preg_match('/^[0-9]+$/', $first));
            if ($is_host && strpos($item, '/') === false) {
                return null;
            }
            $url = $is_host
                ? (wp_parse_url(home_url(), PHP_URL_SCHEME) ?: 'https') . '://' . $item
                : home_url('/' . ltrim($item, '/'));
        }
        // The matcher ignores query strings and fragments (norm_path strips them) — so must the purge URL.
        $url = explode('#', explode('?', $url, 2)[0], 2)[0];
        $urls[] = rtrim($url, '/');
        $urls[] = rtrim($url, '/') . '/';
    }
    return array_values(array_unique($urls));
}

function devdredi_get_bool_setting($name, $default=0){
    $v = devdredi_get_setting($name, $default);
    return $v ? 1 : 0;
}
function devdredi_set_session_flag($flag){
    if (!session_id()) { @session_start(); }
    $_SESSION[$flag] = 1;
}
function devdredi_get_session_flag($flag){
    if (!session_id()) { @session_start(); }
    return !empty($_SESSION[$flag]);
}
function devdredi_clear_session_flag($flag){
    if (!session_id()) { @session_start(); }
    unset($_SESSION[$flag]);
}

/**
 * Per-rule setting suffixes that are statistics or run state: never exported, never imported. Lives here (not in
 * admin.php) because export runs from REST, WP-CLI and the abilities too, where admin.php is not loaded.
 */
function devdredi_io_excluded_suffixes()
{
    return array(
        'visitor_count', 'page_view_count', 'ip_list', 'ua_list', 'ip_link_index', 'ip_redirected_once',
        'last_redirects', 'user_redirects_count', 'user_bypass_count', 'user_bot_skip_count', 'unique_visitor_count',
        'unique_users_count', 'rc_by_source', 'rc_by_dest', 'rc_by_referrer', 'rc_by_country', 'rc_by_found',
        'device_count_desktop', 'device_count_mobile', 'device_count_tablet',
        'reset_count', 'plugin_state', 'start_time', 'stats_daily', 'uu_list',
    );
}
