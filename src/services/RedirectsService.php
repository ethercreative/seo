<?php

namespace ether\seo\services;

use Craft;
use craft\base\Component;
use craft\events\ExceptionEvent;
use ether\seo\helpers\PublicUrl;
use ether\seo\models\Redirect;
use craft\helpers\UrlHelper;
use ether\seo\records\RedirectRecord;
use Exception;
use Throwable;
use Twig\Error\RuntimeError;
use yii\base\ExitException;
use RuntimeException;
use yii\web\HttpException;

class RedirectsService extends Component
{

	// Public Methods
	// =========================================================================

	// Event Handlers
	// -------------------------------------------------------------------------

	/**
	 * Handles 404 exceptions
	 *
	 * @param ExceptionEvent $event
	 *
	 * @return void
	 * @throws \yii\base\Exception
	 * @throws ExitException
	 */
	public function onException (ExceptionEvent $event)
	{
		$exception = $event->exception;
		$craft = Craft::$app;

		if (!($exception instanceof HttpException) || $exception->statusCode !== 404)
		{
			// Account for `{% exit 404 %}` in twig templates
			$prev = $exception->getPrevious();

			if (
				!($exception instanceof RuntimeError)
				|| !($prev instanceof HttpException)
				|| $prev->statusCode !== 404
			) return;
		}

		$path = $craft->request->getFullPath();
		$query = $craft->request->getQueryStringWithoutPath();

		if ($query)
			$path .= '?' . $query;

		if ($redirect = $this->findRedirectByPath($path))
		{
			$event->handled = true;
			$craft->response->redirect($redirect['to'], $redirect['type'])
			                ->send();
			$craft->end();
		}
	}

	// Finders
	// -------------------------------------------------------------------------

	/**
	 * Returns all the redirects
	 *
	 * @param bool $currentSiteOnly
	 *
	 * @return array
	 */
	public function findAllRedirects ($currentSiteOnly = false)
	{
		if ($currentSiteOnly)
			return RedirectRecord::find()->where(
				['or', ['siteId' => null], ['siteId' => Craft::$app->sites->currentSite->id]]
			)->orderBy('order asc')->all();

		return array_reduce(
			RedirectRecord::find()->orderBy('order asc')->all(),
			function ($a, RedirectRecord $record) {
				$a[$record->siteId ?? 'null'][] = $record;
				return $a;
			},
			array_reduce(
				Craft::$app->sites->allSiteIds,
				function ($a, $id) {
					$a[$id] = [];
					return $a;
				},
				[]
			)
		);
	}

	/**
	 * One page of a site's redirects for the control panel, in matching
	 * order. Thousands of redirects are common after a migration, so the
	 * list is never loaded whole unless asked for.
	 *
	 * @param int|string|null $siteId  A site ID, or null / 'null' for redirects on all sites
	 * @param int|null        $limit   Null for everything from the offset on
	 *
	 * @return array{rows: array[], total: int, all: int, nextOrder: int}
	 */
	public function findPage ($siteId, int $offset = 0, ?int $limit = 100, string $search = ''): array
	{
		$query = RedirectRecord::find();

		if ($siteId === null || $siteId === 'null')
			$query->where(['or', ['siteId' => null], ['siteId' => 0]]);
		else
			$query->where(['siteId' => (int)$siteId]);

		$all = (int)(clone $query)->count();
		$nextOrder = $all ? (int)(clone $query)->max('[[order]]') + 1 : 0;

		$search = trim($search);
		if ($search !== '')
			$query->andWhere(['or', ['like', 'uri', $search], ['like', 'to', $search]]);

		$total = $search === '' ? $all : (int)(clone $query)->count();

		$query->orderBy(['order' => SORT_ASC, 'id' => SORT_ASC])->offset(max(0, $offset));
		if ($limit !== null)
			$query->limit(max(1, $limit));

		return [
			'rows' => $query->asArray()->all(),
			'total' => $total,
			'all' => $all,
			'nextOrder' => $nextOrder,
		];
	}

