const puppeteer = require('/project/node_modules/puppeteer');

const URL = 'http://web:8000/?admin';
const sleep = ms => new Promise(r => setTimeout(r, ms));
const [password, mode] = process.argv.slice(2);
let failed = 0;
const check = (name, ok, extra = '') => {
	ok || ++failed;
	console.log(`${ok ? 'PASS' : 'FAIL'} ${name} ${extra}`);
};
const row = (page, name) => page.evaluate(n => {
	const tr = document.querySelector(`tr[data-plugin="${n}"]`);
	const shown = s => null !== tr.querySelector(s).offsetParent;
	return tr && {
		status: tr.querySelector('.spm-status').textContent,
		installed: tr.querySelector('.spm-installed').textContent,
		text: tr.textContent,
		install: shown('.spm-install') && tr.querySelector('.spm-install').textContent,
		uninstall: shown('.spm-uninstall')
	};
}, name);
const waitRow = async (page, name, test, timeout = 200000) => {
	for (const end = Date.now() + timeout; Date.now() < end; await sleep(500)) {
		const data = await row(page, name);
		if (data && test(data)) {
			return data;
		}
	}
	const errors = await page.evaluate(() => [...document.querySelectorAll('.spm-error')].map(e => e.textContent));
	await page.screenshot({ path: `/shots/${mode}.png` });
	throw new Error(`timeout on ${name}: ${JSON.stringify(await row(page, name))} ${errors.join('; ')}`);
};

