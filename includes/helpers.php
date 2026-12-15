<?php
/**
 * Generic helpers.
 */

defined('ABSPATH') || exit;

function devdredi_clean_url($url) {
    if (empty($url)) return $url;

    $url = preg_replace('/^https?:\/\//', '', $url);

    $url = preg_replace('/^www\./', '', $url);

    $url = rtrim($url, '/');

    return $url;
}

/**
 * Normalize a user-entered URL to a site-relative path so Custom URLs match no
 * matter how they're typed (http/https, with/without www, full URL, or bare path).
 * "https://www.site.com/foo/bar?x=1" / "site.com/foo/bar" / "foo/bar" -> "/foo/bar?x=1".
 * The real scheme (http/https) is whatever the site root uses at redirect time.
 */
function devdredi_normalize_path($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return '';
    }
    $url = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url); // scheme://
    $url = preg_replace('#^//#', '', $url);                     // protocol-relative
    $url = preg_replace('#^www\.#i', '', $url);
    // If a host precedes the first slash (host contains a dot), strip the host.
    if (preg_match('#^[^/]*\.[^/]*/#', $url) || preg_match('#^[^/]*\.[^/]+$#', $url)) {
        $slash = strpos($url, '/');
        $url = ($slash === false) ? '' : substr($url, $slash);
    }
    if (preg_match('/\s/', $url)) {
        return ''; // free text, not a link/path
    }
    $url = '/' . ltrim($url, '/');
    return $url === '/' ? '' : $url;
}

/**
 * Normalize a user-entered referring website to a bare host (no scheme, no www, no path),
 * so "https://www.google.com/search?q=x" / "google.com/foo" / "Google.com" -> "google.com".
 * Returns '' for free text or anything that doesn't look like a domain.
 */
function devdredi_normalize_domain($url)
{
    $url = strtolower(trim((string) $url));
    if ($url === '') {
        return '';
    }
    $url = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $url); // scheme://
    $url = preg_replace('#^//#', '', $url);                     // protocol-relative
    $url = preg_replace('#^www\.#i', '', $url);
    $slash = strpos($url, '/');                                 // drop any path/query
    if ($slash !== false) {
        $url = substr($url, 0, $slash);
    }
    if (preg_match('/\s/', $url) || strpos($url, '.') === false) {
        return ''; // free text or not a domain
    }
    return $url;
}

/** sanitize_textarea_field() that keeps %20 and friends: the WordPress function deletes every %XX, which changes an address. */
function devdredi_clean_text($text)
{
    $mark = "\xEE\x80\xA5"; // a private-use character stands in for the percent sign
    return str_replace($mark, '%', sanitize_textarea_field(str_replace('%', $mark, (string) $text)));
}

/** The same for a single line. */
function devdredi_clean_line($text)
{
    $mark = "\xEE\x80\xA5";
    return str_replace($mark, '%', sanitize_text_field(str_replace('%', $mark, (string) $text)));
}

/** A posted text field as typed (valid UTF-8). Callers have verified the nonce, and clean the value for its own format before storing it. */
function devdredi_posted($key)
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? str_replace("\r\n", "\n", wp_check_invalid_utf8(wp_unslash($_POST[$key]))) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above: the typed text is compared with what is stored
}

/** The lines of a list field: what is on the list plus what was typed beside it and not added yet (the Add button needs the page's script, Save does not). */
function devdredi_posted_lines($store, $editor)
{
    return array_values(array_filter(array_map('trim', explode("\n", devdredi_posted($store) . "\n" . devdredi_posted($editor))), 'strlen'));
}

/** A path, a web address or a pattern, the same test the screen uses: no spaces, no free text. */
function devdredi_is_link($line)
{
    $line = trim((string) $line);
    if ($line === '' || preg_match('/\s/', $line)) {
        return false;
    }
    return $line[0] === '^' || strpos($line, '*') !== false || (bool) preg_match('~^(/|https?://|[^/]+\.[^/])~i', $line);
}

/**
 * A destination visitors can be sent to: a web address with a host. A bare path (/landing) is accepted nowhere, because
 * the redirect itself refuses it; "/landing.html" would even be read as the host "landing.html". The same goes for an
 * address inside a private network; the bypass link takes those ($private_ok).
 */
