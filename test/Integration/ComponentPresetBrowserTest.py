# Real TabControl, ModularGrid, ModularDialog, PHP endpoints, ClassMap and JSON SettingsStore.
# Run from the XRM root: python plugin/MissionBayXrm/test/Integration/ComponentPresetBrowserTest.py
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
from urllib.parse import urlparse, parse_qs
import json
import csv
import io
import posixpath
import re
import os
import shutil
import subprocess
import tempfile
import sys

ROOT = Path(__file__).resolve().parents[4]
sys.path.insert(0, str(ROOT / 'plugin/MissionBay/test/Display'))
from ConfigurationOriginGridAssertions import check_origin_grid, check_status_grid, check_enabled_pages, ORIGIN_KEYS, STATUS_KEYS, check_toolbar, check_control_palette, check_selection_export_flow, check_export_popup_alignment, check_vertical_grid_spacing
FIXTURE = Path(__file__).with_name('ComponentPresetBrowserFixture.php')
CATALOGS = ROOT / 'plugin/MissionBay/lang/Administration'
PROFILE_GROUP = 'agent-component-preset'
NATIVE_IDS = {'xrm_read', 'xrm_write', 'xrm_structure'}
READ_ONLY_IDS = NATIVE_IDS | {'time_context', 'base3_qdrant'}


def php(operation, language, data, cache, payload=None):
	return subprocess.check_output(['php', str(FIXTURE), operation, language, str(data), str(cache)], input=json.dumps(payload or {}), text=True)


def call(language, data, cache, payload, deny=False):
	return json.loads(php('json', language, data, cache, {'payload': payload, 'deny': deny}))


def labels(language):
	# Use PHP's actual INI parser, including the plugin's locale-specific values.
	return json.loads(subprocess.check_output(['php', '-r', 'echo json_encode(parse_ini_file($argv[1], true)["missionbay_admin"], JSON_THROW_ON_ERROR);', str(CATALOGS / (language + '.ini'))], text=True))


def export_call(language, data, cache, payload, deny=False):
	return json.loads(php('export', language, data, cache, {'payload': payload, 'deny': deny}))


def export_checks(data, cache, settings):
	before = settings.read_bytes()
	fields = ['id', 'label', 'type', 'enabled', 'capabilities', 'config', 'docks', 'meta']
	request = {'exporter': 'jsonreportexporter', 'scope': 'all', 'fields': fields, 'request': {'page': 99, 'pageSize': 1}}
	result = export_call('en', data, cache, request)
	assert result['status'] == 200, result
	rows = json.loads(result['body'])['rows']
	assert {row['id'] for row in rows} == READ_ONLY_IDS | {'fixture_log', 'custom'}
	assert all(set(row) == set(fields) for row in rows)
	assert next(row for row in rows if row['id'] == 'fixture_log')['config']['scope'] == 'changed'
	selected = dict(request, scope='selected', selectedRowIds=['fixture_log', 'xrm_read'], request={'search':'impossible'})
	assert {row['id'] for row in json.loads(export_call('en', data, cache, selected)['body'])['rows']} == {'fixture_log','xrm_read'}
	filtered = dict(request, scope='filtered', request={'filters':{'fixed':'0'}, 'pageSize':1})
	assert [row['id'] for row in json.loads(export_call('en', data, cache, filtered)['body'])['rows']] == ['custom']
	for invalid in [dict(request, fields=[]), dict(request, fields=['password']), dict(request, exporter='unknown'), dict(request, scope='unknown'), dict(selected, selectedRowIds=[]), dict(selected, selectedRowIds=['missing'])]:
		assert export_call('en', data, cache, invalid)['status'] == 400
	assert export_call('en', data, cache, request, deny=True)['status'] == 403
	assert settings.read_bytes() == before
	stored = json.loads(before)
	stored[PROFILE_GROUP]['mcp_fixture'] = {'label':'=1+2','type':'mcpclientagentresource','enabled':True,'config':{'endpoint':'https://example.invalid','token':'test-secret-never-export','label':'quotes " and slash \\'},'capabilities':['tool'],'docks':[]}
	settings.write_text(json.dumps(stored))
	mcp = dict(request, scope='selected', selectedRowIds=['mcp_fixture'])
	result = export_call('en', data, cache, mcp)
	assert result['status'] == 200, result
	assert 'test-secret-never-export' not in result['body']
	row = json.loads(result['body'])['rows'][0]
	assert row['config']['token'] == '__missionbay_secret_configured__', row
	result = export_call('en', data, cache, dict(mcp, exporter='csvreportexporter', fields=['id','label','config']))
	assert result['status'] == 200, result
	assert 'test-secret-never-export' not in result['body']
	csv_row = list(csv.DictReader(io.StringIO(result['body'])))[0]
	assert csv_row['label'] == "'=1+2" and json.loads(csv_row['config']) == row['config'], csv_row
	stored[PROFILE_GROUP]['missing_schema'] = {'label':'Unknown','type':'not_installed','enabled':True,'config':{'password':'never-export-me'},'capabilities':['tool'],'docks':[]}
	settings.write_text(json.dumps(stored))
	result = export_call('en', data, cache, dict(mcp, selectedRowIds=['missing_schema']))
	assert result['status'] == 400 and 'never-export-me' not in result['body'], result
	settings.write_bytes(before)
	print('Export endpoint: full records, selected/filtered/all, authorization, fields, nested JSON/CSV, formula and secret protection PASS', flush=True)


