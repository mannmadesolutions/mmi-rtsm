<?php
/**
 * Active visitors: how many different addresses reached the site in the last minute.
 *
 * Open sockets aren't counted: HTTPS traffic arrives on 443, and on a site
 * behind a proxy or CDN every socket belongs to the proxy, so a socket count
 * reads 0 on most real sites. A visitor's own address can only be seen in two
 * places a plugin can reach on any host:
 *
 *  1. The web server's access log (nginx, Apache, LiteSpeed), when PHP can
 *     read it and it records the visitor's address rather than the proxy's.
 *     It sees every request, cached pages included.
 *  2. The requests WordPress itself handles. Works on every host, but pages
 *     served from a page cache never reach PHP, so a cached site shows fewer.
 *
 * The access log is used when one is found and usable; otherwise WordPress
 * requests are counted. Neither needs shell access. Which one is in use is
 * re-checked hourly and shown under the count and on the Settings tab.
 *
 * @package MMI_RTSM
 */

if (!defined('ABSPATH')) {
    exit;
}

class RTSM_Active_Visitors {

    /** Seconds counted as "now". */
    const WINDOW = 60;

    /** Autoloaded option: which source is in use, so a page request knows whether to count itself without a query. */
    const STATE_OPTION = 'rtsm_visitor_source';

    /** Non-autoloaded option holding counted request addresses (used only without a persistent object cache). */
    const TRACK_OPTION = 'rtsm_visitor_requests';

    /** Settings key for an access log path the owner sets by hand. */
    const PATH_SETTING = 'rtsm_access_log_path';

    const CACHE_GROUP    = 'rtsm';
    const RECHECK        = 3600;     // re-detect the source hourly
    const CHUNK          = 65536;    // read the log backwards in 64 KB steps
    const MAX_READ       = 4194304;  // never read more than 4 MB of log per count
    const PROBE_READ     = 262144;   // 256 KB is enough to recognise a log
    const PROBE_WINDOW   = 900;      // judge proxy share over the last 15 minutes
    const MAX_TRACKED    = 300;      // addresses kept when counting requests
    const TRACK_THROTTLE = 15;       // seconds before the same address is written again
    const MAX_DETAILS    = 20;
    const MAX_LAG        = 900;      // a log with nothing newer than 15 minutes is quiet, not behind

    /** "IP [ident user] [time]" — combined/common log format, with an optional leading vhost field. */
    const LINE_RE = '/^(\S+)\s+(\S+).*?\[(\d{2}\/[A-Za-z]{3}\/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4})\]/';

    /** User agent: the quoted field after status, bytes and referer. */
    const UA_RE = '/"\s+\d{3}\s+\S+\s+"[^"]*"\s+"([^"]*)"/';

    /**
     * Register the request counter. It only does work while the request
     * source is in use; with a usable access log it returns at once.
     */
    public static function boot() {
        add_action('init', [__CLASS__, 'track_request'], 99);
        RTSM_Visitor_Profiles::boot();
    }

    /** Bring the activity history up to date (log source) or prune it (request source). */
    public static function refresh_activity() {
        $state = self::state();
        if ($state['source'] === 'access_log') {
            RTSM_Visitor_Profiles::refresh($state['paths'], $state['self']);
        } else {
            RTSM_Visitor_Profiles::maintain();
        }
    }

    /* ── Public API ─────────────────────────────────────────────────── */

    /**
     * Visitors in the last minute.
     *
     * @return array{count:int, details:array, bots:int, source:string, scope:string, window:int, note:string, explain:string}
     */
    public static function get() {
        $state = self::state();

        if ($state['source'] === 'access_log') {
            $read = self::read_logs($state['paths'], $state['self'], self::WINDOW, self::MAX_READ);
            if ($read['opened'] === 0) {
                // The saved log can't be opened here (moved, or saved before
                // a permission change): detect again for this context.
                $state = self::save_state(self::detect());
                $read = $state['source'] === 'access_log'
                    ? self::read_logs($state['paths'], $state['self'], self::WINDOW, self::MAX_READ)
                    : null;
            }
            if ($read !== null && $read['proxied']) {
                // The log stopped carrying visitor addresses (a proxy was put
                // in front since the last check) — count requests instead.
                $state = self::save_state(self::request_state('proxied', $state['self']));
            } elseif ($read !== null) {
                RTSM_Visitor_Profiles::refresh($state['paths'], $state['self']);
                return self::result($read['ips'], 'access_log', $state, $read);
            }
        }

        RTSM_Visitor_Profiles::maintain();
        return self::result(self::tracked_ips(), 'requests', $state);
    }