function devdredi_is_destination($line, $private_ok = false)
{
    $line = trim((string) $line);
    if (!devdredi_is_link($line) || strpos($line, '*') !== false || $line[0] === '^' || $line[0] === '/') {
        return false;
    }
    if (!preg_match('~^https?://~i', $line)) {
        if (strpos($line, ':') !== false) {
            return false; // another scheme, or a port without one: the redirect needs the full address
        }
        $line = 'https://' . $line;
    }
    // The whole authority as it was typed: PHP reads ":80x" as port 80, a browser refuses the address.
    if (!preg_match('~^https?://[^/?#\\\\:@\[\]]+(:(\d{1,5})?)?(?=$|[/?#])~i', $line, $m) || (isset($m[2]) && (int) $m[2] > 65535)) {
        return false;
    }
    $parts = wp_parse_url($line);
    $host  = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
    if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    if (strcasecmp($host, (string) wp_parse_url(home_url('/'), PHP_URL_HOST)) === 0) {
        return true;
    }
    $host = rtrim($host, '.');
    if (preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/i', $host)) { // browsers read a name that ends in a number as an IPv4 address
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | ($private_ok ? 0 : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) !== false;
    }
    return devdredi_idn_ok($host) && (bool) preg_match('~^([^.\s"#%/:<>?@\[\]\\\\^`{|}]{1,63}\.)+[^.\s"#%/:<>?@\[\]\\\\^`{|}]{1,63}$~', $host);
}

/** The letters behind "xn--" as code points (RFC 3492, decoding only), null when it is broken. Works without the intl extension. */
function devdredi_puny_points($text)
{
    $cut   = strrpos($text, '-');
    $out   = false === $cut || 0 === $cut ? array() : array_map('ord', str_split(substr($text, 0, $cut)));
    $rest  = false === $cut ? $text : substr($text, $cut + 1);
    if ('' === $rest) {
        return null;
    }
    $n    = 128;
    $i    = 0;
    $bias = 72;
    $len  = strlen($rest);
    $first = true;
    for ($at = 0; $at < $len;) {
        $was = $i;
        $w   = 1;
        for ($k = 36; ; $k += 36) {
            if ($at >= $len) {
                return null; // cut off in the middle of a letter
            }
            $c = ord($rest[$at++]);
            $d = $c >= 97 && $c <= 122 ? $c - 97 : ($c >= 48 && $c <= 57 ? $c - 22 : 99);
            if ($d > 35) {
                return null;
            }
            $i += $d * $w;
            $t  = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
            if ($i > 0x7FFFFFF) {
                return null;
            }
            if ($d < $t) {
                break;
            }
            $w *= 36 - $t;
            if ($w > 0x7FFFFFF) {
                return null;
            }
        }
        $count = count($out) + 1;
        $delta = (int) floor(($i - $was) / ($first ? 700 : 2));
        $first = false;
        $delta += (int) floor($delta / $count);
        for ($k = 0; $delta > 455; $k += 36) {
            $delta = (int) floor($delta / 35);
        }
        $bias = $k + (int) floor(36 * $delta / ($delta + 38));
        $n   += (int) floor($i / $count);
        $i    = $i % $count;
        array_splice($out, $i, 0, array($n));
        $i++;
    }
    return $out;
}

/**
 * True when a browser opens this name with other letters (plain ASCII names pass). With intl the full rules of the
 * browsers are asked. Without it only letters that are certain are accepted: lower-case Latin, Greek and Cyrillic,
 * Japanese, Chinese, Korean; Hebrew and Arabic when nothing else is in the same part. A name nobody can check is refused.
 */
