// Node only. No browser, network or running Craft site.
const test = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");
const fs = require("node:fs");
const vm = require("node:vm");
const { buildSync } = require("../resources/node_modules/esbuild");

const resources = path.resolve(__dirname, "../resources");
function load(name, globals = {}) {
	const { outputFiles } = buildSync({
		entryPoints: [path.resolve(resources, "js", name + ".js")],
		format: "cjs", bundle: true, write: false, platform: "node", external: ["codemirror"],
	});
	const context = { module: {}, URL, FormData, ...globals };
	vm.runInNewContext(outputFiles[0].text, context);
	return context.module.exports;
}

const page = '<html><head><title>Ignore</title></head><body>' +
	'<p>Intro</p><main><article><h1>Red <b>fox</b></h1><p>Fox &amp; dog</p>' +
	'<img src="photo.jpg" alt="Fox"><img src="second.jpg">' +
	'<a href="/about">About</a><a href="https://outside.example/story">News</a>' +
	'<svg><title>Ignore</title><text>Label</text></svg>' +
	'<style>Ignore</style><script>Ignore</script></article></main></body></html>';
const base = "https://example.org";

test("preview analysis uses plain data without a document or resource loader", () => {
	const { extractContent } = load("field/EntryMarkup");
	const data = extractContent(page, base);
	assert.equal(data.text, "IntroRed foxFox & dogAboutNewsLabel");
	assert.deepEqual(Array.from(data.images), ["Fox", ""]);
	assert.equal(data.headings[0].text, "Red fox");
	assert.equal(data.headings[0].tag, "h1");
	assert.equal(data.paragraphs[1], "Fox & dog");
	const external = load("_helpers/isExternalUrl").default;
	assert.equal(external(data.links[0], base), false);
	assert.equal(external(data.links[1], base), true);
	assert.equal(external("https://example.org/article", base), false);
	assert.equal(external("mailto:editor@example.org", base), false);
	assert.throws(() => extractContent("x".repeat(5 * 1024 * 1024 + 1), base));
});

test("preview retry, successful cache, target changes and no target", async () => {
	let calls = 0;
	const state = { value: "draft" };
	const Preview = load("field/EntryMarkup", {
		document: { baseURI: base },
		Craft: { compare: (a, b) => a === b },
		Garnish: { getPostData: () => state.value },
		$: { ajax: async options => {
			assert.equal(options.dataType, "text");
			if (++calls === 1) throw new Error("connection interrupted");
			return page;
		} },
	}).default;
	const editor = {
		settings: { previewTargets: [{url: base}] },
		getTokenizedPreviewUrl: async target => target + "?preview=test",
	};
	const preview = new Preview(editor, {});
	await assert.rejects(preview.update());
	const result = await preview.update();
	assert.equal(result, await preview.update());
	assert.equal(calls, 2);
	assert.ok(!JSON.stringify(result).includes("preview=test"));
	state.value = "revised";
	await preview.update();
	editor.settings.previewTargets[0].url = "https://new.example";
	await preview.update();
	editor.settings.previewTargets = [];
	await assert.rejects(preview.update());
	assert.equal(calls, 4);
});

test("analysis discards stale responses and keeps heading, link and paragraph scores", async () => {
	const Checklist = load("field/KeywordChecklist", { document: {getElementById: () => ({})} }).default;
	const content = load("field/EntryMarkup").extractContent(page, base);
	const checklist = new Checklist("a", {
		snippetFields: {title: {getSafeValue: () => "Red fox"}, desc: {getSafeValue: () => "fox"}},
	});
	const pending = [];
	checklist.preview.update = () => new Promise(resolve => pending.push(resolve));
	checklist.renderChecklist = () => {};
	const ratings = [];
	const first = checklist.calculate("old", () => ratings.push("old"));
	const last = checklist.calculate("fox", () => ratings.push("new"));
	pending[1](content);
	await last;
	pending[0](content);
	await first;
	assert.deepEqual(ratings, ["new"]);
	const reasons = load("const").SEO_REASONS;
	for (const reason of [reasons.headingsSuccess, reasons.linksSuccess, reasons.firstParagraphSuccess])
		assert.ok(checklist.ratings.some(r => r.reason === reason && r.rating === "good"));
});

