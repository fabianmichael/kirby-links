<?php

namespace FabianMichael\Links;

use FabianMichael\TemplateAttributes\Attributes;
use Kirby\Cms\Block;
use Kirby\Cms\Blocks;
use Kirby\Cms\File;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\Page;
use Kirby\Cms\StructureObject;
use Kirby\Cms\Url;
use Kirby\Content\Content;
use Kirby\Content\Field;
use Kirby\Filesystem\Asset;
use Kirby\Toolkit\Obj;
use Kirby\Toolkit\Str;
use Kirby\Uuid\Uuid;
use Stringable;

/**
 * @method Field text()
 * @method string href()
 * @method bool|string current()
 * @method bool external()
 * @method string|null target()
 * @method bool download()
 * @method string|null ariaLabel()
 * @method Content fields()
 * @method Attributes attr()
 */
class Link extends Obj implements Stringable
{
	private Content $contentData;

	/**
	 * Raw link data before computing derived values,
	 * used for re-applying overrides to a resolved link.
	 */
	private array $raw = [];

	/**
	 * Tries to resolve the link and returns an instance of this
	 * class if that was successful.
	 */
	public static function resolve(
		Link|Page|File|Asset|Block|Blocks|Field|StructureObject|Content|string|null $link,
		array $overrides = []
	): ?Obj {

		if ($link instanceof static) {
			// don’t do anything if we already have a resolved link,
			// otherwise rebuild it without modifying the original
			return $overrides === []
				? $link
				: static::build(array_merge($link->raw, $overrides));
		}

		if ($link === null) {
			// accepting `null` as input makes the function easier to use
			return null;
		}

		if ($link instanceof Blocks) {
			return static::resolve($link->first(), $overrides);
		}

		if (!$result = static::extract($link)) {
			return null;
		}

		// apply overrides
		return static::build(array_merge($result, $overrides));
	}

	/**
	 * Collects the raw link data from given source or returns
	 * `null` if the source does not contain a valid link.
	 */
	protected static function extract(
		Page|File|Asset|Block|Field|StructureObject|Content|string $link
	): ?array {
		// start with an empty link
		$result = [
			'href' => null,
			'current' => false,
			'external' => false,
			'rel' => null,
			'target' => null,
			'download' => false,
			'text' => null,
			'ariaLabel' => null,
			'content' => [],
			'attr' => [],
		];

		if (is_string($link)) {
			// just a string, use directly as URL without further validation
			$result = array_merge($result, [
				'href' => $link,
			]);
		} elseif ($link instanceof Page) {
			// plain page object
			$result = array_merge($result, [
				'href' => $link->url(),
				'current' => static::ariaCurrentValue($link),
				'page' => $link,
				'text' => $link->title()->toString(),
			]);
		} elseif ($link instanceof File) {
			// plain file object
			$result = array_merge($result, [
				'href' => $link->url(),
				'file' => $link,
				'text' => $link->filename(),
			]);
		} elseif ($link instanceof Field) {
			// link field
			$href = $link->toUrl();

			if (empty($href)) {
				return null;
			}

			$result = array_merge($result, [
				'href' => (string) $href,
			]);
		} elseif ($link instanceof Block
			|| $link instanceof StructureObject
			|| $link instanceof Content
		) {
			// Link field group from various sources

			$result['target'] = r($link->new_tab()->toBool(), '_blank');
			$result['download'] = $link->download()->toBool();
			$result['ariaLabel'] = $link->aria_label()->value() ?: null;
			$result['rel'] = $link->rel()->split();
			$value = $link->link()->value();
			$href = $link->link()->toUrl();

			if (empty($href)) {
				return null;
			}

			// Content is already the field bag. Block and StructureObject
			// expose it through content().
			$result['content'] = $link instanceof Content
				? $link->toArray()
				: $link->content()->toArray();

			if (str_starts_with($value, '#')) {
				// handle anchor links separately, since Kirby’s
				// url component sometimes converts these to absolute
				// URLs to a differnt page (tested with Kirby 5.1.4)
				$href = $value;

				$result = array_merge($result, [
					'href' => $href,
					'text' => $link->text()->or($value)->toString(),
				]);
			} else if (Uuid::is($value, 'page')) {
				if (!$model = Uuid::for($value)->model()) {
					return null;
				}

				/** @var Page $model */
				$result = array_merge($result, [
					'href' => $model->url([
						'fragment' => $link->anchor()->value(),
					]),
					'page' => $model,
					'current' => static::ariaCurrentValue($model),
					'text' => $link->text()->or($model->title())->toString(),
				]);
			} else if (Uuid::is($value, 'file')) {
				if (!$model = Uuid::for($value)->model()) {
					return null;
				}

				/** @var Page $model */
				$result = array_merge($result, [
					'href' => $model->url(),
					'file' => $model,
					'text' => $link->text()->or($model->filename())->toString(),
				]);
			} else if ($href !== null) {
				$result = array_merge($result, [
					'href' => $href,
					'text' => $link->text()->value(),
				]);
			}
		}

		return $result;
	}

