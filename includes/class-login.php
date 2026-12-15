<?php
/**
 * Login screen: a two-panel layout that doesn't look like WordPress.
 *
 * Left panel:  the site logo (linked home), a large headline in the kit's heading font,
 *              and an accent bar. Light tint of Primary; Secondary when the logo is light.
 * Right panel: solid Primary, underline fields, a round arrow button, "Site by EyeCandy".
 * Stacks on phones.
 *
 * Logo:   Customizer custom logo, else the Elementor kit's Site Logo, else the EyeCandy logo in assets/.
 * Colors: the active Elementor kit's global colors, with neutral fallbacks.
 * Fonts:  the kit's Primary typography for the headline and Text typography for the rest
 *         (Google Fonts and the Adobe Fonts kit set in Elementor are loaded; others fall back).
 *
 * Filters:
 *   ec_login_logo     array{url:string,width:int,height:int,light:bool}  light = logo made for a dark background
 *   ec_login_colors   array{primary:string,secondary:string,text:string,accent:string,background:string}
 *   ec_login_headline string, second arg = the login action (login, lostpassword, rp, register…)
 *   ec_login_credit   bool  return false to hide the "Site by EyeCandy" line
 */
namespace ECLogin;

defined( 'ABSPATH' ) || exit;

class Login {

	public static function init() {
		add_action( 'login_init', [ __CLASS__, 'login_init' ] );
		add_action( 'login_enqueue_scripts', [ __CLASS__, 'styles' ] );
		add_action( 'login_header', [ __CLASS__, 'intro_panel' ] );
		add_action( 'login_footer', [ __CLASS__, 'credit' ] );
		add_filter( 'login_headerurl', [ __CLASS__, 'logo_link' ] );
		add_filter( 'login_headertext', [ __CLASS__, 'logo_text' ] );
		add_filter( 'login_display_language_dropdown', '__return_false' );
	}

	/** Friendlier wording, on the login screen only. */
	public static function login_init() {
		add_filter( 'gettext', [ __CLASS__, 'wording' ], 10, 3 );
	}

	public static function wording( $translation, $text, $domain ) {
		if ( 'default' !== $domain ) {
			return $translation;
		}
		$map = [
			'Log In'                    => 'Sign in',
			'Username or Email Address' => 'Username or email',
			'Lost your password?'       => 'Forgot password?',
			'Remember Me'               => 'Remember me',
			'Log in'                    => 'Sign in',
		];
		return $map[ $text ] ?? $translation;
	}

	public static function logo_link() {
		return home_url( '/' );
	}

	public static function logo_text() {
		return get_bloginfo( 'name', 'display' );
	}

