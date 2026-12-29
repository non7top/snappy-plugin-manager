(rl => {
	if (!rl) {
		return;
	}

	const newer = (a, b) => 0 < a.localeCompare(b, undefined, { numeric: true });

	class SnappyPluginManagerAdminSettings {
		constructor() {
			// the two groups never change; a loop that rebuilds them loses one
			this.groups = [['Plugins', 'plugin'], ['Themes', 'theme']]
				.map(([title, type]) => ({ title, type, items: ko.observableArray(), page: this }));
			this.errors = ko.observableArray();
			this.warnings = ko.observableArray();
			this.log = ko.observableArray();
			// keeps the newest line in view; waits for the text to be drawn
			this.log.subscribe(() => setTimeout(() => {
				const window = document.querySelector('.spm-log');
				window && (window.scrollTop = window.scrollHeight);
			}));
			this.version = ko.observable('');
			this.rate = ko.observable('');
			this.busy = ko.observable(false);
			this.checked = ko.observable(false);
		}

		onShow() {
			this.load(this.checked());
		}

		check() {
			this.load(true, true);
		}

		refresh() {
			this.load(true, true, true);
		}

		// only the buttons ask GitHub again, the server remembers the answers
		load(check, fresh, all) {
			this.request('SpmList', { check: check ? 1 : 0, fresh: fresh ? 1 : 0, all: all ? 1 : 0 }, data => {
				this.checked(check);
				this.version(data.version);
				const rate = data.rate;
				this.rate(!rate ? '' : 'GitHub requests left: ' + rate.remaining + ' of ' + rate.limit
					+ (rate.token ? ' with the token' : ' without a token') + ', resets at ' + rate.reset + ' UTC');
				this.errors(data.errors);
				const rows = data.plugins.map(plugin => this.row(plugin));
				this.groups.forEach(group => group.items(rows.filter(row => row.type === group.type)));
			});
		}

		row(plugin) {
			const version = ko.observable(plugin.versions[0]),
				installed = plugin.installed,
				update = plugin.managed && plugin.versions.length > 0 && newer(plugin.versions[0], installed);
			return Object.assign(plugin, {
				version,
				update,
				// own text colour too, so it reads on light and dark admin themes
				tint: !plugin.managed || !plugin.versions.length ? {}
					: { background: update ? '#cfe2ff' : '#d4edda', color: '#222' },
				url: 'https://github.com/' + plugin.repo,
				status: !plugin.configured ? 'repository is not in the list'
					: plugin.foreign ? 'installed by other means, not managed'
					: plugin.error ? plugin.error
					: !plugin.checked ? ''
					: !plugin.versions.length ? 'no installable release'
					: !installed ? 'not installed'
					: update ? 'update available'
					: 'up to date',
				canInstall: (!plugin.foreign || plugin.adoptable) && plugin.versions.length > 0,
				label: ko.computed(() => plugin.foreign ? 'Take over'
					: !installed ? 'Install'
					: newer(version() || '', installed) ? 'Update'
					: version() === installed ? 'Reinstall'
					: 'Downgrade')
			});
		}

		install(plugin) {
			if (plugin.foreign && !confirm('Replace the installed ' + plugin.name + ' with release '
				+ plugin.version() + ' from ' + plugin.repo + '? Local changes to its files are lost.')) {
				return;
			}
			this.warnings([]);
			this.request('SpmInstall', { repo: plugin.repo, version: plugin.version(), takeOver: plugin.foreign ? 1 : 0 },
				warnings => {
					// this tab still runs the old version of the manager's page
					if ('snappy-plugin-manager' === plugin.name) {
						location.reload();
						return;
					}
					this.warnings(warnings);
					this.load(true);
				});
		}

		uninstall(plugin) {
			if (confirm('Uninstall ' + plugin.name + '?')) {
				this.request('SpmUninstall', { name: plugin.name }, () => this.load(this.checked()));
			}
		}

		request(action, params, done) {
			if (this.busy()) {
				return;
			}
			this.busy(true);
			rl.pluginRemoteRequest((iError, response) => {
				this.busy(false);
				const result = response?.Result;
				// kept across actions, so an install stays readable after the list reloads
				this.log(this.log().concat(result?.log || []).slice(-200));
				if (iError || !result) {
					this.errors(['Request failed' + (iError ? ' (' + iError + ')' : '')]);
				} else if (result.error) {
					this.errors([result.error]);
				} else {
					done(result.data);
				}
			}, action, params, 300000);
		}
	}

	rl.addSettingsViewModelForAdmin(SnappyPluginManagerAdminSettings, 'SnappyPluginManagerSettings',
		'Plugin Manager', 'plugin-manager');
})(window.rl);
