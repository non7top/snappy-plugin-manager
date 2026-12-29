<?php

namespace SnappyPluginManager;

use K2gl\Sigstore\Bundle;
use K2gl\Sigstore\IdentityPolicy;
use K2gl\Sigstore\SigstoreVerifier;
use K2gl\Sigstore\TrustedRoot;

/** What a repository must provide: docs/contract.md */
class Installer
{
	// only plugins carrying this file were installed by us and may be changed
	const MARKER = '.snappy-plugin-manager.json';

	const MAX_BYTES = 20971520;

	const MAX_UNPACKED = 52428800;

	// where github.com sends release downloads; no other redirect is followed
	const ASSET_HOSTS = array('release-assets.githubusercontent.com', 'objects.githubusercontent.com');

	// themes are served by the web server, so nothing executable may get in
	const THEME_FILES = '/(^(VERSION|REQUIRES|LICENSE|NOTICE|README)$|\.(css|less|png|jpe?g|gif|svg|webp|woff2?|ttf|md)$)/D';

	// how long a release feed is reused, unless a fresh one is asked for
	const CACHE_SECONDS = 3600;

	// descriptions rarely change and each one costs an API request
	const DESCRIPTION_SECONDS = 604800;

	private bool $fresh = false;

	private bool $refused = false;

	private bool $all = false;

	private array $log = array();

	public function __construct(private string $token = '')
	{
	}

	/** @return string[] what was done so far, oldest first */
	public function log(): array
	{
		return $this->log;
	}

	/** also goes to SnappyMail's log, if the admin has enabled it */
	private function note(string $message): void
	{
		$this->log[] = \gmdate('H:i:s') . " {$message}";
		\SnappyMail\Log::info('snappy-plugin-manager', $message);
	}

	/** @return array{plugins: array, errors: string[], rate: ?array} */
	public function list(string $config, bool $check, bool $fresh = false, bool $all = false): array
	{
		// $all also asks for the descriptions again
		$this->fresh = $fresh || $all;
		$this->all = $all;
		$errors = array();
		$plugins = array();
		foreach ($this->repos($config, $errors) as $repo) {
			$name = static::pluginName($repo);
			if (isset($plugins[$name])) {
				$errors[] = "{$repo}: plugin name '{$name}' is already taken by {$plugins[$name]['repo']}";
				continue;
			}
			$row = $this->row($name, $repo, true);
			if ($check) {
				try {
					$row['description'] = $this->description($repo);
				} catch (\Throwable $e) {
					$errors[] = "{$repo}: no description, {$e->getMessage()}";
				}
				try {
					[$fullName, $releases] = $this->releases($repo, $name);
					$row['versions'] = \array_keys($releases);
					$row['checked'] = true;
					if ($releases && 'theme' === static::repoType($repo)) {
						$needed = $this->announced($fullName, $name, \reset($releases)['tag']);
						$row['requires'] = null === $needed ? $row['requires'] : $this->states($config, $needed);
					}
				} catch (\Throwable $e) {
					$row['error'] = $e->getMessage();
				}
			}
			$plugins[$name] = $row;
		}
		// managed plugins whose repository was removed from the config can still be uninstalled
		foreach ($this->dirs() as $dir) {
			foreach (\glob($dir . '*', \GLOB_ONLYDIR) ?: array() as $path) {
				$name = \basename($path);
				$marker = $this->marker($name);
				if ($marker && !isset($plugins[$name])) {
					$plugins[$name] = $this->row($name, $marker['repo'], false);
				}
			}
		}
		$rate = null;
		try {
			$rate = $this->rate();
		} catch (\Throwable $e) {
			$errors[] = $e->getMessage();
		}
		if ($this->refused) {
			$errors[] = 'GitHub refused the token, continuing without it. Check it in the plugin settings.';
		}
		return array('plugins' => \array_values($plugins), 'errors' => $errors, 'rate' => $rate);
	}

