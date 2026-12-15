<?php
/**
 * Crawler pace: a crawler that names itself ("ShapBot", "GPTBot", "Bytespider")
 * may fetch at most N pages a minute, counted across all its addresses. Past
 * that, the request is answered 429 Too Many Requests with Retry-After, before
 * the page is built. Search engines (Google, Bing, Apple, Yandex, Baidu,
 * DuckDuckGo) are never slowed.
 *
 * Why: 2026-12-14, ShapBot (Google Cloud, ten addresses) fetched about 4 uncached
 * product pages a second; each one is a full WooCommerce render, so the load sat
 * at 9-10 on 8 cores. The site's Cloudflare rule for hosting networks challenges
 * browsers only and leaves anything named "bot" alone, so honest crawlers on
 * cloud servers had no limit at all.
 *
 * Runs as early as it can: from the stub this plugin puts in mu-plugins (before
 * any plugin loads), or, when the stub can't be written, from the plugin's own
 * file. It needs only a lock file: no database, no class from the rest of the
 * plugin. The live pace is kept in that file; sync() keeps it at the saved pace
 * while the license gate is open and at 0 (off) while it is closed.
 *
 * @package MMI_RTSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'RTSM_Crawler_Pace' ) ) {

	/** Paces self-declared crawlers; see the file header. */
	final class RTSM_Crawler_Pace {

		/** Saved pace in pages a minute per crawler (0 = off), in RTSM's settings. */
		const SETTING = 'rtsm_crawler_pace';
		const DEFAULT_PACE = 30;
		const MAX_PACE     = 600;
		const STUB   = 'mmi-rtsm-crawler-pace.php';

		/** Search engines: never slowed (their own crawl rate follows the site's answers). */
		const SEARCH = '/googlebot|google-inspectiontool|googleother|adsbot-google|mediapartners-google|storebot-google|bingbot|bingpreview|msnbot|adidxbot|applebot|yandex(?:bot|images|mobilebot)|baiduspider|duckduckbot/i';

		/** A user agent that names a crawler. Phone models that end in "bot" (Cubot) are browsers. */
		const NAMED = '/\b([A-Za-z][\w.-]*?(?:bot|crawler|spider|slurp))\b/i';
		const META  = '/meta-externalagent|meta-webindexer|facebookexternalhit/i';
		const NOT_A_CRAWLER = '/^cubot$/i';

		/** @var bool Ran in this request already (the stub, then the plugin file). */
		private static $ran = false;

		/**
		 * The gate. Call as early as possible; a second call in the same request does nothing.
		 *
		 * @param bool $from_stub True from the mu-plugins stub, which must check the plugin is active.
		 */
		public static function run( $from_stub = false ) {
			if ( self::$ran ) {
				return;
			}
			self::$ran = true;

			if ( PHP_SAPI === 'cli' || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return;
			}
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
			if ( $method !== 'GET' && $method !== 'HEAD' ) {
				return; // webhooks and forms are POSTs; only page fetches are paced
			}
			$name = self::crawler( isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '' );
			if ( $name === '' ) {
				return;
			}
			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH );
			if ( preg_match( '#^/(?:robots\.txt|[\w-]*sitemap[\w-]*\.xml)$#i', $path ) ) {
				return; // a crawler can always read the rules
			}
			if ( self::is_own_address( isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '' ) ) {
				return;
			}
			if ( $from_stub && ! self::plugin_active() ) {
				return;
			}

			list( $count, $pace ) = self::count( strtolower( $name ) );
			if ( $pace <= 0 || $count <= $pace ) {
				return;
			}
			$wait = max( 1, 60 - ( time() % 60 ) );
			if ( ! headers_sent() ) {
				http_response_code( 429 );
				header( 'Retry-After: ' . $wait );
				header( 'Cache-Control: no-store, private' );
				header( 'X-Robots-Tag: noindex' );
				header( 'Content-Type: text/plain; charset=utf-8' );
			}
			if ( $method === 'GET' ) {
				echo 'Too many requests. This site lets each crawler fetch ' . (int) $pace . ' pages a minute; try again in ' . (int) $wait . " seconds.\n";
			}
			exit;
		}

		/**
		 * The crawler a user agent names, or '' for browsers, scripts and search engines.
		 *
		 * @param string $ua User agent.
		 * @return string
		 */
		public static function crawler( $ua ) {
			if ( $ua === '' || preg_match( self::SEARCH, $ua ) ) {
				return '';
			}
			if ( preg_match( self::META, $ua ) ) {
				return 'Meta';
			}
			if ( ! preg_match( self::NAMED, $ua, $m ) || preg_match( self::NOT_A_CRAWLER, $m[1] ) ) {
				return '';
			}
			return substr( $m[1], 0, 60 );
		}

		/** This server calling itself (checks, screenshots, cron through the front door). */
		private static function is_own_address( $ip ) {
			if ( $ip === '' || $ip === '127.0.0.1' || $ip === '::1' ) {
				return true;
			}
			return isset( $_SERVER['SERVER_ADDR'] ) && $ip === (string) $_SERVER['SERVER_ADDR'];
		}

		/** The stub runs before plugins load, so it checks this plugin is still active. */
		private static function plugin_active() {
			$me = basename( dirname( __DIR__ ) ) . '/mmi-rtsm.php';
			if ( in_array( $me, (array) get_option( 'active_plugins', [] ), true ) ) {
				return true;
			}
			return is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', [] ) )[ $me ] );
		}

		/* ── Counting ─────────────────────────────────────────────────── */

		/** Lock file with the live pace, this minute's counts and today's tally. */
		public static function state_file() {
			return WP_CONTENT_DIR . '/cache/mmi-rtsm/crawler-pace.json';
		}

		/**
		 * Counts this request against the crawler's minute.
		 *
		 * @param string $key Crawler name, lower case.
		 * @return array{0:int, 1:int} The new count and the live pace; [0, 0] when pacing is
		 *                             off or the file can't be used, so a broken cache folder never blocks anyone.
		 */
		private static function count( $key ) {
			return self::with_state( static function ( array &$state ) use ( $key ) {
				$pace = (int) ( $state['pace'] ?? 0 );
				if ( $pace <= 0 ) {
					return [ 0, 0 ];
				}
				$minute = (int) floor( time() / 60 );
				$day    = gmdate( 'Y-m-d' );
				if ( (int) ( $state['minute'] ?? 0 ) !== $minute ) {
					$state['minute'] = $minute;
					$state['counts'] = [];
				}
				if ( ( $state['day'] ?? '' ) !== $day ) {
					$state['day']    = $day;
					$state['slowed'] = [];
				}
				$n = (int) ( $state['counts'][ $key ] ?? 0 ) + 1;
				$state['counts'][ $key ] = $n;
				if ( $n > $pace ) {
					$s = isset( $state['slowed'][ $key ] ) && is_array( $state['slowed'][ $key ] ) ? $state['slowed'][ $key ] : [ 'refused' => 0, 'minutes' => 0, 'last' => 0 ];
					if ( $n === $pace + 1 ) {
						$s['minutes']++;
					}
					$s['refused']++;
					$s['last'] = time();
					$state['slowed'][ $key ] = $s;
				}
				return [ $n, $pace ];
			}, [ 0, 0 ] );
		}

		/**
		 * Runs $fn on the state under an exclusive lock and writes it back when $fn changed it.
		 *
		 * @param callable $fn       function ( array &$state ): mixed.
		 * @param mixed    $fallback Returned when the file can't be opened or locked.
		 * @return mixed
		 */
		private static function with_state( callable $fn, $fallback ) {
			$file = self::state_file();
			$dir  = dirname( $file );
			if ( ! is_dir( $dir ) ) {
				if ( ! @mkdir( $dir, 0755, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- runs before WP_Filesystem exists; fail open
					return $fallback;
				}
				@file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@file_put_contents( $dir . '/.htaccess', "Require all denied\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			$fh = @fopen( $file, 'c+' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $fh ) {
				return $fallback;
			}
			$out = $fallback;
			if ( flock( $fh, LOCK_EX ) ) {
				$state  = json_decode( (string) stream_get_contents( $fh ), true );
				$state  = is_array( $state ) ? $state : [];
				$before = $state;
				$out    = $fn( $state );
				if ( $state !== $before ) {
					ftruncate( $fh, 0 );
					rewind( $fh );
					fwrite( $fh, (string) wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					fflush( $fh );
				}
				flock( $fh, LOCK_UN );
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $out;
		}

		/**
		 * Crawlers slowed down today (UTC): name (lower case) => refused, minutes, last.
		 *
		 * @return array<string, array{refused:int, minutes:int, last:int}>
		 */
		public static function slowed_today() {
			$state = self::read_state();
			if ( ( $state['day'] ?? '' ) !== gmdate( 'Y-m-d' ) || ! is_array( $state['slowed'] ?? null ) ) {
				return [];
			}
			$out = $state['slowed'];
			uasort( $out, static function ( $a, $b ) {
				return (int) $b['refused'] <=> (int) $a['refused'];
			} );
			return $out;
		}

		/* ── Settings and the mu-plugins stub ─────────────────────────── */

		/** The saved pace (pages a minute per crawler; 0 = off). Needs the plugin loaded. */
		public static function pace() {
			$v = RTSM_Settings_Manager::get_instance()->get( self::SETTING, self::DEFAULT_PACE );
			return max( 0, min( self::MAX_PACE, (int) $v ) );
		}

		/** Saves the pace and makes it live. */
		public static function save( $pace ) {
			RTSM_Settings_Manager::get_instance()->set( self::SETTING, max( 0, min( self::MAX_PACE, (int) $pace ) ) );
			self::sync( true );
		}

		/** The pace the gate applies now (0 = off). */
		public static function live_pace() {
			return (int) ( self::read_state()['pace'] ?? 0 );
		}

		/** The state file, read without the lock (admin display only). */
		private static function read_state() {
			$raw   = @file_get_contents( self::state_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local lock file
			$state = is_string( $raw ) ? json_decode( $raw, true ) : null;
			return is_array( $state ) ? $state : [];
		}

		/**
		 * Puts the saved pace in the gate's file while the license gate is open, 0 while it is closed.
		 * Writes only on a change. Called from admin requests and cron, never on visitors' pages.
		 *
		 * @param bool $gate_open License or trial is active.
		 */
		public static function sync( $gate_open ) {
			$want = $gate_open ? self::pace() : 0;
			if ( self::live_pace() === $want ) {
				return;
			}
			self::with_state( static function ( array &$state ) use ( $want ) {
				$state['pace'] = $want;
			}, null );
		}

		/** Path of the stub in mu-plugins. */
		public static function stub_path() {
			return ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/' . self::STUB;
		}

		/** Whether the gate runs before plugins load (the stub is in place). */
		public static function stub_installed() {
			return is_file( self::stub_path() );
		}

		/** Writes the stub when it is missing. Called on admin requests and on activation. */
		public static function install_stub() {
			$path = self::stub_path();
			if ( is_file( $path ) ) {
				return true;
			}
			$dir = dirname( $path );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return false;
			}
			if ( ! is_writable( $dir ) ) {
				return false;
			}
			$folder = basename( dirname( __DIR__ ) );
			if ( ! preg_match( '/^[\w.-]+$/', $folder ) ) {
				return false; // the name goes into PHP code; the plugin file runs the gate instead
			}
			$code  = "<?php\n"
				. "/**\n"
				. " * MMI Real-Time Server Monitor: crawler pace. Runs the pace check before plugins load, so a\n"
				. " * crawler past its pace is answered before the site is built. Put here by mmi-rtsm and\n"
				. " * removed when that plugin is deactivated; does nothing while it is inactive.\n"
				. " */\n"
				. "if ( defined( 'ABSPATH' ) && is_file( WP_PLUGIN_DIR . '/" . $folder . "/includes/crawler-pace.php' ) ) {\n"
				. "\trequire_once WP_PLUGIN_DIR . '/" . $folder . "/includes/crawler-pace.php';\n"
				. "\tRTSM_Crawler_Pace::run( true );\n"
				. "}\n";
			return @file_put_contents( $path, $code ) !== false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- one small file in mu-plugins
		}

		/** Removes the stub (deactivation, uninstall). Only our own file. */
		public static function remove_stub() {
			$path = self::stub_path();
			if ( is_file( $path ) && strpos( (string) file_get_contents( $path ), 'RTSM_Crawler_Pace::run' ) !== false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				wp_delete_file( $path );
			}
		}
	}
}
