<?php
// Feeds the installer altered downloads of a real release; each must be refused.

$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require '/app/index.php';
$plugin = APP_PLUGINS_PATH . 'snappy-plugin-manager';
require "{$plugin}/vendor/autoload.php";
require "{$plugin}/lib/Installer.php";

$repo = 'non7top/snappymail-cache-browser';
$config = "https://github.com/{$repo}";

class Tampered extends \SnappyPluginManager\Installer
{
	public ?\Closure $change = null;

	protected function get(string $url): string
	{
		return ($this->change)($url, parent::get($url));
	}

	public ?string $signer = null;

	protected function verify(string $archive, string $bundle, string $repo): void
	{
		parent::verify($archive, $bundle, $this->signer ?? $repo);
	}
}

$failed = 0;
$installer = new Tampered();
$installer->change = fn($url, $body) => $body;
$version = $installer->list($config, true)['plugins'][0]['versions'][0];

$cases = array(
	'altered archive' => array(fn($url, $body) => \str_ends_with($url, '.tgz') ? "{$body}x" : $body, null),
	'signature of another repository' => array(fn($url, $body) => $body, 'non7top/snappymail-yandex-smartcaptcha'),
);
foreach ($cases as $case => [$change, $signer]) {
	$installer->change = $change;
	$installer->signer = $signer;
	try {
		$installer->install($config, $repo, $version);
		echo "FAIL {$case}: installed\n";
		++$failed;
	} catch (\K2gl\Sigstore\Exception\SigstoreException $e) {
		echo "PASS {$case}: {$e->getMessage()}\n";
		$log = \implode("\n", $installer->log());
		if (!\str_contains($log, 'Checking the Sigstore attestation') || \str_contains($log, 'Attestation verified')) {
			echo "FAIL {$case}: log does not stop at the check\n";
			++$failed;
		}
		$installer = new Tampered();
		$installer->change = fn($url, $body) => $body;
	}
}
// crafted archives: the signature step is stubbed, everything after it is real
class Crafted extends \SnappyPluginManager\Installer
{
	public string $repo = 'test/snappymail-theme-night';
	public string $version = '1.0.0';
	public string $archive = '';
	public string $requires = '';

	protected function verify(string $archive, string $bundle, string $repo): void
	{
		// a required plugin comes from its real repository and is checked for real
		$repo === $this->repo || parent::verify($archive, $bundle, $repo);
	}

	protected function get(string $url): string
	{
		if (!\str_contains($url, $this->repo) && !\str_contains($url, 'release-assets')) {
			return parent::get($url);
		}
		$name = static::pluginName($this->repo);
		$asset = \str_contains($this->repo, '/snappymail-theme-') ? \basename($this->repo) : $name;
		$file = "https://github.com/{$this->repo}/releases/download/v{$this->version}/{$asset}-{$this->version}.tgz";
		if (\str_ends_with($url, '/releases.atom')) {
			return "<link href=\"https://github.com/{$this->repo}/releases\"/>"
				. "<link href=\"https://github.com/{$this->repo}/releases/tag/v{$this->version}\"/>";
		}
		if (\str_ends_with($url, '/night/REQUIRES')) {
			return $this->requires;
		}
		return $file === $url ? $this->archive : \json_encode(array('full_name' => $this->repo));
	}
}

/** @param array<string, string|array{string}> $entries a string is a file, an array a link to its target */
function tgz(array $entries): string
{
	$tar = '';
	foreach ($entries as $name => $body) {
		$link = \is_array($body) ? $body[0] : '';
		$body = \is_array($body) ? '' : $body;
		$header = \str_pad($name, 100, "\0") . \str_repeat("\0", 24) . \sprintf("%011o\0", \strlen($body))
			. \str_repeat("\0", 20) . ($link ? '2' : '0') . $link;
		$tar .= \str_pad($header, 512, "\0") . ($body ? \str_pad($body, (\strlen($body) + 511) & ~511, "\0") : '');
	}
	return \gzencode($tar . \str_repeat("\0", 1024));
}

$themes = new Crafted();
$url = 'https://github.com/test/snappymail-theme-night';
$install = fn() => $themes->install($url, 'test/snappymail-theme-night', '1.0.0');
$check = function (string $case, bool $ok) use (&$failed) {
	echo ($ok ? 'PASS' : 'FAIL') . " {$case}\n";
	$failed += !$ok;
};
$target = APP_INDEX_ROOT_PATH . 'themes/night';
$good = array('night/styles.css' => 'body{}', 'night/VERSION' => "1.0.0\n", 'night/images/a.svg' => '<svg/>');