	/**
	 * $takeOver replaces a hand-installed folder with the verified release
	 *
	 * @return string[] warnings about plugins the theme needs and did not get
	 */
	public function install(string $config, string $repo, string $version, bool $takeOver = false): array
	{
		$errors = array();
		if (!\in_array($repo, $this->repos($config, $errors), true)) {
			throw new \RuntimeException('Repository is not in the configured list');
		}
		$name = static::pluginName($repo);
		$this->assertInstallable($name, $repo, $takeOver);
		[$fullName, $releases] = $this->releases($repo, $name);
		$release = $releases[$version] ?? null;
		if (!$release) {
			throw new \RuntimeException("No installable release {$version} in {$repo}");
		}

		// downloads and verification can outlast the default limit
		\set_time_limit(300);
		$work = APP_PRIVATE_DATA . 'snappy-plugin-manager-' . \bin2hex(\random_bytes(8));
		if (!\mkdir($work, 0700)) {
			throw new \RuntimeException('Cannot create a working directory');
		}
		try {
			$this->note("Installing {$name} {$version} from {$fullName}");
			$archive = $this->get($release['archive']);
			$this->note('Archive downloaded: ' . \strlen($archive) . ' bytes, sha256 ' . \hash('sha256', $archive));
			$bundle = $this->get($release['bundle']);
			$this->note("Checking the Sigstore attestation: signed by .github/workflows/release.yml of {$fullName}");
			$this->verify($archive, $bundle, $fullName);
			$this->note('Attestation verified');

			$this->extract($archive, "{$work}/out", $name);
			$type = $this->assertPackage("{$work}/out", $name, $version);
			// the list is split by repository name, before anything is downloaded
			if (static::repoType($repo) !== $type) {
				throw new \RuntimeException("{$repo} is named as a " . static::repoType($repo) . " but holds a {$type}");
			}
			$required = 'theme' === $type ? $this->required(self::read("{$work}/out/{$name}/REQUIRES")) : array();
			$marker = $this->marker($name);
			$target = $this->dirs()[$type] . $name;
			if ($marker ? $marker['type'] !== $type : ($takeOver ? !\is_dir($target) : \file_exists($target))) {
				throw new \RuntimeException("'{$name}' cannot replace what is installed under that name");
			}

			try {
				$description = $this->description($repo);
			} catch (\Throwable $e) {
				// only shown in the list, which reports why it is missing
				$description = '';
			}
			\file_put_contents("{$work}/out/{$name}/" . static::MARKER, \json_encode(array(
				'repo' => $repo,
				'version' => $version,
				'description' => $description
			)));
			$this->swap("{$work}/out/{$name}", $target);
			$this->note("Installed {$type} {$name} {$version}");
			'theme' === $type && $this->clearThemeCache($name);
		} finally {
			\MailSo\Base\Utils::RecRmDir($work);
		}
		return $this->provide($config, $required);
	}

	protected function verify(string $archive, string $bundle, string $repo): void
	{
		(new SigstoreVerifier())->verifyArtifact(
			Bundle::fromJson($bundle),
			$archive,
			TrustedRoot::fromSigstorePublicGood(),
			IdentityPolicy::githubActions($repo, 'release.yml')
		);
	}

	public function uninstall(string $name): void
	{
		$marker = $this->marker($name);
		if (!$marker) {
			throw new \RuntimeException("'{$name}' is not managed by the plugin manager");
		}
		if ('plugin' === $marker['type']) {
			\SnappyMail\Repository::enablePackage($name, false);
		}
		if (!\MailSo\Base\Utils::RecRmDir($this->dirs()[$marker['type']] . $name)) {
			throw new \RuntimeException("Cannot remove '{$name}'");
		}
		'theme' === $marker['type'] && $this->clearThemeCache($name);
		$this->note("Uninstalled {$marker['type']} {$name}");
	}

