/* global Craft */
export default function fail (message) {
	Craft.cp.displayError(`SEO: ${message}`);
}