foreach (array(
	'path traversal' => $good + array('night/../../evil.css' => ''),
	'absolute path' => $good + array('/tmp/evil.css' => ''),
	'symbolic link' => $good + array('night/link.css' => array('/etc/passwd')),
	'theme with PHP' => $good + array('night/images/x.php' => '<?php'),
	'theme with .htaccess' => $good + array('night/.htaccess' => ''),
	'theme of another version' => array('night/VERSION' => '0.9.0') + $good,
	'file outside the theme' => $good + array('other/a.css' => ''),
	'theme requiring a path' => $good + array('night/REQUIRES' => "../plugins\n"),
	'plugin in a theme repository' => array('night/index.php' => "<?php\nclass NightPlugin { const VERSION = '1.0.0'; }")
) as $case => $files) {
	$themes->archive = tgz($files);
	try {
		$install();
		$check("{$case} refused", false);
	} catch (\RuntimeException $e) {
		$check("{$case} refused: {$e->getMessage()}", !\is_dir($target) && !\is_dir(APP_PLUGINS_PATH . 'night'));
	}
}

$plain = new Crafted();
$plain->repo = 'test/snappymail-night';
$plain->archive = tgz($good);
try {
	$plain->install('https://github.com/test/snappymail-night', 'test/snappymail-night', '1.0.0');
	$check('theme in a plugin repository refused', false);
} catch (\RuntimeException $e) {
	$check("theme in a plugin repository refused: {$e->getMessage()}", !\is_dir($target));
}
$types = \array_column($themes->list("{$url}\nhttps://github.com/test/snappymail-day", false)['plugins'], 'type', 'name');
$check('type follows the repository name', 'theme' === $types['night'] && 'plugin' === $types['day']);

$needing = function (string $plugin, string $list = '') use ($themes, $url, $good): array {
	$themes->archive = tgz($good + array('night/REQUIRES' => "{$plugin}\n"));
	return $themes->install("{$url}\n{$list}", 'test/snappymail-theme-night', '1.0.0');
};
$check('required plugin that is enabled: no warning', array() === $needing('snappy-plugin-manager'));
foreach (array(
	'no-such-plugin' => 'Add its repository',
	// installed by hand in the test setup, never enabled
	'yandex-smartcaptcha' => 'not enabled'
) as $needed => $text) {
	$warnings = $needing($needed);
	$check("theme installed with a warning about {$needed}", \is_file("{$target}/styles.css")
		&& 1 === \count($warnings) && \str_contains($warnings[0], $text));
}
$warnings = $needing('cache-browser', $config);
$check('required plugin installed from the list and enabled: ' . \implode($warnings), !$warnings
	&& \is_file(APP_PLUGINS_PATH . 'cache-browser/index.php')
	&& \in_array('cache-browser', \SnappyMail\Repository::getEnabledPackagesNames()));
$themes->uninstall('cache-browser');
$themes->uninstall('night');

$themes->requires = "snappy-plugin-manager\nno-such-plugin\ncache-browser\n";
$needs = $themes->list("{$url}\n{$config}", true)['plugins'];
$needs = \array_column($needs, 'requires', 'name')['night'];
$check('list says what a theme needs: ' . \implode(', ', $needs), array(
	'snappy-plugin-manager (installed)',
	'no-such-plugin (not installed, its repository is not in the list)',
	'cache-browser (not installed, comes with the theme)'
) === $needs);

$themes->archive = tgz($good);
$install();
$check('theme installed', \is_file("{$target}/images/a.svg"));
$check('theme known to SnappyMail', \in_array('night@custom', \RainLoop\Api::Actions()->GetThemes()));
$install();
$check('theme reinstalled without leftovers', 1 === \count(\glob(APP_INDEX_ROOT_PATH . 'themes/{,.}[!.]*', \GLOB_BRACE)));
$themes->uninstall('night');
$check('theme uninstalled', !\is_dir($target));

$refused = function (bool $takeOver) use ($themes, $url): bool {
	try {
		$themes->install($url, 'test/snappymail-theme-night', '1.0.0', $takeOver);
		return false;
	} catch (\RuntimeException $e) {
		return true;
	}
};
\mkdir($target);
\file_put_contents("{$target}/styles.css", 'by hand');
$check('hand-installed theme not overwritten', $refused(false) && 'by hand' === \file_get_contents("{$target}/styles.css"));
$check('hand-installed theme taken over', !$refused(true) && 'body{}' === \file_get_contents("{$target}/styles.css"));
$themes->uninstall('night');
\mkdir('/tmp/linked');
\file_put_contents('/tmp/linked/styles.css', 'keep');
\symlink('/tmp/linked', $target);
$check('linked folder not taken over', $refused(true) && \is_link($target) && 'keep' === \file_get_contents('/tmp/linked/styles.css'));
\unlink($target);