    /**
     * Current source as stored, for the Settings tab.
     *
     * @return array
     */
    public static function describe() {
        $state = self::state();
        $r = self::result([], $state['source'], $state);
        return [
            'source'  => $state['source'],
            'paths'   => $state['paths'],
            'scope'   => $state['scope'],
            'note'    => $r['note'],
            'explain' => $r['explain'],
        ];
    }

    /** Forget the detected source so the next count detects it again (after Settings change). */
    public static function reset() {
        delete_option(self::STATE_OPTION);
        delete_transient('rtsm_stat_connections');
        delete_transient('rtsm_snapshot');
    }

    /**
     * Validate an access log path an owner typed in Settings.
     *
     * @param string $path
     * @return string '' when usable, otherwise why not.
     */
    public static function check_path($path) {
        $path = (string) $path;
        if ($path === '' || strpos($path, "\0") !== false) {
            return __('No file given.', 'mmi-rtsm');
        }
        if (!self::readable_logs([$path])) {
            return __('WordPress cannot read that file. It may not exist, or the web server user may not have permission to read it.', 'mmi-rtsm');
        }
        $probe = self::read_log($path, self::own_addresses(), self::PROBE_WINDOW, self::PROBE_READ);
        if ($probe['parsed'] === 0) {
            return __('That file does not look like a web server access log.', 'mmi-rtsm');
        }
        if ($probe['proxied']) {
            return __('That log records your proxy or CDN\'s addresses, not your visitors\'.', 'mmi-rtsm');
        }
        return '';
    }

    /* ── Request counter (works on every host) ──────────────────────── */

    /**
     * Note this request's visitor address while the request source is in use.
     * Writes at most once per address per TRACK_THROTTLE seconds.
     */
    public static function track_request() {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }
        $state = get_option(self::STATE_OPTION);
        if (!is_array($state) || ($state['source'] ?? '') !== 'requests') {
            return;
        }

        $ip = self::client_ip();
        if ($ip === '') {
            return;
        }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';
        // Private addresses are counted here (a LAN or local site's visitors
        // are private); only the server talking to itself is left out.
        if (self::is_self($ip, (array) ($state['self'] ?? []), $ua)) {
            return;
        }

        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $path   = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';

        $now = time();
        $map = self::load_tracked();
        if (isset($map[$ip]['t']) && $now - (int) $map[$ip]['t'] < self::TRACK_THROTTLE) {
            // Throttled, but probes and login attempts are always recorded.
            if (RTSM_Visitor_Profiles::request_matters($method, $path)) {
                RTSM_Visitor_Profiles::record_request($ip, $ua, $method, $path);
            }
            return;
        }
        RTSM_Visitor_Profiles::record_request($ip, $ua, $method, $path);

