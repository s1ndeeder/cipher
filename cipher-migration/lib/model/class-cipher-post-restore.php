<?php
/**
 * Cipher Post-Restore — steps that run after `wp ncres restore` (WP-CLI only).
 *
 *   1. reset_htaccess() — back up current .htaccess, write the WordPress default block,
 *                         drop cached rewrite_rules so WP rebuilds them (fixes 404 on inner pages).
 *   2. check_site()     — request home / one inner page / wp-login.php through THIS server's IP
 *                         (same idea as `curl --resolve`), so it works before DNS is switched.
 *   3. self_delete()    — remove the plugin from the site (asked interactively, or via flags).
 *
 * Flags (see `wp help ncres restore`):
 *   --keep-htaccess  --skip-check  --check-ip=<ip>  --keep-plugin  --delete-plugin
 */

class Cipher_Post_Restore {

	/**
	 * Entry point called at the end of Ai1wm_WP_CLI_Command::restore().
	 *
	 * @param array $assoc_args WP-CLI associative args of the restore command
	 */
	public static function run( $assoc_args ) {
		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%Y== Cipher post-restore ==%n' ) );

		// 1. .htaccess
		if ( isset( $assoc_args['keep-htaccess'] ) ) {
			self::line( 'skip', '.htaccess left as is (--keep-htaccess)' );
		} else {
			$r = self::reset_htaccess();
			self::line( $r['status'], $r['message'] );
			Cipher_Restore_Logger::log( 'post.htaccess', $r );
		}

		// 2. HTTP check through this server
		if ( isset( $assoc_args['skip-check'] ) ) {
			self::line( 'skip', 'Site check skipped (--skip-check)' );
		} else {
			$ip = isset( $assoc_args['check-ip'] ) ? trim( $assoc_args['check-ip'] ) : '';
			self::check_site( $ip );
		}

		// 3. Remove the plugin from the site
		self::maybe_self_delete( $assoc_args );
	}

	/* ------------------------------------------------------------------ */
	/* 1. .htaccess                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Replace .htaccess with the WordPress default rewrite block (backup is kept next to it).
	 *
	 * @return array status: ok|skip|fail, message, backup
	 */
	public static function reset_htaccess() {
		global $wp_rewrite;

		// DB was replaced by the restore — drop values cached in this PHP process
		wp_cache_flush();

		// rewrite_rules in the restored DB were built on the source (its plugins / CPTs / paths).
		// Delete instead of flushing here: this CLI process still has the PRE-restore plugins and
		// theme loaded, so a flush now would miss CPT rules. WP rebuilds the option on the next
		// front-end request (WP_Rewrite::wp_rewrite_rules() -> refresh_rewrite_rules()).
		delete_option( 'rewrite_rules' );

		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$site_path = (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH );
		if ( $home_path !== $site_path ) {
			return array(
				'status'  => 'warn',
				'message' => sprintf( '.htaccess not touched: WordPress lives in its own directory (home %s, siteurl %s)', $home_path, $site_path ),
				'backup'  => null,
			);
		}

		// Re-read permalink_structure from the restored DB
		$wp_rewrite->init();
		$rules = $wp_rewrite->mod_rewrite_rules(); // '' when plain permalinks are used

		$file   = ABSPATH . '.htaccess';
		$backup = null;
		$custom = 0;

		if ( file_exists( $file ) ) {
			// Name starts with ".ht" — Apache denies web access to it by default
			$backup = ABSPATH . '.htaccess.cipher-' . date( 'Ymd-His' ) . '.bak';
			if ( ! @copy( $file, $backup ) ) {
				return array(
					'status'  => 'fail',
					'message' => '.htaccess not touched: could not create backup copy in ' . ABSPATH,
					'backup'  => null,
				);
			}
			$custom = self::count_custom_lines( (string) @file_get_contents( $file ) );
		}

		// Start from an empty file, then let WordPress write its own block (same as "Save permalinks")
		if ( false === @file_put_contents( $file, '' ) ) {
			return array(
				'status'  => 'fail',
				'message' => '.htaccess is not writable: ' . $file,
				'backup'  => $backup,
			);
		}

		require_once ABSPATH . 'wp-admin/includes/misc.php';

		if ( ! insert_with_markers( $file, 'WordPress', explode( "\n", $rules ) ) ) {
			if ( $backup ) {
				@copy( $backup, $file ); // put the old one back
			}
			return array(
				'status'  => 'fail',
				'message' => 'Could not write WordPress block to .htaccess (old file restored)',
				'backup'  => $backup,
			);
		}

		$message = '.htaccess reset to WordPress default';
		if ( '' === $rules ) {
			$message .= ' (plain permalinks — empty block)';
		}
		if ( $backup ) {
			$message .= sprintf( '; old one: %s', basename( $backup ) );
			if ( $custom > 0 ) {
				$message .= sprintf( ' (%d custom line(s) outside WP block are only in the backup)', $custom );
			}
		}

		return array(
			'status'  => 'ok',
			'message' => $message,
			'backup'  => $backup,
		);
	}

