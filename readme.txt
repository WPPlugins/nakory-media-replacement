=== Nakory Media Replacement ===
Contributors: nakory
Tags: replace media, replace image, media library, rollback, svg
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Replaces a file of the media library with a new one: every link keeps working, and any replacement can be rolled back.

== Description ==

* "Replace file" in the media library (grid and list), on the edit screen of a file and in the media window of editors.
* Same type: the new file gets the name of the old one, so its address does not change. Old image sizes keep their addresses too.
* Another type (for example JPG to WebP): the address gets the new extension, links in the database are updated and the old address redirects (301).
* The ID of the file never changes.
* Comparison of the old and the new file, the list of places where the file is used, progress of the work.
* History of versions with a limit, rollback to any of them. A failed replacement puts the old file back by itself.
* Security check: name, real content, program code, scripts in PDF files, macros in office documents. Allowed types and roles are chosen in the settings.
* SVG only where the site already allows uploading SVG (for example with an SVG plugin); the plugin never allows it by itself. Every SVG is cleaned.
* A version mark (`?ver=`) on the pages of the site and clearing of caching plugins.
* Replacement log with filters, WP-CLI commands, ready for translation.

= Where links are updated =

Posts, custom fields, categories, comments, users and options: plain addresses, JSON (Gutenberg, Elementor), shortcodes (Divi, WPBakery), serialized data (ACF, widgets).

= Good to know =

* A direct link without the version mark can show the old copy until the cache of the visitor's browser expires. That time is set by the server.
* Redirects need a web server that passes requests for missing files to WordPress. Some nginx configurations answer with 404 for images themselves.
* Background images inside static CSS files of Divi do not get the version mark.
* Files that are stored only outside of the server (for example on Amazon S3) cannot be replaced.

= Privacy =

The plugin sends nothing to other servers. The replacement log on your site keeps which user replaced which file and when.

= Source code =

The scripts and styles in `assets/dist` are minified. Their sources are in `assets/src` of the plugin. To build them: `pnpm install && pnpm build` (Node 20 or newer).

SVG files are cleaned with the library [enshrined/svg-sanitize](https://github.com/darylldoyle/svg-sanitizer) (GPL-2.0-or-later), which is included in `lib/svg-sanitize`.

== Installation ==

1. Install the plugin at Plugins → Add New and activate it.
2. Check the allowed types and roles at Settings → Media Replacement.

== Frequently Asked Questions ==

= Where are the old versions? =

In a folder with a random name inside the uploads folder, under random names without their extensions. Direct access is closed for Apache and IIS. For nginx add: `location ~ /nkmr-[0-9a-f]+/ { deny all; }`

= Does the address of the file change? =

Not when the new file has the same type. When the type changes, only the extension does: links in the database are updated and the old address redirects to the new one.

= Who can replace files? =

Administrators and the roles chosen in the settings. A user also needs the right to edit the file itself, so authors can only replace their own files.

= What happens when I delete the plugin? =

Current files always stay. Old versions, the log, redirects and settings are deleted only when you switch this on in the settings.

= Can I replace SVG files? =

Yes, where the site already allows uploading SVG files, for example with an SVG plugin. WordPress itself does not allow SVG, and this plugin never allows it by itself. Every new SVG is cleaned: scripts, event handlers and links to other sites are removed.

Some SVG plugins allow SVG only for certain roles. With WP-CLI, add `--user=<login>` of such a user.

= Can I replace files from the command line? =

Yes, with WP-CLI:

* `wp nakory-media replace <id> <file> [--yes]`: replaces the file of attachment <id>.
* `wp nakory-media history <id> [--format=table|csv|json|ids]`: lists the saved versions.
* `wp nakory-media rollback <id> [--version-id=<version>] [--yes]`: brings back the newest version, or the one given.

Add `--user=<login>` to show that user in the replacement log.

== Screenshots ==

1. The new file next to the current one, before the replacement.
2. History of versions with rollback.
3. Replacement log.
4. Settings: file types, security, access and history.

== Changelog ==

= 1.0.2 =
* The settings are now at Settings → Media Replacement.
* SVG follows the site: it can be replaced only where the site already allows uploading SVG. The separate SVG switch is gone; SVG is in the list of image types.

= 1.0.1 =
* Fixed: after a replacement the media library could show the old image from the browser cache.
* Two replacements within one second get different version marks.

= 1.0.0 =
* First version.
