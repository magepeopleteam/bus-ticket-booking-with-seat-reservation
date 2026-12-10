/*
 * Every field of a boarding / dropping group added with "Add More Point" carries that group's id.
 *
 * WBTM_Settings::save reads each column of a group (point, time, gate, landmark, map URL and
 * add-on fields such as the PRO fee) as $_POST[<field>][<group id>]. The add-group handler
 * used to re-key only the point and time, so from the second group added in one session the
 * gate / landmark / map / fee inputs still carried an earlier group's id and were lost on save.
 *
 * The group markup is rendered by the real WBTM_Settings_Pickup_Point methods (WordPress
 * functions stubbed); an add-on cell is printed through the *_item_fields hooks like PRO does.
 *
 * Also: every field in a row carries its own label (the rows used to rely on placeholders the
 * narrow columns cut to "Gat / Lan / Map"), pickup rows get the two-line class that puts
 * gate / landmark / map URL on their own line, and a group labels its boarding / dropping
 * point for the stacked narrow-screen layout.
 *
 * npm install --prefix /tmp/wbtm-filter-qa jsdom@26 --ignore-scripts
 * NODE_PATH=/tmp/wbtm-filter-qa/node_modules node --test tests/point-group-rekey.test.cjs
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const plugin = path.resolve(__dirname, '..');
const jquery = path.resolve(plugin, '../../../wp-includes/js/jquery/jquery.min.js');

const markup = JSON.parse(execFileSync('php', ['-r', `
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function do_action($hook, ...$args) {
    if ($hook === 'wbtm_pickup_point_item_fields') { echo '<td><label><span class="wbtm_point_label">Fee</span><input name="wbtm_pickup_fee[' . $args[0] . '][]"></label></td>'; }
    if ($hook === 'wbtm_drop_off_point_item_fields') { echo '<td><label><span class="wbtm_point_label">Fee</span><input name="wbtm_drop_off_fee[' . $args[0] . '][]"></label></td>'; }
}
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_attr_e($v, $d = '') { echo esc_attr($v); }
function esc_html_e($v, $d = '') { echo esc_html($v); }
function esc_html__($v, $d = '') { return esc_html($v); }
function __($v, $d = '') { return $v; }
class WBTM_Translations { public static function __callStatic($name, $args) { return $name; } }
class WBTM_Custom_Layout {
    public static function add_new_button($text, $class = 'wbtm_add_item', ...$rest) { echo '<button type="button" class="' . $class . '">' . $text . '</button>'; }
    public static function move_remove_button() {}
}
require ${JSON.stringify(path.join(plugin, 'admin/settings/WBTM_Settings_Pickup_Point.php'))};
$s = new WBTM_Settings_Pickup_Point();
$points = array('Patong', 'Kata');
$stops  = array('Paris', 'Frankfurt', 'Hamburg');
$out = array();
ob_start(); $s->bp_point_item($points, $stops, array('bp_point' => 'Paris', 'pickup_info' => array(array('pickup_point' => 'Patong', 'time' => '07:00', 'gate' => 'Lobby')))); $out['pickup_existing'] = ob_get_clean();
ob_start(); $s->bp_point_item($points, $stops); $out['pickup_template'] = ob_get_clean();
ob_start(); $s->dp_point_item($points, $stops, array('dp_point' => 'Paris', 'drop_off_info' => array(array('drop_off_point' => 'Kata', 'time' => '18:00')))); $out['drop_existing'] = ob_get_clean();
ob_start(); $s->dp_point_item($points, $stops); $out['drop_template'] = ob_get_clean();
echo json_encode($out);
`], { cwd: plugin }).toString());

async function page(kind) {
	const dom = new JSDOM(`<!doctype html><body>
		<div class="wbtm_settings_area"><div class="_dLayout">
			<div class="ovAuto"><table><tbody class="wbtm_sortable_area wbtm_item_insert">${markup[kind + '_existing']}</tbody></table></div>
			<button type="button" class="${kind === 'pickup' ? 'wbtm_add_group_pickup' : 'wbtm_add_group_drop_off'}">Add More Point</button>
			<div class="wbtm_hidden_content"><table><tbody class="wbtm_hidden_item">${markup[kind + '_template']}</tbody></table></div>
		</div></div>
	</body>`, { runScripts: 'outside-only' });
	const w = dom.window;
	w.eval(fs.readFileSync(jquery, 'utf8'));
	// jQuery UI / select2 are not under test.
	w.eval('jQuery.fn.sortable = jQuery.fn.select2 = jQuery.fn.datepicker = function () { return this; }; window.wbtm_load_date_picker = function () {};');
	w.eval(fs.readFileSync(path.join(plugin, 'mp_global/assets/admin/wbtm_admin_settings.js'), 'utf8'));
	w.eval(fs.readFileSync(path.join(plugin, 'assets/admin/wbtm_admin.js'), 'utf8'));
	const $ = w.jQuery;
	await new Promise((resolve) => $(resolve));
	return $;
}

// [group id, every field name inside that group] for each group in the outer list.
function groups($, idField) {
	return $('.ovAuto > table > tbody.wbtm_item_insert > tr').map(function () {
		const id = $(this).find(`[name="${idField}"]`).val();
		const names = $(this).find('[name]').map(function () { return this.getAttribute('name'); }).get()
			.filter((n) => n !== idField);
		return [[id, names]];
	}).get();
}

for (const [kind, idField, addOn] of [
	['pickup', 'wbtm_pickup_unique_id[]', 'wbtm_pickup_fee'],
	['drop', 'wbtm_drop_off_unique_id[]', 'wbtm_drop_off_fee'],
]) {
	test(`${kind}: groups added in one session keep every field under their own id`, async () => {
		const $ = await page(kind);
		for (let i = 0; i < 3; i++) {
			$('.wbtm_add_group_pickup, .wbtm_add_group_drop_off').first().trigger('click');
			// Add a row inside the new group, as the admin does before typing gate / landmark / map.
			$('.ovAuto > table > tbody.wbtm_item_insert > tr').last().find('.wbtm_add_item').first().trigger('click');
		}
		const list = groups($, idField);
		assert.equal(list.length, 4, 'existing group plus three new ones');
		assert.equal(new Set(list.map(([id]) => id)).size, 4, 'every group has its own id');
		for (const [id, names] of list) {
			assert.ok(names.length > 0, `group ${id} has fields`);
			for (const name of names) {
				assert.ok(name.includes(`[${id}]`), `${name} belongs to group ${id}`);
			}
			if (kind === 'pickup') {
				for (const field of ['wbtm_pickup_gate', 'wbtm_pickup_landmark', 'wbtm_pickup_map_url']) {
					assert.ok(names.includes(`${field}[${id}][]`), `${field} keyed to group ${id}`);
				}
			}
			assert.ok(names.includes(`${addOn}[${id}][]`), `add-on field keyed to group ${id}`);
		}
	});
}

for (const [kind, groupLabel, rowLabels, details] of [
	['pickup', 'Boarding Point', ['text_pickup_point', 'Time', 'Gate / Bay', 'Landmark', 'Map URL', 'Fee'], true],
	['drop', 'Dropping Point', ['text_drop_off_point', 'Time', 'Fee'], false],
]) {
	test(`${kind}: every field is labelled, on existing and newly added groups`, async () => {
		const $ = await page(kind);
		$('.wbtm_add_group_pickup, .wbtm_add_group_drop_off').first().trigger('click');
		$('.ovAuto > table > tbody.wbtm_item_insert > tr').last().find('.wbtm_add_item').first().trigger('click');
		const groupRows = $('.ovAuto > table > tbody.wbtm_item_insert > tr');
		assert.equal(groupRows.length, 2, 'existing group plus a new one');
		groupRows.each(function () {
			const group = $(this);
			assert.ok(group.hasClass('wbtm_point_group'), 'group row is marked for the stacked layout');
			assert.equal(group.find('> td.wbtm_point_group_stop .wbtm_point_group_label').text().trim(), groupLabel, 'group point labelled');
			const row = group.find('tbody.wbtm_item_insert > tr').first();
			assert.ok(row.hasClass('wbtm_point_row'), 'row is marked for the wrapping layout');
			assert.equal(row.hasClass('wbtm_point_row_details'), details, 'two-line class only where gate / landmark / map exist');
			const cells = row.children('td').not('.wbtm_point_cell_actions');
			const labels = cells.map(function () { return $(this).find('label > span.wbtm_point_label').first().text().trim(); }).get();
			assert.deepEqual(Array.from(labels), rowLabels, 'one label per field, in order, add-on field included');
			assert.equal(row.children('td.wbtm_point_cell_actions').length, 1, 'buttons in their own cell');
		});
	});
}
