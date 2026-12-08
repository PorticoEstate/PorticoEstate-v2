const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function setup(children)
{
	const root = { children };
	const calls = [];
	let click;
	let saved;
	const navbar = {
		tree(action, node, animate)
		{
			if (action === 'getTree') return root;
			if (action === 'toJson') return JSON.stringify(root.children);
			assert.notEqual(node, root, 'synthetic root must not be passed to node APIs');
			calls.push({ action, node, animate });
			if (action === 'closeNode') node.is_open = false;
		}
	};
	const document = {};
	const context = vm.createContext({
		window: {},
		document,
		sessionid: 'collapse-test',
		localStorage: { setItem: (key, value) => { saved = { key, value }; } },
		$: selector => selector === document
			? { ready() {} }
			: { on: (event, handler) => { assert.equal(event, 'click'); click = handler; } }
	});
	vm.runInContext(fs.readFileSync(path.join(__dirname,
		'../src/modules/phpgwapi/templates/digdir/js/sidenav.js'), 'utf8'), context);
	context.sideNav.navbar = navbar;
	context.sideNav.setupCollapseNavbar();
	return {
		calls,
		click()
		{
			let prevented = false;
			click({ preventDefault: () => { prevented = true; } });
			assert.equal(prevented, true);
			return saved;
		}
	};
}

test('collapses nested branches and clears selection without operating on the synthetic root', () =>
{
	const leaf = { children: [], selected: 1 };
	const nested = { children: [leaf], selected: 1, is_open: true };
	const branch = { children: [nested], selected: 1, is_open: true };
	const sibling = { children: [], selected: 0 };
	const fixture = setup([branch, sibling]);
	const saved = fixture.click();
	assert.deepEqual(fixture.calls.filter(call => call.action === 'removeFromSelection')
		.map(call => call.node), [branch, nested, leaf, sibling]);
	assert.equal(fixture.calls.filter(call => call.action === 'closeNode').length, 4);
	for (const node of [branch, nested, leaf, sibling])
	{
		assert.equal(node.selected, 0);
		assert.equal(node.is_open, false);
	}
	assert.equal(saved.key, 'menu_tree_collapse-test');
	assert.deepEqual(JSON.parse(saved.value), [branch, sibling]);
});

test('persists an empty tree without calling node APIs', () =>
{
	const fixture = setup([]);
	assert.deepEqual(fixture.click(), { key: 'menu_tree_collapse-test', value: '[]' });
	assert.deepEqual(fixture.calls, []);
});