	/**
	 * Count non-empty, non-comment lines outside the "# BEGIN/END WordPress" markers.
	 */
	private static function count_custom_lines( $content ) {
		$count = 0;
		$in_wp = false;
		foreach ( preg_split( '/\r\n|\r|\n/', $content ) as $line ) {
			$line = trim( $line );
			if ( '# BEGIN WordPress' === $line ) {
				$in_wp = true;
				continue;
			}
			if ( '# END WordPress' === $line ) {
				$in_wp = false;
				continue;
			}
			if ( ! $in_wp && '' !== $line && '#' !== $line[0] ) {
				$count++;
			}
		}
		return $count;
	}

	/* ------------------------------------------------------------------ */
	/* 2. HTTP check through this server                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Request the site via this server's IP (CURLOPT_RESOLVE) and print the result.
	 *
	 * @param string $ip Forced IP (--check-ip). Empty = auto (hostname IP, then 127.0.0.1)
	 */
	public static function check_site( $ip = '' ) {
		if ( ! function_exists( 'curl_init' ) ) {
			self::line( 'warn', 'Site check skipped: php-curl is not available' );
			return;
		}

		$home  = home_url( '/' );
		$host  = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$alt   = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
		$hosts = array( $host, $alt );

		// Candidate IPs of this server
		$cands = array();
		if ( '' !== $ip ) {
			$cands[] = $ip;
		} else {
			$self = gethostbyname( gethostname() );
			if ( filter_var( $self, FILTER_VALIDATE_IP ) && 0 !== strpos( $self, '127.' ) ) {
				$cands[] = $self;
			}
			$cands[] = '127.0.0.1';
		}

		// Pick the first IP where home answers like WordPress; else the first that answers at all
		$chosen = null;
		$first  = null;
		foreach ( $cands as $cand ) {
			$r = self::request( $home, $cand, $hosts );
			if ( $r['code'] > 0 && null === $first ) {
				$first = array( $cand, $r );
			}
			if ( $r['code'] > 0 && $r['wp'] ) {
				$chosen = array( $cand, $r );
				break;
			}
		}
		if ( null === $chosen ) {
			$chosen = $first;
		}

		if ( null === $chosen ) {
			self::line( 'fail', sprintf( 'Site check: no HTTP response from %s for %s', implode( ', ', $cands ), $host ) );
			self::hint( 'Pass the server IP explicitly: --check-ip=<IP>' );
			Cipher_Restore_Logger::log( 'post.check', array( 'result' => 'no_response', 'ips' => $cands ) );
			return;
		}

		list( $ip, $home_r ) = $chosen;
		WP_CLI::log( sprintf( '  Checking %s via %s', $host, $ip ) );

		$results = array( 'home' => $home_r );

		// Inner page — the one that 404s when rewrite/.htaccess is broken
		$inner_url = self::inner_url();
		if ( $inner_url ) {
			$results['inner'] = self::request( $inner_url, $ip, $hosts );
		}

		$results['login'] = self::request( site_url( 'wp-login.php' ), $ip, $hosts );

		foreach ( $results as $key => $r ) {
			self::print_result( $key, $r );
		}

		// SSL on this server (only matters for https sites)
		if ( 'https' === wp_parse_url( $home, PHP_URL_SCHEME ) ) {
			$ssl = self::request( $home, $ip, $hosts, true, 0 );
			if ( in_array( $ssl['errno'], array( 35, 51, 58, 60 ), true ) ) {
				self::line( 'warn', 'SSL certificate on this server is not valid for ' . $host . ' yet (' . $ssl['error'] . ')' );
			} elseif ( 0 === $ssl['errno'] ) {
				self::line( 'ok', 'SSL certificate valid for ' . $host );
			}
		}

		// DNS vs this server
		$dns = gethostbyname( $host );
		if ( $dns === $host ) {
			$dns = '';
		}
		if ( '' !== $dns && $dns === $ip ) {
			self::line( 'ok', sprintf( 'DNS: %s -> %s (this server)', $host, $dns ) );
		} else {
			self::line( 'info', sprintf( 'DNS: %s -> %s (not this server yet)', $host, $dns ? $dns : 'unresolved' ) );
			if ( 0 !== strpos( $ip, '127.' ) ) {
				self::hint( sprintf( 'hosts file: %s %s %s', $ip, $host, $alt ) );
				$scheme = ( 'https' === wp_parse_url( $home, PHP_URL_SCHEME ) ) ? 'https' : 'http';
				self::hint( sprintf( 'curl -skI --resolve %s:%d:%s %s://%s/', $host, 'https' === $scheme ? 443 : 80, $ip, $scheme, $host ) );
			} else {
				self::hint( 'Checked via loopback; for a hosts-file line pass --check-ip=<public IP of this server>' );
			}
		}

		$log = array( 'ip' => $ip, 'dns' => $dns );
		foreach ( $results as $key => $r ) {
			unset( $r['body'] );
			$log[ $key ] = $r;
		}
		Cipher_Restore_Logger::log( 'post.check', $log );
	}

