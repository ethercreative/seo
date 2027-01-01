/* globals Craft */

/**
 * SEO Settings
 *
 * @author    Tam McDonald
 * @copyright Ether Creative 2017
 * @link      https://ethercreative.co.uk
 * @package   SEO
 * @since     2.0.0
 */

import Redirects from "./settings/Redirects";
import Settings from "./settings/Settings";

class SeoSettings {
	
	// Variables
	// =========================================================================
	
	namespace = null;
	csrf = null;
	
	// SeoSettings
	// =========================================================================
	
	constructor (
		namespace,
		run,
		csrf = [Craft.csrfTokenName, Craft.csrfTokenValue]
	) {
		this.namespace = namespace;
		this.csrf = {
			name: csrf[0],
			token: csrf[1],
		};
		
		switch (run) {
			case "sitemap":
				SeoSettings.EditableTable(
					`${this.namespace}-customUrls`,
					`${this.namespace}-addCustomUrl`
				);
				break;
			case "redirects":
				new Redirects(this.namespace, this.csrf);
				break;
			case "settings":
				new Settings(this.namespace, this.csrf);
				break;
		}
	}
	
	// Helpers
	// =========================================================================
	
	static EditableTable (tableId, addButtonId) {
		const table = document.getElementById(tableId).tBodies[0];
		const template = table.querySelector("template");
		let next = table.rows.length + 1;

		table.addEventListener("click", event => {
			const button = event.target.closest(".delete");
			if (button) button.closest("tr").remove();
		});
		document.getElementById(addButtonId).addEventListener("click", () => {
			const row = template.content.cloneNode(true);
			for (const input of row.querySelectorAll("[name]"))
				input.name = input.name.replace("{i}", next);
			next++;
			table.appendChild(row);
		});
	}

}

window.SeoSettings = SeoSettings;