function devdredi_idn_ok($host, $intl = true)
{
    if (!preg_match('/[\x80-\xff]|(^|\.)xn--/i', $host)) {
        return true;
    }
    if ($intl && function_exists('idn_to_ascii') && defined('INTL_IDNA_VARIANT_UTS46')) {
        $info  = array();
        $ascii = @idn_to_ascii($host, IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken name: the answer is false, the notice is noise
        $bad   = isset($info['errors']) ? $info['errors'] & ~(IDNA_ERROR_LEADING_HYPHEN | IDNA_ERROR_TRAILING_HYPHEN | IDNA_ERROR_HYPHEN_3_4) : (false === $ascii ? 1 : 0); // browsers let hyphens pass
        return 0 === $bad;
    }
    foreach (explode('.', strtr($host, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')) as $label) { // strtolower() of PHP 7.4 breaks other letters under some locales
        if (0 === strpos($label, 'xn--')) {
            $points = devdredi_puny_points(substr($label, 4));
        } elseif (preg_match('/[\x80-\xff]/', $label)) {
            $points = preg_match_all('/./su', $label, $m) ? array_map(function ($c) {
                $b = array_map('ord', str_split($c));
                return 1 === count($b) ? $b[0] : array_reduce(array_slice($b, 1), function ($n, $x) { return $n << 6 | ($x & 63); }, $b[0] & (0xFF >> (count($b) + 1)));
            }, $m[0]) : null;
        } else {
            continue;
        }
        $left = 0;
        $right = 0;
        foreach ((array) $points as $p) {
            $rtl = ($p >= 0x5D0 && $p <= 0x5EA) || ($p >= 0x620 && $p <= 0x63F) || ($p >= 0x641 && $p <= 0x64A);
            $ltr = ($p >= 97 && $p <= 122) || ($p >= 0xDF && $p <= 0xFF && 0xF7 !== $p) || ($p >= 0x3AC && $p <= 0x3CE) || ($p >= 0x430 && $p <= 0x45F)
                || ($p >= 0x100 && $p <= 0x17E && !in_array($p, array(0x133, 0x140, 0x149), true) && (bool) preg_match('/^\p{Ll}$/u', chr(0xC0 | $p >> 6) . chr(0x80 | ($p & 63))))
                || 0x491 === $p || 0x3005 === $p || ($p >= 0x3041 && $p <= 0x3096) || ($p >= 0x30A1 && $p <= 0x30FA) || 0x30FC === $p || ($p >= 0x4E00 && $p <= 0x9FFF) || ($p >= 0xAC00 && $p <= 0xD7A3);
            if (!$rtl && !$ltr && 45 !== $p && !($p >= 48 && $p <= 57)) {
                return false;
            }
            $right += $rtl ? 1 : 0;
            $left  += $rtl ? 0 : 1;
        }
        if (!$points || ($right && $left)) {
            return false;
        }
    }
    return true;
}

/** esc_attr() for a text field: an "&amp;" that is part of the text survives the round trip through the form. */
function devdredi_attr($text)
{
    return esc_attr(str_replace('&', '&amp;', (string) $text));
}

/**
 * One change of the rules at a time, per site: "has anybody changed this meanwhile" and the write belong together. The
 * lock is a row in the options table, the same for everybody: named database locks do not exist on every host, and two
 * kinds of lock let two changes in. A row older than three minutes belongs to a request that died. Every write proves
 * first that the row is still this request's (devdredi_locked). False = another change is running.
 */
function devdredi_rules_lock($take)
{
    global $wpdb;
    static $held = 0;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock: nothing to cache
    if (!$take) {
        if ($held === 1) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = 'devdredi_lock' AND option_value = %s", $GLOBALS['devdredi_lock_row']));
            unset($GLOBALS['devdredi_lock_row']);
        }
        $held = max(0, $held - 1);
        return true;
    }
    if ($held > 0) {
        $held++;
        return true;
    }
    $me = time() . '|' . wp_generate_password(12, false);
    for ($i = 0; $i < 5; $i++) {
        $took = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('devdredi_lock', %s, 'no')", $me)) === 1;
        if (!$took) {
            $old = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'devdredi_lock'");
            $took = $old !== '' && time() - (int) $old > 3 * MINUTE_IN_SECONDS
                && $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'devdredi_lock' AND option_value = %s", $me, $old)) === 1;
        }
        if ($took) {
            $GLOBALS['devdredi_lock_row'] = $me;
            $held = 1;
            add_action('shutdown', function () { // a request that ended in an error answer
                global $wpdb;
                if (isset($GLOBALS['devdredi_lock_row'])) {
                    $wpdb->query('ROLLBACK');
                    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = 'devdredi_lock' AND option_value = %s", $GLOBALS['devdredi_lock_row']));
                }
            });
            return true;
        }
        sleep(1);
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
    return false;
}

/** True when this request holds no lock, or still owns it: its time is renewed, and inside a transaction the row stays taken until the write is committed. */
function devdredi_lock_hold()
{
    global $wpdb;
    if (!isset($GLOBALS['devdredi_lock_row'])) {
        return true;
    }
    $mine = $GLOBALS['devdredi_lock_row'];
    $next = time() . strstr($mine, '|');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- compare-and-set on this request's own lock
    if ($wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'devdredi_lock' AND option_value = %s", $next, $mine)) === 1) {
        $GLOBALS['devdredi_lock_row'] = $next;
        return true;
    }
    $now = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'devdredi_lock' FOR UPDATE");
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
    return $now === $mine; // the same second: there was nothing to change
}

/** Run a write of a request that holds the lock: the proof that it still does and the write are one transaction. */
function devdredi_locked($do)
{
    global $wpdb;
    if (!isset($GLOBALS['devdredi_lock_row']) || !empty($GLOBALS['devdredi_in_txn'])) {
        return $do();
    }
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- transaction control
    if ($wpdb->query('START TRANSACTION') === false) {
        return false;
    }
    $GLOBALS['devdredi_in_txn'] = true;
    $done = devdredi_lock_hold() ? $do() : false;
    unset($GLOBALS['devdredi_in_txn']);
    if ($done !== false && $wpdb->query('COMMIT') !== false) {
        return $done;
    }
    $GLOBALS['devdredi_write_failed'] = true;
    $wpdb->query('ROLLBACK');
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
    return false;
}
