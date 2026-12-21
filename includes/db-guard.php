<?php
/**
 * Request-wide database guard (DESIGN.md 24, Redirect Manager 1.5.7).
 *
 * $wpdb reports a failed query only through last_error, and the NEXT query clears it. A failed read that a
 * call site took for an empty answer ("no rows" = nothing to reset, "no rule" = already gone) was invisible by
 * the time the action reported success. The guard records every failed query as it happens, and inside an
 * action window (AJAX handler, ability, the settings page) the plugin's own write helper refuses once a query
 * failed ("no write after a failed read") while the response boundary answers a database error instead of
 * "done". Outside a window (front-end redirects, other plugins calling in, the test suite) nothing changes.
 *
 * Reference: Malware Scanner 1.2.3 includes/findings.php, copied with this plugin's prefix.
 */

defined('ABSPATH') || exit;

$GLOBALS['devdredi_db_guard'] = array('errors' => array(), 'count' => 0, 'last' => '', 'mark' => 0, 'open' => 0, 'pending' => false);

/**
 * Did the last failed query read or write a table of ANOTHER plugin? Such a failure (a listener on our save with a
 * broken table of its own) is not ours to report. Only a table that is neither WordPress's nor a DevDome one counts as
 * foreign; everything else, a statement without a table included, stays ours.
 */
function devdredi_db_guard_foreign()
{
    global $wpdb;
    $sql = isset($GLOBALS['devdredi_db_guard']['sql']) ? $GLOBALS['devdredi_db_guard']['sql'] : '';
    if ('' === $sql || empty($wpdb->base_prefix) || !method_exists($wpdb, 'tables')
        || !preg_match('/\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?([A-Za-z0-9_$]+)/i', $sql, $m)) {
        return false;
    }
    if ( $m[1] === $wpdb->options ) {
        return ! devdredi_db_guard_own_option( $sql );
    }
    return 0 === strpos($m[1], $wpdb->base_prefix) && false === strpos($m[1], 'devd') && !in_array($m[1], $wpdb->tables('all'), true);
}

/**
 * Is this a row of the options table that is ours or the DevDome connection's? Only the NAME of the row counts: our name
 * inside a value another plugin stores does not make it ours. A query without a name in it stays ours.
 */
function devdredi_db_guard_own_option( $query ) {
    $texts = array(); // every quoted text of the query, by number
    $bare  = preg_replace_callback( '/\'((?:[^\'\\\\]++|\\\\.)*+)\'|"((?:[^"\\\\]++|\\\\.)*+)"/s', function ( $m ) use ( &$texts ) {
        $texts[] = isset( $m[2] ) ? $m[2] : $m[1];
        return "'" . ( count( $texts ) - 1 ) . "'";
    }, $query );
    if ( null === $bare ) {
        return true; // too large to take apart: not known, so it counts
    }
    $names = array();
    if ( preg_match_all( "/option_name`?\s*(?:=|LIKE|IN\s*\()\s*((?:'\d+'[\s,]*)+)/i", $bare, $m ) ) {
        preg_match_all( "/'(\d+)'/", implode( ' ', $m[1] ), $n );
        $names = $n[1];
    }
    if ( preg_match( "/^\s*(?:INSERT|REPLACE)\b[^(]*\(\s*`?option_name`?[^)]*\)\s*VALUES\s*\(\s*'(\d+)'/i", $bare, $m ) ) {
        $names[] = $m[1];
    }
    if ( ! $names ) {
        return true;
    }
    foreach ( $names as $i ) {
        if ( preg_match( '/^(?:_(?:site_)?transient_(?:timeout_)?)?(?:devdredi_|devdcorev1_|devdome_site_id|devdome_site_token)/', str_replace( '\\', '', $texts[ (int) $i ] ) ) ) {
            return true;
        }
    }
    return false;
}

/** Record the pending $wpdb->last_error once (internal). */
function devdredi_db_guard_sync()
{
    global $wpdb;
    $g = &$GLOBALS['devdredi_db_guard'];
    if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '' && empty($g['pending']) && !devdredi_db_guard_foreign()) {
        $g['count'] = (int) $g['count'] + 1; // the counter never saturates; the list below is diagnostic
        $g['last']  = (string) $wpdb->last_error;
        if (count($g['errors']) < 50) {
            $g['errors'][] = (string) $wpdb->last_error;
        }
        $g['pending'] = true;
    }
}

/** 'query' filter (priority 1): the previous query's error is recorded before wpdb::query() flushes it. */
function devdredi_db_guard_record($query)
{
    devdredi_db_guard_sync();
    $GLOBALS['devdredi_db_guard']['pending'] = false; // a new query starts; its own error is fresh
    $GLOBALS['devdredi_db_guard']['sql'] = (string) $query;
    return $query;
}