	/**
	 * Latest published post permalink; falls back to a published page that is not the front page.
	 */
	private static function inner_url() {
		$front = (int) get_option( 'page_on_front' );
		foreach ( array( 'post', 'page' ) as $type ) {
			$posts = get_posts( array(
				'post_type'        => $type,
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'exclude'          => $front ? array( $front ) : array(),
				'suppress_filters' => true,
			) );
			if ( ! empty( $posts ) ) {
				return get_permalink( $posts[0] );
			}
		}
		return null;
	}

	/**
	 * GET $url with host pinned to $ip; follows redirects only while they stay on $hosts.
	 *
	 * @return array code, url (final), redirect (off-host target), time, errno, error, wp, body
	 */
	private static function request( $url, $ip, $hosts, $verify_ssl = false, $max_redirects = 5 ) {
		$addr    = ( false !== strpos( $ip, ':' ) ) ? '[' . $ip . ']' : $ip; // IPv6 needs brackets
		$resolve = array();
		foreach ( $hosts as $h ) {
			$resolve[] = $h . ':80:' . $addr;
			$resolve[] = $h . ':443:' . $addr;
		}

		$total = 0.0;
		for ( $i = 0; $i <= $max_redirects; $i++ ) {
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array(
				CURLOPT_RESOLVE        => $resolve,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT        => 25,
				CURLOPT_SSL_VERIFYPEER => $verify_ssl,
				CURLOPT_SSL_VERIFYHOST => $verify_ssl ? 2 : 0,
				CURLOPT_USERAGENT      => 'Cipher-PostRestore-Check',
			) );
			$body   = curl_exec( $ch );
			$code   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$loc    = (string) curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
			$total += (float) curl_getinfo( $ch, CURLINFO_TOTAL_TIME );
			$errno  = curl_errno( $ch );
			$error  = $errno ? curl_error( $ch ) : '';
			unset( $ch );

			$result = array(
				'code'     => $code,
				'url'      => $url,
				'redirect' => '',
				'time'     => round( $total, 2 ),
				'errno'    => $errno,
				'error'    => $error,
				'wp'       => is_string( $body ) && ( false !== strpos( $body, '/wp-content/' ) || false !== strpos( $body, '/wp-includes/' ) ),
				'body'     => is_string( $body ) ? substr( $body, 0, 2000 ) : '',
			);

			if ( $code >= 300 && $code < 400 && '' !== $loc ) {
				$loc_host = strtolower( (string) wp_parse_url( $loc, PHP_URL_HOST ) );
				if ( in_array( $loc_host, $hosts, true ) && $loc !== $url && $i < $max_redirects ) {
					$url = $loc;
					continue;
				}
				$result['redirect'] = $loc;
			}

			return $result;
		}