test("snippet posts repeated namespaced inputs and the original signed context only", async () => {
	let form;
	const pairs = [
		["title", "Draft"], ["content[fields][tags][]", "3"], ["content[fields][tags][]", "7"],
		["action", "save"], ["seoPreview", "ignored"], ["other", "ignored"], ["postDate[date]", "2026-12-31"],
	];
	const Snippet = load("field/Snippet", {
		$: () => ({serializeArray: () => pairs.map(([name, value]) => ({name, value}))}),
		Craft: {sendActionRequest: async (method, action, {data}) => {
			assert.equal(method, "POST");
			assert.equal(action, "seo/seo/render-data");
			form = data;
			return {data: {one: "test"}};
		}},
	}).default;
	const snippet = Object.create(Snippet.prototype);
	snippet.SEO = {options: {fieldNamespace: "content.fields", renderData: {seoPreview: "signed"}}};
	assert.equal((await snippet._renderTokens()).one, "test");
	assert.deepEqual(form.getAll("content[fields][tags][]"), ["3", "7"]);
	assert.deepEqual([...form.keys()], ["title", "content[fields][tags][]", "content[fields][tags][]", "postDate[date]", "seoPreview"]);
	assert.equal(form.get("seoPreview"), "signed");
});

test("a snippet retry preserves editor text, ignores older responses and restores observers", async () => {
	const Snippet = load("field/Snippet").default;
	const field = Object.create(Snippet.prototype);
	const el = {dataset: {key: "k"}, textContent: "Original", classList: {contains: () => false}};
	const tasks = [];
	let observes = 0;
	Object.assign(field, {
		version: 0, signal: {}, _dirtyTokens: {}, titleField: {querySelectorAll: () => [el]},
		titleObserver: {disconnect() {}}, _observeTitleEditables: () => observes++,
		_renderTokens: () => new Promise((resolve, reject) => tasks.push({resolve, reject})),
		_signature: () => "title=Original",
	});
	const initial = field.refresh(true);
	tasks[0].resolve({k: "Original"});
	await initial;
	const old = field.refresh(false);
	const recent = field.refresh(false);
	tasks[2].resolve({k: "<literal>"});
	await recent;
	tasks[1].resolve({k: "Late"});
	await old;
	assert.equal(el.textContent, "<literal>");
	const failure = field.refresh(false);
	tasks[3].reject();
	await failure;
	field._dirtyTokens.k = true;
	el.textContent = "Manual";
	const retry = field.refresh(false);
	tasks[4].resolve({k: "Changed"});
	await retry;
	assert.equal(el.textContent, "Manual");
	assert.equal(observes, 3);
});

test("packaged JS is reproducible and the maps contain the current field and settings sources", () => {
	const outdir = path.resolve(resources, "../src/web/assets/js");
	const build = buildSync({
		absWorkingDir: resources,
		entryPoints: ["js/SeoField.js", "js/SeoSettings.js"],
		minify: true, bundle: true, write: false, target: "es2020",
		outdir, entryNames: "[name].min", legalComments: "inline",
		supported: {"template-literal": false}, sourcemap: "linked",
	});
	for (const file of build.outputFiles) {
		const name = path.basename(file.path);
		assert.ok(fs.readFileSync(file.path).equals(file.contents), "Rebuild " + name);
		if (!name.endsWith(".map")) continue;
		const map = JSON.parse(file.text);
		for (const [i, source] of map.sources.entries()) {
			if (source.includes("resources/js/"))
				assert.equal(map.sourcesContent[i], fs.readFileSync(path.resolve(outdir, source), "utf8"));
		}
	}
});

