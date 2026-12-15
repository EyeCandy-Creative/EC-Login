<?php
/**
 * Updates from GitHub releases (public or private repo).
 *
 * A release named/tagged "v1.2.3" with a zip asset (top folder = plugin slug) shows up
 * as a normal "Update now" in WordPress. For a private repo, give the site a read-only
 * fine-grained token (Contents: Read) either way:
 *   define( 'EC_GITHUB_TOKEN', 'github_pat_…' );   // wp-config.php (preferred)
 *   or paste it under Design Sync › Updates (stored in the database, never shown again)
 *
 * Reusable for other Eye Candy plugins: new GitHub_Updater( __FILE__, 'Owner/Repo', 'plugin-slug', VERSION );
 */
namespace ECLogin;

defined( 'ABSPATH' ) || exit;

class GitHub_Updater {
	const TOKEN_OPTION = 'ec_github_token';

	private $file;
	private $basename;
	private $repo;
	private $slug;
	private $version;
	private $cache_key;

	public function __construct( $file, $repo, $slug, $version ) {
		$this->file      = $file;
		$this->basename  = plugin_basename( $file );
		$this->repo      = $repo;
		$this->slug      = $slug;
		$this->version   = $version;
		$this->cache_key = 'ec_gh_release_' . md5( $repo . $slug );

		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'inject_update' ] );
		add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );
		add_filter( 'http_request_args', [ $this, 'auth_download' ], 10, 2 );
		add_action( 'requests-requests.before_redirect', [ $this, 'strip_auth_on_redirect' ], 10, 2 );
		add_action( 'upgrader_process_complete', [ $this, 'flush' ], 10, 0 );
		add_filter( 'upgrader_source_selection', [ $this, 'select_plugin_folder' ], 10, 4 );
		add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );
		add_action( 'admin_init', [ $this, 'handle_check_now' ] );
	}

	public static function token() {
		if ( defined( 'EC_GITHUB_TOKEN' ) && EC_GITHUB_TOKEN ) {
			return trim( (string) EC_GITHUB_TOKEN );
		}
		return trim( (string) get_option( self::TOKEN_OPTION, '' ) );
	}

	private function api_headers() {
		$h     = [ 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'EC-Updater/' . $this->slug ];
		$token = self::token();
		if ( $token ) {
			$h['Authorization'] = 'Bearer ' . $token;
		}
		return $h;
	}

	/** Latest release (cached 6 hours; errors cached 30 minutes so a bad token can't hammer GitHub). */
	public function release( $force = false ) {
		$cached = $force ? false : get_site_transient( $this->cache_key );
		if ( false !== $cached ) {
			return $cached ?: null;
		}
		$res  = wp_remote_get( "https://api.github.com/repos/{$this->repo}/releases/latest", [ 'headers' => $this->api_headers(), 'timeout' => 10 ] );
		$code = wp_remote_retrieve_response_code( $res );
		$data = 200 === $code ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
		$rel  = null;
		if ( is_array( $data ) && ! empty( $data['tag_name'] ) ) {
			$rel = [
				'version'   => ltrim( $data['tag_name'], 'vV' ),
				// Default: the tag's source zip (served by api.github.com). The plugin folder is picked out of it on install.
				'package'   => "https://api.github.com/repos/{$this->repo}/zipball/" . rawurlencode( $data['tag_name'] ),
				'notes'     => (string) ( $data['body'] ?? '' ),
				'url'       => $data['html_url'],
				'published' => $data['published_at'],
			];
			// Prefer an attached build zip ("<slug>-x.y.z.zip") when the release has one.
			foreach ( $data['assets'] ?? [] as $asset ) {
				if ( preg_match( '/\.zip$/i', $asset['name'] ) && 0 === strpos( $asset['name'], $this->slug ) ) {
					$rel['package'] = $asset['url']; // needs Accept: application/octet-stream (+ token if private)
					break;
				}
			}
		}
		update_option( 'ec_gh_last_check_' . $this->slug, [ 'time' => time(), 'http' => $code ?: ( is_wp_error( $res ) ? $res->get_error_message() : 0 ), 'version' => $rel['version'] ?? null ], false );
		set_site_transient( $this->cache_key, $rel ?: 0, $rel ? 6 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS );
		return $rel;
	}

	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$rel  = $this->release();
		$item = (object) [
			'id'          => $this->repo,
			'slug'        => $this->slug,
			'plugin'      => $this->basename,
			'new_version' => $rel['version'] ?? $this->version,
			'url'         => $rel['url'] ?? "https://github.com/{$this->repo}",
			'package'     => $rel['package'] ?? '',
		];
		if ( $rel && version_compare( $rel['version'], $this->version, '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			unset( $transient->response[ $this->basename ] );
			$transient->no_update[ $this->basename ] = $item;
		}
		return $transient;
	}

	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== $this->slug ) {
			return $result;
		}
		$rel  = $this->release();
		$data = get_plugin_data( $this->file, false, false );
		return (object) [
			'name'          => $data['Name'],
			'slug'          => $this->slug,
			'version'       => $rel['version'] ?? $this->version,
			'author'        => $data['Author'],
			'homepage'      => $rel['url'] ?? "https://github.com/{$this->repo}",
			'requires'      => $data['RequiresWP'],
			'requires_php'  => $data['RequiresPHP'],
			'last_updated'  => $rel['published'] ?? '',
			'download_link' => $rel['package'] ?? '',
			'sections'      => [
				'description' => wpautop( esc_html( $data['Description'] ) ),
				'changelog'   => $rel ? '<pre style="white-space:pre-wrap">' . esc_html( $rel['notes'] ) . '</pre>' : 'No release found.',
			],
		];
	}

	private function is_our_download( $url ) {
		$url = (string) $url;
		return 0 === strpos( $url, "https://api.github.com/repos/{$this->repo}/releases/assets/" )
			|| 0 === strpos( $url, "https://api.github.com/repos/{$this->repo}/zipball/" )
			// A renamed repo answers at /repositories/<id>/… (GitHub redirects the old name there).
			|| (bool) preg_match( '#^https://api\.github\.com/repositories/\d+/(zipball|releases/assets)/#', $url );
	}

	/** The token may only ever be sent to GitHub's API host. */
	private static function is_github_api( $url ) {
		return 'api.github.com' === strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	}

	public function auth_download( $args, $url ) {
		if ( $this->is_our_download( $url ) ) {
			$args['headers'] = array_merge( (array) ( $args['headers'] ?? [] ), $this->api_headers() );
			if ( false !== strpos( $url, '/releases/assets/' ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}
		}
		return $args;
	}

	/**
	 * A source zip unpacks to "Owner-Repo-<sha>/" with the plugin in a subfolder.
	 * Hand WordPress just that subfolder, named after the plugin slug.
	 */
	public function select_plugin_folder( $source, $remote_source, $upgrader, $hook_extra = [] ) {
		global $wp_filesystem;
		if ( ( $hook_extra['plugin'] ?? '' ) !== $this->basename || is_wp_error( $source ) ) {
			return $source;
		}
		$source = trailingslashit( $source );
		if ( file_exists( $source . basename( $this->basename ) ) ) {
			// Already a plugin folder; make sure it is named like the installed one.
			$want = trailingslashit( $remote_source ) . $this->slug . '/';
			if ( untrailingslashit( $source ) !== untrailingslashit( $want ) && $wp_filesystem && $wp_filesystem->move( $source, $want, true ) ) {
				return $want;
			}
			return $source;
		}
		$inner = $source . $this->slug . '/';
		if ( is_dir( $inner ) && file_exists( $inner . basename( $this->basename ) ) ) {
			$want = trailingslashit( $remote_source ) . $this->slug . '/';
			if ( $wp_filesystem && $wp_filesystem->move( $inner, $want, true ) ) {
				return $want;
			}
			return new \WP_Error( 'ec_updater_move', 'Could not prepare the plugin folder from the GitHub release.' );
		}
		return new \WP_Error( 'ec_updater_layout', "The GitHub release does not contain a {$this->slug}/ folder." );
	}

	/** GitHub redirects downloads to signed storage URLs; never forward the token off api.github.com. */
	public function strip_auth_on_redirect( &$location, &$headers ) {
		// Redirects inside api.github.com (a renamed repo) keep the token; anywhere else (signed storage URLs) it is removed.
		if ( ! self::is_github_api( $location ) && isset( $headers['Authorization'] ) && self::token() && $headers['Authorization'] === 'Bearer ' . self::token() ) {
			unset( $headers['Authorization'] );
		}
	}

	public function flush() {
		delete_site_transient( $this->cache_key );
	}

	public function row_meta( $links, $file ) {
		if ( $file === $this->basename && current_user_can( 'update_plugins' ) ) {
			$links[] = $this->connection_badge();
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'plugins.php?ec_gh_check=' . $this->slug ), 'ec_gh_check' ) ) . '">Check for updates</a>';
		}
		return $links;
	}

	/**
	 * Whether this site's GitHub read key can reach the repo, from the last update check
	 * (release() caches its answer, so this adds no extra calls to GitHub).
	 *
	 * @return array{state:string,message:string} state: ok | none | bad | error
	 */
	public function connection() {
		if ( '' === self::token() ) {
			return [ 'state' => 'none', 'message' => 'Not connected: no update key' ];
		}
		$last = get_option( 'ec_gh_last_check_' . $this->slug, [] );
		if ( ! isset( $last['http'] ) ) {
			$this->release();
			$last = get_option( 'ec_gh_last_check_' . $this->slug, [] );
		}
		$http = $last['http'] ?? 0;
		if ( 200 === $http ) {
			return [ 'state' => 'ok', 'message' => 'Connected for updates' ];
		}
		if ( 401 === $http ) {
			return [ 'state' => 'bad', 'message' => 'Not connected: the key was rejected (expired or revoked)' ];
		}
		if ( 403 === $http || 404 === $http ) {
			return [ 'state' => 'bad', 'message' => "Not connected: the key can't see this plugin's repo" ];
		}
		return [ 'state' => 'error', 'message' => is_int( $http ) && $http ? "GitHub answered {$http}" : "Couldn't reach GitHub to check" ];
	}

	/** Check mark (or warning) for the Plugins screen and the Updates panel. */
	public function connection_badge() {
		$c     = $this->connection();
		$ok    = 'ok' === $c['state'];
		$color = $ok ? '#00a32a' : ( 'error' === $c['state'] ? '#996800' : '#d63638' );
		$icon  = $ok ? 'dashicons-yes-alt' : 'dashicons-warning';
		return sprintf(
			'<span class="ec-gh-connection is-%1$s" style="color:%2$s;"><span class="dashicons %3$s" style="font-size:16px;width:16px;height:16px;vertical-align:text-bottom;" aria-hidden="true"></span> %4$s</span>',
			esc_attr( $c['state'] ),
			esc_attr( $color ),
			esc_attr( $icon ),
			esc_html( $c['message'] )
		);
	}

	public function handle_check_now() {
		if ( ( $_GET['ec_gh_check'] ?? '' ) !== $this->slug || ! current_user_can( 'update_plugins' ) ) { // phpcs:ignore
			return;
		}
		check_admin_referer( 'ec_gh_check' );
		$this->release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php?plugin_status=all' ) );
		exit;
	}

	/** For the Design Sync screen. */
	public function status() {
		$last = get_option( 'ec_gh_last_check_' . $this->slug, [] );
		return [
			'repo'        => $this->repo,
			'installed'   => $this->version,
			'latest'      => $last['version'] ?? null,
			'lastCheck'   => isset( $last['time'] ) ? human_time_diff( $last['time'] ) . ' ago' : null,
			'http'        => $last['http'] ?? null,
			'tokenSource' => defined( 'EC_GITHUB_TOKEN' ) && EC_GITHUB_TOKEN ? 'wp-config.php' : ( get_option( self::TOKEN_OPTION ) ? 'saved in Design Sync' : null ),
		];
	}
}