	/** @return array{url:string,width:int,height:int,light:bool} */
	public static function logo() {
		$id = (int) get_theme_mod( 'custom_logo' );
		if ( ! $id ) {
			$kit = self::kit_settings();
			$id  = (int) ( $kit['site_logo']['id'] ?? 0 );
		}
		$logo = null;
		if ( $id ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src && ! empty( $src[0] ) ) {
				$logo = [ 'url' => $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2], 'light' => self::is_light_image( $id ) ];
			}
		}
		if ( ! $logo ) {
			$logo = [ 'url' => ECLOGIN_URL . 'assets/eyecandy-logo.png', 'width' => 480, 'height' => 143, 'light' => false ];
		}
		return apply_filters( 'ec_login_logo', $logo );
	}

	/**
	 * True when a logo is mostly light (made for a dark header), so it needs a dark panel behind it.
	 * Averages the visible (non-transparent) pixels; cached per attachment and file change.
	 */
	private static function is_light_image( $id ) {
		$file = get_attached_file( $id );
		if ( ! $file || ! is_readable( $file ) ) {
			return false;
		}
		$key    = 'ec_login_tone_' . $id . '_' . filemtime( $file );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'light' === $cached;
		}
		$light = false;
		if ( preg_match( '/\.svg$/i', $file ) ) {
			// SVG: read fill colors; light if the visible fills are mostly white-ish.
			$svg = (string) file_get_contents( $file );
			preg_match_all( '/(?:fill|stop-color)\s*[:=]\s*["\']?\s*(#[0-9a-f]{3,6}|white)/i', $svg, $m );
			$n   = 0;
			$sum = 0;
			foreach ( $m[1] as $c ) {
				$hex = 'white' === strtolower( $c ) ? '#ffffff' : self::hex( $c );
				if ( $hex ) {
					$sum += self::luminance( $hex );
					$n++;
				}
			}
			$light = $n && ( $sum / $n ) > 0.6;
		} elseif ( function_exists( 'imagecreatefromstring' ) ) {
			$img = @imagecreatefromstring( (string) file_get_contents( $file ) );
			if ( $img ) {
				$w     = imagesx( $img );
				$h     = imagesy( $img );
				$step  = max( 1, (int) floor( min( $w, $h ) / 60 ) );
				$sum   = 0;
				$count = 0;
				for ( $x = 0; $x < $w; $x += $step ) {
					for ( $y = 0; $y < $h; $y += $step ) {
						$rgba = imagecolorsforindex( $img, imagecolorat( $img, $x, $y ) );
						if ( $rgba['alpha'] > 63 ) { // mostly transparent (GD alpha: 0 opaque, 127 clear)
							continue;
						}
						$sum += self::luminance( sprintf( '#%02x%02x%02x', $rgba['red'], $rgba['green'], $rgba['blue'] ) );
						$count++;
					}
				}
				unset( $img );
				$light = $count && ( $sum / $count ) > 0.6;
			}
		}
		set_transient( $key, $light ? 'light' : 'dark', MONTH_IN_SECONDS );
		return $light;
	}

	/** Active Elementor kit settings, or [] when Elementor isn't there. */
	private static function kit_settings() {
		$kit_id = (int) get_option( 'elementor_active_kit' );
		if ( ! $kit_id ) {
			return [];
		}
		$settings = get_post_meta( $kit_id, '_elementor_page_settings', true );
		return is_array( $settings ) ? $settings : [];
	}

	/** @return array{primary:string,secondary:string,text:string,accent:string,background:string} */
	public static function colors() {
		$colors = [
			'primary'    => '#2271b1',
			'secondary'  => '#135e96',
			'text'       => '#1d2327',
			'accent'     => '#72aee6',
			'background' => '',
		];
		$kit = self::kit_settings();
		foreach ( (array) ( $kit['system_colors'] ?? [] ) as $c ) {
			$key = $c['_id'] ?? '';
			$hex = self::hex( $c['color'] ?? '' );
			if ( $hex && isset( $colors[ $key ] ) ) {
				$colors[ $key ] = $hex;
			}
		}
		if ( '' === $colors['background'] ) {
			$colors['background'] = self::mix( $colors['primary'], '#ffffff', 0.94 ); // a whisper of Primary
		}
		return apply_filters( 'ec_login_colors', $colors );
	}

	/** Kit font families: [ heading, body ]; '' when not set. */
	private static function fonts() {
		$kit  = self::kit_settings();
		$find = function ( $id ) use ( $kit ) {
			foreach ( (array) ( $kit['system_typography'] ?? [] ) as $t ) {
				if ( ( $t['_id'] ?? '' ) === $id && ! empty( $t['typography_font_family'] ) ) {
					return (string) $t['typography_font_family'];
				}
			}
			return '';
		};
		return [ $find( 'primary' ), $find( 'text' ) ];
	}

	/** Load the kit fonts the way the front end would: Google Fonts and/or the Elementor Adobe Fonts kit. */
	private static function enqueue_fonts( array $families ) {
		$google = [];
		foreach ( array_unique( array_filter( $families ) ) as $family ) {
			$type = class_exists( '\Elementor\Fonts' ) ? \Elementor\Fonts::get_font_type( $family ) : '';
			if ( 'googlefonts' === $type ) {
				$google[] = 'family=' . str_replace( ' ', '+', $family ) . ':wght@400;500;700';
			}
		}
		if ( $google ) {
			wp_enqueue_style( 'ec-login-fonts', 'https://fonts.googleapis.com/css2?' . implode( '&', $google ) . '&display=swap', [], null ); // phpcs:ignore
		}
		$typekit = trim( (string) get_option( 'elementor_typekit-kit-id' ) );
		if ( $typekit && preg_match( '/^[a-z0-9]+$/i', $typekit ) ) {
			wp_enqueue_style( 'ec-login-typekit', 'https://use.typekit.net/' . $typekit . '.css', [], null ); // phpcs:ignore
		}
	}

	private static function font_stack( $family ) {
		$fallback = '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
		return $family ? '"' . str_replace( '"', '', $family ) . '",' . $fallback : $fallback;
	}

	/** Normalise to #rrggbb; '' if it isn't a plain hex color. */
	private static function hex( $color ) {
		$color = trim( (string) $color );
		if ( preg_match( '/^#([0-9a-f]{3})$/i', $color, $m ) ) {
			return strtolower( '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] );
		}
		if ( preg_match( '/^#([0-9a-f]{6})([0-9a-f]{2})?$/i', $color, $m ) ) {
			return '#' . strtolower( $m[1] ); // alpha dropped
		}
		return '';
	}

	/** $a mixed toward $b by $t (0 = all $a, 1 = all $b). */
	private static function mix( $a, $b, $t ) {
		$out = '#';
		for ( $i = 1; $i < 7; $i += 2 ) {
			$out .= sprintf( '%02x', (int) round( hexdec( substr( $a, $i, 2 ) ) * ( 1 - $t ) + hexdec( substr( $b, $i, 2 ) ) * $t ) );
		}
		return $out;
	}

	/** WCAG relative luminance of a #rrggbb color (0 = black, 1 = white). */
	private static function luminance( $hex ) {
		$hex = ltrim( $hex, '#' );
		$lin = function ( $v ) {
			$v = hexdec( $v ) / 255;
			return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
		};
		return 0.2126 * $lin( substr( $hex, 0, 2 ) ) + 0.7152 * $lin( substr( $hex, 2, 2 ) ) + 0.0722 * $lin( substr( $hex, 4, 2 ) );
	}

	private static function ratio( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/** Black or white, whichever reads better on $hex. */
	private static function contrast( $hex ) {
		return self::ratio( $hex, '#ffffff' ) >= self::ratio( $hex, '#000000' ) ? '#ffffff' : '#000000';
	}

	/** First candidate that reaches $min contrast on $bg, else black/white. */
	private static function readable( $bg, array $candidates, $min = 4.5 ) {
		foreach ( $candidates as $c ) {
			if ( $c && self::ratio( $bg, $c ) >= $min ) {
				return $c;
			}
		}
		return self::contrast( $bg );
	}

	private static function action() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login'; // phpcs:ignore
		return $action ?: 'login';
	}

	/** Shared palette for the CSS and the panel markup. */
	private static function palette() {
		$c     = self::colors();
		$logo  = self::logo();
		$intro = ! empty( $logo['light'] ) ? $c['secondary'] : $c['background'];
		if ( ! empty( $logo['light'] ) && self::luminance( $intro ) > 0.4 ) {
			$intro = $c['text']; // Secondary isn't dark enough for a light logo
		}
		$panel = $c['primary'];
		$on    = self::contrast( $panel );
		return [
			'c'          => $c,
			'logo'       => $logo,
			'intro_bg'   => $intro,
			'headline'   => self::readable( $intro, [ $c['secondary'], $c['text'], $c['primary'] ] ),
			'intro_text' => self::readable( $intro, [ $c['text'] ] ),
			'panel_bg'   => $panel,
			'on_panel'   => $on,
			'focus'      => self::readable( $panel, [ $c['accent'] ], 3 ),
			'error_edge' => self::ratio( '#ffffff', $c['accent'] ) >= 3 ? $c['accent'] : $c['secondary'],
		];
	}

	public static function styles() {
		$p = self::palette();
		[ $heading_font, $body_font ] = self::fonts();
		self::enqueue_fonts( [ $heading_font, $body_font ] );

		$arrow = 'data:image/svg+xml,' . rawurlencode( '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="' . $p['panel_bg'] . '" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>' );

		$vars = sprintf(
			':root{--ecl-intro:%1$s;--ecl-headline:%2$s;--ecl-intro-text:%3$s;--ecl-panel:%4$s;--ecl-on:%5$s;--ecl-accent:%6$s;--ecl-focus:%7$s;--ecl-edge:%8$s;--ecl-text:%9$s;--ecl-heading-font:%10$s;--ecl-body-font:%11$s;--ecl-arrow:url("%12$s");}',
			$p['intro_bg'],
			$p['headline'],
			$p['intro_text'],
			$p['panel_bg'],
			$p['on_panel'],
			$p['c']['accent'],
			$p['focus'],
			$p['error_edge'],
			$p['c']['text'],
			self::font_stack( $heading_font ),
			self::font_stack( $body_font ),
			$arrow
		);

		$css = <<<'CSS'
body.login{background:var(--ecl-panel);color:var(--ecl-on);font-family:var(--ecl-body-font);min-height:100vh;padding:0 0 0 50%;display:flex;flex-direction:column;justify-content:center;box-sizing:border-box;}
.ec-login-intro{position:fixed;inset:0 50% 0 0;background:var(--ecl-intro);color:var(--ecl-intro-text);display:flex;flex-direction:column;justify-content:center;padding:0 8%;box-sizing:border-box;}
.ec-login-intro__logo{display:inline-block;margin-bottom:48px;line-height:0;}
.ec-login-intro__logo img{max-width:min(260px,80%);max-height:72px;width:auto;height:auto;}
.ec-login-intro__headline{font-family:var(--ecl-heading-font);font-size:clamp(40px,5.2vw,76px);line-height:1.02;font-weight:700;letter-spacing:-.02em;color:var(--ecl-headline);margin:0;}
.ec-login-intro__bar{width:64px;height:6px;background:var(--ecl-accent);margin-top:28px;}
.login h1,.login #backtoblog,.login .language-switcher,body.login>.clear{display:none;}
#login{width:340px;max-width:calc(100% - 48px);padding:40px 0;margin:0 auto;}
.login form{background:transparent;border:0;box-shadow:none;padding:0;margin:0;overflow:visible;}
.login label,.login form .forgetmenot label{color:var(--ecl-on);font-size:13px;letter-spacing:.02em;}
.login form .input,.login input[type=text],.login input[type=password],.login input[type=email]{background:transparent;border:0;border-bottom:2px solid var(--ecl-on);border-radius:0;box-shadow:none;color:var(--ecl-on);font-family:var(--ecl-body-font);font-size:20px;padding:6px 0;margin:4px 0 28px;min-height:44px;}
.login form .input:focus,.login input[type=text]:focus,.login input[type=password]:focus,.login input[type=email]:focus{border-bottom-color:var(--ecl-focus);box-shadow:none;outline:0;}
.login input:-webkit-autofill{-webkit-box-shadow:0 0 0 1000px var(--ecl-panel) inset;-webkit-text-fill-color:var(--ecl-on);caret-color:var(--ecl-on);}
.login .wp-pwd{position:relative;}
.login .button.wp-hide-pw{color:var(--ecl-on);background:transparent;border:0;box-shadow:none;top:6px;}
.login .button.wp-hide-pw:focus{box-shadow:0 0 0 2px var(--ecl-focus);}
.login input[type=checkbox]{background:transparent;border:2px solid var(--ecl-on);border-radius:3px;box-shadow:none;}
.login input[type=checkbox]:checked{background:var(--ecl-on);}
.login input[type=checkbox]:checked::before{filter:invert(1);}
.login input[type=checkbox]:focus{box-shadow:0 0 0 2px var(--ecl-focus);}
.login .forgetmenot{float:none;display:inline-flex;align-items:center;margin:0;}
.login p.submit,.login .submit{float:right;margin:0;padding:0;}
.login .button-primary,.login #wp-submit{width:64px;height:64px;min-height:0;padding:0;border-radius:50%;border:0;background:var(--ecl-on) var(--ecl-arrow) center/26px no-repeat;color:transparent;font-size:0;text-shadow:none;box-shadow:none;cursor:pointer;transition:transform .15s ease;}
.login .button-primary:hover,.login #wp-submit:hover{background-color:var(--ecl-on);transform:translateX(4px);}
.login .button-primary:focus,.login #wp-submit:focus{box-shadow:0 0 0 3px var(--ecl-panel),0 0 0 5px var(--ecl-focus);outline:0;}
.login form::after{content:"";display:block;clear:both;}
.login #nav{margin:36px 0 0;padding:0;}
.login #nav a{color:var(--ecl-on);font-size:14px;text-decoration:underline;text-underline-offset:3px;}
.login #nav a:hover,.login #nav a:focus{color:var(--ecl-on);text-decoration-thickness:2px;}
.login .message,.login .notice,.login .success,.login #login_error{background:#fff;color:var(--ecl-text);border-left:4px solid var(--ecl-edge);border-radius:0;box-shadow:none;margin:0 0 28px;}
.login #login_error a,.login .message a{color:var(--ecl-text);}
.login .privacy-policy-page-link{text-align:left;margin:0 auto;width:340px;max-width:calc(100% - 48px);}
.login .privacy-policy-page-link a{color:var(--ecl-on);}
.ec-login-credit{width:340px;max-width:calc(100% - 48px);margin:8px auto 32px;font-size:12px;color:var(--ecl-on);}
.ec-login-credit a{color:inherit;text-decoration:underline;text-underline-offset:2px;}
.login #pass-strength-result{border-radius:0;}
@media (max-width:782px){
body.login{padding:0;display:block;}
.ec-login-intro{position:static;inset:auto;padding:40px 24px 36px;}
.ec-login-intro__logo{margin-bottom:28px;}
.ec-login-intro__logo img{max-height:52px;}
.ec-login-intro__headline{font-size:44px;}
.ec-login-intro__bar{margin-top:18px;}
#login{padding:36px 0 16px;}
}
CSS;

		wp_register_style( 'ec-login', false, [], ECLOGIN_VERSION );
		wp_enqueue_style( 'ec-login' );
		wp_add_inline_style( 'ec-login', $vars . preg_replace( '/\s*\n\s*/', '', $css ) );
	}

	public static function intro_panel() {
		$p        = self::palette();
		$action   = self::action();
		$headings = [
			'lostpassword' => 'Forgot your password?',
			'retrievepassword' => 'Forgot your password?',
			'rp'           => 'Choose a new password.',
			'resetpass'    => 'Choose a new password.',
			'register'     => 'Create your account.',
			'confirmaction' => 'Confirm your request.',
		];
		$headline = apply_filters( 'ec_login_headline', $headings[ $action ] ?? 'Hello again.', $action );
		printf(
			'<aside class="ec-login-intro"><a class="ec-login-intro__logo" href="%1$s"><img src="%2$s" alt="%3$s" width="%4$d" height="%5$d"></a><h2 class="ec-login-intro__headline">%6$s</h2><div class="ec-login-intro__bar" aria-hidden="true"></div></aside>',
			esc_url( home_url( '/' ) ),
			esc_url( $p['logo']['url'] ),
			esc_attr( get_bloginfo( 'name', 'display' ) ),
			(int) $p['logo']['width'],
			(int) $p['logo']['height'],
			esc_html( $headline )
		);
	}

	public static function credit() {
		if ( ! apply_filters( 'ec_login_credit', true ) ) {
			return;
		}
		echo '<p class="ec-login-credit">Site by <a href="https://eyecandycreative.net/" target="_blank" rel="noopener">EyeCandy</a></p>';
	}
}