test("failed sorts restore order and repeated table setup binds each action once", () => {
	let errors = 0, notices = 0, handlers = 0;
	const restored = [];
	const rows = ["1", "0"].map(order => ({
		dataset: {id: "row" + order, order},
		getElementsByTagName: () => Array(3).fill({addEventListener: () => handlers++}),
		querySelector: () => ({dataset: {}}),
	}));
	const table = {
		dataset: {redirects: "2"}, getElementsByTagName: () => rows,
		querySelectorAll: () => rows, appendChild: row => restored.push(row.dataset.order),
	};
	let reply = {success: false, error: "Rejected"};
	const Redirects = load("settings/Redirects", {
		document: {
			querySelectorAll: name => name.startsWith("tbody") ? [table] : [],
			querySelector: () => null,
			getElementById: () => ({addEventListener() {}}),
		},
		window: {location: {href: "/redirects"}},
		Craft: {
			DataTableSorter: class {destroy() {}},
			cp: {displayError: () => errors++, displayNotice: () => notices++},
		},
		$: {ajax: ({type, data}) => {
			assert.equal(type, "POST");
			assert.equal(data.csrf, "token");
			assert.equal(data.action, "seo/redirects/sort");
			return {done(fn) { fn(reply); return this; }, fail() {}};
		}},
	}).default;
	const ui = new Redirects("data", {name: "csrf", token: "token"});
	ui.initTables();
	ui.initTables();
	assert.equal(handlers, 4);
	ui.onSort(table);
	assert.deepEqual(restored, ["0", "1"]);
	assert.equal(notices, 0);
	assert.equal(errors, 1);
	reply = {success: true};
	ui.onSort(table);
	assert.equal(notices, 1);
	assert.deepEqual(rows.map(row => row.dataset.order), [0, 1]);
});

test("sitemap row keys survive a middle deletion and two additions", () => {
	const window = {}, names = [1, 2, 3].map(i => "data[customUrls][" + i + "][url]");
	const table = {
		rows: names,
		addEventListener(type, fn) { this.click = fn; },
		querySelector: () => ({content: {cloneNode() {
			const input = {name: "data[customUrls][{i}][url]"};
			return {querySelectorAll: () => [input], input};
		}}}),
		appendChild: row => names.push(row.input.name),
	};
	const add = {addEventListener(type, fn) { this.click = fn; }};
	load("SeoSettings", {
		window, require: () => ({}),
		document: {getElementById: id => id === "table" ? {tBodies: [table]} : add},
	});
	window.SeoSettings.EditableTable("table", "add");
	table.click({target: {closest: () => ({closest: () => ({remove: () => names.splice(1, 1)})})}});
	add.click();
	add.click();
	assert.deepEqual(names, [1, 3, 4, 5].map(i => "data[customUrls][" + i + "][url]"));
});

test("shipped editor isolates two fields and releases listeners on removal", async () => {
	const bundle = fs.readFileSync(path.resolve(resources, "../src/web/assets/js/SeoField.min.js"), "utf8");
	const watchers = new Map(), fields = {}, calls = [], listeners = new Set();
	const form = {
		addEventListener(type, callback, {signal}) {
			listeners.add(callback);
			signal.addEventListener("abort", () => listeners.delete(callback));
		},
	};
	const window = {addEventListener() {}};
	const document = {body: {}, getElementById: id => fields[id] ?? null, querySelectorAll: () => []};
	const inputs = {};
	for (const name of ["a", "b"]) {
		const tab = {classList: {add() {}}, dataset: {seoTab: "main"}, addEventListener() {}};
		fields[name + "Tabs"] = {getElementsByTagName: () => [tab]};
		fields[name + "Pages"] = {children: [tab]};
		fields[name + "Field"] = {closest: () => form, isConnected: true, querySelectorAll: () => []};
		fields[name + "Description"] = {tagName: "textarea", value: "", addEventListener() {}};
		inputs[name] = {textContent: "Original", dataset: {key: "1", default: "Original"},
			classList: {contains: () => false}, nextElementSibling: {type: "hidden"}};
		fields[name + "Title"] = {
			tagName: "div", textContent: "Original",
			querySelectorAll: () => [inputs[name]], getElementsByClassName: () => [inputs[name]],
		};
	}
	vm.runInNewContext(bundle, {
		window, document, AbortController, FormData, URL, queueMicrotask, setTimeout: () => {}, clearTimeout() {},
		MutationObserver: class {
			constructor(fn) { this.fn = fn; }
			observe(node) { if (node === document.body) watchers.set(this, this.fn); }
			disconnect() { watchers.delete(this); }
		},
		$: () => ({serializeArray: () => []}),
		Craft: {sendActionRequest: async (method, action, {data}) => {
			const key = data.get("seoPreview");
			calls.push(key);
			return {data: {"1": "<" + key + ">"}};
		}},
	});
	const mount = name => new window.SeoField(name, {fieldNamespace: "fields", renderData: {seoPreview: name}});
	const a = mount("a");
	mount("a");
	mount("b");
	await new Promise(setImmediate);
	assert.equal(listeners.size, 2);
	assert.deepEqual(calls, ["a", "b"]);
	await a.snippet.refresh(false);
	assert.equal(inputs.a.textContent, "<a>");
	assert.equal(inputs.a.nextElementSibling.value, "<a>");
	assert.equal(inputs.b.textContent, "Original");
	fields.aField.isConnected = false;
	for (const fn of watchers.values()) fn();
	assert.equal(listeners.size, 1);
	fields.aField.isConnected = true;
	mount("a");
	await new Promise(setImmediate);
	assert.equal(listeners.size, 2);
	assert.deepEqual(calls, ["a", "b", "a", "a"]);
});