	/** @return string "plugin" or "theme" */
	private static function repoType(string $repo): string
	{
		return 0 === \stripos(\basename($repo), 'snappymail-theme-') ? 'theme' : 'plugin';
	}

	public static function pluginName(string $repo): string
	{
		$name = \preg_replace('/^snappymail-(theme-)?/', '', \strtolower(\basename($repo)));
		if (!\preg_match('/^[a-z0-9-]+$/D', $name)) {
			throw new \RuntimeException("{$repo}: '{$name}' is not a valid plugin name");
		}
		return $name;
	}

	/** @return string[] "owner/repo" */
	private function repos(string $config, array &$errors): array
	{
		$repos = array();
		foreach (\preg_split('/\s+/', $config, -1, \PREG_SPLIT_NO_EMPTY) as $url) {
			if (\preg_match('#^https://github\.com/([A-Za-z0-9-]+/[A-Za-z0-9-]+)(?:\.git)?/?$#D', $url, $match)) {
				try {
					static::pluginName($match[1]);
					$repos[\strtolower($match[1])] = $match[1];
				} catch (\RuntimeException $e) {
					$errors[] = $e->getMessage();
				}
			} else {
				$errors[] = "Not a GitHub repository URL: {$url}";
			}
		}
		return \array_values($repos);
	}

	private function row(string $name, string $repo, bool $configured): array
	{
		$marker = $this->marker($name);
		$exists = \is_dir(APP_PLUGINS_PATH . $name) || \is_file(APP_PLUGINS_PATH . "{$name}.phar")
			|| \is_dir($this->dirs()['theme'] . $name);
		$managed = $marker && 0 === \strcasecmp($marker['repo'], $repo);
		$requires = array();
		if ($managed && 'theme' === $marker['type']) {
			$requires = $this->states('', $this->required(self::read($this->dirs()['theme'] . "{$name}/REQUIRES")));
		}
		return array(
			'name' => $name,
			'requires' => $requires,
			'type' => $managed ? $marker['type'] : static::repoType($repo),
			'repo' => $repo,
			'configured' => $configured,
			'managed' => $managed,
			// present but installed by hand, by SnappyMail or from another repository
			'foreign' => $exists && !$managed,
			'adoptable' => !$marker && $this->adoptable($name),
			'installed' => $managed ? $marker['version'] : '',
			'description' => $managed ? (string) ($marker['description'] ?? '') : '',
			'versions' => array(),
			'checked' => false,
			'error' => ''
		);
	}

	private function dirs(): array
	{
		return array(
			'plugin' => APP_PLUGINS_PATH,
			// custom themes survive SnappyMail upgrades here
			'theme' => APP_INDEX_ROOT_PATH . 'themes/'
		);
	}

	private function marker(string $name): ?array
	{
		if (!\preg_match('/^[a-z0-9-]+$/D', $name)) {
			return null;
		}
		foreach ($this->dirs() as $type => $dir) {
			$file = "{$dir}{$name}/" . static::MARKER;
			$data = \is_file($file) ? \json_decode(\file_get_contents($file), true) : null;
			if (isset($data['repo'], $data['version'])) {
				return array('type' => $type) + $data;
			}
		}
		return null;
	}

	private function adoptable(string $name): bool
	{
		$found = false;
		foreach ($this->dirs() as $dir) {
			// removing the old files through a link would empty its target
			if (\is_link($dir . $name)) {
				return false;
			}
			$found = $found || \is_dir($dir . $name);
		}
		return $found && !\is_file(APP_PLUGINS_PATH . "{$name}.phar");
	}

	private function assertInstallable(string $name, string $repo, bool $takeOver): void
	{
		$row = $this->row($name, $repo, true);
		if ($row['foreign'] && !($takeOver && $row['adoptable'])) {
			throw new \RuntimeException("'{$name}' is already installed and not managed by the plugin manager from {$repo}");
		}
	}

