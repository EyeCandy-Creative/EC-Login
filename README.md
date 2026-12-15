# EC Login

A login screen for EyeCandy sites that doesn't look like WordPress. Replaces Ultimate Dashboard + PRO in the starter set. No settings screen; nothing stored except a cached "is this logo light?" check.

## Layout

- **Left panel:** the site logo (linked to the home page), a large headline in the kit's heading font ("Hello again.", or "Forgot your password?" and so on per screen) and a short Accent bar. Background is a light tint of the kit's Primary color; if the logo is light (made for a dark header), the panel uses the kit's Secondary color instead.
- **Right panel:** solid kit Primary. Underline fields, a round arrow button, "Forgot password?" and a small "Site by EyeCandy" credit. Text and the button flip to black or white for contrast.
- **Phones:** the panels stack, logo and headline on top.
- **WordPress chrome removed:** no WordPress logo, no language switcher, no "← Go to site" link. Wording: "Sign in", "Username or email", "Forgot password?", "Remember me".

## Where things come from

- **Logo:** Customizer custom logo, else the Elementor kit's Site Logo, else `assets/eyecandy-logo.png`. Light logos are detected from the image (PNG, JPG, WebP, or SVG fills) and cached.
- **Colors:** the active Elementor kit's global colors (Primary, Secondary, Text, Accent), with neutral fallbacks.
- **Fonts:** the kit's Primary typography for the headline, Text typography for everything else. Google Fonts and the Adobe Fonts kit set in Elementor are loaded on the login page; other fonts fall back to the system stack.
- **Updates:** GitHub releases through the shared EC updater (`EC_GITHUB_TOKEN` in wp-config, the "EyeCandy Plugins – Read" token). Repo `EyeCandy-Creative/EC-Login`; override with `ECLOGIN_UPDATE_REPO`.

## Filters

```php
add_filter( 'ec_login_logo', fn( $logo ) => [ 'url' => '…', 'width' => 400, 'height' => 120, 'light' => false ] );
add_filter( 'ec_login_colors', fn( $c ) => array_merge( $c, [ 'background' => '#ffffff' ] ) ); // left panel tint
add_filter( 'ec_login_headline', fn( $text, $action ) => 'login' === $action ? 'Welcome back.' : $text, 10, 2 );
add_filter( 'ec_login_credit', '__return_false' );
```

## Releasing

1. Bump `Version:` in the plugin header and `ECLOGIN_VERSION` (they must match the tag).
2. Tag `vX.Y.Z` and publish a GitHub release.
3. The Action attaches `ec-login.zip`; sites see the update.
