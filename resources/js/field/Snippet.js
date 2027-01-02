/* globals Craft, $ */

/**
 * Snippet
 *
 * @author    Tam McDonald
 * @copyright Ether Creative 2017
 * @link      https://ethercreative.co.uk
 * @package   SEO
 * @since     2.0.0
 */

import { debounce } from '../helpers';

export default class Snippet {

	// Properties
	// =========================================================================

	_dirtyTokens = Object.create(null);
	version = 0;

	constructor (namespace, SEO) {
		this.namespace = namespace;
		this.SEO = SEO;

		this.mainForm = SEO.form;
		this.signal = SEO.controller.signal;

		this.titleField = document.getElementById(`${namespace}Title`);
		this.slugField  = document.getElementById(`${namespace}Slug`);
		this.descField  = document.getElementById(`${namespace}Description`);

		function getSafeValue (attr = 'textContent') {
			return decodeURI(
				this[attr]
					.trim()
					.replace(/[\r\n\t]/g, ' ')
					.replace(/\s{2,}/g, ' ')
					.replace(/%/g, '%25')
			);
		}

		this.titleField.getSafeValue = getSafeValue.bind(this.titleField);
		this.slugField && (this.slugField.getSafeValue = getSafeValue.bind(this.slugField.parentNode));
		this.descField.getSafeValue = getSafeValue.bind(this.descField, 'value');

		this.SEO.snippetFields = {
			title: this.titleField,
			slug:  this.slugField,
			desc:  this.descField,
		};

		this.title();
		this.slugField && SEO.options.hasPreview && this.slug();
		this.desc();
	}

	// Initializers
	// =========================================================================

	/**
	 * Sync up the main title input with the SEO one
	 * (if it's a new entry, or we don't have a title)
	 */
	async title () {
		for (const el of this.titleField.querySelectorAll("[data-default]")) {
			// A token emptied on purpose is saved as a single space
			const blank = el.nextElementSibling?.value === " ";
			this._dirtyTokens[el.dataset.key] = blank ||
				(!!el.textContent.trim() && el.textContent !== el.dataset.default);
		}

		this.titleObserver = new MutationObserver(this.onTitleEditableMutation);
		this._observeTitleEditables();

		this.formObserver = new MutationObserver(this.onAnyChange);
		this._observeMainForm();
		this.mainForm.addEventListener("input", event => this.onAnyChange([event]), {signal: this.signal});
		await this.refresh(true);
	}

	/**
	 * Sync up the SEO slug with crafts
	 */
	slug () {
		const mainSlugField = this.mainForm.querySelector('[name="slug"]');

		// Skip if we don't have a slug field (i.e. the homepage)
		if (!mainSlugField) return;

		const onSlugChange = () => {
			this.slugField.textContent = mainSlugField.value;
		};

		mainSlugField.addEventListener('input', onSlugChange, {signal: this.signal});

		// Slug generation has a debounce that we need to account for to keep
		// the slugs in sync
		const title = this.mainForm.querySelector('[name="title"]');
		title && title.addEventListener('input', debounce(onSlugChange, 500), {signal: this.signal});

		// Sync straight away (see above in title() as to why)
		onSlugChange();
	}

	/**
	 * Adjust the height of the description TextArea to ensure it never scrolls,
	 * and handle descriptions that are longer than the recommended length.
	 */
	desc () {
		const adjustHeight = () => {
			setTimeout(() => {
				this.descField.style.height = '';
				this.descField.style.height = this.descField.scrollHeight + 'px';
			}, 1);
		};

		// Prevent line breaks
		this.descField.addEventListener('keydown', e => {
			if (e.keyCode === 13) e.preventDefault();
		});

		// Cleanse line breaks & check length
		this.descField.addEventListener('input', () => {
			this.descField.value =
				this.descField.value.replace(/(\r\n|\r|\n)/gm, ' ');

			if (this.descField.value.length > 313)
				this.descField.classList.add('invalid');
			else
				this.descField.classList.remove('invalid');

			adjustHeight();
		});

		// Adjust height TextArea size changes

		// On tab change
		if (document.getElementById('tabs')) {
			const tabs = document.querySelectorAll('#tabs a.tab');
			for (let i = 0; i < tabs.length; i++) {
				tabs[i].addEventListener('click', adjustHeight, {signal: this.signal});
			}
		}

		// On open / close live preview
		if (Craft.livePreview) {
			Craft.livePreview.on('enter', adjustHeight);
			Craft.livePreview.on('exit', adjustHeight);
			const preview = Craft.livePreview;
			this.signal.addEventListener("abort", () => {
				preview.off("enter", adjustHeight);
				preview.off("exit", adjustHeight);
			});
		}

		// On window resize
		window.addEventListener('resize', adjustHeight, {signal: this.signal});

		// Set initial height (extra delay to fix FF bug)
		setTimeout(() => {
			adjustHeight();
		}, 15);
	}

	// Events
	// =========================================================================

	onTitleEditableMutation = mutations => {
		mutations.forEach(mutation => {
			let target = mutation.target;

			if (target.nodeName !== '#text') {
				if (document.activeElement === target) {
					const sel = Snippet._getSelection(target);
					target.textContent = target.textContent;
					Snippet._restoreSelection(target, sel);
				} else {
					target.textContent = target.textContent;
				}
			}

			while (target !== null && target.nodeName === '#text')
				target = target.parentNode;

			this.titleObserver.disconnect();
			this.titleObserver.takeRecords();

			if (target?.dataset?.key != null && target.nextElementSibling) {
				const key = target.dataset.key;
				// Emptying a token keeps it empty, so part of the title (the
				// site name, say) can be left off one page.
				this._dirtyTokens[key] = true;

				target.nextElementSibling.value =
					target.textContent.trim() === '' ? ' ' : target.textContent;
			}

			this._observeTitleEditables();
		});
	};

