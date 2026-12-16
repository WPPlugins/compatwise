=== Compatwise – PHP Compatibility Checker & Update Readiness Scan ===
Contributors: digitalpritam
Tags: php compatibility, php 8, compatibility checker, site health, outdated plugins
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check if your plugins and themes will work on PHP 8.4, 8.5, 8.6 and the latest WordPress. Spot closed, abandoned and outdated plugins early.

== Description ==

Your host will move you to a newer PHP version sooner or later. PHP 8.2 stops getting security fixes on 31 December 2026, and every November a new PHP version arrives. Compatwise tells you, in plain words, which plugins and themes are ready and which are not, before the upgrade breaks your site.

Activate it, open **Compatwise** in the admin menu and click once. There is nothing to set up.

= One answer per plugin =

Every plugin and theme gets one of three verdicts for the PHP version you pick (8.4, 8.5 or 8.6):

* **Will break**: code that stops working on that PHP version, a plugin that was closed on WordPress.org, or one that needs a newer PHP than your server has.
* **Needs attention**: code that PHP has deprecated, code that already cannot run on your current PHP, a plugin with no update for more than two years, one not tested with the last three WordPress releases, or an update you have not installed.
* **Ready**: no known problems.

= What it checks =

* **PHP code scan.** 215 rules from the official php.net migration guides, covering PHP 7.0 to 8.6: removed and deprecated functions, constants, classes, ini settings and syntax such as implicitly nullable parameters (8.4), the backtick operator (8.5) and CSV calls without the escape argument (8.4).
* **Fewer false alarms.** Calls wrapped in `function_exists()` or `extension_loaded()` checks, and functions a plugin ships its own copy of, are shown as safely guarded instead of as problems. Anything else you know is fine can be marked "Not a problem".
* **Plugin health (optional, asks first).** Closed plugins, plugins with no update for two years, plugins not tested with the last three WordPress releases, plugins with a pending update, and plugins that need a newer PHP than you run. Closed and abandoned plugins get a "Find a maintained alternative" link.
* **Your server's PHP.** Whether your PHP release is behind the latest patch release, when its security support ends, and which version to move to next. A ready message for your host is one click away.
* **Share the result.** Copy a plain-text summary for a client, a developer or your host.
* **Live warnings (optional).** Some problems only show when code runs. Switch Live warnings on and Compatwise notes each PHP deprecation warning your site raises and which plugin caused it. It never changes what visitors see and switches itself off after seven days.
* **Site Health.** The result appears in Tools > Site Health, and each plugin's verdict appears under it on the Plugins screen.
* **CSV report and WP-CLI.** Download the full report, or run `wp compatwise check --php=8.5` on the command line.

= Built to finish =

Scans run in short batches, so large plugins never time out, and the site keeps working normally while Compatwise reads files. It reads your plugin files without running them. It works on any host: no `exec()`, no account and no paid plan.

== External services ==

Compatwise works without any outside service: the code scan runs on your own server. Only if you agree, on the first screen or in Compatwise > Settings, it asks one service, WordPress.org (api.wordpress.org), in two ways that WordPress itself already uses:

1. The Plugin Directory API, through `plugins_api()`, the same call as the Add Plugins screen.
2. The PHP version check, through `wp_check_php_version()`, the same call behind the "PHP update required" notice on the Dashboard. It sends your PHP version number only, and the answer is cached.

* **What is sent and when:** the folder name (slug) of each installed plugin, one request per plugin, and your PHP version number, when you open the Compatwise screen, run a check there or run it with WP-CLI. The Plugins screen and Site Health only show saved results and send nothing. Nothing is sent before you agree, and you can switch it off at any time, which also deletes what was fetched. Answers are cached for 12 hours. Nothing is sent in the background, and nothing about your site's content, users or visitors is sent.
* **Why:** to read each plugin's public status: whether it is closed, when it was last updated, which WordPress version it was tested with, and its latest version.
* **Service provider:** WordPress.org. Privacy policy: https://wordpress.org/about/privacy/

