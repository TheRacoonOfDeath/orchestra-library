<?php

declare(strict_types=1);

namespace Orchestra\Library;

use Orchestra\Core\Ui\Pages;
use Orchestra\Library\Download\DownloadController;
use Orchestra\Library\File\FileRepository;
use Orchestra\Library\File\LibraryFile;
use Orchestra\Library\Frontend\LibraryShortcode;
use Orchestra\Library\Part\Instrument;
use Orchestra\Library\Part\Instruments;
use Orchestra\Library\Part\Part;
use Orchestra\Library\Part\PartRepository;
use Orchestra\Library\Piece\Piece;
use Orchestra\Library\Piece\PieceRepository;

/**
 * The public, read-only API of orchestra-library for other plugins.
 *
 *     $library = \Orchestra\Library\Plugin::instance()->library();
 *
 * Other plugins must not access the library's tables or post meta directly.
 */
final class LibraryService
{
    public function __construct(
        private readonly PieceRepository $pieces,
        private readonly PartRepository $parts,
        private readonly FileRepository $files,
        private readonly Instruments $instruments,
    ) {
    }

    public function piece(int $pieceId): ?Piece
    {
        return $this->pieces->find($pieceId);
    }

    /**
     * Published pieces matching the query in title, description or composer.
     *
     * @return list<Piece>
     */
    public function searchPieces(string $query = '', bool $includeArchived = false, int $limit = 100): array
    {
        return $this->pieces->search($query, $includeArchived, $limit);
    }

    /**
     * Since 0.16: the URL of the piece's editor on the library page, or null if no published page
     * contains `[orchestra_library]`. With a back URL (of this site), the editor's back link and
     * "Cancel" lead there instead of to the library, labelled with the back label. Show it only to
     * users with {@see Capabilities::PIECE_EDIT}.
     */
    public function pieceEditUrl(int $pieceId, string $backUrl = '', string $backLabel = ''): ?string
    {
        $page = Pages::url(LibraryShortcode::TAG);
        if ($page === null) {
            return null;
        }
        $args = [LibraryShortcode::PIECE_PARAMETER => (string) $pieceId];
        if ($backUrl !== '') {
            $args[LibraryShortcode::BACK_PARAMETER] = $backUrl;
            if ($backLabel !== '') {
                $args[LibraryShortcode::BACK_LABEL_PARAMETER] = $backLabel;
            }
        }

        return \add_query_arg(\array_map('rawurlencode', $args), $page);
    }

    public function part(int $partId): ?Part
    {
        return $this->parts->find($partId);
    }

    /**
     * @param list<int> $partIds
     * @return list<Part> in the given order; unknown IDs are skipped
     */
    public function partsByIds(array $partIds): array
    {
        return $this->parts->findMany($partIds);
    }

    /**
     * @return list<Part> ordered by position
     */
    public function parts(int $pieceId): array
    {
        return $this->parts->forPiece($pieceId);
    }

    /**
     * The instruments that voices are built from.
     *
     * @return list<Instrument> sorted by name
     */
    public function instruments(): array
    {
        return $this->instruments->all();
    }

    /**
     * Since 0.11: the label of the part with the short name of its instrument, e.g.
     * "Solo Git 1 (tief)", for places with little space. It is the name if the instrument has no
     * short name, and for parts without an instrument.
     */
    public function shortName(Part $part): string
    {
        if ($part->instrumentId === 0) {
            return $part->name;
        }
        $instrument = $this->instruments->find($part->instrumentId);

        return $instrument === null ? $part->name : $part->voice()->label($instrument, true);
    }

    public function sheetMusic(int $partId): ?LibraryFile
    {
        return $this->files->forPart($partId);
    }

    /**
     * @return list<LibraryFile> files of the piece itself (score, notes, …)
     */
    public function pieceFiles(int $pieceId): array
    {
        return $this->files->pieceFiles($pieceId);
    }

    public function downloadUrl(LibraryFile $file): string
    {
        return DownloadController::fileUrl($file->id);
    }

    /**
     * A URL that downloads the sheet music of the given parts as one zip archive.
     *
     * @param list<int> $partIds
     * @param string $archiveName File name of the archive without extension, e.g. "Spring Concert 2027"
     */
    public function bundleDownloadUrl(array $partIds, string $archiveName): string
    {
        return DownloadController::bundleUrl($partIds, $archiveName);
    }
}
