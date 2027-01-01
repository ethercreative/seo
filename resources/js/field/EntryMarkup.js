/* globals $, Craft, Garnish */
import { parse } from "parse5";

// parse5 builds plain objects. Never load preview resources or attach preview
// nodes to the control panel. Only retain values used by the checklist.
export function extractContent(html, base) {
	if (typeof html !== "string" || html.length > 5 * 1024 * 1024)
		throw new Error("Preview unavailable");

	const root = parse(html).childNodes.find(node => node.tagName === "html");
	const body = root?.childNodes.find(node => node.tagName === "body");
	if (!body) throw new Error("Preview unavailable");

	const text = [], paragraphs = {}, headings = [], images = [], links = [];
	const stack = [{ node: body }];
	const ignored = new Set(["script", "style", "template", "noscript", "iframe"]);
	while (stack.length) {
		const { node, ...context } = stack.pop();
		const tag = node.tagName;
		if (ignored.has(tag)) continue;

		if (node.nodeName === "#text") {
			if (context.svg && !context.svgText) continue;
			text.push(node.value);
			if (context.paragraph) context.paragraph.push(node.value);
			if (context.heading) context.heading.parts.push(node.value);
			continue;
		}

		if (tag === "svg") context.svg = true;
		if (tag === "text") context.svgText = true;
		if (tag === "main" || tag === "article") context[tag] = true;
		if (tag === "p") {
			context.paragraph = [];
			paragraphs.first ??= context.paragraph;
			if (context.main) paragraphs.main ??= context.paragraph;
			if (context.article) paragraphs.article ??= context.paragraph;
		}
		if (/^h[1-6]$/.test(tag)) {
			context.heading = { tag, parts: [] };
			headings.push(context.heading);
		}

		if (tag === "img") images.push(node.attrs.find(a => a.name === "alt")?.value || "");
		if (tag === "a") links.push(node.attrs.find(a => a.name === "href")?.value || "");
		for (let i = (node.childNodes?.length || 0) - 1; i >= 0; i--)
			stack.push({ ...context, node: node.childNodes[i] });
	}

	return {
		base, text: text.join(""), images, links,
		paragraphs: Object.values(paragraphs).map(parts => parts.join("")),
		headings: headings.map(({tag, parts}) => ({tag, text: parts.join("")})),
	};
}

export default class EntryMarkup {
	constructor(editor, form) {
		this.editor = editor;
		this.form = form;
		this.version = 0;
	}

	async update() {
		const target = this.editor?.settings.previewTargets?.[0]?.url;
		if (!target) throw new Error("No preview target");

		const data = Garnish.getPostData(this.form);
		const version = ++this.version;
		if (this.cache?.target === target && Craft.compare(data, this.cache.data))
			return this.cache.content;

		const url = await this.editor.getTokenizedPreviewUrl(target, "x-craft-live-preview");
		const html = await $.ajax({ url, method: "GET", dataType: "text", timeout: 30000 });
		const content = extractContent(html, new URL(target, document.baseURI).origin);
		if (version === this.version) this.cache = { data, target, content };
		return content;
	}
}
