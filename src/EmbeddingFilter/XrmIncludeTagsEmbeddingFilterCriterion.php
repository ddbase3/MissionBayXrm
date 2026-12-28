<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of MissionBayXrm for BASE3 Framework.
 *
 * MissionBayXrm integrates XRM content with MissionBay agent workflows.
 * Its pipeline indexes XRM sysentries into a vector database.
 * Incremental updates, deduplication and deletions are coordinated.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/missionbayxrm
 * https://github.com/ddbase3/MissionBayXrm
 **********************************************************************/

namespace Base3\MissionBayXrm\EmbeddingFilter;

/** Admits entries with at least one selected tag. */
final class XrmIncludeTagsEmbeddingFilterCriterion extends AbstractXrmTagEmbeddingFilterCriterion {

	public static function getName(): string {
		return 'xrmincludetagsembeddingfiltercriterion';
	}

	protected function acceptsTags(array $tags, array $values): bool {
		return array_intersect($tags, $values) !== [];
	}
}
