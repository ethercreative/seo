/**
 * SEO for Craft CMS
 *
 * @author    Tam McDonald
 * @copyright Ether Creative 2017
 * @link      https://ethercreative.co.uk
 * @package   SEO
 * @since     2.0.0
 */

import Tabs from "./field/Tabs";
import FocusKeywords from "./field/FocusKeywords";
import Snippet from "./field/Snippet";
import Social from "./field/Social";

const fields = new WeakMap();

class SeoField {
	
	// Variables
	// =========================================================================
	
	// Set in Snippet
	snippetFields = {
		title: null,
		slug:  null,
		desc:  null,
	};
	
	// Overwritten, but useful for auto-complete
	options = {
		hasPreview: false,
		isNew: false,
	};
	
	// SeoField
	// =========================================================================
	
	/**
	 * Initialize the SEO field
	 *
	 * @param {string} namespace - Field namespace
	 * @param {object} options - The options for the SEO field
	 * @constructor
	 */
	constructor (namespace, options) {
		const root = document.getElementById(namespace + "Field");
		if (!root || fields.has(root)) return;
		this.options = options;
		this.form = root.closest("form") || document.getElementById("main-form");
		if (!this.form) return;
		fields.set(root, this);
		this.controller = new AbortController();
		new Tabs(namespace);
		this.snippet = new Snippet(namespace, this);
		this.social = new Social(namespace, this);

		// Craft attaches the editor to its container during init. Watch the
		// container instead of replacing ElementEditor.prototype for every field.
		const sync = () => {
			if (!root.isConnected) {
				this.disposed = true;
				observer.disconnect();
				this.controller.abort();
				this.snippet.destroy();
				this.social.snippetObserver.disconnect();
				this.keywords?.stopObserving();
				if (this.keywords) this.keywords.keywordsChecklist.version++;
				fields.delete(root);
				return;
			}
			if (this.keywords || !options.hasPreview) return;
			this.editor = $(root.closest("[data-element-editor]") || this.form).data("elementEditor");
			if (this.editor) this.keywords = new FocusKeywords(namespace, this);
		};
		const observer = new MutationObserver(sync);
		observer.observe(document.body, {
			childList: true, subtree: true, attributes: true, attributeFilter: ["data-element-editor"],
		});
		queueMicrotask(sync);
	}
	
}

window.SeoField = SeoField;