        $map[$ip] = ['t' => $now, 'b' => self::bot_name($ua)];
        $cut = $now - self::WINDOW;
        $map = array_filter($map, static function ($row) use ($cut) {
            return is_array($row) && (int) ($row['t'] ?? 0) >= $cut;
        });
        if (count($map) > self::MAX_TRACKED) {
            uasort($map, static function ($a, $b) {
                return (int) $b['t'] <=> (int) $a['t'];
            });
            $map = array_slice($map, 0, self::MAX_TRACKED, true);
        }
        self::save_tracked($map);
    }

    /** @return array<string, array{count:int|null, bot:string}> */
    private static function tracked_ips() {
        $cut = time() - self::WINDOW;
        $ips = [];
        foreach (self::load_tracked() as $ip => $row) {
            if (is_array($row) && (int) ($row['t'] ?? 0) >= $cut) {
                // Writes are throttled, so a request count per address isn't known.
                $ips[(string) $ip] = ['count' => null, 'bot' => (string) ($row['b'] ?? '')];
            }
        }
        return $ips;
    }

    /** The address => {t: last seen, b: bot name} map of counted requests, from the object cache or the option. */
    private static function load_tracked() {
        $map = wp_using_ext_object_cache()
            ? wp_cache_get('visitor_requests', self::CACHE_GROUP)
            : get_option(self::TRACK_OPTION, []);
        return is_array($map) ? $map : [];
    }

    /** Stores the counted-requests map where load_tracked() reads it. */
    private static function save_tracked(array $map) {
        if (wp_using_ext_object_cache()) {
            wp_cache_set('visitor_requests', $map, self::CACHE_GROUP, self::WINDOW * 2);
        } else {
            update_option(self::TRACK_OPTION, $map, false);
        }
    }

    /**
     * Flag the rows that are the person looking at the list: the same address
     * as this request, or (IPv6) the same /64, since a computer rotates its
     * temporary IPv6 addresses inside one network. Done per request, after the
     * shared cached result is read, so each admin sees only their own row.
     *
     * @param array $rows Rows with an 'ip' key.
     * @return array The rows, each with 'you' => bool.
     */
    public static function mark_viewer(array $rows) {
        $viewer = self::client_ip();
        foreach ($rows as &$row) {
            $row['you'] = $viewer !== '' && is_array($row) && isset($row['ip'])
                && self::same_network((string) $row['ip'], $viewer);
        }
        unset($row);
        return $rows;
    }

    /** Same IPv4 address, or IPv6 addresses in the same /64. */
    private static function same_network($a, $b) {
        if ($a === $b) {
            return true;
        }
        $pa = @inet_pton($a);
        $pb = @inet_pton($b);
        if ($pa === false || $pb === false) {
            return false;
        }
        return strlen($pa) === 16 && strlen($pb) === 16
            ? substr($pa, 0, 8) === substr($pb, 0, 8)
            : $pa === $pb;
    }

    /**
     * The visitor's address for this request. Forwarding headers are honoured
     * only when the connecting peer is a known CDN (filter 'rtsm_trusted_proxies')
     * or a private/loopback address, i.e. a proxy on the same machine or network.
     */
    private static function client_ip() {
        $remote = self::valid_ip(isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '');
        if ($remote === '') {
            return '';
        }
        if (self::is_trusted_proxy($remote) || !self::is_public($remote)) {
            foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $key) {
                if (empty($_SERVER[$key])) {
                    continue;
                }
                $candidate = self::valid_ip(explode(',', (string) $_SERVER[$key])[0]);
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }
        return $remote;
    }

    /* ── Access log ─────────────────────────────────────────────────── */

    /**
     * Read the last WINDOW seconds of one or more logs and merge them.
     */
    private static function read_logs(array $paths, array $self, $window, $max_read) {
        $merged = ['ips' => [], 'proxied' => false, 'parsed' => 0, 'opened' => 0, 'anchor' => 0, 'quiet' => true];
        $countable = 0;
        $proxy = 0;
        foreach ($paths as $path) {
            $r = self::read_log((string) $path, $self, $window, $max_read);
            $merged['parsed'] += $r['parsed'];
            $merged['opened'] += $r['opened'] ? 1 : 0;
            if ($r['opened'] && !$r['quiet']) {
                $merged['quiet'] = false;
                $merged['anchor'] = max($merged['anchor'], $r['anchor']);
            }
            $countable += $r['countable'];
            $proxy += $r['proxy'];
            foreach ($r['ips'] as $ip => $row) {
                if (!isset($merged['ips'][$ip])) {
                    $merged['ips'][$ip] = $row;
                } else {
                    $merged['ips'][$ip]['count'] += $row['count'];
                }
            }
        }
        $merged['proxied'] = self::looks_proxied($countable, $proxy);
        return $merged;
    }

    /**
     * Read one log backwards from its end and count the last $window seconds
     * it has recorded.
     *
     * Web servers often write their log in batches (nginx `buffer=`), so the
     * newest line can be a minute or more old. The window therefore ends at
     * the log's newest line, not at "now", and the result says how far
     * behind that is ('anchor'). A log with nothing newer than MAX_LAG
     * counts as quiet: the window ends now and finds nothing.
     *
     * @return array{parsed:int, countable:int, proxy:int, proxied:bool, ips:array, opened:bool, anchor:int}
     */
    private static function read_log($path, array $self, $window, $max_read) {
        $out = ['parsed' => 0, 'countable' => 0, 'proxy' => 0, 'proxied' => false, 'ips' => [], 'opened' => false, 'anchor' => 0, 'quiet' => true];

        $fh = @fopen($path, 'rb');
        if (!$fh) {
            $buf = self::shell_tail_window($path, $window, $max_read);
            if ($buf === null) {
                return $out;
            }
            $out['opened'] = true;
            $newest = self::newest_time($buf);
            $out['anchor'] = self::anchor($newest);
            $out['quiet'] = $out['anchor'] !== $newest;
            return self::parse_lines($buf, $out, $self, $out['anchor'] - (int) $window);
        }
        $out['opened'] = true;
        $stat = @fstat($fh);
        $pos = $stat ? (int) $stat['size'] : 0;
        $buf = '';
        $read = 0;
        $anchor = 0;
        $newest = 0;

        while ($pos > 0 && $read < $max_read) {
            $len = (int) min(self::CHUNK, $pos);
            $pos -= $len;
            if (fseek($fh, $pos) !== 0) {
                break;
            }
            $chunk = fread($fh, $len);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $read += strlen($chunk);
            $buf = $chunk . $buf;

            if ($anchor === 0) {
                $newest = self::newest_time($buf);
                if ($newest === 0) {
                    continue; // no whole line yet
                }
                $anchor = self::anchor($newest);
            }
            // Stop once the oldest whole line read is past the window (a few
            // seconds of slack: lines are written when requests finish).
            $t = self::oldest_time($buf);
            if ($t > 0 && $t < $anchor - $window - 5) {
                break;
            }
        }
        fclose($fh);

        // The first line in the buffer is cut in half unless the file start was reached.
        if ($pos > 0) {
            $nl = strpos($buf, "\n");
            $buf = ($nl === false) ? '' : substr($buf, $nl + 1);
        }

        $out['anchor'] = $anchor ?: time();
        $out['quiet'] = $out['anchor'] !== $newest;
        return self::parse_lines($buf, $out, $self, $out['anchor'] - (int) $window);
    }

    /** Where the counted window ends: the log's newest line, or now when the log is quiet. */
    private static function anchor($newest) {
        $now = time();
        $lag = $now - (int) $newest;
        return ($newest > 0 && $lag >= 0 && $lag <= self::MAX_LAG) ? (int) $newest : $now;
    }

    /** Time of the last whole line in a buffer (looking a few lines back past a half-written one); 0 if none. */
    private static function newest_time($buf) {
        $end = strlen($buf);
        for ($i = 0; $i < 5 && $end > 0; $i++) {
            $nl = strrpos($buf, "\n", $end - strlen($buf) - 1);
            $line = substr($buf, $nl === false ? 0 : $nl + 1, $end - ($nl === false ? 0 : $nl + 1));
            if ($line !== '' && preg_match(self::LINE_RE, $line, $m)) {
                return self::to_time($m[3]);
            }
            if ($nl === false) {
                break;
            }
            $end = $nl;
        }
        return 0;
    }

    /** Time of the first whole line in a buffer that starts mid-line; 0 if none. */
    private static function oldest_time($buf) {
        $nl = strpos($buf, "\n");
        if ($nl === false) {
            return 0;
        }
        $next = strpos($buf, "\n", $nl + 1);
        $oldest = substr($buf, $nl + 1, $next === false ? null : $next - $nl - 1);
        return preg_match(self::LINE_RE, $oldest, $m) ? self::to_time($m[3]) : 0;
    }

    /**
     * Read the end of a log with `tail` when PHP may not open it (open_basedir
     * on RunCloud and many shared hosts keeps PHP inside the site folder; shell
     * commands aren't bound by it). 256 KB first, the full cap if that wasn't
     * enough to reach back past the window.
     *
     * @return string|null Whole lines, or null when the file can't be read this way.
     */
    private static function shell_tail_window($path, $window, $max_read) {
        if (!self::can_shell() || !function_exists('escapeshellarg')) {
            return null;
        }
        foreach (array_unique([min(self::PROBE_READ, $max_read), $max_read]) as $bytes) {
            $buf = @shell_exec('tail -c ' . (int) $bytes . ' ' . escapeshellarg($path) . ' 2>/dev/null');
            if (!is_string($buf) || $buf === '') {
                return null;
            }
            $short = strlen($buf) < $bytes; // whole file read
            $cutoff = self::anchor(self::newest_time($buf)) - (int) $window;
            $t = self::oldest_time($buf);
            if ($short || ($t > 0 && $t < $cutoff - 5) || $bytes >= $max_read) {
                if (!$short) {
                    $nl = strpos($buf, "\n");
                    $buf = ($nl === false) ? '' : substr($buf, $nl + 1);
                }
                return $buf;
            }
        }
        return null;
    }

    /** Count the lines of $buf inside the window into $out. */
    private static function parse_lines($buf, array $out, array $self, $cutoff) {
        foreach (explode("\n", $buf) as $line) {
            if ($line === '' || !preg_match(self::LINE_RE, $line, $m)) {
                continue;
            }
            $ip = self::valid_ip($m[1]);
            if ($ip === '') {
                $ip = self::valid_ip($m[2]); // "vhost:port IP …" formats
            }
            $t = self::to_time($m[3]);
            if ($ip === '' || $t === 0) {
                continue;
            }
            $out['parsed']++;
            if ($t < $cutoff) {
                continue;
            }

            $ua = preg_match(self::UA_RE, $line, $u) ? $u[1] : '';
            if (self::is_self($ip, $self, $ua)) {
                continue;
            }
            $out['countable']++;
            if (self::is_trusted_proxy($ip) || !self::is_public($ip)) {
                $out['proxy']++;
                continue;
            }
            if (!isset($out['ips'][$ip])) {
                $out['ips'][$ip] = ['count' => 0, 'bot' => ''];
            }
            $out['ips'][$ip]['count']++;
            if ($out['ips'][$ip]['bot'] === '' && $ua !== '') {
                $out['ips'][$ip]['bot'] = self::bot_name($ua);
            }
        }

        $out['proxied'] = self::looks_proxied($out['countable'], $out['proxy']);
        return $out;
    }

    /** A log where most requests come from proxy or private addresses doesn't carry visitor addresses. */
    private static function looks_proxied($countable, $proxy) {
        return $countable >= 5 && $proxy * 2 > $countable;
    }

    /**
     * Possible access log locations for this site, most specific first.
     * Add to them with the 'rtsm_access_log_paths' filter.
     *
     * @return array{site:string[], server:string[]}
     */
    private static function log_candidates() {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $bare = preg_replace('/^www\./', '', $host);
        $site = [];

        // Walk up from the WordPress folder: hosting panels keep logs beside
        // or above the site's files.
        $dir = rtrim(str_replace('\\', '/', ABSPATH), '/');
        for ($i = 0; $i < 4 && $dir !== '' && $dir !== '/' && $dir !== '.'; $i++) {
            $parent = dirname($dir);
            $name   = basename($dir);
            if (basename($parent) === 'webapps') {
                // RunCloud: ~/webapps/<app> → ~/logs/<server>/<app>_access.log
                $home = dirname($parent);
                foreach (['nginx', 'apache2', 'openlitespeed'] as $srv) {
                    $site[] = "$home/logs/$srv/{$name}_access.log";
                }
            }
            foreach (array_unique([$host, $bare]) as $h) {
                if ($h === '') {
                    continue;
                }
                $site[] = "$dir/access-logs/$h";          // cPanel
                $site[] = "$dir/access-logs/$h-ssl_log";  // cPanel, HTTPS
                $site[] = "$dir/logs/$h.access.log";
                $site[] = "$dir/logs/$h-access.log";
                $site[] = "$dir/logs/{$h}_access.log";
            }
            $site[] = "$dir/logs/access.log";
            $site[] = "$dir/logs/access_log";
            $site[] = "$dir/logs/nginx/access.log";
            $site[] = "$dir/logs/apache/access.log";
            $dir = $parent;
        }

        foreach (array_unique([$host, $bare]) as $h) {
            if ($h === '') {
                continue;
            }
            $site[] = "/var/www/vhosts/system/$h/logs/access_log";     // Plesk
            $site[] = "/var/www/vhosts/system/$h/logs/access_ssl_log"; // Plesk, HTTPS
            $site[] = "/var/log/nginx/$h.access.log";                  // GridPane, many VPS setups
            $site[] = "/var/log/nginx/$h-access.log";
            $site[] = "/var/log/nginx/{$h}_access.log";
            $site[] = "/var/log/nginx/$h.log";
            $site[] = "/var/log/apache2/$h-access.log";
            $site[] = "/var/log/apache2/{$h}_access.log";
            $site[] = "/var/log/apache2/$h.access.log";
            $site[] = "/var/log/httpd/$h-access_log";
            $site[] = "/usr/local/apache/domlogs/$h";                   // cPanel (root-readable on most)
            $site[] = "/usr/local/apache/domlogs/$h-ssl_log";
            $site[] = "/usr/local/lsws/logs/$h.access.log";
        }

        // Shared by every site on the server; used only when nothing site-specific is found.
        $server = [
            '/var/log/nginx/access.log',
            '/var/log/apache2/access.log',
            '/var/log/apache2/other_vhosts_access.log',
            '/var/log/httpd/access_log',
            '/usr/local/lsws/logs/access.log',
        ];

        $paths = (array) apply_filters('rtsm_access_log_paths', ['site' => $site, 'server' => $server], $host);
        return [
            'site'   => array_values(array_unique(array_map('strval', (array) ($paths['site'] ?? [])))),
            'server' => array_values(array_unique(array_map('strval', (array) ($paths['server'] ?? [])))),
        ];
    }

    /* ── Source detection ───────────────────────────────────────────── */

    /** Stored state, re-detected hourly. */
    private static function state() {
        $state = get_option(self::STATE_OPTION);
        $cli = defined('WP_CLI') && WP_CLI;
        if (is_array($state) && isset($state['source'], $state['checked']) && ($cli || time() - (int) $state['checked'] < self::RECHECK)) {
            return $state + ['paths' => [], 'scope' => 'site', 'reason' => '', 'self' => []];
        }
        return self::save_state(self::detect());
    }

    /**
     * Stamps a freshly detected source state, keeps "since" while the source
     * is unchanged, and saves it (except under WP-CLI). Returns the state.
     */
    private static function save_state(array $state) {
        $state['checked'] = time();
        // WP-CLI runs without the web server's limits (open_basedir, user), so
        // what it can read says nothing about the dashboard. It reports its own
        // finding without saving it.
        if (defined('WP_CLI') && WP_CLI) {
            return $state + ['since' => time()];
        }
        $previous = get_option(self::STATE_OPTION);
        if (!is_array($previous) || ($previous['source'] ?? '') !== $state['source']) {
            $state['since'] = time();
        } else {
            $state['since'] = (int) ($previous['since'] ?? time());
        }
        update_option(self::STATE_OPTION, $state, true);
        return $state;
    }

    /**
     * Picks the visitor source: the access log set by hand, else the first
     * readable, recent log that records visitors' own addresses (site logs
     * before server-wide ones), else WordPress requests with the reason why.
     */
    private static function detect() {
        $self = self::own_addresses();

        $configured = self::configured_path();
        if ($configured !== '') {
            if (self::check_path($configured) === '') {
                return ['source' => 'access_log', 'paths' => [$configured], 'scope' => 'site', 'reason' => '', 'self' => $self];
            }
            return self::request_state('configured', $self);
        }

        $proxied = false;
        $candidates = self::log_candidates();
        foreach (['site', 'server'] as $scope) {
            $usable = [];
            foreach (self::readable_logs($candidates[$scope]) as $path => $mtime) {
                // A log untouched for a week belongs to something else (or was rotated away).
                if ($mtime && time() - $mtime > 7 * DAY_IN_SECONDS) {
                    continue;
                }
                $probe = self::read_log($path, $self, self::PROBE_WINDOW, self::PROBE_READ);
                if ($probe['parsed'] === 0) {
                    continue;
                }
                if ($probe['proxied']) {
                    $proxied = true;
                    continue;
                }
                $usable[] = $path;
                if ($scope === 'server') {
                    break; // one shared log is enough
                }
            }
            if ($usable) {
                return ['source' => 'access_log', 'paths' => self::pick_logs($usable), 'scope' => $scope, 'reason' => '', 'self' => $self];
            }
        }

        return self::request_state($proxied ? 'proxied' : 'none_found', $self);
    }

    /**
     * Which of several usable logs to read. Two web servers in a chain
     * (nginx in front of Apache) log the same requests twice, so only the
     * first — the front server, listed first — is read. The exception is an
     * HTTP/HTTPS pair in one folder (cPanel "-ssl_log", Plesk "access_ssl_log"),
     * which hold different requests and are read together.
     *
     * @param string[] $usable
     * @return string[]
     */
    private static function pick_logs(array $usable) {
        $primary = $usable[0];
        $picked  = [$primary];
        $is_ssl  = static function ($path) {
            return stripos(basename($path), 'ssl') !== false;
        };
        foreach (array_slice($usable, 1) as $path) {
            if (dirname($path) === dirname($primary) && $is_ssl($path) !== $is_ssl($primary)) {
                $picked[] = $path;
                break;
            }
        }
        return $picked;
    }

    /**
     * Which of $paths can be read, in order, with their modification times
     * (0 when unknown). PHP is asked first; paths PHP may not see (open_basedir)
     * are checked in one shell call.
     *
     * @param string[] $paths
     * @return array<string, int>
     */
    private static function readable_logs(array $paths) {
        $found = [];
        $blocked = [];
        foreach ($paths as $path) {
            if (@is_file($path) && @is_readable($path)) {
                $found[$path] = (int) @filemtime($path);
            } elseif (self::outside_basedir($path)) {
                $blocked[] = $path;
            }
        }
        if ($blocked && self::can_shell() && function_exists('escapeshellarg')) {
            $cmd = 'for f in ' . implode(' ', array_map('escapeshellarg', $blocked)) . '; do'
                . ' if [ -f "$f" ] && [ -r "$f" ]; then printf \'%s|%s\\n\' "$f" "$(stat -c %Y "$f" 2>/dev/null)"; fi; done';
            $out = @shell_exec($cmd);
            foreach (is_string($out) ? explode("\n", trim($out)) : [] as $row) {
                $bar = strrpos($row, '|');
                // audit-ok: loop and haystack are the few candidate access-log paths
                if ($bar !== false && in_array(substr($row, 0, $bar), $blocked, true)) {
                    $found[substr($row, 0, $bar)] = (int) substr($row, $bar + 1);
                }
            }
            // keep candidate order
            $order = array_flip($paths);
            uksort($found, static function ($a, $b) use ($order) {
                return $order[$a] <=> $order[$b];
            });
        }
        return $found;
    }

    /** Whether open_basedir keeps PHP away from $path (so only a shell command could read it). */
    private static function outside_basedir($path) {
        $basedir = (string) ini_get('open_basedir');
        if ($basedir === '') {
            return false;
        }
        foreach (explode(PATH_SEPARATOR, $basedir) as $allowed) {
            $allowed = rtrim($allowed, '/');
            if ($allowed !== '' && ($path === $allowed || strpos($path, $allowed . '/') === 0)) {
                return false;
            }
        }
        return true;
    }

    /** The state for counting WordPress requests, with why no access log is used. */
    private static function request_state($reason, array $self) {
        return ['source' => 'requests', 'paths' => [], 'scope' => 'site', 'reason' => $reason, 'self' => $self];
    }

    /** The access log path set by hand (RTSM_ACCESS_LOG constant, then the setting), or ''. */
    private static function configured_path() {
        if (defined('RTSM_ACCESS_LOG') && is_string(RTSM_ACCESS_LOG)) {
            return trim(RTSM_ACCESS_LOG);
        }
        if (class_exists('RTSM_Settings_Manager')) {
            return trim((string) RTSM_Settings_Manager::get_instance()->get(self::PATH_SETTING, ''));
        }
        return '';
    }

    /** This server's own addresses, so its requests to itself (cron, loopback checks) aren't visitors. */
    private static function own_addresses() {
        $ips = [];
        foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $key) {
            if (!empty($_SERVER[$key])) {
                $ips[] = (string) $_SERVER[$key];
            }
        }
        $hostname = function_exists('gethostname') ? gethostname() : false;
        if ($hostname) {
            $resolved = @gethostbynamel($hostname);
            if (is_array($resolved)) {
                $ips = array_merge($ips, $resolved);
            }
        }
        if (self::can_shell()) {
            $out = @shell_exec('hostname -I 2>/dev/null');
            if (is_string($out)) {
                $ips = array_merge($ips, preg_split('/\s+/', trim($out)));
            }
        }
        $ips = array_filter(array_map([__CLASS__, 'valid_ip'], $ips));
        return array_values(array_unique($ips));
    }

    /** @internal Shared with RTSM_Visitor_Profiles. */
    public static function can_shell() {
        if (!function_exists('shell_exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return !in_array('shell_exec', $disabled, true);
    }

    /* ── Result ─────────────────────────────────────────────────────── */

    /**
     * Builds the visitors payload: each address judged by its profile and
     * sorted worst first, up to MAX_DETAILS rows, with the level counts and
     * the note and explanation for the source in use.
     */
    private static function result(array $ips, $source, array $state, array $read = []) {
        // Each address is judged on its recent hours, not just this minute.
        $profiles = RTSM_Visitor_Profiles::profiles(array_map('strval', array_keys($ips)), RTSM_Visitor_Profiles::JUDGE);
        $levels   = ['bad' => 0, 'watch' => 0, 'verified' => 0];
        foreach ($ips as $ip => &$row) {
            $p = $profiles[(string) $ip] ?? null;
            $row['level']   = $p ? $p['level'] : '';
            $row['label']   = $p ? $p['label'] : '';
            $row['reasons'] = $p ? $p['reasons'] : [];
            if (isset($levels[$row['level']])) {
                $levels[$row['level']]++;
            }
        }
        unset($row);
        $rank = ['bad' => 0, 'watch' => 1, '' => 2, 'verified' => 3];
        uasort($ips, static function ($a, $b) use ($rank) {
            return (($rank[$a['level']] ?? 2) <=> ($rank[$b['level']] ?? 2))
                ?: ((int) $b['count'] <=> (int) $a['count']);
        });

        $details = [];
        $bots = 0;
        foreach ($ips as $ip => $row) {
            if ($row['bot'] !== '') {
                $bots++;
            }
            if (count($details) < self::MAX_DETAILS) {
                $details[] = [
                    'ip'      => (string) $ip,
                    'count'   => $row['count'],
                    'bot'     => $row['bot'],
                    'level'   => $row['level'],
                    'label'   => $row['label'],
                    'reasons' => $row['reasons'],
                ];
            }
        }

        if ($source === 'access_log') {
            $server_wide = ($state['scope'] ?? 'site') === 'server';
            $where = $server_wide ? __('all sites on this server', 'mmi-rtsm') : __('from the server log', 'mmi-rtsm');
            $quiet = !empty($read['quiet']);
            $lag   = (!$quiet && !empty($read['anchor'])) ? max(0, time() - (int) $read['anchor']) : 0;
            $ago   = $lag < 90
                /* translators: %d: seconds */
                ? sprintf(__('%d s', 'mmi-rtsm'), $lag)
                /* translators: %d: minutes */
                : sprintf(__('%d min', 'mmi-rtsm'), (int) round($lag / 60));

            $explain = sprintf(
                /* translators: %s: access log file path(s) */
                __('Different visitor addresses in the web server\'s access log (%s) over 60 seconds. Includes cached pages and bots.', 'mmi-rtsm'),
                implode(', ', (array) $state['paths'])
            );
            if ($quiet) {
                $note = __('Nothing logged in 15 min', 'mmi-rtsm');
                $explain .= ' ' . __('Nothing has been written to the log in the last 15 minutes: the site is quiet, or the web server is holding log lines back.', 'mmi-rtsm');
            } elseif ($lag >= 20) {
                /* translators: 1: how long ago, e.g. "2 min"; 2: where the count comes from */
                $note = sprintf(__('Minute ending %1$s ago · %2$s', 'mmi-rtsm'), $ago, $where);
                /* translators: %s: how long ago, e.g. "2 min" */
                $explain .= ' ' . sprintf(__('The web server writes its log in batches, so this is the latest minute it has written, ending %s ago.', 'mmi-rtsm'), $ago);
            } else {
                /* translators: %s: where the count comes from */
                $note = sprintf(__('Last minute · %s', 'mmi-rtsm'), $where);
            }
            if ($server_wide) {
                $explain .= ' ' . __('This log is shared by every site on the server; set this site\'s own log in Settings to count it alone.', 'mmi-rtsm');
            }
        } else {
            $note = __('Last minute · from WordPress requests', 'mmi-rtsm');
            $why = [
                'none_found' => __('No readable access log was found for this site.', 'mmi-rtsm'),
                'proxied'    => __('The access log records your proxy or CDN\'s addresses, not your visitors\'.', 'mmi-rtsm'),
                'configured' => __('The access log set in Settings could not be used.', 'mmi-rtsm'),
            ];
            $explain = __('Different visitor addresses among the requests WordPress handled in the last 60 seconds. Pages served from a cache never reach WordPress, so a cached site shows fewer visitors than it has.', 'mmi-rtsm');
            $reason = (string) ($state['reason'] ?? '');
            if (isset($why[$reason])) {
                $explain .= ' ' . $why[$reason];
            }
        }

        return [
            'count'   => count($ips),
            'details' => $details,
            'bots'    => $bots,
            'flagged' => $levels['bad'],
            'watch'   => $levels['watch'],
            'verified'=> $levels['verified'],
            'source'  => $source,
            'scope'   => (string) ($state['scope'] ?? 'site'),
            'window'  => self::WINDOW,
            'note'    => $note,
            'explain' => $explain,
        ];
    }

    /* ── Helpers ────────────────────────────────────────────────────── */

    /** Normalised IP or ''. IPv4-mapped IPv6 ("::ffff:1.2.3.4") becomes plain IPv4. */
    /** @internal Shared with RTSM_Visitor_Profiles. */
    public static function valid_ip($ip) {
        $ip = trim((string) $ip, " \t\n\r\0\x0B[]");
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /**
     * @internal Whether a log line's address is a visitor: not the server
     * itself, not a CDN/proxy, not a private or reserved address.
     */
    public static function counts_as_visitor($ip, array $self, $ua = '') {
        return !self::is_self($ip, $self, $ua) && !self::is_trusted_proxy($ip) && self::is_public($ip);
    }

    /** Whether $ip is outside the private and reserved ranges. */
    private static function is_public($ip) {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** Whether $ip belongs to a CDN or proxy the traffic logger trusts. */
    private static function is_trusted_proxy($ip) {
        return class_exists('RTSM_Traffic_Logger') && RTSM_Traffic_Logger::is_trusted_proxy($ip);
    }

    /** The server itself: loopback, its own addresses, or WordPress calling its own site. */
    private static function is_self($ip, array $self, $ua = '') {
        if ($ip === '::1' || strpos($ip, '127.') === 0 || in_array($ip, $self, true)) {
            return true;
        }
        if ($ua !== '' && strpos($ua, 'WordPress/') === 0) {
            static $host = null;
            if ($host === null) {
                $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            }
            return $host !== '' && stripos($ua, $host) !== false;
        }
        return false;
    }

    /** The crawler's name for a user agent, "Bot" for an unnamed one, or '' for a browser. */
    private static function bot_name($ua) {
        $ua = (string) $ua;
        if ($ua === '') {
            return '';
        }
        $name = class_exists('RTSM_Traffic_Logger') ? RTSM_Traffic_Logger::known_crawler($ua) : '';
        if ($name === '' && preg_match('/bot\b|crawl|spider|slurp|scrap/i', $ua)) {
            $name = __('Bot', 'mmi-rtsm');
        }
        return $name;
    }

    /** @internal Shared with RTSM_Visitor_Profiles. */
    public static function to_time($s) {
        static $cache = [];
        if (isset($cache[$s])) {
            return $cache[$s];
        }
        if (count($cache) > 4096) {
            $cache = [];
        }
        $d = DateTime::createFromFormat('d/M/Y:H:i:s O', $s);
        return $cache[$s] = $d ? $d->getTimestamp() : 0;
    }
}