	private function description(string $repo): string
	{
		$data = \json_decode($this->saved("https://api.github.com/repos/{$repo}", static::DESCRIPTION_SECONDS, $this->all), true);
		return (string) ($data['description'] ?? '');
	}

	/**
	 * Read from the public feed, which is outside the API and its limit. It names no files, so their
	 * addresses follow from the contract, and it does not mark prereleases.
	 *
	 * @return array{0: string, 1: array<string, array{archive: string, bundle: string}>} name as GitHub spells it, newest first
	 */
	private function releases(string $repo, string $name): array
	{
		$feed = $this->saved("https://github.com/{$repo}/releases.atom", static::CACHE_SECONDS, $this->fresh);
		// the signer identity is case sensitive; release notes are escaped, so they cannot pose as these links
		if (!\preg_match('#href="https://github\.com/([A-Za-z0-9-]+/[A-Za-z0-9-]+)/releases"#', $feed, $match)
		 || 0 !== \strcasecmp($match[1], $repo)
		) {
			throw new \RuntimeException("{$repo}: unexpected answer from GitHub");
		}
		$repo = $match[1];
		\preg_match_all("#href=\"https://github\\.com/{$repo}/releases/tag/(v?(\\d+\\.\\d+\\.\\d+))\"#", $feed, $tags, \PREG_SET_ORDER);
		$releases = array();
		// a theme's archive is named like its repository, a plugin's like its folder
		$asset = 'theme' === static::repoType($repo) ? \basename($repo) : $name;
		foreach ($tags as [, $tag, $version]) {
			$file = "https://github.com/{$repo}/releases/download/{$tag}/{$asset}-{$version}.tgz";
			$releases[$version] = array('tag' => $tag, 'archive' => $file, 'bundle' => "{$file}.cosign.bundle");
		}
		\uksort($releases, fn($a, $b) => \version_compare($b, $a));
		return array($repo, $releases);
	}

	/** asking for this does not count against the limit */
	private function rate(): ?array
	{
		$core = \json_decode($this->get('https://api.github.com/rate_limit'), true)['resources']['core'] ?? null;
		return isset($core['limit'], $core['remaining'], $core['reset']) ? array(
			'limit' => (int) $core['limit'],
			'remaining' => (int) $core['remaining'],
			'reset' => \gmdate('H:i', (int) $core['reset']),
			'token' => '' !== $this->token && !$this->refused
		) : null;
	}

	private function saved(string $url, int $seconds, bool $fresh = false): string
	{
		$cache = \RainLoop\Api::Actions()->Cacher();
		$key = "/SnappyPluginManager/{$url}";
		$saved = $fresh ? null : \json_decode((string) $cache->Get($key), true);
		if (isset($saved['time'], $saved['body']) && \time() - $saved['time'] < $seconds) {
			$this->note("Using the saved answer for {$url}");
			return $saved['body'];
		}
		$body = $this->get($url);
		$cache->Set($key, \json_encode(array('time' => \time(), 'body' => $body)));
		return $body;
	}

	protected function get(string $url): string
	{
		$body = \fopen('php://temp', 'w+b');
		$response = $this->request($url, $body);
		if (401 === $response->status && $this->sendsToken($url)) {
			$this->refused = true;
			\ftruncate($body, 0);
			\rewind($body);
			$response = $this->request($url, $body);
		}
		if (302 === $response->status && \str_starts_with($url, 'https://github.com/')) {
			$target = (string) $response->getRedirectLocation();
			if ('https' !== \parse_url($target, \PHP_URL_SCHEME)
			 || !\in_array(\parse_url($target, \PHP_URL_HOST), static::ASSET_HOSTS, true)
			) {
				throw new \RuntimeException("Refusing the redirect from {$url}");
			}
			\ftruncate($body, 0);
			$response = $this->request($target, $body);
		}
		if (\in_array($response->status, array(403, 429)) && '0' === $response->getHeader('x-ratelimit-remaining')) {
			throw new \RuntimeException('GitHub request limit reached, try again after '
				. \gmdate('H:i', (int) $response->getHeader('x-ratelimit-reset')) . ' UTC');
		}
		if (200 !== $response->status) {
			throw new \RuntimeException("HTTP {$response->status} from {$url}"
				. (\in_array($response->status, array(403, 429)) ? ' (GitHub rate limit?)' : ''));
		}
		\rewind($body);
		$data = \stream_get_contents($body, static::MAX_BYTES + 1);
		\fclose($body);
		if (\strlen($data) > static::MAX_BYTES) {
			throw new \RuntimeException("Response is too large: {$url}");
		}
		return $data;
	}

