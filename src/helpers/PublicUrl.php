<?php

namespace ether\seo\helpers;

/** URLs shared by public metadata, redirects and sitemap output. */
final class PublicUrl
{
	/** Strip Craft's request credentials before publishing an otherwise valid URL. */
	public static function clean (string $url): string
	{
		if (!self::valid($url))
			return '';
		if (!str_contains($url, '?'))
			return $url;

		$config = \Craft::$app->getConfig()->getGeneral();
		$names = array_filter([$config->tokenParam, $config->siteToken ?? null, 'x-craft-preview', 'x-craft-live-preview']);
		// Rebuilding via parse_str would collapse repeated keys and rename dotted keys.
		[$path, $fragment] = array_pad(explode('#', $url, 2), 2, null);
		if (!str_contains($path, '?'))
			return $url;

		[$path, $query] = explode('?', $path, 2);
		$keep = [];
		foreach (explode('&', $query) as $pair) {
			$key = urldecode(explode('=', $pair, 2)[0]);
			if (!in_array(explode('[', $key, 2)[0], $names, true))
				$keep[] = $pair;
		}
		return $path . ($keep ? '?' . implode('&', $keep) : '') .
			($fragment !== null ? '#' . $fragment : '');
	}

	/** A site-relative path, or an HTTP(S) URL on a host one of this install's sites uses. */
	public static function onSite (mixed $url): bool
	{
		if (self::valid($url, true))
			return true;
		if (!self::valid($url))
			return false;

		$host = strtolower((string)parse_url($url, PHP_URL_HOST));
		foreach (\Craft::$app->getSites()->getAllSites(true) as $site) {
			$base = $site->getBaseUrl();
			if ($base && strtolower((string)parse_url($base, PHP_URL_HOST)) === $host)
				return true;
		}
		return false;
	}

	public static function valid (mixed $url, bool $localOnly = false): bool
	{
		if (!is_string($url) || $url === '' || trim($url) !== $url ||
			preg_match('/[\x00-\x1f\x7f<>"\\\\]/', $url) ||
			str_starts_with($url, '//'))
			return false;

		if (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $url))
			return true;

		if ($localOnly || !preg_match('~^https?://~i', $url))
			return false;

		$parts = parse_url($url);
		return isset($parts['host']) && !isset($parts['user']) &&
			!preg_match('/[\s%]/', $parts['host']);
	}
}
