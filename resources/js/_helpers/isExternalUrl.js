export default function isExternalUrl(url, base) {
	try {
		const parsed = new URL(url, base);
		return ["http:", "https:"].includes(parsed.protocol) &&
			parsed.hostname !== new URL(base).hostname;
	} catch {
		return false;
	}
}