	// only the API gets the token, never a download or the host it redirects to
	private function sendsToken(string $url): bool
	{
		return '' !== $this->token && !$this->refused && \str_starts_with($url, 'https://api.github.com/');
	}

	private function request(string $url, $body): \SnappyMail\HTTP\Response
	{
		$http = \SnappyMail\HTTP\Request::factory();
		$http->timeout = 30;
		$http->max_redirects = 0;
		$http->verify_peer = true;
		$http->streamBodyTo($body);
		if ($this->sendsToken($url)) {
			// a line break would add headers of its own
			if (\preg_match('/^[A-Za-z0-9_]+$/D', $this->token)) {
				$http->addHeader("Authorization: Bearer {$this->token}");
			} else {
				$this->refused = true;
			}
		}
		$response = $http->doRequest('GET', $url);
		if (!$response) {
			throw new \RuntimeException("No answer from {$url}");
		}
		// a redirect target carries a signature in its query, which stays out of the log
		\str_ends_with($url, '/rate_limit') || $this->note('GET ' . \explode('?', $url)[0] . " -> HTTP {$response->status}");
		return $response;
	}

	/**
	 * Unpacks plain files and directories below <name>/ only. Written out here so that
	 * links, "..", absolute paths and other entry types are refused, not interpreted.
	 */
	private function extract(string $archive, string $dir, string $name): void
	{
		$tar = @\gzdecode($archive, static::MAX_UNPACKED);
		if (false === $tar) {
			throw new \RuntimeException('The archive is not gzip or unpacks to too much');
		}
		$long = null;
		for ($at = 0; $at + 512 <= \strlen($tar); $at += ($size + 511) & ~511) {
			$header = \substr($tar, $at, 512);
			$at += 512;
			if ('' === \trim($header, "\0")) {
				return;
			}
			$octal = \trim(\substr($header, 124, 12), " \0");
			$size = \preg_match('/^[0-7]+$/D', $octal) ? \octdec($octal) : -1;
			if ($size < 0 || $size > \strlen($tar) - $at) {
				throw new \RuntimeException('The archive is damaged');
			}
			$type = $header[156];
			if ('L' === $type) {
				// GNU tar's long file name of the next entry
				$long = \rtrim(\substr($tar, $at, $size), "\0");
				continue;
			}
			$path = $long ?? \explode("\0", \substr($header, 0, 100))[0];
			if (null === $long && "ustar\0" === \substr($header, 257, 6) && "\0" !== $header[345]) {
				$path = \explode("\0", \substr($header, 345, 155))[0] . "/{$path}";
			}
			$long = null;
			$isDir = '5' === $type;
			if (!$isDir && '0' !== $type && "\0" !== $type) {
				throw new \RuntimeException("The archive has a link or special file: {$path}");
			}
			$parts = \explode('/', $isDir ? \rtrim($path, '/') : $path);
			if ($parts[0] !== $name || \preg_grep('/^(?!\.\.?$)[A-Za-z0-9._@+ -]+$/D', $parts, \PREG_GREP_INVERT)) {
				throw new \RuntimeException("The archive has a path outside '{$name}' or with odd characters: {$path}");
			}
			$to = "{$dir}/" . \implode('/', $parts);
			$parent = $isDir ? $to : \dirname($to);
			if ((!\is_dir($parent) && !@\mkdir($parent, 0755, true))
			 || (!$isDir && false === @\file_put_contents($to, \substr($tar, $at, $size)))
			) {
				throw new \RuntimeException("Cannot unpack {$path}");
			}
		}
	}