def backend_checks(data, cache):
	settings = data / 'cnf/settings.json'
	initial = call('en', data, cache, {'mode': 'page'})['body']
	assert {row['preset_id'] for row in initial['data']} == READ_ONLY_IDS | {'fixture_log'}
	assert not settings.exists()
	materialized = json.loads(php('repository-check', 'en', data, cache))
	assert {row['id'] for row in materialized['catalog']} == NATIVE_IDS | {'fixture_log'}
	assert all(row['tools'] > 0 and not row['warnings'] for row in materialized['presets'].values())
	time = materialized['time']
	assert time['preset'] == {'id': 'time_context', 'label': 'Time Context', 'type': 'timememoryagentresource', 'enabled': True, 'capabilities': ['context'], 'config': [], 'docks': [], 'meta': {'description': 'Current date and time for agent context'}, 'fixed': True, 'editable': False}, time
	assert time['ready'] and time['capabilities'] == ['context'] and time['no_stored_preset']
	assert re.fullmatch(r'Current time is .+ \(weekday: [A-Za-z]+\)', time['block']), time
	assert 'time_context' in {row['id'] for row in time['context_catalog']}
	assert time['components'][0]['preset'] == 'time_context' and time['components'][0]['attach_as'] == ['context']
	assert time['excluded'] and time['excluded_materialization'] and time['excluded_profile_rejected']
	assert not settings.exists()
	print('Time Context: exact defaults, context contribution, existing profile, exclusion and no persistence PASS', flush=True)
	qdrant = materialized['qdrant']
	assert qdrant['preset'] == {'id': 'base3_qdrant', 'label': 'BASE3 Qdrant', 'type': 'configuredvectorstoreagentresource', 'enabled': True, 'capabilities': [], 'config': {'service': 'base3_qdrant_vectorstore'}, 'docks': [], 'meta': {'description': 'BASE3 Qdrant'}, 'fixed': True, 'editable': False}, qdrant
	assert qdrant['ready'] and qdrant['capabilities'] == [] and qdrant['index'] and qdrant['config'] == {'service': 'base3_qdrant_vectorstore'} and qdrant['blocked'], qdrant
	assert 'base3_qdrant' in {row['id'] for row in qdrant['catalog']}
	assert qdrant['no_stored_preset'] and qdrant['excluded'] and not settings.exists()
	print('BASE3 Qdrant: discovered fixed preset, exact service reference, lazy runtime rejection and exclusion PASS', flush=True)
	assert 'Duplicate fixed component preset id' in php('duplicate-definition', 'en', data, cache)
	for identifier in READ_ONLY_IDS:
		record = call('en', data, cache, {'mode': 'record', 'id': identifier})['body']['record']
		assert record['fixed'] and not record['editable'] and not record['docks']
		assert record['config'] == ({'service': 'base3_qdrant_vectorstore'} if identifier == 'base3_qdrant' else []), record
		assert not call('en', data, cache, {'mode': 'delete', 'id': identifier.upper()})['body']['ok']
		payload = dict(record, mode='save', old_id=identifier)
		assert not call('en', data, cache, payload)['body']['ok']
		assert not json.loads(php('repository-remove', 'en', data, cache, {'id': identifier}))['ok']
		assert not json.loads(php('repository-save', 'en', data, cache, {'id': identifier, 'preset': record}))['ok']
	assert not settings.exists()
	record = call('en', data, cache, {'mode': 'record', 'id': 'fixture_log'})['body']['record']
	assert record['fixed'] and record['editable'] and record['config']['scope'] == 'fixture'
	payload = dict(record, mode='save', old_id='fixture_log', config_json=json.dumps({'scope': 'changed', 'defaultlevel': 'warning'}))
	assert call('en', data, cache, payload)['body']['ok']
	stored = settings.read_bytes()
	assert call('en', data, cache, {'mode': 'delete', 'id': 'fixture_log'}, deny=True)['status'] == 403
	assert not call('en', data, cache, {'mode': 'delete', 'id': 'fixture_log'})['body']['ok']
	assert not call('en', data, cache, dict(payload, id='renamed'))['body']['ok']
	assert not call('en', data, cache, dict(payload, label='renamed'))['body']['ok']
	assert not call('en', data, cache, dict(payload, old_id=''))['body']['ok']
	assert settings.read_bytes() == stored
	assert call('en', data, cache, {'mode': 'record', 'id': 'fixture_log'})['body']['record']['config']['scope'] == 'changed'
	assert 'fixed' not in json.loads(stored)[PROFILE_GROUP]['fixture_log']
	copy = dict(payload, id='custom', old_id='', label='Custom', fixed=True, editable=False)
	assert call('en', data, cache, copy)['body']['ok']
	custom = call('en', data, cache, {'mode':'record','id':'custom'})['body']['record']
	assert not custom['fixed'] and custom['editable']
	for value, expected in [('0', {'custom'}), ('1', READ_ONLY_IDS | {'fixture_log'}), ('', READ_ONLY_IDS | {'fixture_log', 'custom'})]:
		result = call('en', data, cache, {'mode': 'page', 'filters': {'fixed': value}})['body']
		assert result['total'] == len(expected) and {row['preset_id'] for row in result['data']} == expected
	for direction in ['asc', 'desc']:
		result = call('en', data, cache, {'mode': 'page', 'pageSize': 1, 'sort': [{'key': 'fixed', 'dir': direction}]})['body']
		assert result['total'] == len(READ_ONLY_IDS) + 2 and result['data'][0]['fixed'] is (direction == 'desc')
	assert call('en', data, cache, {'mode': 'page', 'filters': {'fixed': '0', 'enabled': '0'}})['body']['total'] == 0
	result = call('en', data, cache, {'mode': 'page', 'filters': {'fixed': '1'}, 'pageSize': 1, 'page': 2, 'sort': [{'key': 'fixed', 'dir': 'asc'}]})['body']
	assert result['total'] == len(READ_ONLY_IDS) + 1 and result['data'][0]['preset_id'] == sorted(READ_ONLY_IDS | {'fixture_log'})[1]
	assert call('en', data, cache, {'mode': 'page', 'filters': {'fixed': '1'}}, deny=True)['status'] == 403
	assert call('en', data, cache, dict(copy, old_id='custom', enabled=False))['body']['ok']
	check_enabled_pages(lambda p: call('en', data, cache, p)['body'], 'preset_id', 'fixed')
	export_checks(data, cache, settings)
	assert call('en', data, cache, {'mode': 'delete', 'id': 'custom'})['body']['ok']
	settings.write_text(json.dumps({PROFILE_GROUP: {'xrm_read': {'type': 'xrmreadagenttool', 'enabled': False}}}))
	stored = settings.read_bytes()
	assert not call('en', data, cache, {'mode': 'page'})['body']['ok']
	assert settings.read_bytes() == stored
	print('Backend: discovery, real materializer, catalog, editable defaults, identity and denial, legacy collision PASS', flush=True)
	return READ_ONLY_IDS


