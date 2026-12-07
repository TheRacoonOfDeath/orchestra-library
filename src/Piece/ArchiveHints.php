<?php

declare(strict_types=1);

namespace Orchestra\Library\Piece;

/**
 * Hints next to pieces for those who maintain the library, e.g. that a piece has not been in a
 * project for a long time (orchestra-projects), so they can archive it. Other plugins give them
 * through the filter {@see self::FILTER}; nothing is stored.
 */
final class ArchiveHints
{
    /**
     * Filter: `array<int, string> $hints, list<int> $pieceIds` => piece ID => hint (plain text).
     */
    public const FILTER = 'orchestra_library_archive_hints';

    /**
     * The hints for the published pieces that are not archived, for viewers who may edit pieces.
     *
     * @param list<Piece> $pieces
     * @param bool $mayEdit Whether the viewer has {@see \Orchestra\Library\Capabilities::PIECE_EDIT}
     * @return array<int, string> piece ID => hint
     */
    public function for(array $pieces, bool $mayEdit): array
    {
        if (!$mayEdit) {
            return [];
        }

        $pieceIds = [];
        foreach ($pieces as $piece) {
            if ($piece->published && !$piece->archived) {
                $pieceIds[] = $piece->id;
            }
        }
        if ($pieceIds === []) {
            return [];
        }

        $filtered = \apply_filters(self::FILTER, [], $pieceIds);
        $hints = [];
        foreach (\is_array($filtered) ? $filtered : [] as $pieceId => $hint) {
            if (\is_int($pieceId) && \in_array($pieceId, $pieceIds, true) && \is_string($hint) && \trim($hint) !== '') {
                $hints[$pieceId] = \trim($hint);
            }
        }

        return $hints;
    }
}