	/** @return string "plugin" or "theme" */
	private function assertPackage(string $dir, string $name, string $version): string
	{
		$root = "{$dir}/{$name}";
		if (\is_file("{$root}/index.php")) {
			$this->assertPlugin(\file_get_contents("{$root}/index.php"), $name, $version);
			return 'plugin';
		}
		if (!\is_file("{$root}/styles.css") && !\is_file("{$root}/styles.less")) {
			throw new \RuntimeException('The archive is neither a plugin nor a theme');
		}
		foreach ($this->tree($dir) as $file) {
			if (!$file->isDir() && !\preg_match(static::THEME_FILES, $file->getFilename())) {
				throw new \RuntimeException("A theme cannot contain {$file->getFilename()}");
			}
		}
		if (!\is_file("{$root}/VERSION") || \trim(\file_get_contents("{$root}/VERSION")) !== $version) {
			throw new \RuntimeException("{$name}/VERSION does not say {$version}");
		}
		return 'theme';
	}

	/** @return string[] plugin names listed in a theme's REQUIRES */
	private function required(string $list): array
	{
		$plugins = \preg_split('/\s+/', $list, -1, \PREG_SPLIT_NO_EMPTY);
		if (\preg_grep('/^[a-z0-9-]+$/D', $plugins, \PREG_GREP_INVERT)) {
			throw new \RuntimeException('REQUIRES has a line that is not a plugin name');
		}
		return $plugins;
	}

	private static function read(string $file): string
	{
		return \is_file($file) ? \file_get_contents($file) : '';
	}

	/**
	 * What the repository says at the release tag, for display only: installing reads the signed archive.
	 *
	 * @return ?string[] null if it says nothing
	 */
	private function announced(string $repo, string $name, string $tag): ?array
	{
		try {
			$url = "https://raw.githubusercontent.com/{$repo}/{$tag}/{$name}/REQUIRES";
			return $this->required($this->saved($url, static::CACHE_SECONDS, $this->fresh));
		} catch (\Throwable $e) {
			return null;
		}
	}

	/** @return string[] each plugin with what installing the theme would find */
	private function states(string $config, array $plugins): array
	{
		$errors = array();
		$repos = $plugins && $config ? $this->repos($config, $errors) : array();
		$states = array();
		foreach ($plugins as $plugin) {
			if (\is_dir(APP_PLUGINS_PATH . $plugin) || \is_file(APP_PLUGINS_PATH . "{$plugin}.phar")) {
				$state = \in_array($plugin, \SnappyMail\Repository::getEnabledPackagesNames(), true)
					? 'installed' : 'not enabled';
			} else {
				$state = $this->repoFor($repos, $plugin) ? 'not installed, comes with the theme'
					: ($config ? 'not installed, its repository is not in the list' : 'not installed');
			}
			$states[] = "{$plugin} ({$state})";
		}
		return $states;
	}

	private function repoFor(array $repos, string $plugin): ?string
	{
		foreach ($repos as $repo) {
			if ('plugin' === static::repoType($repo) && static::pluginName($repo) === $plugin) {
				return $repo;
			}
		}
		return null;
	}