	/**
	 * Creates a link object from raw link data and computes
	 * all derived values.
	 */
	protected static function build(array $result): ?static
	{
		// return `null` if href is empty
		if (empty($result['href'])) {
			return null;
		}

		// compute rel attribute
		$rel = static::relAttribute($result['href'], $result['target'] === '_blank', $result['rel']);
		$text = new Field(null, 'text', !empty($result['text']) ? $result['text'] : static::fallbackText($result['href']));

		$link = new static(array_merge($result, [
			'text' => $text,
			'rel' => $rel,
			'external' => static::isExternal($result['href']),
			'attr' => attributes([
				'href' => $result['href'],
				'rel' => $rel,
				'target' => $result['target'],
				'aria-current' => $result['current'],
				'aria-label' => $result['ariaLabel'],
				'download' => $result['download'] ? true : null,
			])->merge($result['attr']),
		]));

		$link->raw = $result;

		return $link;
	}

	public function fields(): Content
	{
		if (!isset($this->contentData)) {
			$this->contentData = new Content($this->content());
		}

		return $this->contentData;
	}

	public static function relAttribute(
		string $href,
		bool $newTab = false,
		array|null $additional = null
	): ?string {
		$rel = [];
		$external = static::isExternal($href);

		if ($external) {
			$rel[] = 'external';
		}

		// `target="_blank"` keeps `window.opener` unless `noopener` is set,
		// including for same-origin URLs.
		if ($newTab) {
			$rel[] = 'noopener';

			if ($external) {
				$rel[] = 'noreferrer';
			}
		}

		if (is_array($additional)) {
			$rel = array_merge($rel, $additional);
			$rel = array_unique($rel);
		}

		return count($rel) > 0 ? implode(' ', $rel) : null;
	}


	public static function isExternal(string $href): bool
	{
		$scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

		// These schemes have no host, but they are not links to another site.
		if (in_array($scheme, ['mailto', 'tel'], true)) {
			return false;
		}

		$host = parse_url($href, PHP_URL_HOST);

		if ($host === null && $scheme === '') {
			// relative URLs (e.g. `/foo`, `#anchor`) always point to this site
			return false;
		}

		return $host !== parse_url(kirby()->url('index'), PHP_URL_HOST);
	}

	/**
	 * Returns the `aria-current` value as string for given page object
	 * or boolean `false` if the $model is not the current page.
	 */
	public static function ariaCurrentValue(ModelWithContent $model): string|bool
	{
		if (!$model instanceof Page) {
			return false;
		}

		if ($model->isActive()) {
			return 'page';}

		if ($model->isOpen()) {
			return 'true';
		}

		return false;
	}

	/**
	 * Generates a fallback text for given URL.
	 */
	protected static function fallbackText(string $href): string {
		$scheme = parse_url($href, PHP_URL_SCHEME);

		if (in_array($scheme, ['mailto', 'tel'])) {
			// Url::short() does not support `mailto:` or `tel:` links
			return parse_url($href, PHP_URL_PATH);
		} else if (in_array($scheme, ['http', 'https', 'ftp'])) {
			return Url::short($href);
		}

		return $href;
	}

	/**
	 * Converts the link object to HTML.
	 */
	public function __toString() : string {
		return Str::template('<a {attr}>{text}</a>', [
			'attr' => (string)$this->attr(),
			'text' => html($this->text()),
		]);
	}
}