	/**
	 * Finds a redirect matching the given path
	 *
	 * @param $path
	 *
	 * @return array|bool
	 * @throws \yii\base\Exception
	 */
	public function findRedirectByPath ($path)
	{
		$redirects = $this->findAllRedirects(true);
		$path = (string)$path;

		// Rules are tried against the path with its query string first, so a
		// rule can target one. Failing that they are tried against the path
		// alone, and the visitor's query string (campaign tags and the like)
		// is passed on to the destination.
		$attempts = [[$path, null]];
		if (($at = strpos($path, '?')) !== false)
			$attempts[] = [substr($path, 0, $at), substr($path, $at + 1)];

		foreach ($attempts as [$candidate, $query]) {
			if ($found = $this->_match($redirects, $candidate, $query))
				return $found;
		}

		return false;
	}

	private function _match ($redirects, string $path, ?string $query)
	{
		foreach ($redirects as $redirect) {
			$target = $redirect['to'];
			if (trim($redirect['uri'], '/') !== $path) {
				$pattern = $this->_isRedirectRegex($redirect['uri']);
				if (!$pattern)
					continue;

				$target = preg_replace($pattern, $target, $path, -1, $matches);
				if (!$matches || $target === null)
					continue;
			}

			if ($query !== null && $query !== '' && !str_contains($target, '?')) {
				$fragment = '';
				if (($hash = strpos($target, '#')) !== false) {
					$fragment = substr($target, $hash);
					$target = substr($target, 0, $hash);
				}
				$target .= '?' . $query . $fragment;
			}

			// A relative rule must stay relative even after capture substitution.
			$local = !preg_match('~^https?://~i', $redirect['to']);
			if (!PublicUrl::valid($target, $local) ||
				!in_array((string)$redirect['type'], ['301', '302'], true))
				continue;

			if (!$local && (parse_url($target, PHP_URL_HOST) !== parse_url($redirect['to'], PHP_URL_HOST) ||
				parse_url($target, PHP_URL_PORT) !== parse_url($redirect['to'], PHP_URL_PORT)))
				continue;

			$url = $local ? $this->_localUrl($target) : $target;
			if (PublicUrl::valid($url))
				return ['to' => $url, 'type' => (int)$redirect['type']];
		}

		return false;
	}

	/**
	 * Turns a relative destination into a full URL.
	 *
	 * Rules are matched against the whole request path, so on an install
	 * whose sites live in sub-folders (`/en/`, `/nl/`) a destination is
	 * naturally written the same way. When it starts with a site's folder it
	 * is resolved against that site, which is what lets `en/home` redirect
	 * to `nl/home`. Anything else stays relative to the current site.
	 */
	private function _localUrl (string $target): string
	{
		$path = ltrim($target, '/');
		$best = null;

		foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
			if (empty($site->hasUrls))
				continue;

			$base = (string)$site->getBaseUrl();
			$folder = trim((string)parse_url($base, PHP_URL_PATH), '/');
			if ($folder === '')
				continue;

			$rest = substr($path, strlen($folder));
			if (stripos($path, $folder) !== 0 || ($rest !== '' && !in_array($rest[0], ['/', '?', '#'], true)))
				continue;

			if ($best === null || strlen($folder) > strlen($best[1]))
				$best = [$base, $folder, $rest];
		}

		if ($best === null)
			return UrlHelper::siteUrl($target);

		[$base, , $rest] = $best;
		$rest = ltrim($rest, '/');