	onAnyChange = records => {
		if (!records.some(({target}) => !(target.closest ? target : target.parentElement)?.closest(".seo--wrap")))
			return;

		// The title tokens are rendered from the title, slug and dates alone,
		// so edits to any other field don't need a request.
		if (!this._needsRefresh())
			return;

		this.version++;
		this.schedule(records);
	};

	_needsRefresh () {
		return this._signature() !== this._lastSignature;
	}

	/**
	 * The form values the title tokens are rendered from
	 */
	_signature () {
		const parts = [];
		for (const {name, value} of $(this.mainForm).serializeArray())
			if (name === "title" || name === "slug" || /^(postDate|expiryDate)(\[|$)/.test(name))
				parts.push(name + "=" + value);
		return parts.join("&");
	}

	schedule = debounce(() => this.refresh(false), 500);

	async refresh(initial) {
		if (this.signal.aborted) return;
		const version = ++this.version;
		this._lastSignature = this._signature();
		let tokens;
		try {
			tokens = await this._renderTokens();
		} catch {
			// A failed request must never replace an editor's saved text.
			// Forget the signature so the next change tries again.
			this._lastSignature = null;
			return;
		}
		if (version !== this.version || this.signal.aborted) return;

		// Keep observing user input during the request. Only pause for our own writes.
		this.titleObserver.disconnect();
		try {
			for (const el of this.titleField.querySelectorAll("[data-key]")) {
				const key = el.dataset.key;
				if (initial) {
					if (this._dirtyTokens[key] === undefined)
						this._dirtyTokens[key] = !!el.textContent.trim() && el.textContent !== tokens[key];
				} else if (typeof tokens[key] === "string" &&
					(el.classList.contains("seo--snippet-title-locked") ||
					this._dirtyTokens[key] === false)) {
					el.textContent = tokens[key];
					if (el.nextElementSibling?.type === "hidden")
						el.nextElementSibling.value = tokens[key];
				}
			}
		} finally {
			this._observeTitleEditables();
		}
	}

	destroy() {
		this.titleObserver.disconnect();
		this.formObserver.disconnect();
	}

	static _getSelection (el) {
		if (window.getSelection && document.createRange) {
			let range = window.getSelection().getRangeAt(0);
			let preSelectionRange = range.cloneRange();
			preSelectionRange.selectNodeContents(el);
			preSelectionRange.setEnd(range.startContainer, range.startOffset);
			let start = preSelectionRange.toString().length;

			return {
				start: start,
				end: start + range.toString().length
			};
		}

		let selectedTextRange = document.selection.createRange();
		let preSelectionTextRange = document.body.createTextRange();
		preSelectionTextRange.moveToElementText(el);
		preSelectionTextRange.setEndPoint('EndToStart', selectedTextRange);
		let start = preSelectionTextRange.text.length;

		return {
			start: start,
			end: start + selectedTextRange.text.length
		};
	}

	static _restoreSelection (el, sel) {
		if (window.getSelection && document.createRange) {
			let charIndex = 0, range = document.createRange();
			range.setStart(el, 0);
			range.collapse(true);
			let nodeStack = [el], node, foundStart = false,
				stop = false;

			while (!stop && (node = nodeStack.pop())) {
				if (node.nodeType === 3) {
					let nextCharIndex = charIndex + node.length;
					if (!foundStart && sel.start >= charIndex && sel.start <= nextCharIndex) {
						range.setStart(node, sel.start - charIndex);
						foundStart = true;
					}
					if (foundStart && sel.end >= charIndex && sel.end <= nextCharIndex) {
						range.setEnd(node, sel.end - charIndex);
						stop = true;
					}
					charIndex = nextCharIndex;
				} else {
					let i = node.childNodes.length;
					while (i--) {
						nodeStack.push(node.childNodes[i]);
					}
				}
			}

			sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange(range);

			return;
		}

		let textRange = document.body.createTextRange();
		textRange.moveToElementText(el);
		textRange.collapse(true);
		textRange.moveEnd('character', sel.end);
		textRange.moveStart('character', sel.start);
		textRange.select();
	}

	async _renderTokens () {
		const data = new FormData();
		const {fieldNamespace, renderData} = this.SEO.options;
		const prefix = fieldNamespace.split(".").reduce((path, part) => path ? path + "[" + part + "]" : part);
		for (const {name, value} of $(this.mainForm).serializeArray()) {
			if (name === "title" || name === "slug" || name.startsWith(prefix + "[") ||
				/^(postDate|expiryDate)(\[|$)/.test(name))
				data.append(name, value);
		}
		data.set("seoPreview", renderData.seoPreview);
		const response = await Craft.sendActionRequest("POST", "seo/seo/render-data", {
			data, signal: this.signal,
		});
		return response.data || {};
	}

	_observeTitleEditables () {
		const editables = this.titleField.getElementsByClassName(
			'seo--snippet-title-editable'
		);

		for (let i = 0, l = editables.length; i < l; ++i) {
			this.titleObserver.observe(editables[i], {
				childList: true,
				characterData: true,
				subtree: true,
			});
		}
	}

	_observeMainForm () {
		this.formObserver.observe(this.mainForm, {
			childList: true,
			attributes: true,
			characterData: true,
			subtree: true,
			attributeOldValue: true,
			characterDataOldValue: true,
		});
	}
}
