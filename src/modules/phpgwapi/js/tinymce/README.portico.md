# TinyMCE in Portico

Portico self-hosts TinyMCE 8.11.1 from the `tinymce` npm distribution and
selects its GPLv2-or-later license with `license_key: 'gpl'`. See
`license.md` and `notices.txt` for the upstream terms and notices. Community
language files in `langs/` are from `tinymce-i18n` 26.12.7; their licensing and
provenance are described in `langs/LICENSE.md`.

The shared initialization is in `../../inc/class.jquery.inc.php`. When updating
TinyMCE, retain the corresponding plugins, skins, icons, models, theme and
language files; verify that the selected license and language packs remain
compatible. Test rich-text editing, formatting, template insertion and form
submission in helpdesk, booking and event planning.

Existing `ckeditor` preferences are migrated to `tinymce` by the phpgwapi setup
upgrade. Until that upgrade runs, the old preference is treated as TinyMCE.
Summernote, Quill and no-editor preferences are unchanged. Internet Explorer
is no longer supported as a rich-text editor fallback.
