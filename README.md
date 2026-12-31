# Restrict Media File Access

**Contributors:** wpcomspecialprojects  
**Tags:** media, files, access control, security, attachments, protection  
**Requires at least:** 6.5  
**Tested up to:** 6.5  
**Requires PHP:** 8.3  
**Stable tag:** 1.5.2  
**License:** GPLv3 or later  
**License URI:** <http://www.gnu.org/licenses/gpl-3.0.html>  

Secure your WordPress media files by restricting access to authenticated users only, with custom access control. Protect images, documents, and other uploads with granular access control.

**[Download the latest release](https://github.com/a8cteam51/restrict-media-file-access/releases/latest/download/restrict-media-file-access.zip)**

## Description

Restrict Media File Access is a powerful WordPress plugin that helps you protect your media files from unauthorized access. It provides a secure way to ensure your media files are only accessible to authenticated users, while maintaining the flexibility to control access on a per-file basis.

### Key Features

* **Selective File Protection**: Choose which media files to protect on a per-file basis
* **Secure File Storage**: Protected files are moved to a `.protected` folder inside uploads that the web server must not serve directly (see [Web server configuration](#web-server-configuration))
* **Automatic Image Handling**: Supports all image sizes and variations
* **Performance-Optimized**: Built with performance in mind, using WordPress filesystem abstraction
* **Developer Friendly**: Includes filters and actions for customization
* **REST API**: Programmatic access to manage file restrictions

### Requirements

* Pretty permalinks must be used
* The server needs to support dot folders, and must refuse direct requests for them (see [Web server configuration](#web-server-configuration))

### Technical Features

* Uses WordPress Filesystem API for secure file operations
* Supports all media file types
* Handles image sizes and thumbnails
* Maintains original file paths for easy restoration
* Implements proper cache control headers
* Secure hash-based file access
* REST API endpoints for programmatic control

### Use Cases

* Membership sites
* Client portals
* Private galleries
* Protected documents
* Premium content
* Educational materials

## Installation

### Manual Installation

1. Download the plugin ZIP file
2. Log in to your WordPress dashboard
3. Navigate to Plugins → Add New → Upload Plugin
4. Upload the ZIP file and click "Install Now"
5. Activate the plugin
6. Check **Tools → Site Health** for the "Restricted media files" result

### Web server configuration

Protected files live in `wp-content/uploads/.protected/`. Requests for that folder must never be answered with a file, otherwise anyone who knows a file's address can skip the access check. Site Health requests harmless test files and reports whether the folder is reachable. It tests the address WordPress uses for uploads, so if that is a CDN, add the rule to the site's own server as well.

* **Apache, and other servers that read `.htaccess`**: the plugin writes a `.htaccess` that refuses direct requests. It has no effect where `AllowOverride None` is set, or where another server, such as nginx, serves static files in front of Apache.
* **nginx**: `.htaccess` is ignored, so add this rule to the `server` block. It must come before any other regex `location`, such as one for image extensions, because nginx uses the first one that matches. If a `location ^~` block already handles uploads, put the rule inside that block instead, because nginx skips the other regex locations there:

```nginx
location ~ /\.protected/ {
	deny all;
}
```

* **Other servers**: add an equivalent rule for any path that contains `/.protected/`. On multisite, each site has its own folder under `uploads/sites/<id>/`.
* **Managed hosting**: some hosts already refuse requests for dot folders. Site Health shows whether yours does.

## Usage

### Protecting Files

1. Go to Media Library
2. Click on a file to edit
3. Check the "Is restricted file" checkbox
4. Save changes

The file will be moved to a protected location and only be accessible to authenticated users.

### Managing Protected Files

* Protected files are marked with a lock icon in the Media Library
* Original file paths are preserved in metadata for easy restoration
* All image sizes are automatically protected
* Files can be unprotected by unchecking the restriction

### Developer Features

#### Filters

* `restrict_media_file_access_protect_file`: Control whether a file should be protected
* `restrict_media_file_access_serve_contents`: Substitute the bytes served for a protected file on a per-request basis (e.g. watermarking). Return a string to serve it verbatim (range serving is disabled), or `null` to serve the file unchanged. Receives `( $contents, $attachment_id, $file_path, $mime_type )`.
* `restrict_media_file_access_serve_cache_control`: Adjust the `Cache-Control` header sent with successfully served files (default `private, no-store, max-age=0`). Only relax it when every credential is part of the URL itself and the served bytes are not personalized per request. Receives `( $cache_control, $attachment_id, $file_path )`.
* `restrict_media_file_access_serve_on_parse_request`: Whether to serve protected files on `parse_request` (default `true`). Return `false` to fall back to serving on `template_redirect`, e.g. when an access integration registers its `restrict_media_file_access_protect_file` filter later than `init`.
* `restrict_media_file_access_a8c_edge_cache`: Value of the `A8C-Edge-Cache` header sent with protected-file responses (default `no-cache`, which keeps these per-user responses out of the WordPress.com/WP Cloud edge cache so conditional requests reach the plugin). Return an empty string to suppress the header. Ignored by other hosts.
* `restrict_media_file_access_require_uploads_dir`: Whether a served file must resolve (via `realpath()`, so a symlinked uploads directory is fine) to a path inside the uploads directory (default `true`). Files that fail the check get the same 404 as a missing file. Return `false` only when protected files are deliberately kept elsewhere, e.g. a `.protected` directory symlinked outside uploads. Receives `( $require_uploads_dir, $file_path )`.

#### Integration entry points

`AttachmentsProtector` exposes two public methods for integrations that resolve the `protected-files/{segment}` URL themselves (for example a lightweight handler that runs before the rewrite rules and main query). Both send the response and exit, exactly like the built-in `parse_request` / `template_redirect` handlers:

* `serve_request( string $segment )`: runs the full pipeline — the `restrict_media_file_access_protect_file` access check, the placeholder for denied requests, and the file response (conditional requests, `HEAD`, `Range`, `restrict_media_file_access_serve_contents`) otherwise. Any filter the integration relies on must already be registered. Does nothing for an empty segment.
* `serve_placeholder( string $segment )`: sends the denied-access placeholder (`restrict_media_file_access_protected_headers` / `restrict_media_file_access_protected_image`) without re-running the access check, for callers that have already denied the request.

```php
$protector = new \A8C\SpecialProjects\RestrictMediaFileAccess\AttachmentsProtector();
$protector->serve_request( $segment ); // never returns for a non-empty $segment
```

### Security Features

* Files are stored in a hidden folder
* Uses WordPress Filesystem API
* Implements proper cache control
* Secure hash-based file access
* Direct requests for protected files are refused, given the [web server configuration](#web-server-configuration) above

## REST API

This plugin provides REST API endpoints for managing file restrictions programmatically. All endpoints require authentication and appropriate capabilities.

### Base URL

All endpoints are prefixed with `/wp-json/restrict-media-file-access/v1/`

### Authentication

All endpoints require WordPress authentication. You can authenticate using:

* WordPress REST API authentication
* Application passwords
* Nonces for logged-in users

### Permissions

* **Media endpoints**: Require `upload_files` capability and `edit_post` capability for the specific file ID

### Endpoints

#### 1. Restrict/Unrestrict a File

**Endpoint:** `POST /wp-json/restrict-media-file-access/v1/media/{file_id}/restrict`

**Parameters:**

* `file_id` (required): The ID of the attachment to restrict/unrestrict
* `restrict` (optional): Boolean to restrict (true) or unrestrict (false). Default: true
* `update_post` (optional): Boolean update all posts where the file is located. Default: true

**Permissions:** Requires `upload_files` capability and `edit_post` capability for the file ID

#### 2. Get File Status

**Endpoint:** `GET /wp-json/restrict-media-file-access/v1/media/{file_id}/status`

**Parameters:**

* `file_id` (required): The ID of the attachment

**Permissions:** Requires `upload_files` capability and `edit_post` capability for the file ID

### Security Notes

1. The media endpoints require `upload_files` capability and `edit_post` capability for the specific file ID
2. File IDs are validated to ensure they are valid attachments
3. File existence is verified before processing
4. All input is sanitized and validated
5. Error messages do not expose sensitive information

## Frequently Asked Questions

### What happens to protected files when the plugin is deactivated?

Protected files stay in the `.protected` folder and their `protected-files` links stop working. Upon reactivation, all protected files become accessible again. The folder and its `.htaccess` are kept, so keep any server rule you added for as long as the folder exists.

### Can I protect files selectively?

Yes, you can choose which files to protect on a per-file basis in the Media Library.

### Does it work with all file types?

Yes, the plugin works with all file types that WordPress allows uploading.

### How does it handle image sizes?

All image sizes (thumbnails, medium, large, etc.) are automatically protected when you protect the original image. The same goes for the other files WordPress keeps for an image: the full-size original of a scaled, rotated or converted image, and the versions from before an edit in the image editor.

### Can I use the REST API to manage file restrictions?

Yes, the plugin provides REST API endpoints for programmatically managing file restrictions. See the REST API section above for details.

## Contributing

We welcome contributions! Please feel free to submit a Pull Request.

## Changelog

### 1.5.2

* Restrict every file WordPress keeps for an attachment, including the originals of scaled, rotated and converted images and the versions from before an edit. They are moved back when the restriction is removed and deleted with the attachment.
* Replace links to the originals and pre-edit versions of an image in posts when it is restricted, and restore them when the restriction is removed. While restricted, these links show the current version of the image. The video WordPress makes from an animated GIF has no protected link, so it is not available while the GIF is restricted.
* Keep the names of new uploads different from every file of a restricted image, so two images can never share a file.
* Restrict an image completely when another restricted image already has its name. Older versions kept its file in the public folder and showed the other image instead. It now gets its own folder inside `.protected`. Images that are already affected have to be restricted again.
* Do not mark a file as restricted or unrestricted when it cannot be moved. The REST API returns an error in that case.
* Serve the requested size of scaled, rotated and edited images instead of the full-size file. When an edit left a size out because the new image is too small for it, the edited full-size image is shown.
* Keep the file name of an image that was edited while restricted when the restriction is removed, and keep track of its sizes and earlier versions.
* Fix links in posts on sites that add arguments to attachment links or keep WordPress in its own directory.
* Fix cases where deleting an image or removing its restriction deleted or moved the files of another image with the same name.
* Keep the links of an image working when its original is restored after an older version restricted the edited image. Links that such a restore already broke work again when the restriction is removed after updating.
* Delete the originals that older versions left in the public folder when an edited image is deleted.

### 1.5.1.1

* Refuse direct web requests for the `.protected` folder on Apache and other servers that read `.htaccess`. Existing sites get the rule on the first request after updating.
* Add a Site Health test that warns when restricted files can be downloaded directly.
* Document the web server configuration, including the rule nginx needs.
* Use a neutral identifier for restricted attachments in feeds.

### 1.5.1

* Stop the Media Library grid from overwriting the open Edit Media modal. The attachment render override reaches `.attachment-details` with a document-wide selector, so while the grid was still loading pages, every tile rendered behind the modal replaced the preview image with its own file and toggled the restricted-file styling on and off. Both writes are now skipped unless the attachment being rendered is the one the modal is showing.

### 1.5.0

* Add `AttachmentsProtector::serve_request()` and `AttachmentsProtector::serve_placeholder()` as public entry points so integrations can serve a protected-file request (or the denied placeholder) with the built-in behaviour.
* Refuse to serve a file that does not resolve inside the uploads directory (both sides compared via `realpath()`; responds with the file-not-found 404). Controlled by the new `restrict_media_file_access_require_uploads_dir` filter (default `true`).
* Check file existence on the serve path with native `is_file()` / `is_readable()` instead of `WP_Filesystem`, so serving a file no longer triggers the `WP_Filesystem` initialization (and, when `FS_METHOD` is unset, its temporary-file write probe) on every request. `WP_Filesystem` is still used for moving and deleting files.