	/** installs and enables what is missing from the listed repositories; the admin's choices are left alone */
	private function provide(string $config, array $plugins): array
	{
		$errors = array();
		$repos = $plugins ? $this->repos($config, $errors) : array();
		$warnings = array();
		foreach ($plugins as $plugin) {
			if (\is_dir(APP_PLUGINS_PATH . $plugin) || \is_file(APP_PLUGINS_PATH . "{$plugin}.phar")) {
				if (!\in_array($plugin, \SnappyMail\Repository::getEnabledPackagesNames(), true)) {
					$warnings[] = "The theme needs the plugin {$plugin}, which is installed but not enabled. Enable it under Extensions.";
				}
				continue;
			}
			$repo = $this->repoFor($repos, $plugin);
			if (!$repo) {
				$warnings[] = "The theme needs the plugin {$plugin}. Add its repository to the list, or install it yourself.";
				continue;
			}
			try {
				$version = \array_key_first($this->releases($repo, $plugin)[1]);
				if (null === $version) {
					throw new \RuntimeException("{$repo} has no release");
				}
				$this->note("The theme needs the plugin {$plugin}");
				$this->install($config, $repo, $version);
				if (!\SnappyMail\Repository::enablePackage($plugin)) {
					throw new \RuntimeException('installed, but it could not be enabled');
				}
				$this->note("Enabled plugin {$plugin}");
			} catch (\Throwable $e) {
				$warnings[] = "The theme needs the plugin {$plugin}: {$e->getMessage()}";
			}
		}
		foreach ($warnings as $warning) {
			$this->note($warning);
		}
		return $warnings;
	}

	private function assertPlugin(string $code, string $name, string $version): void
	{
		$class = \RainLoop\Api::Actions()->Plugins()->convertPluginFolderNameToClassName($name);
		if (!\preg_match("/^\s*(?:final\s+)?class\s+{$class}\b/mi", $code)) {
			throw new \RuntimeException("{$name}/index.php does not declare class {$class}");
		}
		// an older signed archive must not pass as a newer release
		if (!\preg_match('/\bVERSION\s*=\s*([\'"])' . \preg_quote($version, '/') . '\1/', $code)) {
			throw new \RuntimeException("{$name}/index.php does not have VERSION '{$version}'");
		}
	}

	private function tree(string $dir): \RecursiveIteratorIterator
	{
		return new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST
		);
	}

	private function swap(string $source, string $target): void
	{
		$parent = \dirname($target);
		if (!\is_dir($parent) && !\mkdir($parent, 0755, true)) {
			throw new \RuntimeException("Cannot create {$parent}");
		}
		// copy next to the target first: the themes may be on another filesystem, where rename fails
		// SnappyMail skips dot directories
		$suffix = \bin2hex(\random_bytes(8));
		$new = "{$parent}/.spm-new-{$suffix}";
		$old = "{$parent}/.spm-old-{$suffix}";
		try {
			$ok = \mkdir($new, 0755);
			foreach ($this->tree($source) as $file) {
				$to = $new . \substr($file->getPathname(), \strlen($source));
				$ok = $ok && ($file->isDir() ? \mkdir($to, 0755) : \copy($file->getPathname(), $to));
			}
			$update = \is_dir($target);
			if (!$ok || ($update && !\rename($target, $old))) {
				throw new \RuntimeException("Cannot write to {$parent}");
			}
			if (!\rename($new, $target)) {
				$update && \rename($old, $target);
				throw new \RuntimeException("Cannot move {$target} into place");
			}
		} finally {
			\MailSo\Base\Utils::RecRmDir($new);
			\MailSo\Base\Utils::RecRmDir($old);
		}
		if (\function_exists('opcache_invalidate')) {
			foreach ($this->tree($target) as $file) {
				'php' === $file->getExtension() && \opcache_invalidate($file->getPathname(), true);
			}
		}
	}

	/** SnappyMail caches compiled CSS without looking at the theme files */
	private function clearThemeCache(string $name): void
	{
		$actions = \RainLoop\Api::Actions();
		foreach (array('', 'min') as $min) {
			$actions->Cacher()->Delete('/CssCache/' . $actions->Plugins()->Hash() . "/{$name}@custom/" . APP_VERSION . "/{$min}");
		}
		// browsers revalidate against an ETag that includes this value
		$config = \RainLoop\Api::Config();
		$config->Set('cache', 'index', \bin2hex(\random_bytes(8)));
		$config->Save();
	}
}
