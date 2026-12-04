<?php

use FabianMichael\Links\Link;
use Kirby\Cms\Block;
use Kirby\Cms\Blocks;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\StructureObject;
use Kirby\Content\Content;
use Kirby\Filesystem\Asset;
use Kirby\Content\Field;

if (function_exists('resolve_link') === false) {
	function resolve_link(
		Link|Page|File|Asset|Block|Blocks|Field|StructureObject|Content|string|null $link,
		array $options = []): ?Link
	{
		return Link::resolve($link, $options);
	}
}
