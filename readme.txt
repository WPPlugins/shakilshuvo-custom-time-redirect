=== SK Custom Time Redirect – Random Link & Traffic Manager ===
Contributors: shakilshuvo
Tags: redirect, random redirect, visitors, shortcode, timer
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 4.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirect website visitors randomly to target URLs using custom visitor ratios, delay timers, embeddable scripts, and shortcodes.

== Description ==

SK Custom Time Redirect – Random Link & Traffic Manager allows site administrators to configure target destination URLs, custom visitor count ratios (1 out of N visitors), redirect delay timers, custom rule endpoints, embeddable script codes, and shortcodes.

== External Services ==

This plugin connects to an external API service hosted at **trickbd.online** (`https://trickbd.online/sr-master/api.php` and `https://trickbd.online/sr-master/decide.php`) to synchronize redirect rules, check service status, deliver admin messages, and calculate visitor redirect intervals.

* **What data is sent:** Normalized site domain name, WordPress version, plugin version, configured visitor ratio/delay rules, target URLs, and visitor IP addresses during redirect evaluation requests.
* **When data is sent:** Upon plugin activation, during administrator dashboard synchronization, and when front-end visitor redirect checks are triggered when target URLs are configured.
* **Service Provider:** Shuvo Shakil (`trickbd.online`)
* **Terms of Service:** [https://trickbd.online/terms/](https://trickbd.online/terms/)
* **Privacy Policy:** [https://trickbd.online/privacy-policy/](https://trickbd.online/privacy-policy/)

== Installation ==

1. Upload the `shakilshuvo-custom-time-redirect` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Open **SK Custom Time Redirect – Random Link & Traffic Manager** directly from the WordPress admin sidebar to configure target URLs, visitor count, delay timers, and copy redirect links or script embeds.

== Changelog ==

= 4.3.2 =
* Updated admin navigation to a top-level sidebar menu with full plugin title.
* Added line-by-line Copy Link and Copy Script buttons for default and custom redirect rules.
* Enabled automatic domain sync and direct admin message notifications with unread indicator.
* Improved remote decision engine handling, auto-expiry support, and integrity checks.

= 4.3.1 =
* Removed invalid filename characters and aligned Stable tag with plugin version.
* Added External Services documentation with Privacy Policy and Terms of Service links.
* Improved script registration, cache headers, and remote request timeouts.

= 4.3 =
* Initial release with custom visitor ratio, delay timer, rules, and shortcodes.