		return rtrim($base, '/') . ($rest === '' || $rest[0] === '?' || $rest[0] === '#' ? '' : '/') . $rest;
	}

	private function integer ($value, int $min = 1): bool
	{
		return (is_int($value) || is_string($value)) &&
			filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]]) !== false;
	}

	private function validateRedirect ($order, $uri, $to, $type, $siteId): Redirect|string
	{
		if (!is_string($uri) || !is_string($to) || !is_scalar($type) ||
			!$this->integer($order, 0) || preg_match('/[\x00-\x1f\x7f]/', $uri))
			return 'Invalid redirect fields.';

		if ($siteId === 'null')
			$siteId = null;
		if ($siteId !== null && (!$this->integer($siteId) ||
			!Craft::$app->sites->getSiteById((int)$siteId)))
			return 'Choose an existing site.';

		$model = new Redirect([
			'order' => (int)$order,
			'uri' => trim($uri),
			'to' => trim($to),
			'type' => (string)$type,
			'siteId' => $siteId === null ? null : (int)$siteId,
		]);
		if (!$model->validate())
			return 'Check the path, destination, status and order.';
		if (!PublicUrl::valid($model->to) || preg_match('~^https?://[^/?#]*\$~i', $model->to))
			return 'Use a site path or an HTTP(S) destination.';
		if (!$this->_isRedirectRegex($model->uri))
			return 'Invalid redirect pattern.';

		return $model;
	}

	private function persist (Redirect $model, RedirectRecord $record): array
	{
		$values = $model->getAttributes(['uri', 'to', 'order', 'type', 'siteId']);
		$record->setAttributes($values, false);
		if (!$record->save())
			throw new RuntimeException('Could not save redirect.');
		return ['id' => $record->id] + $values;
	}

	// Keep the public service return type (ID or error) for existing callers.
	public function save ($order, $uri, $to, $type, $siteId = null, $id = null, &$saved = null)
	{
		if ($id !== null && !$this->integer($id))
			return 'Invalid redirect ID.';

		try {
			$record = $id === null ? new RedirectRecord() : RedirectRecord::findOne((int)$id);
			if (!$record)
				return 'Redirect no longer exists.';

			// Older versions displayed site 0 as “All Sites”.
			if ($siteId === false)
				$siteId = $record->siteId ?: null;
			$model = $this->validateRedirect($order, $uri, $to, $type, $siteId);
			if (is_string($model))
				return $model;

			// Preserve case-sensitive URI matching on both database drivers.
			$existing = RedirectRecord::find()->where(['uri' => $model->uri, 'siteId' => $model->siteId]);
			foreach ($existing->all() as $other) {
				if ($other->uri === $model->uri && $other->id != $record->id)
					return 'A redirect with that URI already exists!';
			}

			$saved = $this->persist($model, $record);
			return $saved['id'];
		} catch (Throwable $e) {
			Craft::error('Redirect save failed.', __METHOD__);
			return 'Could not save redirect.';
		}
	}

	public function bulk ($redirects, $separator, $type, $siteId)
	{
		if (!is_string($redirects) || !is_string($separator) || strlen($separator) !== 1 ||
			in_array($separator, ["\r", "\n", "\0", '"'], true))
			return [[], 'Use a single CSV separator.'];

		if ($siteId === 'null')
			$siteId = null;
		if ($siteId !== null && !$this->integer($siteId))
			return [[], 'Invalid site.'];

		$lines = preg_split('/\r\n|\r|\n/', trim($redirects, "\r\n"));
		if (count($lines) > 10000)
			return [[], 'Import at most 10,000 redirects per batch.'];

		$existing = RedirectRecord::find()->where(['siteId' => $siteId]);
		$seen = array_fill_keys($existing->select('uri')->column(), true);
		$order = (int)($existing->max('[[order]]') ?? -1) + 1;
		$models = [];
		foreach ($lines as $index => $line) {
			if (trim($line) === '')
				continue;
			$prefix = 'Row ' . ($index + 1) . ': ';
			$row = str_getcsv($line, $separator, '"', '');
			if (count($row) < 2 || count($row) > 3 || substr_count($line, '"') % 2)
				return [[], $prefix . 'Expected a path, destination and optional status.'];

			$model = $this->validateRedirect($order++, $row[0], $row[1], $row[2] ?? $type, $siteId);
			if (is_string($model))
				return [[], $prefix . $model];
			if (isset($seen[$model->uri]))
				return [[], $prefix . 'Duplicate path.'];
			$seen[$model->uri] = true;
			$models[] = $model;
		}
		if (!$models)
			return [[], 'No redirects to import.'];

		try {
			$saved = Craft::$app->getDb()->transaction(function () use ($models) {
				$rows = [];
				foreach ($models as $model)
					$rows[] = $this->persist($model, new RedirectRecord());
				return $rows;
			});
			return [$saved, false];
		} catch (Throwable $e) {
			Craft::error('Redirect import rolled back.', __METHOD__);
			return [[], 'Could not save the batch. No redirects imported.'];
		}
	}

	public function sort ($order)
	{
		if (!is_array($order) || !$order)
			return 'Invalid redirect order.';

		$positions = [];
		foreach ($order as $row) {
			if (!is_array($row) || !$this->integer($row['id'] ?? null) ||
				!$this->integer($row['order'] ?? null, 0) || isset($positions[$row['id']]))
				return 'Invalid redirect order.';
			$positions[$row['id']] = (int)$row['order'];
		}
		if (count(array_unique($positions)) !== count($positions))
			return 'Duplicate redirect position.';

		try {
			Craft::$app->getDb()->transaction(function () use ($positions) {
				$records = RedirectRecord::findAll(array_keys($positions));
				if (count($records) !== count($positions))
					throw new RuntimeException();
				foreach ($records as $record) {
					$record->order = $positions[$record->id];
					if ($record->siteId != $records[0]->siteId || !$record->save())
						throw new RuntimeException();
				}
			});
			return false;
		} catch (Throwable $e) {
			return 'Unable to save order. Refresh the redirect list.';
		}
	}

	public function delete ($id)
	{
		if (!$this->integer($id))
			return 'Invalid redirect ID.';
		try {
			if (RedirectRecord::findOne((int)$id)?->delete() === 1)
				return false;
		} catch (Throwable $e) {
			Craft::error('Redirect deletion failed.', __METHOD__);
		}
		return 'Could not delete redirect.';
	}

	// Private Methods
	// =========================================================================

	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Checks if the redirect URI is a regex
	 *
	 * @param string $uri
	 *
	 * @return bool|mixed|string
	 */
	private function _isRedirectRegex ($uri)
	{
		// A normal path can also start with a slash and end in a segment like
		// "/us" or "/mix". Only treat it as a delimited pattern if it has valid
		// modifiers and actually uses pattern syntax between its delimiters.
		$explicit = preg_match('~^/(.+)/[imsxXuUAJDnSr]+$~D', $uri, $body)
			&& strpbrk($body[1], '^$()[]{}*+?|\\') !== false
			&& @preg_match($uri, '') !== false;
		if (!$explicit && preg_match('~^/\^.*?/[a-z]*$~iD', $uri))
			return false;

		if (!$explicit)
		{
			// Paths are matched without their outer slashes, as plain rules are.
			$uri = ltrim($uri, '/');
			if (str_ends_with($uri, '/') && !str_ends_with($uri, '\\/'))
				$uri = substr($uri, 0, -1);

			// Escape all non-escaped `?` not inside parentheses
			$i = preg_match_all(
				'/(?<!\\\\)\?(?![^(]*\))/',
				$uri,
				$matches,
				PREG_OFFSET_CAPTURE
			);

			while ($i--)
			{
				$x   = $matches[0][$i][1];
				$uri = substr_replace($uri, '\?', $x, 1);
			}

			// Escape all non-escaped `/` not inside parentheses
			$i = preg_match_all(
				'/(?<!\\\\)\/(?![^(]*\))/',
				$uri,
				$matches,
				PREG_OFFSET_CAPTURE
			);

			while ($i--)
			{
				$x   = $matches[0][$i][1];
				$uri = substr_replace($uri, '\/', $x, 1);
			}
		}

		// Keep the documented implicit, case-insensitive syntax as well as
		// explicit delimited patterns. Validate the exact expression used at runtime.
		if (!$explicit && @preg_match($uri, '') === false)
			$uri = '/^' . $uri . '$/i';
		$pattern = $uri[0] . '(*LIMIT_MATCH=100000)(*LIMIT_DEPTH=1000)' . substr($uri, 1);
		return @preg_match($pattern, '') !== false ? $pattern : false;
	}

}