/** Clear $wpdb->last_error the honest way: record it first. No code in this plugin clears it by hand. */
function devdredi_db_reset_error()
{
    global $wpdb;
    devdredi_db_guard_sync();
    $GLOBALS['devdredi_db_guard']['pending'] = false;
    if (isset($wpdb->last_error)) {
        $wpdb->last_error = '';
    }
}

/** True when the query run since devdredi_db_reset_error() failed. */
function devdredi_db_failed()
{
    global $wpdb;
    return isset($wpdb->last_error) && (string) $wpdb->last_error !== '';
}

/** Open a guard window. Nested windows share the outer list; only the outermost begin() clears it. */
function devdredi_db_guard_begin()
{
    global $wpdb;
    devdredi_db_guard_sync(); // a nested window inherits what is pending
    $g = &$GLOBALS['devdredi_db_guard'];
    $g['open'] = (int) $g['open'] + 1;
    if ($g['open'] === 1) {
        $g['errors']  = array();
        $g['count']   = 0;
        $g['last']    = '';
        $g['mark']    = 0;
        $g['pending'] = false;
        if (isset($wpdb->last_error)) {
            $wpdb->last_error = ''; // an error from before this action is not this action's
        }
    }
}

function devdredi_db_guard_end()
{
    $g = &$GLOBALS['devdredi_db_guard'];
    $g['open'] = max(0, (int) $g['open'] - 1);
}

/** True while an action window is open. */
function devdredi_db_guard_open()
{
    return (int) $GLOBALS['devdredi_db_guard']['open'] > 0;
}

/** Move the mark to now: errors before it are handled (reported by their own step). */
function devdredi_db_guard_rebase()
{
    devdredi_db_guard_sync();
    $GLOBALS['devdredi_db_guard']['mark'] = (int) $GLOBALS['devdredi_db_guard']['count'];
}

/** True when a query failed since the mark. */
function devdredi_db_guard_failed()
{
    devdredi_db_guard_sync();
    $g = $GLOBALS['devdredi_db_guard'];
    return (int) $g['count'] > (int) $g['mark'];
}

/** True when a window is open AND a query failed since its mark: the write helper and the boundaries refuse on this. */
function devdredi_db_guard_active()
{
    return devdredi_db_guard_open() && devdredi_db_guard_failed();
}

/** The last recorded error text ('' when none). */
function devdredi_db_guard_error()
{
    devdredi_db_guard_sync();
    return (string) $GLOBALS['devdredi_db_guard']['last'];
}

/**
 * Mask what must never travel in an error text or an agent answer: credentials in URLs (user:pass@host),
 * secret-looking query values (key, token, secret, pass, auth, sig, ...) and email addresses.
 */
function devdredi_redact_text($text)
{
    $text = (string) $text;
    $text = preg_replace('~(https?://)[^\s/@:]+:[^\s/@]+@~i', '$1[redacted]@', $text);
    $text = preg_replace('~([?&;][^=&;\s]*(?:key|token|secret|pass|pwd|auth|sig|signature|credential|session)[^=&;\s]*=)[^&;\s]*~i', '$1[redacted]', $text);
    $text = preg_replace('~[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}~i', '[email redacted]', $text);
    return $text;
}

/**
 * A database error without the data in it. MySQL quotes what it complains about, and that can be something a visitor or
 * the owner typed, quotes of its own included: only the name of one of our own tables is kept, everything from the first
 * other quote on goes.
 */
function devdredi_db_error_text( $error ) {
    $e = preg_replace( '/\s+/', ' ', (string) $error );
    $e = preg_replace( array( "/\bcan't\b/i", "/\b(does|is|did|was)n't\b/i" ), array( 'cannot', '$1 not' ), (string) $e ); // MySQL's own words, not quotes
    $e = preg_replace( '/^([^\'"]*)([\'"])(?:[A-Za-z0-9_$-]+\.)?([A-Za-z0-9_$-]*devdredi_[a-z_]+)\2/', '$1$3', (string) $e );
    $e = preg_replace( '/[\'"].*$/', '?', (string) $e );
    return mb_substr( devdredi_redact_text( (string) $e ), 0, 300, 'UTF-8' );
}

/** The one text every boundary uses. */
function devdredi_db_guard_message()
{
    $err = devdredi_db_error_text(devdredi_db_guard_error()); // without the data in it, redacted BEFORE the cut
    if (function_exists('mb_substr')) {
        $err = mb_substr($err, 0, 160);
    } else {
        $err = substr($err, 0, 160);
    }
    return 'A database query failed during this action' . ($err !== '' ? ' (' . $err . ')' : '') . '. The result is not trusted and nothing more was changed: reload the page and check the current state before trying again.';
}

/** AJAX boundary: "done" only when no query failed inside the handler's window. */
function devdredi_json_success($data = null)
{
    if (devdredi_db_guard_active()) {
        wp_send_json_error(devdredi_db_guard_message(), 500);
    }
    wp_send_json_success($data);
}