Plugins that are not listed on WordPress.org (premium or custom plugins) are shown as "Not on WordPress.org". Their code is still scanned on your own server.

== Installation ==

1. In your admin, go to Plugins > Add New, search for "Compatwise" and click Install, then Activate.
2. Open Compatwise in the admin menu and click "Check code and WordPress.org status" or "Code only".

== Frequently Asked Questions ==

= Does Compatwise change my plugins or my PHP version? =

No. It only reads files and, if you agree, asks WordPress.org about plugin status. It never edits code, updates plugins or changes your PHP version.

= Can a static scan miss problems? =

Yes. A scan of the code cannot see everything that happens when code runs, for example a plugin passing `null` to a PHP function that does not accept it. That is what the optional Live warnings setting is for. Always keep a backup and test on a staging copy before a PHP upgrade.

= Why is a call marked "Safely guarded"? =

The code first checks that the function exists, or the plugin ships its own copy of it. On a newer PHP version that code takes the safe path, so it does not count as a problem.

= Something is flagged that is not a problem. =

Click "Not a problem" next to it. It is hidden from the verdict for that plugin, and you can bring it back from Settings.

= Does it slow down my site? =

No. Scans run only when you start them, in the admin. The optional Live warnings setting only listens for deprecation warnings and writes to the database at most once an hour per notice.

= Does it work on multisite? =

On multisite, Compatwise lives in the Network Admin and is available to super admins.

= Which PHP versions are covered? =

Rules come from the php.net migration guides for PHP 7.0 up to 8.6. You can check against any version from 8.0 to 8.6.

== Screenshots ==

1. Results: one verdict per plugin and theme, grouped by what to do next, for PHP 8.4, 8.5 or 8.6.
2. The check runs live: every plugin and theme, the file being read and the time left.
3. Details: each finding with its file, line and how to fix it.
4. A ready message for your host when your server's PHP is behind.
5. Settings in plain words: default PHP version, WordPress.org status, Live warnings and your data.

== Changelog ==

= 1.1.0 =
* New: warns when the server's PHP is behind the latest patch release or near its end of security support, with a ready message to send your host.
* New: security support end date for each PHP version, and the recommended next version.
* New: Copy summary button, for a client, a developer or your host.
* New: "Before you switch" checklist: back up, test on staging, know the way back.
* New: results grouped by what to do next: Fix first, Keep an eye on, All good.
* New: code removed in a PHP version your site already runs is shown as "Already fails on PHP x" instead of counting as a break caused by the upgrade.
* New: lines the plugin authors marked with phpcs:ignore for PHPCompatibility are shown as "Marked safe by author" and do not count.
* Changed: "Tested only up to" now warns after 3 missed WordPress releases, the same rule as the WordPress.org directory.
* New: the first screen asks before anything is sent to WordPress.org; "Code only" works fully offline.
* Cleaner screens with less text, a simpler Settings page, and the first screen now loads with the page instead of after it.

= 1.0.1 =
* New check screen: every plugin and theme listed live with its result, the file being read, overall progress and time left.
* New results summary at the top of the overview.
* Fixed: a backtick inside a quoted SQL string was reported as a shell command.
* Fixed: WordPress functions such as mysql_to_rfc3339() were reported as the removed mysql extension.

= 1.0.0 =
* First release: PHP 8.4, 8.5 and 8.6 readiness scan with 215 rules, plugin health from WordPress.org, live notice recorder, Site Health test, Plugins screen verdicts, CSV export and WP-CLI.

== Upgrade Notice ==

= 1.1.0 =
Server PHP warnings, a message for your host, copy summary, grouped results and fewer false alarms.

= 1.0.1 =
Clearer check screen and two fewer false alarms (fixes WooCommerce being shown as Will break).

= 1.0.0 =
First release.
