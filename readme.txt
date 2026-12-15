=== Folderino ===
Contributors: rinodeboer
Tags: media library, folders, media folders, organize, drag and drop
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Organise the Media Library into folders. Drag and drop, subfolders, and no file on disk is ever moved.

== Description ==

Folderino adds a folder sidebar to Media > Library, in grid and list view.

* Create, rename and delete folders, with subfolders
* Drag files onto a folder, drag folders to reorder or nest them
* A Folder dropdown inside every media modal (post editor, page builders)
* New uploads go into the folder you have open
* Works in the Bricks builder media modal
* Media usage: filter the library by used and unused files, and see where a file is used

Folders are virtual. A file is only linked to a folder, so no file in wp-content/uploads is ever moved, renamed or deleted, and every file URL stays the same. Folderino uses no custom database tables, only WordPress taxonomies. Switch it off and the Media Library is simply flat again.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/ and activate it.
2. Open Media > Library. The folder sidebar is on the left.

== Changelog ==

= 1.0.7 =
* Improved: the media usage check no longer depends on support for specific plugins or page builders. It reads every database table of the site, your theme files, files in uploads (like page builder CSS) and your pages as visitors see them.
* Fixed: background images, gallery images, profile photos and images set in builders or theme options could show up as unused.
* Files that look unused are now labelled "Probably unused". Folderino never deletes anything.
* A note appears when the site can't open its own pages, so you know the check may have missed something.

= 1.0.6 =
* New: the media usage check also looks in the files of your active theme and parent theme (CSS, PHP, JS, JSON and HTML).
* New: category and tag images count as used.
* "Used in" now also lists theme files and categories.

= 1.0.5 =
* New: Media usage block in the sidebar. See which files are used and which are not, with a quiet background check when you open the Media Library and a Rescan button.
* New: "Used in" on the file details shows the posts, pages and settings that use a file.

= 1.0.4 =
* Updates always install into the folderino folder.

= 1.0.3 =
* Folder panel scrollbar is hidden (it still scrolls).
* Darker text and icons on the active folder and buttons, for better contrast on every colour scheme.

= 1.0.2 =
* Cleaner, simpler folder sidebar that follows your admin colour scheme.
* Removed the Folderino admin page. Use Check for updates on the Plugins screen.

= 1.0.1 =
* Public GitHub updates require no site token or config changes.

= 1.0.0 =
* First release.