test("removing the active keyword invalidates the pending analysis and keeps the other rating", async () => {
	const children = [];
	const input = {addEventListener() {}};
	const wrapper = {
		children, lastElementChild: input, addEventListener() {},
		insertBefore(el) { children.push(el); el.parentNode = this; },
		removeChild(el) { children.splice(children.indexOf(el), 1); },
	};
	const fields = {
		aKeywordsInput: wrapper, aScore: {},
		aKeywords: {form: {}, value: JSON.stringify([
			{keyword: "<literal>", rating: "unknown"}, null, {keyword: "second", rating: "good"},
		])},
	};
	const pending = [];
	const Focus = load("field/FocusKeywords", {
		document: {
			getElementById: id => fields[id],
			createElement: () => ({
				addEventListener() {}, classList: {add() {}, remove() {}}, dataset: {},
				setAttribute() {}, appendChild() {},
			}),
		},
		MutationObserver: class {observe() {} disconnect() {} takeRecords() {}},
		setTimeout() {}, clearTimeout() {},
		Garnish: {getPostData: () => "form"}, $: {ajax: () => new Promise(resolve => pending.push(resolve))},
	}).default;
	const ui = new Focus("a", {editor: {
		settings: {previewTargets: [{url: base}]}, getTokenizedPreviewUrl: async () => base,
	}});
	await new Promise(setImmediate);
	assert.equal(pending.length, 1);
	assert.equal(ui.keywords[0].rating, "neutral");
	const version = ui.keywordsChecklist.version;
	ui.onKeywordRemoveClick({
		currentTarget: {parentNode: {parentNode: {dataset: {index: "0"}}}},
		preventDefault() {}, stopPropagation() {},
	});
	assert.ok(ui.keywordsChecklist.version > version);
	pending[0](page);
	await new Promise(setImmediate);
	assert.equal(children.length, 1);
	assert.equal(children[0].dataset.index, 0);
	assert.deepEqual(JSON.parse(fields.aKeywords.value), [{keyword: "second", rating: "good"}]);
});

test("page text with long runs of spaces is cleaned in linear time", () => {
	const TextStatistics = load("_helpers/TextStatistics").default;
	assert.equal(TextStatistics.cleanText("  One   two.\n\n   Three ,  four  "), "One two. Three four.");

	// Deeply indented templates leave thousands of spaces between words
	const text = ("word" + " ".repeat(20000) + "next. ").repeat(50);
	const started = Date.now();
	const stats = new TextStatistics(text);
	assert.equal(stats.text.slice(0, 21), "word next. word next.");
	assert.ok(stats.text.length < 600);
	assert.ok(Date.now() - started < 2000, "Cleaning a megabyte of padded text should not stall the editor");
});

