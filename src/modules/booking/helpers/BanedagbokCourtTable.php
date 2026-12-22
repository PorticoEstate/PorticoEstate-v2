<?php

namespace App\modules\booking\helpers;

use App\modules\booking\repositories\BanedagbokCourtLinkRepository;

/**
 * The content of the court table on the building form (part of GH issue 1583): one row per court with the resources it is
 * linked to, and the links that do not apply. Pure: the saved links and the resources come from
 * BanedagbokCourtLinkRepository, and the template (building_form.xsl) does the markup.
 */
final class BanedagbokCourtTable
{
	/**
	 * courts   the courts of the building's venue that have a link, or were posted, sorted by name. Per court:
	 *            options  every resource that can be linked, with selected = 1 for those that are;
	 *            inert    the names of the resources the court is linked to that have got a venue of their own: the link
	 *                     does not apply, the resource is no option, and the next save drops it.
	 *          A link to a resource that has left the building is not shown; the next save drops it too.
	 * options  the resources that can be linked, none selected: for a court without links.
	 * stale    the links made for another venue than the building's current one, per venue, each with the key that marks
	 *          it for deletion. They are kept until then, and apply again if the building gets that venue back.
	 *
	 * @param array $links BanedagbokCourtLinkRepository::allLinks()
	 * @param array $resources BanedagbokCourtLinkRepository::buildingResources()
	 * @param array<int, array{court: mixed, resource_ids: mixed}>|null $posted the courts of a refused save: each one
	 *     replaces what is saved for that court. Null shows what is saved.
	 * @param array $deletions the keys of the links marked for deletion in a refused save, as posted: still marked
	 * @return array{courts: array, options: array, stale: array}
	 */
	public static function build(array $links, array $resources, ?array $posted = null, array $deletions = []): array
	{
		$marked = array_fill_keys(array_map([BanedagbokCourtLinkRepository::class, 'normaliseCourtName'], array_filter($deletions, 'is_string')), true);
		$names = array_column($resources, 'name', 'id');
		$linkable = array_filter($resources, static fn(array $resource): bool => !$resource['own_venue']);
		$linkableIds = array_fill_keys(array_column($linkable, 'id'), true);

		$courts = [];
		$stale = [];
		foreach ($links as $link)
		{
			if ($link['stale'])
			{
				$key = BanedagbokCourtLinkRepository::linkKey($link);
				$stale[$link['venue_unit_id']][] = [
					'key' => $key,
					'court' => $link['court_name'],
					'resource' => $link['resource_name'],
					'marked' => isset($marked[$key]) ? 1 : 0,
				];
			}
			else if ($link['resource_in_building'])
			{
				$key = BanedagbokCourtLinkRepository::courtKey($link['court_name']);
				$courts[$key]['court'] ??= $link['court_name'];
				$courts[$key][$link['resource_own_venue'] ? 'inert' : 'linked'][$link['resource_id']] = true;
			}
		}

		$replaced = [];
		foreach ($posted ?? [] as $entry)
		{
			$court = is_string($entry['court']) ? BanedagbokCourtLinkRepository::normaliseCourtName($entry['court']) : '';
			if ($court === '')
			{
				continue;
			}
			$key = BanedagbokCourtLinkRepository::courtKey($court);
			$courts[$key]['court'] ??= $court;
			if (!isset($replaced[$key]))
			{
				$courts[$key]['linked'] = [];
				$replaced[$key] = true;
			}
			foreach (is_array($entry['resource_ids']) ? $entry['resource_ids'] : [] as $id)
			{
				if (is_scalar($id) && isset($names[(int)$id]))
				{
					$courts[$key][isset($linkableIds[(int)$id]) ? 'linked' : 'inert'][(int)$id] = true;
				}
			}
		}
		ksort($courts, SORT_NATURAL);

		$rows = [];
		foreach ($courts as $court)
		{
			$rows[] = [
				'court' => $court['court'],
				'options' => self::options($linkable, $court['linked'] ?? []),
				'inert' => array_map(static fn(int $id): array => ['name' => $names[$id]], array_keys($court['inert'] ?? [])),
			];
		}

		$staleRows = [];
		foreach ($stale as $venueUnitId => $staleLinks)
		{
			$staleRows[] = ['venue_unit_id' => $venueUnitId, 'links' => $staleLinks];
		}

		return ['courts' => $rows, 'options' => self::options($linkable, []), 'stale' => $staleRows];
	}

	/** @param array<int, true> $selectedIds */
	private static function options(array $resources, array $selectedIds): array
	{
		return array_values(array_map(static fn(array $resource): array => [
			'id' => $resource['id'],
			'name' => $resource['name'],
			'active' => $resource['active'] ? 1 : 0,
			'selected' => isset($selectedIds[$resource['id']]) ? 1 : 0,
		], $resources));
	}
}
