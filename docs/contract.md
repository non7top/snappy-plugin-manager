# What a repository must provide

The plugin manager installs from GitHub releases of a repository that follows these
rules. A plugin and a theme differ in the name of the archive and in what it holds.

## Repository

| | plugin | theme |
|---|---|---|
| repository name | `snappymail-<name>` or `<name>` | `snappymail-theme-<name>` |
| release archive | `<name>-X.Y.Z.tgz` | `snappymail-theme-<name>-X.Y.Z.tgz` |
| folder in the archive | `<name>/` | `<name>/` |
| installed into | the data folder's `plugins/<name>/` | `themes/<name>/` next to `index.php` |

`<name>` is lowercase letters, digits and `-`. The repository description is shown as
the description of the plugin or theme.

## Releases

- Tag `vX.Y.Z` (or `X.Y.Z`). Only the releases in the repository's `releases.atom` feed,
  the recent ones, are offered. One marked as a prerelease counts too.
- Each archive comes with `<archive>.cosign.bundle`, made with
  `cosign sign-blob --bundle`.
- The signer must be `.github/workflows/release.yml` of the same repository.

## Archive

- A gzip tar made by GNU tar, named `.tgz`. A `.tar.gz` asset is not looked for.
- Everything is below `<name>/`: plain files and folders only, no links.
- Path parts use letters, digits, space and `. _ @ + -`.
- At most 20 MiB to download and 50 MiB unpacked.

## Plugin

`<name>/index.php` declares `class <Name>Plugin` with `VERSION = 'X.Y.Z'`, the version
of the release.

## Theme

- `<name>/styles.css` or `<name>/styles.less`.
- `<name>/VERSION` containing `X.Y.Z`, the version of the release.
- Static files only: css, less, png, jpg, gif, svg, webp, woff, woff2, ttf, md, and files
  called `VERSION`, `REQUIRES`, `LICENSE`, `NOTICE` or `README`.

A theme is selected as `<name>@custom`.

### Installed file modes

The web server reads a theme's images and fonts directly, and SnappyMail sets
`umask(0077)`, so the manager sets modes with `chmod` instead of relying on the mode
passed to `mkdir` or `copy`.

- Everything from the theme archive is `0755` for folders and `0644` for files,
  `styles.css` included, so there is no list of file types that bypass PHP.
- `themes/` is `0755` when the manager creates it.
- The manager's own `.snappy-plugin-manager.json` is `0600`: only PHP reads it.
- Plugins are not covered by this rule.

### Required plugins

A theme that needs plugins lists their folder names in `<name>/REQUIRES`, one per line:

```
avatars
custom-settings-tab
```

Keep the file at `<name>/REQUIRES` in the repository too: the manager shows it next to the
theme before install, read at the newest release tag. What gets installed is decided by
the file in the signed archive.

When the theme is installed or updated, a missing plugin whose repository is in the
manager's list is installed (newest release, verified like any other) and enabled.
Otherwise there is a warning, also for a plugin that is installed but disabled. The theme
is installed either way, and disabling or removing a plugin later is not blocked.
