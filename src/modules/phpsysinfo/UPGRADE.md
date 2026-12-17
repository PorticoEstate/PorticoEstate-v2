# Upgrading phpSysInfo

Portico bundles phpSysInfo rather than installing it through Composer. The
installed upstream version is recorded in `read_config.php` (`PSI_VERSION`)
and `setup/setup.inc.php`.

## Prepare

1. Check the [upstream releases](https://github.com/phpsysinfo/phpsysinfo/releases)
   and read the release notes and changelog for all versions since the bundled
   version. Check PHP and extension requirements against the target runtime.
2. Download the current and target upstream release tags into separate
   temporary directories. Compare the current tag with this module to identify
   Portico changes, then compare the two upstream tags to identify additions,
   updates, removals and renamed assets. Review any existing worktree changes
   before modifying files.
3. Keep the installation's `phpsysinfo.ini` and any other local configuration
   or data. The INI file is Git-ignored and may contain sensitive settings;
   never commit or overwrite it.

## Update

1. Bring in the target release's files, including its changelog, default INI,
   assets and any new files. Remove obsolete **upstream-owned** files only
   after confirming they were removed or renamed upstream. Do not remove
   Portico files or untracked local data.
2. Preserve and review Portico's integration:
   - `helpers/RunHelper.php`, `routes/`, `inc/`, `setup/`, the root
     `index.html`, and `templates/base/`.
   - `includes/output/class.WebpageXSLT.inc.php` uses an absolute path under
     `PSI_APP_ROOT` because Portico invokes it outside the module directory.
   - `RunHelper` embeds the static XSLT output, inlines its CSS, rewrites image
     URLs, and shows setup instructions when `phpsysinfo.ini` is missing.
     Check these paths against the new upstream template and preserve the
     session and access middleware on the Portico route.
   - Check local asset-path fixes in `templates/index_all.html` and
     `tools/checkpng.php` against upstream changes.
3. Set the module version in `setup/setup.inc.php` to the release version and
   verify that it agrees with `PSI_VERSION` in `read_config.php`.
4. Compare the new `phpsysinfo.ini.new` with the previous version and document
   any configuration changes operators need to apply. Keep existing settings
   unless deliberately changed by an administrator.

## Verify

From the repository root:

```sh
find src/modules/phpsysinfo -type f -name '*.php' -print0 | xargs -0 -n1 php -l
git diff --check
git status --short -- src/modules/phpsysinfo
```

Review additions as well as tracked changes. With the required PHP extensions,
including XSL for Portico's static renderer:

- Sign in and open `/phpsysinfo`; check the version, system data, styling and
  distribution icon at desktop and mobile widths.
- In an isolated test installation without `phpsysinfo.ini`, verify the page
  gives instructions for creating it. Do not move or remove an active
  installation's configuration for this test.
- Check that existing configuration still works and that the web server cannot
  serve the INI file or other sensitive configuration data directly.

On a clean installation, copy `phpsysinfo.ini.new` to `phpsysinfo.ini`, review
the settings, and ensure the web server can read it. Configure web-server
access controls to prevent clients from downloading the file.
