# snappy-plugin-manager

A [SnappyMail](https://github.com/the-djmaze/snappymail) plugin that installs, updates
and uninstalls plugins and themes from GitHub releases, verified with
[Sigstore](https://k2gl.com/packages/sigstore-verify).

It adds "Plugin Manager" to the menu of the admin panel.

## Install

Unpack `snappy-plugin-manager-X.Y.Z.tgz` from the
[latest release](https://github.com/non7top/snappy-plugin-manager/releases/latest)
into `data/_data_/_default_/plugins/`, enable the plugin under Extensions and list the
repositories in its settings, one `https://github.com/owner/repo` per line.
List `https://github.com/non7top/snappy-plugin-manager` to let it update itself.

Needs PHP 8.1 with openssl and zlib, and outgoing HTTPS to `api.github.com`,
`github.com`, `*.githubusercontent.com` and `tuf-repo-cdn.sigstore.dev`.
Tested with SnappyMail 3.3.3.

## What a repository must provide

| | |
|---|---|
| name | the repository name without `snappymail-theme-` (themes) or `snappymail-` (plugins): lowercase letters, digits, `-` |
| description | the repository description |
| versions | recent releases tagged `vX.Y.Z`; one marked as a prerelease counts too |
| assets | `<name>-X.Y.Z.tgz` and `<name>-X.Y.Z.tgz.cosign.bundle` (`cosign sign-blob --bundle`) |
| signer | `.github/workflows/release.yml` of the same repository |
| archive | gzip tar made by GNU tar, plain files and folders below `<name>/` only |

A plugin has `<name>/index.php` with `class <Name>Plugin` and `VERSION = 'X.Y.Z'`.

A theme has `<name>/styles.css` or `styles.less` and `<name>/VERSION` containing
`X.Y.Z`, and only static files (css, less, images, fonts, md, LICENSE, NOTICE).
It is installed into `themes/<name>/` and selected as `<name>@custom`.
Its repository must be named `snappymail-theme-<name>`, which puts it in the list of themes;
such a repository cannot hold a plugin.

A theme that needs plugins lists their folder names in `<name>/REQUIRES`, one per line:

```
avatars
custom-settings-tab
```

When the theme is installed or updated, a missing plugin whose repository is in your list
is installed (newest release, verified like any other) and enabled. Otherwise you get a
warning, also for a plugin that is installed but disabled. The theme is installed either
way, and disabling or removing a plugin later is not blocked.

## What it touches

Only what it installed itself, marked by `.snappy-plugin-manager.json` in the folder.
Anything else under the same name is shown as not managed and left alone, unless you press
"Take over": that replaces its folder with the verified release. Plugin settings are kept,
they live outside the folder. Linked folders and `.phar` plugins cannot be taken over.

Releases are checked when you press "Check for updates"; nothing runs on its own.
Versions come from each repository's public release feed, which is outside GitHub's API
limit; an answer is reused for an hour unless you press the button. Only the repository
descriptions use the API (60 anonymous requests per hour and IP): one request each,
reused for a week. "Force full refresh" asks for everything again.

A GitHub token in the plugin settings raises the limit to 5000. It only reads public
repositories: create a fine-grained token with "Public repositories" access and no
permissions (a classic token needs no scopes). It is stored encrypted with SnappyMail's
own key and sent to `api.github.com` only.

The page shows how many requests are left. If GitHub refuses the token, the page says so
and carries on without it.

The steps of each action (requests, download, attestation check) are listed below the table
once it finishes, and go to SnappyMail's log if that is enabled.

The signature proves that the release workflow of that repository built the archive.
It says nothing about what the code does, so list only repositories you trust.

## Verify a release of this plugin

```
gh attestation verify snappy-plugin-manager-X.Y.Z.tgz --repo non7top/snappy-plugin-manager
```

## Development

```
make test
make lint
```

Both run in containers. The test installs a real release from GitHub and answers
`api.github.com` itself, so it uses none of the limit above.

## License

Apache License 2.0; see [LICENSE](LICENSE) and [NOTICE](NOTICE).