		return $result;
	}

	private static function print_result( $key, $r ) {
		$labels = array( 'home' => 'Home', 'inner' => 'Inner page', 'login' => 'wp-login.php' );
		$label  = $labels[ $key ];
		$where  = sprintf( '%s  %s (%ss)', $r['code'] ? $r['code'] : '---', $r['url'], $r['time'] );

		if ( 0 === $r['code'] ) {
			self::line( 'fail', sprintf( '%s: no response — %s', $label, $r['error'] ) );
			return;
		}

		if ( '' !== $r['redirect'] ) {
			self::line( 'warn', sprintf( '%s: %s -> redirects to another host: %s', $label, $where, $r['redirect'] ) );
			return;
		}

		if ( $r['code'] >= 500 ) {
			self::line( 'fail', sprintf( '%s: %s', $label, $where ) );
			$fatal = self::last_fatal();
			self::hint( $fatal ? $fatal : 'No fatal in debug.log / error_log. Enable WP_DEBUG_LOG and repeat.' );
			return;
		}

		if ( 404 === $r['code'] ) {
			self::line( 'fail', sprintf( '%s: %s', $label, $where ) );
			if ( 'inner' === $key ) {
				self::hint( 'Rewrite not applied: check .htaccess / AllowOverride, or nginx-only vhost without try_files' );
			}
			return;
		}

		if ( 200 === $r['code'] && 'home' === $key && ! $r['wp'] ) {
			self::line( 'warn', sprintf( '%s: %s — 200, but does not look like WordPress (default/parking page?)', $label, $where ) );
			return;
		}

		self::line( $r['code'] < 400 ? 'ok' : 'warn', sprintf( '%s: %s', $label, $where ) );
	}

	/**
	 * Last "PHP Fatal" line from wp-content/debug.log or the docroot error_log.
	 */
	private static function last_fatal() {
		foreach ( array( WP_CONTENT_DIR . '/debug.log', ABSPATH . 'error_log' ) as $log ) {
			if ( ! is_readable( $log ) ) {
				continue;
			}
			$size = filesize( $log );
			$fh   = @fopen( $log, 'r' );
			if ( ! $fh ) {
				continue;
			}
			fseek( $fh, max( 0, $size - 65536 ) ); // last 64 KB is enough
			$tail = (string) stream_get_contents( $fh );
			fclose( $fh );
			if ( preg_match_all( '/^.*PHP Fatal error.*$/m', $tail, $m ) ) {
				return basename( $log ) . ': ' . substr( trim( end( $m[0] ) ), 0, 300 );
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* 3. Self delete                                                      */
	/* ------------------------------------------------------------------ */

	private static function maybe_self_delete( $assoc_args ) {
		$hint = 'Remove later: wp ncres self-delete';

		if ( isset( $assoc_args['keep-plugin'] ) ) {
			self::line( 'info', 'Plugin kept (--keep-plugin). ' . $hint );
			return;
		}

		if ( ! isset( $assoc_args['delete-plugin'] ) ) {
			// Only ask when a human is at the terminal (not piped / cron / passthru without TTY)
			$tty = function_exists( 'stream_isatty' ) ? @stream_isatty( STDIN ) : ( function_exists( 'posix_isatty' ) && @posix_isatty( STDIN ) );
			if ( ! $tty ) {
				self::line( 'info', 'Plugin kept (no terminal to ask). ' . $hint );
				return;
			}
			WP_CLI::out( WP_CLI::colorize( '%YDelete Cipher Migration plugin from this site? [y/N]: %n' ) );
			$answer = strtolower( trim( (string) fgets( STDIN ) ) );
			if ( ! in_array( $answer, array( 'y', 'yes' ), true ) ) {
				self::line( 'info', 'Plugin kept. ' . $hint );
				return;
			}
		}

		$r = self::self_delete();
		self::line( $r['status'], $r['message'] );
	}

	/**
	 * Deactivate and delete this plugin's directory. Backups in wp-content/ai1wm-backups stay.
	 *
	 * @return array status, message
	 */
	public static function self_delete() {
		$dir = AI1WM_PATH;

		// Safety: only a directory directly inside the plugins dir
		if ( realpath( dirname( $dir ) ) !== realpath( WP_PLUGIN_DIR ) || realpath( $dir ) === realpath( WP_PLUGIN_DIR ) ) {
			return array( 'status' => 'fail', 'message' => 'Refusing to delete unexpected path: ' . $dir );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( AI1WM_PLUGIN_BASENAME, true );

		try {
			self::rrmdir( $dir );
		} catch ( Exception $e ) {
			return array( 'status' => 'fail', 'message' => 'Delete failed: ' . $e->getMessage() );
		}

		Cipher_Restore_Logger::log( 'post.self_delete', array( 'dir' => $dir, 'removed' => ! file_exists( $dir ) ) );

		if ( file_exists( $dir ) ) {
			return array( 'status' => 'fail', 'message' => 'Plugin deactivated, but some files were not removed: ' . $dir );
		}

		$msg = 'Plugin deactivated and deleted (' . basename( $dir ) . ')';
		if ( is_dir( AI1WM_BACKUPS_PATH ) ) {
			$msg .= '; backups kept in ' . AI1WM_BACKUPS_PATH;
		}
		return array( 'status' => 'ok', 'message' => $msg );
	}

	/**
	 * Recursive delete that never follows symlinks (a link is unlinked, its target is untouched).
	 */
	private static function rrmdir( $dir ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $item ) {
			if ( $item->isLink() || ! $item->isDir() ) {
				@unlink( $item->getPathname() );
			} else {
				@rmdir( $item->getPathname() );
			}
		}
		return @rmdir( $dir );
	}

	/* ------------------------------------------------------------------ */
	/* Output helpers                                                      */
	/* ------------------------------------------------------------------ */

	private static function line( $status, $message ) {
		$marks = array(
			'ok'   => '%G+%n',
			'warn' => '%Y!%n',
			'fail' => '%Rx%n',
			'skip' => '%K-%n',
			'info' => '%C*%n',
		);
		$mark = isset( $marks[ $status ] ) ? $marks[ $status ] : '*';
		WP_CLI::log( '  ' . WP_CLI::colorize( $mark ) . ' ' . $message );
	}

	private static function hint( $message ) {
		// '%%' = literal % for colorize (URLs may contain %2F etc.)
		WP_CLI::log( '      ' . WP_CLI::colorize( '%K' . str_replace( '%', '%%', $message ) . '%n' ) );
	}
}