test("the snippet only asks for title tokens when the title, slug or dates change", () => {
	let pairs = [["title", "One"], ["slug", "one"], ["fields[body]", "a"]];
	const Snippet = load("field/Snippet", {
		$: () => ({serializeArray: () => pairs.map(([name, value]) => ({name, value}))}),
	}).default;
	const field = Object.create(Snippet.prototype);
	field.mainForm = {};
	field._lastSignature = field._signature();

	pairs = [["title", "One"], ["slug", "one"], ["fields[body]", "a much longer body"]];
	assert.equal(field._needsRefresh(), false);

	pairs = [["title", "Two"], ["slug", "one"], ["fields[body]", "a much longer body"]];
	assert.equal(field._needsRefresh(), true);

	field._lastSignature = field._signature();
	pairs = [["title", "Two"], ["slug", "one"], ["postDate[date]", "2027-01-02"]];
	assert.equal(field._needsRefresh(), true);
});

test("redirects load in pages, and reordering waits for the whole list", async () => {
	const el = (extra = {}) => ({
		hidden: false, textContent: "", dataset: {}, classList: {add() {}, remove() {}, toggle(name, on) { this[name] = on; }},
		addEventListener() {}, ...extra,
	});
	const made = () => {
		const row = el({remove() { rows.splice(rows.indexOf(row), 1); }});
		return row;
	};
	const rows = [];
	for (let i = 0; i < 2; i++) { const row = made(); row.dataset.id = String(i + 1); rows.push(row); }
	const table = {
		dataset: {redirects: "null"}, parentNode: {},
		getElementsByTagName: () => [], querySelectorAll: () => rows,
		querySelector: sel => rows.find(row => sel.includes('"' + row.dataset.id + '"')),
		appendChild: row => { if (!rows.includes(row)) rows.push(row); },
	};
	const form = el({dataset: {redirects: "null"}});
	const parts = {};
	const part = name => parts[name] ??= el();
	const tools = el({dataset: {all: "5", nextOrder: "9"}, querySelector: part});
	const more = el({querySelector: part});
	let sorters = 0, asked;
	const Redirects = load("settings/Redirects", {
		document: {
			querySelectorAll: name => name.startsWith("tbody") ? [table] : [form],
			querySelector: name => name.includes("tools") ? tools : more,
			getElementById: () => ({addEventListener() {}}),
		},
		window: {location: {href: "/redirects"}},
		Craft: {
			DataTableSorter: class { constructor() { sorters++; } destroy() {} },
			cp: {displayError() {}, displayNotice() {}},
			sendActionRequest: async (method, action, {params}) => {
				asked = [method, action, params];
				return {data: {
					rows: [3, 4, 5].map(id => ({id, order: id, uri: "u" + id, to: "t", type: "301", added: "x"})),
					total: 5, all: 5, nextOrder: 9,
				}};
			},
		},
	}).default;
	const ui = new Redirects("data", {name: "csrf", token: "token"});
	ui.rowStatic = id => { const row = made(); row.dataset.id = String(id); return row; };

	// Two of five are on screen: no dragging, and a way to get the rest
	assert.equal(ui.canSort("null"), false);
	assert.equal(sorters, 0);
	assert.equal(more.hidden, false);
	assert.equal(form.classList["redirects--no-sort"], true);
	assert.equal(parts["[data-redirect-count]"].textContent, "Showing 2 of 5");
	assert.equal(parts["[data-more]"].textContent, "Show 3 more");

	ui.load("null");
	await new Promise(resolve => setTimeout(resolve));
	assert.equal(JSON.stringify(asked), JSON.stringify(["GET", "seo/redirects/list", {siteId: "null", offset: 2, q: ""}]));
	assert.deepEqual(rows.map(row => row.dataset.id), ["1", "2", "3", "4", "5"]);
	assert.equal(ui.canSort("null"), true);
	assert.equal(sorters, 1);
	assert.equal(more.hidden, true);
	assert.equal(form.classList["redirects--no-sort"], false);

	// A search is a subset, so dragging is off again
	ui.pages.null.q = "u";
	assert.equal(ui.canSort("null"), false);
});
