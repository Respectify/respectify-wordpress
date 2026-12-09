# Respectify WordPress Plugin

## Building and Releasing

### Build the plugin

From the repository root:

```bash
./build.sh
```

This runs PHPStan, builds with scoped dependencies into `build/`, and copies the result to `../respectify-wordpress-svn/` (a plain folder, not an SVN working copy).

### Publish to WordPress.org

After building, run the publish script in a real terminal (it asks for a confirmation and for the SVN password, so it cannot run non-interactively):

```bash
./publish.sh --dry-run   # everything except the commit and the tag
./publish.sh             # commit trunk and assets, then tag the version
```

The script:

1. Reads the version from `respectify/respectify.php` and refuses to continue if `build/` is a different version or `tags/<version>` already exists on WordPress.org.
2. Makes a fresh checkout of `trunk` and `assets` from `https://plugins.svn.wordpress.org/respectify` in a temporary folder.
3. Replaces `trunk` with the contents of `build/` and copies `svn-assets/` into `assets`, adding new files and removing ones the build no longer has.
4. Lists the changes and waits for `yes`.
5. Commits as `respectify`, copies `trunk` to `tags/<version>` and commits the tag.

The password is the WordPress.org SVN password for the `respectify` account, not the website login password.

### Version Locations

Update version in these files before building:
- `respectify/respectify.php` - Plugin header `Version:` and `define('RESPECTIFY_VERSION', ...)`
- `respectify/README.txt` - `Stable tag:` and changelog section
- `respectify/includes/respectify-constants.php` - `RESPECTIFY_VERSION` constant
