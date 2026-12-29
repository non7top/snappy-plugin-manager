<?php

class SnappyPluginManagerPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME        = 'Plugin Manager',
		VERSION     = '0.5.0', // x-release-please-version
		RELEASE     = '2026-12-29', // x-release-please-date
		AUTHOR      = 'non7top',
		URL         = 'https://github.com/non7top/snappy-plugin-manager',
		LICENSE     = 'Apache-2.0',
		REQUIRED    = '2.36.0',
		CATEGORY    = 'General',
		DESCRIPTION = 'Install, update and uninstall plugins from GitHub releases, verified with Sigstore.';

	public function Init(): void
	{
		$this->addJs('admin.js', true);
		$this->addTemplate('templates/SnappyPluginManagerSettings.html', true);
		$this->addJsonHook('SpmList', 'DoList');
		$this->addJsonHook('SpmInstall', 'DoInstall');
		$this->addJsonHook('SpmUninstall', 'DoUninstall');
	}

	public function Supported(): string
	{
		if (\PHP_VERSION_ID < 80100) {
			return 'PHP 8.1 or newer is required';
		}
		foreach (['openssl' => 'openssl_verify', 'zlib' => 'gzdecode'] as $name => $function) {
			if (!\function_exists($function)) {
				return "PHP extension {$name} is missing";
			}
		}
		return '';
	}

	protected function configMapping(): array
	{
		return array(
			\RainLoop\Plugins\Property::NewInstance('repos')->SetLabel('GitHub repositories with plugins')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::STRING_TEXT)
				->SetDescription('One https://github.com/owner/repo URL per line')
				->SetDefaultValue(''),
			\RainLoop\Plugins\Property::NewInstance('token')->SetLabel('GitHub token (optional)')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::PASSWORD)
				->SetEncrypted()
				->SetDescription('Raises the limit from 60 to 5000 requests an hour. A fine-grained token for public '
					. 'repositories with no permissions is enough')
		);
	}

	public function DoList(): array
	{
		return $this->run(__FUNCTION__, 'SpmList', fn($installer) => $installer->list(
			(string) $this->Config()->Get('plugin', 'repos', ''),
			!empty($this->jsonParam('check')),
			!empty($this->jsonParam('fresh')),
			!empty($this->jsonParam('all'))
		) +array('version' => self::VERSION));
	}

	public function DoInstall(): array
	{
		return $this->run(__FUNCTION__, 'SpmInstall', function ($installer) {
			$installer->install(
				(string) $this->Config()->Get('plugin', 'repos', ''),
				(string) $this->jsonParam('repo', ''),
				(string) $this->jsonParam('version', ''),
				!empty($this->jsonParam('takeOver'))
			);
			return true;
		});
	}

	public function DoUninstall(): array
	{
		return $this->run(__FUNCTION__, 'SpmUninstall', function ($installer) {
			$installer->uninstall((string) $this->jsonParam('name', ''));
			return true;
		});
	}

	private function run(string $function, string $action, \Closure $work): array
	{
		// SnappyMail checks admin login only for its own "Admin*" actions, not for plugin actions
		$this->Manager()->Actions()->IsAdminLoggined();
		require_once __DIR__ . '/vendor/autoload.php';
		require_once __DIR__ . '/lib/Installer.php';
		$installer = new \SnappyPluginManager\Installer(
			(string) $this->Config()->getDecrypted('plugin', 'token', '')
		);
		try {
			$result = array('data' => $work($installer));
		} catch (\Throwable $e) {
			\SnappyMail\Log::error('snappy-plugin-manager', "{$function}: {$e->getMessage()}");
			$result = array('error' => $e->getMessage());
		}
		$result['log'] = $installer->log();
		return $this->jsonResponse($action, $result);
	}
}