def run_round(browser, index, language, width, dev, initial_ajax, reverse_css, count, data, cache, fixed, screenshot_dir):
	settings = data / 'cnf/settings.json'
	settings.parent.mkdir(parents=True)
	customs = {'zz-custom-%03d' % i: {'label': 'Custom preset %03d' % i, 'enabled': i % 2 == 0, 'type': 'xrmreadagenttool', 'capabilities': ['tool'], 'config': [], 'docks': []} for i in range(count)}
	settings.write_text(json.dumps({PROFILE_GROUP: customs, 'service-llm': {'test-llm': {'name': 'Fixture LLM', 'serviceType': 'llm', 'driver': 'openai-chat', 'model': 'fixture-model', 'enabled': True}}}))
	text = labels(language)
	context = browser.new_context(viewport={'width': width, 'height': 950})
	page = context.new_page()
	page.set_default_timeout(10000)
	errors = []
	requests = []
	page.on('pageerror', lambda error: errors.append(str(error)))
	assets = ROOT / 'plugin/ClientStack/assets'
	grid = ROOT / 'plugin/ClientStack/dev/ModularGrid/src' if dev else assets / 'modulargrid'
	page.set_content('<html lang="' + language + '"><head></head><body class="embed"><main></main></body></html>')
	styles = [(ROOT / 'plugin/Base3Template/assets/custom/style.css').read_text(), (assets / 'modulardropdown/styles/modulardropdown.css').read_text(), re.sub(r'@import[^;]+;', '', (grid / 'styles/modulargrid.css').read_text()), (assets / 'modulardialog/styles/modulardialog.css').read_text()]
	if reverse_css:
		styles = styles[1:] + styles[:1]
	for css in styles:
		page.add_style_tag(content=css)
	modules = {}
	for folder, name in [(grid, 'modulargrid'), (assets / 'modulardialog', 'modulardialog'), (assets / 'modulardropdown', 'modulardropdown')]:
		for file in folder.rglob('*.js'):
			key = name + '/' + file.relative_to(folder).as_posix()
			def replace(match):
				return match[1] + match[2] + '@fixture/' + posixpath.normpath(posixpath.join(posixpath.dirname(key), match[3])) + match[2]
			modules['@fixture/' + key] = re.sub(r'(\bfrom\s+|\bimport\s*)([\'"])(\.[^\'"\n]+)\2', replace, file.read_text())
	urls = page.evaluate('''sources => {
		const imports = {};
		for (const [id, source] of Object.entries(sources)) imports[id] = URL.createObjectURL(new Blob([source], {type:'text/javascript'}));
		const map = document.createElement('script');
		map.type = 'importmap';
		map.textContent = JSON.stringify({imports});
		document.head.append(map);
		return imports;
	}''', modules)
	def fragment(operation, payload=None):
		html = php(operation, language, data, cache, payload)
		html = re.sub(r'<link\b[^>]*>', '', html)
		for name in ['modulargrid', 'modulardialog']:
			html = re.sub(r'assets/ClientStack/' + name + r'/index\.js\?t=[a-f0-9]+', urls['@fixture/' + name + '/index.js'], html)
		# The application normally runs at an HTTP origin. The test stays on about:blank
		# and transports the actual PHP endpoint responses without a network connection.
		return html.replace('"?name=', '"https://fixture.invalid/?name=')
	def fixture_fetch(source, url, method, body):
		url = urlparse(url)
		assert url.netloc == 'fixture.invalid', url
		if url.path.startswith('/tabs/'):
			return [200, fragment(url.path.split('/')[-1])]
		query = parse_qs(url.query)
		name = query['name'][0]
		if name == 'agentcomponentpresetadmindisplay':
			payload = json.loads(body)
			requests.append(payload)
			if query.get('out') == ['export']:
				result = export_call(language, data, cache, payload)
				return [result['status'], result['body']]
			result = call(language, data, cache, payload)
		elif name == 'llmconfigdisplay':
			params = {key: values[-1] for key, values in parse_qs(body or '', keep_blank_values=True).items()}
			params.update({key: values[-1] for key, values in query.items()})
			result = json.loads(php('llm-json', language, data, cache, {'payload': params}))
		else:
			raise AssertionError(name)
		return [result['status'], json.dumps(result['body'])]
	page.expose_binding('fixtureFetch', fixture_fetch)
	page.evaluate('''() => {
		window.copiedRecords = []; window.failClipboard = false;
		Object.defineProperty(navigator, 'clipboard', {configurable: true, value: {writeText: async text => { if (window.failClipboard) throw new Error('clipboard denied'); window.copiedRecords.push(text); }}});
		window.fetch = async (url, options = {}) => {
			if (options.signal?.aborted) throw new DOMException('Aborted', 'AbortError');
			const [status, body] = await window.fixtureFetch(new URL(url, "https://fixture.invalid/").href, options.method || 'GET', options.body == null ? null : String(options.body));
			if (options.signal?.aborted) throw new DOMException('Aborted', 'AbortError');
			return new Response(body, {status});
		};
	}''')
	try:
		page.evaluate('''html => {
			const template = document.createElement('template');
			template.innerHTML = html;
			const scripts = [...template.content.querySelectorAll('script')];
			for (const script of scripts) script.remove();
			document.querySelector('main').append(template.content);
			for (const source of scripts) {
				const script = document.createElement('script');
				script.textContent = source.textContent;
				document.querySelector('main').append(script);
			}
		}''', fragment('tab', {'active': 'llms', 'ajax': initial_ajax}))
		panel = page.locator('[data-base3-tab-panel]')
		llm_grid = page.locator('.llm-config-admin .mg-table')
		expect(llm_grid).to_be_visible()
		check_vertical_grid_spacing(page.locator('.llm-config-admin'))
		if screenshot_dir:
			page.screenshot(path=str(screenshot_dir / f'{index:02}-llm.png'))
		def switch(name):
			page.locator('.base3-tab-control-primary-bar [data-base3-tab-target="' + name + '"]').first.click()
			expect(panel).to_have_count(1)
			expect(panel).to_have_attribute('data-base3-tab-target', name)
			expect(page.locator('[data-base3-tab-control]')).to_have_attribute('aria-busy', 'false')
		def ready():
			expect(page.locator('[data-preset-grid] .mg-table')).to_be_visible()
			expect(page.locator('[data-preset-grid] tbody tr.mg-row').first).to_be_visible()
		def row(identifier):
			return page.locator('[data-preset-grid] tbody tr.mg-row').filter(has=page.locator('.agent-component-preset-step5-cell-sub', has_text=re.compile(r'^' + re.escape(identifier) + r'(?: · .*)?$'))).first
		def menu(identifier):
			trigger = row(identifier).locator('.mg-row-actions-trigger')
			# A grid append may replace a row between actions; locator.click resolves the current row.
			trigger.click()
			items = page.locator('.mg-row-action-button:visible')
			expect(items.first).to_be_visible()
			return trigger, items
		def check_fixed():
			for identifier in sorted(fixed):
				trigger, items = menu(identifier)
				assert items.all_text_contents() == [text['open_preset'], text['duplicate_preset'], text['copy_to_clipboard']], (identifier, items.all_text_contents())
				trigger.click()
		switch('presets')
		ready()
		check_origin_grid(page, page.locator('[data-preset-grid]'), 'fixed', 'preset_id', '.agent-component-preset-step5-cell-stack > .agent-component-preset-step5-cell-sub', fixed | {'fixture_log'}, {'fixture_log'}, count, text, requests)
		check_status_grid(page, page.locator('[data-preset-grid]'), 'fixed', 'preset_id', len(fixed) + 1 + (count + 1) // 2, count // 2, text, requests)
		check_toolbar(page, page.locator('[data-preset-grid]'), urls['@fixture/modulargrid/index.js'], text['reload'], 'preset_id', 'boxes', text['add_preset'])
		root = page.locator('[data-preset-grid]')
		assert root.locator('.mg-layout-root > .mg-zone').evaluate_all('(zones) => zones.map(z => z.dataset.zone)') == ['toolbar', 'filters', 'footerInfo']
		assert root.locator('.mg-bulk-actions').evaluate('(node) => node.closest(".mg-zone").dataset.zone') == 'toolbar'
		assert root.locator('thead th').first.get_attribute('data-mg-column-key') == '__mg_selection__'
		export = root.locator('.mg-export-button')
		expect(export).to_be_visible()
		assert export.evaluate('(node) => node.closest(".mg-zone").dataset.zone') == 'toolbar'
		assert export.evaluate('(node) => getComputedStyle(node).backgroundColor') == 'rgb(25, 135, 84)'
		assert export.evaluate('(node) => node.closest("details").parentElement.lastElementChild === node.closest("details")')
		check_control_palette(root, text['reload'])
		check_selection_export_flow(root)
		copy = root.get_by_role('button', name=text['copy_selected_entries'], exact=True)
		clear = root.get_by_role('button', name=text['clear_selection'], exact=True)
		expect(copy).to_have_count(0)
		expect(clear).to_have_count(0)
		expect(root.locator('.mg-bulk-actions')).to_have_count(1)
		expect(root.locator('.mg-bulk-actions [role="status"]')).to_have_text(text['cs_grid_noSelection'])
		row('xrm_read').locator('.mg-selection-toggle input').check()
		row('fixture_log').locator('.mg-selection-toggle input').check()
		expect(copy).to_be_enabled()
		expect(root.locator('.mg-bulk-actions > button')).to_have_count(2)
		assert root.locator('.mg-bulk-actions').evaluate('(node) => getComputedStyle(node).borderTopWidth') == '1px'
		assert root.locator('.mg-bulk-actions').evaluate('(node) => node.tagName') == 'DIV' 
		check_selection_export_flow(root)
		copy.click()
		confirm = root.locator('.mg-bulk-actions').get_by_role('button', name=text['copied'], exact=True)
		expect(confirm).to_be_visible()
		assert confirm.locator('svg').count() == 1
		expect(copy).to_be_visible(timeout=4000)
		page.wait_for_function('window.copiedRecords.length === 1')
		assert {rec['id'] for rec in json.loads(page.evaluate('window.copiedRecords[0]'))} == {'xrm_read', 'fixture_log'}
		export.click()
		menu_export = page.locator('.mg-export-menu:visible')
		check_export_popup_alignment(export, menu_export)
		with page.expect_download() as downloaded:
			menu_export.locator('.mg-export-run-button').click()
		assert downloaded.value.suggested_filename == 'component-presets.json'
		assert {rec['id'] for rec in json.loads(Path(downloaded.value.path()).read_text())['rows']} == {'xrm_read', 'fixture_log'}
		if menu_export.is_visible(): export.click()
		clear.click()
		expect(copy).to_have_count(0)
		expect(clear).to_have_count(0)
		expect(root.locator('.mg-bulk-actions')).to_have_count(1)
		expect(root.locator('.mg-bulk-actions [role="status"]')).to_have_text(text['cs_grid_noSelection'])
		trigger, items = menu('xrm_read')
		assert page.locator('.mg-row-actions-list:visible .mg-row-actions-section').count() == 2
		separator = page.locator('.mg-row-actions-list:visible .mg-menu-section-divider[role="separator"]')
		expect(separator).to_have_count(1)
		assert separator.bounding_box()['height'] == 1 and separator.bounding_box()['width'] > 10
		items.filter(has_text=text['copy_to_clipboard']).click()
		page.wait_for_function('window.copiedRecords.length === 2')
		assert json.loads(page.evaluate('window.copiedRecords[1]'))['id'] == 'xrm_read'
		page.evaluate('window.failClipboard = true')
		trigger, items = menu('xrm_read')
		items.filter(has_text=text['copy_to_clipboard']).click()
		expect(page.locator('[data-preset-output]')).to_contain_text(text['preset_export_clipboard_failed'])
		assert page.evaluate('window.copiedRecords.length') == 2
		page.evaluate('window.failClipboard = false')
		export.click()
		menu_export.locator('.mg-export-tab').filter(has_text=text['export_tab_format']).click()
		menu_export.get_by_text('CSV', exact=True).click()
		menu_export.locator('.mg-export-tab').filter(has_text=text['export_tab_data']).click()
		menu_export.get_by_text(text['export_scope_all'], exact=True).click()
		menu_export.locator('.mg-export-tab').filter(has_text=text['export_tab_fields']).click()
		fields = menu_export.locator('.mg-export-field-list input')
		for i in range(1, fields.count()): fields.nth(i).uncheck()
		with page.expect_download() as downloaded:
			menu_export.locator('.mg-export-run-button').click()
		assert downloaded.value.suggested_filename == 'component-presets.csv'
		csv_rows = list(csv.DictReader(io.StringIO(Path(downloaded.value.path()).read_text())))
		assert len(csv_rows) == count + len(fixed) + 1 and all(set(rec) == {'id'} for rec in csv_rows)
		if menu_export.is_visible(): export.click()
		if screenshot_dir: page.screenshot(path=str(screenshot_dir / f'{index:02}-export.png'))

		check_fixed()
		trigger, items = menu('time_context')
		items.filter(has_text=text['open_preset']).click()
		time_dialog = page.locator('.agent-component-preset-step5-dialog.md-open')
		expect(time_dialog.locator('[name="id"]')).to_have_value('time_context')
		expect(time_dialog.locator('[data-md-button="save"]')).to_have_count(0)
		expect(time_dialog.locator('[data-md-button="delete-current-preset"]')).to_have_count(0)
		time_dialog.locator('.md-close-button').click()
		if screenshot_dir:
			trigger, items = menu('xrm_read')
			page.screenshot(path=str(screenshot_dir / f'{index:02}-fixed-menu.png'))
			trigger.click()
		trigger, items = menu('xrm_read')
		items.filter(has_text=text['open_preset']).click()
		dialog = page.locator('.agent-component-preset-step5-dialog.md-open')
		expect(dialog).to_be_visible()
		expect(dialog.locator('[name="id"]')).to_be_disabled()
		expect(dialog.locator('[data-md-button="save"]')).to_have_count(0)
		expect(dialog.locator('[data-md-button="delete-current-preset"]')).to_have_count(0)
		dialog.locator('.md-close-button').click()
		trigger, items = menu('fixture_log')
		assert items.all_text_contents() == [text['edit_preset'], text['duplicate_preset'], text['copy_to_clipboard']]
		items.filter(has_text=text['edit_preset']).click()
		expect(dialog).to_be_visible()
		assert dialog.locator('[name="id"]').evaluate('(node) => node.readOnly')
		expect(dialog.locator('[name="type"]')).to_be_disabled()
		expect(dialog.locator('[data-md-button="delete-current-preset"]')).to_have_count(0)
		expect(dialog.locator('[data-md-button="save"]')).to_be_visible()
		scope = dialog.locator('[data-preset-config-fields] input[type="text"]').first
		expect(scope).to_have_value('fixture')
		scope.fill('changed')
		dialog.locator('[data-md-button="save"]').click()
		expect(dialog).to_have_count(0)
		assert json.loads(settings.read_text())[PROFILE_GROUP]['fixture_log']['config']['scope'] == 'changed'
		trigger, items = menu('xrm_read')
		items.filter(has_text=text['duplicate_preset']).click()
		expect(dialog.locator('[name="id"]')).to_have_value('xrm_read_copy')
		expect(dialog.locator('[name="id"]')).to_be_editable()
		dialog.locator('[data-md-button="save"]').click()
		expect(dialog).to_have_count(0)
		expect(row('xrm_read_copy')).to_be_visible()
		trigger, items = menu('xrm_read_copy')
		assert items.all_text_contents() == [text['edit_preset'], text['duplicate_preset'], text['delete_preset'], text['copy_to_clipboard']]
		items.filter(has_text=text['delete_preset']).click()
		page.locator('.md-open [data-md-button="cancel"]').click()
		expect(row('xrm_read_copy')).to_be_visible()
		trigger, items = menu('xrm_read_copy')
		items.filter(has_text=text['delete_preset']).click()
		page.locator('.md-open [data-md-button="confirm"]').click()
		expect(row('xrm_read_copy')).to_have_count(0)
		assert not any(item.get('mode') == 'delete' and item.get('id') in fixed for item in requests)
		trigger, items = menu('xrm_read')
		items.filter(has_text=text['open_preset']).click()
		expect(dialog).to_be_visible()
		old_root = page.locator('.agent-component-preset-step5-shell').get_attribute('id')
		page.locator('.base3-tab-control-primary-bar [data-base3-tab-target="llms"]').first.evaluate('(node) => node.click()')
		expect(llm_grid).to_be_visible()
		expect(dialog).to_have_count(0)
		switch('presets')
		ready()
		assert page.locator('.agent-component-preset-step5-shell').get_attribute('id') != old_root
		check_fixed()
		assert not errors, errors
		print(f'Round {index:02}: {language}, {width}px, {"dev" if dev else "assets"}, {count} custom presets, real tab re-entry PASS', flush=True)
	finally:
		context.close()


with tempfile.TemporaryDirectory(prefix='missionbay-preset-test-') as tmp:
	tmp = Path(tmp)
	cache = tmp / 'cache'
	cache.mkdir()
	fixed = backend_checks(tmp / 'backend', cache)
	for catalog in sorted(CATALOGS.glob('*.ini')):
		assert all(labels(catalog.stem)[k].strip() for k in ['open_preset','preset_mutation_protected','preset_no_configuration_schema'] + ORIGIN_KEYS + STATUS_KEYS + ['export_scope_selected','export_scope_filtered','export_scope_all','export_tab_format','export_tab_data','export_tab_fields','export_run','export_failed','preset_export_clipboard_failed','preset_select_loaded','embedding_inventory_in_progress','embedding_inventory_last_completed']), catalog
	for catalog in sorted((ROOT / 'plugin/MissionBay/lang/AgentResourceTypes').glob('*.ini')):
		translated = json.loads(subprocess.check_output(['php', '-r', 'echo json_encode(parse_ini_file($argv[1], true)["timememoryagentresource"], JSON_THROW_ON_ERROR);', str(catalog)], text=True))
		assert all(translated[key].strip() for key in ['label', 'preset_label', 'description']), catalog
	print('New action and status translations: all catalogs PASS', flush=True)
	screenshot_dir = Path(os.environ['PRESET_BROWSER_SCREENSHOTS']) if 'PRESET_BROWSER_SCREENSHOTS' in os.environ else None
	if screenshot_dir:
		screenshot_dir.mkdir(parents=True, exist_ok=True)
	with sync_playwright() as pw:
		browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM', shutil.which('chromium') or 'chromium'), headless=True, args=['--no-sandbox', '--disable-dev-shm-usage'])
		try:
			for i in [int(round_number) - 1 for round_number in os.environ.get('PRESET_BROWSER_ROUNDS', '1,2,3,4,5,6,7,8,9,10').split(',')]:
				run_round(browser, i + 1, 'en' if i % 2 == 0 else 'de', [1440, 900, 768, 390, 1280][i % 5], i % 2 == 1, i % 3 != 0, i % 2 == 1, [1, 3, 0, 120, 2][i % 5], tmp / f'round-{i}', cache, fixed, screenshot_dir)
		finally:
			browser.close()