(async () => {
	const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'] });
	try {
		const page = await browser.newPage();
		page.on('pageerror', e => console.log('page error:', e.message));
		page.on('dialog', d => d.accept());
		await page.goto(URL, { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('input[type=password]', { visible: true });

		// plugin actions are reachable from outside the admin panel, so they must check the login themselves
		const denied = await page.evaluate(async () => {
			const token = rl.settings.app('token');
			const response = await fetch('/?/Json/&q[]=/0/', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-SM-Token': token },
				body: JSON.stringify({ Action: 'PluginSpmUninstall', name: 'yandex-smartcaptcha' })
			});
			return response.json();
		});
		check('refused without admin login', !denied.Result && 102 === denied.code, JSON.stringify(denied));

		await page.type('input[name=Login], input[name=Email], input[type=text]', 'admin');
		await page.type('input[type=password]', password);
		await page.keyboard.press('Enter');
		await sleep(3000);
		if ('token' === mode) {
			const admin = (Action, params) => page.evaluate(async body => {
				// SnappyMail's own admin actions exist only under ?admin
				const response = await fetch('/?admin/Json/&q[]=/0/', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-SM-Token': rl.settings.app('token') },
					body: JSON.stringify(body)
				});
				return response.json();
			}, { Action, ...params });
			const id = 'snappy-plugin-manager',
				repos = 'https://github.com/non7top/echo';
			await admin('AdminPluginSettingsUpdate', { id, settings: { repos, token: 'ghp_bad' } });
			await page.goto(URL + '#/plugin-manager', { waitUntil: 'domcontentloaded' });
			await page.waitForSelector('.spm-error');
			const shown = await page.evaluate(() => [document.querySelector('.spm-error').textContent,
				document.querySelector('.spm-rate').textContent]);
			check('refused token shown, limit of no token', /refused the token/.test(shown[0])
				&& /of 60 without a token/.test(shown[1]), shown.join(' | '));
			const saved = await admin('AdminPluginSettingsUpdate', { id, settings: { repos, token: 'ghp_endtoend' } });
			check('token saved', true === saved.Result, JSON.stringify(saved));
			const loaded = await admin('AdminPluginLoad', { id });
			check('token not sent back to the browser', loaded.Result?.config?.some(p => 'token' === p.name)
				&& !JSON.stringify(loaded).includes('ghp_endtoend'), JSON.stringify(loaded.Result?.config));
			const list = await admin('PluginSpmList', { check: 1, fresh: 1 });
			check('saved token used', 'Bearer ghp_endtoend' === list.Result?.data?.plugins[0].description, JSON.stringify(list));
			await browser.close();
			process.exit(failed ? 1 : 0);
		}
		await page.goto(URL + '#/plugin-manager', { waitUntil: 'domcontentloaded' });
		await page.waitForSelector('tr[data-plugin]');
		await page.waitForSelector('.spm-check:not([disabled])', { visible: true });
		check('hint before the check', await page.$eval('.spm-hint', e => null !== e.offsetParent));
		check('log window shown from the start', await page.$eval('.spm-log',
			e => null !== e.offsetParent && 'auto' === getComputedStyle(e).overflowY && e.clientHeight > 100));
		const listed = type => page.$eval(`div[data-type="${type}"]`, e => ({
			names: [...e.querySelectorAll('tr[data-plugin]')].map(tr => tr.dataset.plugin),
			empty: null !== e.querySelector('.spm-none').offsetParent
		}));
		const [plugins, themes] =[await listed('plugin'), await listed('theme')];
		check('plugins and themes listed apart', plugins.names.includes('cache-browser') && !plugins.empty
			&& !themes.names.length && themes.empty, JSON.stringify([plugins, themes]));
		await page.click('.spm-check');
		const version = await page.$eval('.spm-version', e => e.textContent);
		check('own version shown', /^\d+\.\d+\.\d+$/.test(version), version);

		await page.waitForSelector('.spm-hint', { hidden: true, timeout: 200000 });
		const rate = await page.$eval('.spm-rate', e => e.textContent);
		check('requests left shown', /left: 59 of 60 without a token/.test(rate), rate);

		if ('install' === mode) {
			const fresh = await waitRow(page, 'cache-browser', r => 'not installed' === r.status);
			check('release offered', 'Install' === fresh.install && !fresh.uninstall);
			check('repository description shown', /SnappyMail/i.test(fresh.text), fresh.text.replace(/\s+/g, ' '));
			const foreign = await row(page, 'yandex-smartcaptcha');
			check('plugin installed by hand is left alone', /not managed/.test(foreign.status)
				&& [false, 'Take over'].includes(foreign.install) && !foreign.uninstall);
			const colour = await page.$eval('.spm-refresh', e => getComputedStyle(e).backgroundColor);
			const [r, g, b] = colour.match(/\d+/g).map(Number);
			check('full refresh button is reddish orange', r > 200 && g > 40 && g < 100 && b < 60, colour);
			await page.click('.spm-refresh');
			await page.waitForSelector('.spm-check:not([disabled])', { timeout: 200000 });
			const widths = await page.$$eval('div[data-type] table', tables => tables.map(t =>
				[...t.querySelectorAll('th')].map(th => Math.round(th.getBoundingClientRect().width)).join()));
			check('both tables have the same columns', 2 === widths.length && widths[0] === widths[1], widths.join(' | '));
			const spilling = await page.$$eval('tr[data-plugin] select', all => all.filter(e => e.offsetParent
				&& e.getBoundingClientRect().right > e.closest('td').getBoundingClientRect().right).length);
			check('release lists stay inside their column', 0 === spilling, String(spilling));
			check('full refresh lists releases', 'Install' === (await row(page, 'cache-browser')).install);
			await page.click('tr[data-plugin="cache-browser"] .spm-install');
			const done = await waitRow(page, 'cache-browser', r => 'up to date' === r.status);
			check('installed and verified', !!done.installed && done.uninstall, done.installed);
			const log = await page.$eval('.spm-log', e => e.offsetParent && e.textContent);
			check('steps shown', /Archive downloaded[\s\S]*Checking the Sigstore attestation[\s\S]*Attestation verified[\s\S]*Installed plugin/
				.test(log), log);
			check('actions framed in the log',
				/= Force full refresh: start =[\s\S]*= Force full refresh: end =[\s\S]*= Install cache-browser [\d.]+: start =[\s\S]*Attestation verified[\s\S]*= Install cache-browser [\d.]+: end =/
					.test(log), log);

			// the install is faked: only what the page does afterwards is tested
			await page.setRequestInterception(true);
			page.on('request', r => (r.postData() || '').includes('PluginSpmInstall')
				? r.respond({ contentType: 'application/json', body: '{"Result":{"data":[],"log":[]}}' })
				: r.continue());
			await page.evaluate(() => {
				window.stale = true;
				ko.dataFor(document.querySelector('.spm-log'))
					.install({ name: 'snappy-plugin-manager', repo: 'x', foreign: false, version: () => '9.9.9' });
			});
			const reloaded = await page.waitForFunction(() => !window.stale, { timeout: 30000 })
				.then(() => true, () => false);
			check('page reloaded after updating itself', reloaded);
		} else if ('takeover' === mode) {
			const byHand = await waitRow(page, 'cache-browser', r => 'Take over' === r.install);
			check('take over offered', /not managed/.test(byHand.status) && !byHand.uninstall);
			await page.click('tr[data-plugin="cache-browser"] .spm-install');
			const done = await waitRow(page, 'cache-browser', r => 'up to date' === r.status);
			check('taken over', !!done.installed && done.uninstall, done.installed);
			await page.click('tr[data-plugin="cache-browser"] .spm-uninstall');
			await waitRow(page, 'cache-browser', r => 'not installed' === r.status);
		} else {
			const old = await waitRow(page, 'cache-browser', r => 'update available' === r.status);
			check('update offered', 'Update' === old.install);
			const marks = await page.$$eval('tr[data-plugin]', rows => rows.map(tr => [tr.dataset.plugin,
				getComputedStyle(tr.querySelector('.spm-status')).backgroundColor,
				getComputedStyle(tr.querySelector('td')).boxShadow]));
			const marked = marks.filter(([, colour, bar]) => 'rgb(11, 94, 215)' === colour && 'none' !== bar);
			check('only the outdated row is marked', 1 === marked.length && 'cache-browser' === marked[0][0],
				JSON.stringify(marks));
			const tint = name => page.$eval(`tr[data-plugin="${name}"] select`, e => getComputedStyle(e).backgroundColor);
			check('release tinted blue while an update waits', 'rgb(207, 226, 255)' === await tint('cache-browser'));
			const stripes = await page.$$eval('div[data-type="plugin"] tbody tr', rows => rows.slice(0, 2)
				.map(tr => getComputedStyle(tr.querySelector('td')).backgroundColor));
			check('rows alternate', 2 === stripes.length && stripes[0] !== stripes[1], stripes.join(' | '));
			await page.screenshot({ path: '/shots/update.png' });
			await page.click('tr[data-plugin="cache-browser"] .spm-install');
			const done = await waitRow(page, 'cache-browser', r => 'up to date' === r.status);
			check('updated', '0.0.1' !== done.installed, done.installed);
			check('release tinted green when up to date', 'rgb(212, 237, 218)' === await page.$eval(
				'tr[data-plugin="cache-browser"] select', e => getComputedStyle(e).backgroundColor));
			await page.screenshot({ path: '/shots/list.png' });
			await page.click('tr[data-plugin="cache-browser"] .spm-uninstall');
			const gone = await waitRow(page, 'cache-browser', r => 'not installed' === r.status);
			check('uninstalled', !gone.installed && !gone.uninstall);
		}
	} catch (e) {
		check(mode, false, e.message);
	}
	await browser.close();
	process.exit(failed ? 1 : 0);
})();