$self = new Crafted();
$self->repo = 'non7top/snappy-plugin-manager';
// the archive is the working tree, so its version is whatever was released last
\preg_match("/VERSION\s*=\s*'([\d.]+)'/", \file_get_contents("{$plugin}/index.php"), $match);
$self->version = $match[1];
$self->archive = \file_get_contents('/app/self.tgz');
$self->install("https://github.com/{$self->repo}", $self->repo, $self->version);
$check('updates itself', \is_file("{$plugin}/vendor/autoload.php") && \is_file("{$plugin}/.snappy-plugin-manager.json"));

$errors = $installer->list(\implode("\n", array(
	'https://github.com/owner/..',
	'https://github.com/../etc',
	'https://github.com/owner/repo/../../x',
	'https://github.com/owner/%2e%2e',
	'https://github.com.example.org/owner/repo',
	'http://github.com/owner/repo',
	'https://user@github.com/owner/repo'
)), false);
$check('odd repository URLs refused', 7 === \count($errors['errors'])
	&& !\array_filter($errors['plugins'], fn($p) => $p['configured']));

class Counting extends \SnappyPluginManager\Installer
{
	public array $asked = array();

	protected function get(string $url): string
	{
		// the limit itself is asked every time and costs nothing
		\str_ends_with($url, '/rate_limit') || $this->asked[] = $url;
		return parent::get($url);
	}

	public function api(): array
	{
		return \preg_grep('#^https://api\.#', $this->asked);
	}
}
$counting = new Counting();
$counting->list($config, true, true);
$counting->asked = array();
$counting->list($config, true, true);
$check('the button asks for the feeds only', 1 === \count($counting->asked) && !$counting->api());
$counting->asked = array();
$counting->list($config, true, true, true);
$check('a full refresh asks for the descriptions too', 1 === \count($counting->api()) && 2 === \count($counting->asked));
$counting->asked = array();
$saved = $counting->list($config, true);
$check('saved answers reused', !$counting->asked && $saved['plugins'][0]['versions']);
$counting->install($config, $repo, $version);
$check('installing costs no API request', !$counting->api());
$counting->uninstall('cache-browser');

// repositories that exist only on the fake API get an empty feed
class Listed extends \SnappyPluginManager\Installer
{
	protected function get(string $url): string
	{
		return \preg_match('#^(https://github\.com/non7top/(echo|limited)/releases)\.atom$#', $url, $match)
			? "<link href=\"{$match[1]}\"/>" : parent::get($url);
	}
}
$forget = fn() => \RainLoop\Api::Actions()->Cacher()->Delete('/SnappyPluginManager/https://api.github.com/repos/non7top/echo');

$echo = 'https://github.com/non7top/echo';
$listed = function (string $token) use ($echo, $forget) {
	$forget();
	return (new Listed($token))->list($echo, true, true);
};
$sent = fn(string $token) => $listed($token)['plugins'][0];
$logging = new Listed('ghp_secret');
$forget();
$logging->list($echo, true, true);
$check('token not in the log', $logging->log() && !\str_contains(\implode($logging->log()), 'ghp_secret'));
$check('token sent to the API', 'Bearer ghp_unit' === $sent('ghp_unit')['description']);
$check('no token, no header', '' === $sent('')['description']);

$good = $listed('ghp_unit');
$check('requests left shown with a token', 4999 === $good['rate']['remaining'] && 5000 === $good['rate']['limit']
	&& $good['rate']['token'] && '12:34' === $good['rate']['reset'] && !$good['errors']);
foreach (array('refused token' => 'ghp_bad', 'token with a line break' => "a\r\nX: y") as $case => $token) {
	$result = $listed($token);
	$check("{$case} reported", \str_contains(\implode($result['errors']), 'refused the token'));
	$check("{$case}: continued without it", '' === $result['plugins'][0]['error'] && '' === $result['plugins'][0]['description']
		&& 60 === $result['rate']['limit'] && !$result['rate']['token']);
}

$limited = (new Listed())->list('https://github.com/non7top/limited', true, true)['errors'];
$check('reset time of the limit shown', \str_ends_with(\implode($limited), 'try again after 12:34 UTC'));

if (\is_file(APP_PRIVATE_DATA . 'evil.css') || \is_file('/tmp/evil.css') || \is_dir(APP_PLUGINS_PATH . 'cache-browser') || \glob(APP_PRIVATE_DATA . 'snappy-plugin-manager-*')) {
	echo "FAIL refused package left files behind\n";
	++$failed;
}
echo "DONE\n";
exit($failed ? 1 : 0);
