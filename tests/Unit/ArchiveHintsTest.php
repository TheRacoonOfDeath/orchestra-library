<?php

declare(strict_types=1);

namespace Orchestra\Library\Tests\Unit;

use Orchestra\Library\Piece\ArchiveHints;
use Orchestra\Library\Piece\Piece;
use PHPUnit\Framework\TestCase;

final class ArchiveHintsTest extends TestCase
{
    /** @var list<list<int>> The piece IDs the filter was asked for */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->asked = [];
        $GLOBALS['orchestra_library_test_filters'] = [
            ArchiveHints::FILTER => [function (array $hints, array $pieceIds): array {
                $this->asked[] = $pieceIds;
                foreach ($pieceIds as $pieceId) {
                    $hints[$pieceId] = " Hint for {$pieceId} ";
                }

                return $hints;
            }],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['orchestra_library_test_filters']);
    }

    public function testAsksOnceForThePublishedPiecesThatAreNotArchived(): void
    {
        $hints = (new ArchiveHints())->for(
            [self::piece(1), self::piece(2, archived: true), self::piece(3, published: false), self::piece(4)],
            true
        );

        $this->assertSame([[1, 4]], $this->asked);
        $this->assertSame([1 => 'Hint for 1', 4 => 'Hint for 4'], $hints);
    }

    public function testAsksNothingForViewersWhoMayNotEditPieces(): void
    {
        $this->assertSame([], (new ArchiveHints())->for([self::piece(1)], false));
        $this->assertSame([], $this->asked);
    }

    public function testAsksNothingWithoutPiecesToHint(): void
    {
        $this->assertSame([], (new ArchiveHints())->for([self::piece(1, archived: true)], true));
        $this->assertSame([], $this->asked);
    }

    public function testKeepsOnlyNonEmptyTextsForThePiecesAskedFor(): void
    {
        $GLOBALS['orchestra_library_test_filters'][ArchiveHints::FILTER][] = static fn (array $hints): array => [
            1 => '  ',
            2 => 'Hint for 2',
            9 => 'Not asked for',
            4 => ['not', 'a', 'string'],
        ];

        $this->assertSame(
            [2 => 'Hint for 2'],
            (new ArchiveHints())->for([self::piece(1), self::piece(2), self::piece(3), self::piece(4)], true)
        );
    }

    public function testIgnoresAFilterThatReturnsNoArray(): void
    {
        $GLOBALS['orchestra_library_test_filters'][ArchiveHints::FILTER] = [static fn (): string => 'broken'];

        $this->assertSame([], (new ArchiveHints())->for([self::piece(1)], true));
    }

    private static function piece(int $id, bool $archived = false, bool $published = true): Piece
    {
        return new Piece($id, 'Piece ' . $id, '', '', $archived, $published);
    }
}
