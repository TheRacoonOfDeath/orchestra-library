<?php

declare(strict_types=1);

namespace Orchestra\Library\Piece;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Library\Capabilities;
use Orchestra\Library\Download\DownloadController;
use Orchestra\Library\File\FileRepository;
use Orchestra\Library\File\LibraryFile;
use Orchestra\Library\File\UploadValidator;
use Orchestra\Library\Part\Instrument;
use Orchestra\Library\Part\Instruments;
use Orchestra\Library\Part\Part;
use Orchestra\Library\Part\PartNames;
use Orchestra\Library\Part\PartRepository;
use Orchestra\Library\Part\Voice;

/**
 * The fields for editing a piece: details, parts with sheet music, and piece files. Rendered in the
 * meta boxes of the piece editor in wp-admin and on the library page; saved by {@see PieceFormHandler}.
 * The surrounding form must use `multipart/form-data`.
 */
final class PieceForm
{
    public const FIELD_COMPOSER = 'orchestra_library_composer';
    public const FIELD_ARCHIVED = 'orchestra_library_archived';
    public const FIELD_DURATION_MINUTES = 'orchestra_library_duration_minutes';
    public const FIELD_DURATION_SECONDS = 'orchestra_library_duration_seconds';
    public const FIELD_PARTS = 'orchestra_parts';
    /** The delete button of a part submits the form with the part's ID in this field. */
    public const FIELD_DELETE_PART = 'orchestra_delete_part';
    public const FIELD_NEW_PARTS = 'orchestra_new_parts';
    /** The keys of the part rows in display order: part IDs, or "new:INDEX" for new rows. */
    public const FIELD_PART_ORDER = 'orchestra_part_order';
    public const NEW_PART_KEY_PREFIX = 'new:';
    public const FIELD_PART_FILE = 'orchestra_part_file';
    public const FIELD_NEW_PART_FILE = 'orchestra_new_part_file';
    /** The display names of the existing piece files, by file ID. */
    public const FIELD_PIECE_FILE_NAMES = 'orchestra_piece_file_names';
    /** The display names of new piece files, by row key; the files are in {@see FIELD_NEW_PIECE_FILE}. */
    public const FIELD_NEW_PIECE_FILES = 'orchestra_new_piece_files';
    public const FIELD_NEW_PIECE_FILE = 'orchestra_new_piece_file';

    /** orchestra-ui.js (orchestra-core 0.22 or later) requires the marked fields of a row together. */
    private const REQUIRED_TOGETHER = 'data-orchestra-required-together';
    public const FIELD_DELETE_PIECE_FILES = 'orchestra_delete_piece_files';
    /** The remove button of a part's sheet music submits the part's ID in this field. */
    public const FIELD_REMOVE_PART_FILE = 'orchestra_remove_part_file';
    /** The delete button of a piece file submits the file's ID in this field. */
    public const FIELD_DELETE_PIECE_FILE = 'orchestra_delete_piece_file';
    /**
     * Which part of the form was submitted: {@see SECTION_PIECE} (details and piece files) or
     * {@see SECTION_PARTS}. Without it (wp-admin), every section is saved.
     */
    public const FIELD_SECTION = 'orchestra_library_section';
    public const SECTION_PIECE = 'piece';
    public const SECTION_PARTS = 'parts';

    public function __construct(
        private readonly PartRepository $parts,
        private readonly FileRepository $files,
        private readonly Instruments $instruments,
    ) {
    }

    public function details(?Piece $piece): string
    {
        return '<div class="orchestra-stack">'
            . Html::field(
                'orchestra-library-composer',
                \__('Composer', 'orchestra-library'),
                '<input type="text" id="orchestra-library-composer" name="' . self::FIELD_COMPOSER . '" value="'
                    . \esc_attr($piece->composer ?? '') . '">'
            )
            . self::duration($piece?->duration)
            . '<label class="orchestra-checkbox"><input type="checkbox" name="' . self::FIELD_ARCHIVED . '" value="1"'
            . \checked($piece->archived ?? false, true, false) . '> <span>'
            . \esc_html__('Archived', 'orchestra-library')
            . '</span></label><p class="orchestra-muted">' . \esc_html__(
                'Archived pieces are hidden in the library and cannot be added to new projects.',
                'orchestra-library'
            ) . '</p></div>';
    }

    private static function duration(?int $seconds): string
    {
        $minutes = $seconds === null ? '' : (string) \intdiv($seconds, 60);
        $rest = $seconds === null ? '' : (string) ($seconds % 60);

        return '<div class="orchestra-field"><span class="orchestra-field__label">'
            . \esc_html__('Duration', 'orchestra-library') . '</span><div class="orchestra-actions">'
            . '<input type="number" id="orchestra-library-duration-minutes" name="' . self::FIELD_DURATION_MINUTES
            . '" value="' . \esc_attr($minutes) . '" min="0" max="' . Duration::MAX_MINUTES . '" step="1"'
            . ' inputmode="numeric" style="width:6rem" aria-label="'
            . \esc_attr__('Minutes', 'orchestra-library') . '">'
            . '<label for="orchestra-library-duration-minutes">' . \esc_html__('min', 'orchestra-library') . '</label>'
            . '<input type="number" id="orchestra-library-duration-seconds" name="' . self::FIELD_DURATION_SECONDS
            . '" value="' . \esc_attr($rest) . '" min="0" max="59" step="1"'
            . ' inputmode="numeric" style="width:6rem" aria-label="'
            . \esc_attr__('Seconds', 'orchestra-library') . '">'
            . '<label for="orchestra-library-duration-seconds">' . \esc_html__('sec', 'orchestra-library') . '</label>'
            . '</div><span class="orchestra-field__hint">'
            . \esc_html__('How long the piece takes. Leave empty if not known.', 'orchestra-library')
            . '</span></div>';
    }

    public function parts(int $pieceId): string
    {
        $parts = $pieceId > 0 ? $this->parts->forPiece($pieceId) : [];
        $sheetMusic = $this->files->forParts(\array_map(static fn (Part $part): int => $part->id, $parts));
        $canManageFiles = \current_user_can(Capabilities::SHEET_MUSIC_MANAGE);
        $instruments = $this->instruments->all();

        $headings = [
            '',
            \__('Solo', 'orchestra-library'),
            \__('Instrument', 'orchestra-library'),
            \__('Number', 'orchestra-library'),
            \__('Free text', 'orchestra-library'),
            \__('Sheet music', 'orchestra-library'),
            \__('Delete', 'orchestra-library'),
        ];
        $html = '<div class="orchestra-table-wrap"><table class="orchestra-table orchestra-table--stacked"><thead><tr>';
        foreach ($headings as $heading) {
            $html .= '<th scope="col">' . \esc_html($heading) . '</th>';
        }
        $html .= '</tr></thead><tbody id="orchestra-library-part-rows" data-orchestra-sortable>';

        foreach ($parts as $part) {
            $field = self::FIELD_PARTS . '[' . $part->id . ']';
            $file = $sheetMusic[$part->id] ?? null;
            $fileCell = '';
            if ($file !== null) {
                // The file and its remove button on one line.
                $fileCell .= '<div class="orchestra-actions"><span>' . self::fileLink($file) . '</span>';
                if ($canManageFiles) {
                    /* translators: %s: part name */
                    $confirm = \__('Remove the sheet music of "%s"?', 'orchestra-library');
                    $fileCell .= self::immediateButton(
                        self::FIELD_REMOVE_PART_FILE,
                        $part->id,
                        \__('Remove', 'orchestra-library'),
                        \sprintf($confirm, $part->name)
                    );
                }
                $fileCell .= '</div>';
            }
            if ($canManageFiles) {
                $label = $file === null
                    ? \__('Upload sheet music', 'orchestra-library')
                    : \__('Replace sheet music', 'orchestra-library');
                $fileCell .= self::fileInput(self::FIELD_PART_FILE . '[' . $part->id . ']', $label);
            }

            $html .= $this->row(
                $headings,
                self::moveButtons((string) $part->id, $part->name),
                ...[
                    ...self::voiceCells($field, $part->voice(), $instruments, $part->name),
                    $fileCell,
                    self::deleteButton($part),
                ]
            );
        }

        $html .= $this->newRow($headings, '0', $canManageFiles, $instruments) . '</tbody></table></div>';
        $html .= '<template id="orchestra-library-new-part">'
            . $this->newRow($headings, '__INDEX__', $canManageFiles, $instruments) . '</template>';

        return $html
            . '<div class="orchestra-actions"><button type="button" class="orchestra-button orchestra-button--small"'
            . ' data-orchestra-add-row="orchestra-library-new-part"'
            . ' data-orchestra-target="orchestra-library-part-rows">'
            . \esc_html__('+ Add part', 'orchestra-library') . '</button><span class="orchestra-muted">' . \esc_html__(
                'Change the order with the arrow buttons. Every part has one sheet music file;'
                    . ' uploading a new file replaces the old one. Missing instruments are added under'
                    . ' "Instruments" in the library.',
                'orchestra-library'
            ) . '</span></div>';
    }

    /**
     * Deletes the part right away, after a confirmation; the other changes in the form are saved
     * with it.
     */
    private static function deleteButton(Part $part): string
    {
        /* translators: %s: part name */
        $confirm = \__('Delete the part "%s" and its sheet music?', 'orchestra-library');

        return self::immediateButton(
            self::FIELD_DELETE_PART,
            $part->id,
            \__('Delete part', 'orchestra-library'),
            \sprintf($confirm, $part->name)
        );
    }

    /**
     * A button that deletes or removes something right away, after a confirmation. It submits the
     * whole form, so the other changes are saved with it.
     */
    private static function immediateButton(string $field, int $id, string $label, string $confirm): string
    {
        return '<button type="submit" class="orchestra-button orchestra-button--small orchestra-button--danger"'
            . ' name="' . \esc_attr($field) . '" value="' . $id . '" formnovalidate'
            . ' data-orchestra-confirm="' . \esc_attr($confirm) . '">' . \esc_html($label) . '</button>';
    }

    /**
     * The files of the whole piece, each with a display name that is shown instead of the file
     * name, like the parts with their sheet music.
     */
    public function pieceFiles(int $pieceId): string
    {
        $files = $pieceId > 0 ? $this->files->pieceFiles($pieceId) : [];
        $canManageFiles = \current_user_can(Capabilities::SHEET_MUSIC_MANAGE);

        $html = '<p class="orchestra-muted">' . \esc_html__(
            'Files for the whole piece, e.g. the full score, performance notes, a MIDI file or a ZIP archive.'
                . ' The name is shown in the library instead of the file name.',
            'orchestra-library'
        ) . '</p>';
        if ($files === [] && !$canManageFiles) {
            return $html;
        }

        $headings = [
            \__('Name', 'orchestra-library'),
            \__('File', 'orchestra-library'),
            \__('Delete', 'orchestra-library'),
        ];
        $html .= '<div class="orchestra-table-wrap"><table class="orchestra-table orchestra-table--stacked">'
            . '<thead><tr>';
        foreach ($headings as $heading) {
            $html .= '<th scope="col">' . \esc_html($heading) . '</th>';
        }
        $html .= '</tr></thead><tbody id="orchestra-library-piece-file-rows">';
        foreach ($files as $file) {
            $download = '<div class="orchestra-actions">'
                . Form::link(DownloadController::fileUrl($file->id), \__('Download', 'orchestra-library'), 'small')
                . '<span class="orchestra-muted">' . \esc_html(\size_format($file->size) ?: '') . '</span></div>';
            if (!$canManageFiles) {
                $html .= $this->row($headings, \esc_html($file->displayName), $download, '');
                continue;
            }
            /* translators: %s: name of a piece file */
            $confirm = \__('Delete the file "%s"?', 'orchestra-library');
            $html .= $this->row(
                $headings,
                self::displayNameInput(self::FIELD_PIECE_FILE_NAMES . '[' . $file->id . ']', $file->displayName, true),
                $download,
                self::immediateButton(
                    self::FIELD_DELETE_PIECE_FILE,
                    $file->id,
                    \__('Delete', 'orchestra-library'),
                    \sprintf($confirm, $file->displayName)
                )
            );
        }
        if ($canManageFiles) {
            $html .= $this->newPieceFileRow($headings, '0');
        }
        $html .= '</tbody></table></div>';
        if (!$canManageFiles) {
            return $html;
        }

        return $html . '<template id="orchestra-library-new-piece-file">'
            . $this->newPieceFileRow($headings, '__INDEX__') . '</template>'
            . '<div class="orchestra-actions"><button type="button" class="orchestra-button orchestra-button--small"'
            . ' data-orchestra-add-row="orchestra-library-new-piece-file"'
            . ' data-orchestra-target="orchestra-library-piece-file-rows">'
            . \esc_html__('+ Add file', 'orchestra-library') . '</button></div>';
    }

    /**
     * @param list<string> $headings
     */
    private function newPieceFileRow(array $headings, string $key): string
    {
        return $this->row(
            $headings,
            self::displayNameInput(self::FIELD_NEW_PIECE_FILES . '[' . $key . ']', '', false),
            self::fileInput(
                self::FIELD_NEW_PIECE_FILE . '[' . $key . ']',
                \__('Upload piece file', 'orchestra-library'),
                true,
                true
            ),
            '<button type="button" class="orchestra-button orchestra-button--small" data-orchestra-remove-row>'
                . \esc_html__('Remove', 'orchestra-library') . '</button>'
        );
    }

    /**
     * Names of existing files are required. A new row may stay empty, but its name and file are
     * required together, so the browser asks for the missing one before a chosen file is lost to
     * the server's error.
     */
    private static function displayNameInput(string $name, string $value, bool $required): string
    {
        return '<input type="text" name="' . \esc_attr($name) . '" value="' . \esc_attr($value) . '" maxlength="'
            . LibraryFile::MAX_DISPLAY_NAME_LENGTH . '"'
            . ($required ? ' required' : ' ' . self::REQUIRED_TOGETHER)
            . ' placeholder="' . \esc_attr__('e.g. Full score', 'orchestra-library') . '" aria-label="'
            . \esc_attr__('Name of the piece file', 'orchestra-library') . '">';
    }

    /**
     * @param list<Part> $parts
     */
    public static function nextPosition(array $parts): int
    {
        return $parts === [] ? 1 : \max(\array_map(static fn (Part $part): int => $part->position, $parts)) + 1;
    }

    public static function fileLink(LibraryFile $file): string
    {
        return '<a href="' . \esc_url(DownloadController::fileUrl($file->id)) . '">' . \esc_html($file->originalName)
            . '</a> <span class="orchestra-muted">(' . \esc_html(\size_format($file->size) ?: '') . ')</span>';
    }

    /**
     * @param list<string> $headings
     * @param list<Instrument> $instruments
     */
    private function newRow(array $headings, string $key, bool $canManageFiles, array $instruments): string
    {
        $field = self::FIELD_NEW_PARTS . '[' . $key . ']';
        $name = \__('New part', 'orchestra-library');

        return $this->row(
            $headings,
            self::moveButtons(self::NEW_PART_KEY_PREFIX . $key, $name),
            ...[
                ...self::voiceCells($field, new Voice(0, false, 0, ''), $instruments, $name),
                $canManageFiles
                    ? self::fileInput(self::FIELD_NEW_PART_FILE . '[' . $key
                        . ']', \__('Upload sheet music', 'orchestra-library'))
                    : '',
                '<button type="button" class="orchestra-button orchestra-button--small" data-orchestra-remove-row>'
                    . \esc_html__('Remove', 'orchestra-library') . '</button>',
            ]
        );
    }

    /**
     * The fields of a voice in the order of its label: solo, instrument, number and free text.
     *
     * @param list<Instrument> $instruments sorted by name
     * @return list<string>
     */
    private static function voiceCells(string $field, Voice $voice, array $instruments, string $partName): array
    {
        $field = \esc_attr($field);
        /* translators: 1: field, e.g. "Instrument", 2: part name */
        $of = \__('%1$s of %2$s', 'orchestra-library');
        $label = static fn (string $what): string => \esc_attr(\sprintf($of, $what, $partName));

        $instrumentOptions = '<option value="0">–</option>';
        foreach ($instruments as $instrument) {
            $instrumentOptions .= '<option value="' . $instrument->id . '"'
                . \selected($voice->instrumentId, $instrument->id, false) . '>' . \esc_html($instrument->name)
                . '</option>';
        }
        $numberOptions = '<option value="0"></option>';
        for ($number = 1; $number <= Voice::MAX_NUMBER; $number++) {
            $numberOptions .= '<option value="' . $number . '"' . \selected($voice->number, $number, false) . '>'
                . $number . '</option>';
        }

        return [
            '<input type="checkbox" name="' . $field . '[solo]" value="1"' . \checked($voice->solo, true, false)
                . ' aria-label="' . $label(\__('Solo', 'orchestra-library')) . '">',
            '<select name="' . $field . '[instrument]" aria-label="' . $label(\__('Instrument', 'orchestra-library'))
                . '">' . $instrumentOptions . '</select>',
            '<select name="' . $field . '[number]" aria-label="' . $label(\__('Number', 'orchestra-library')) . '">'
                . $numberOptions . '</select>',
            '<input type="text" name="' . $field . '[note]" maxlength="' . PartNames::MAX_LENGTH . '" value="'
                . \esc_attr($voice->note) . '" aria-label="' . $label(\__('Free text', 'orchestra-library')) . '">',
        ];
    }

    /**
     * @param list<string> $headings
     */
    private function row(array $headings, string ...$cells): string
    {
        $html = '<tr>';
        foreach ($cells as $index => $cell) {
            $html .= '<td data-label="' . \esc_attr($headings[$index] ?? '') . '"><div class="orchestra-cell">' . $cell
                . '</div></td>';
        }

        return $html . '</tr>';
    }

    /**
     * The buttons that move a row up or down; the hidden field submits the row's place in the order.
     */
    private static function moveButtons(string $key, string $name): string
    {
        return Form::hidden(self::FIELD_PART_ORDER . '[]', $key) . Html::moveButtons($name);
    }

    private static function fileInput(
        string $name,
        string $label,
        bool $pieceFile = false,
        bool $requiredTogether = false,
    ): string {
        return '<input type="file" name="' . \esc_attr($name) . '" accept="'
            . \esc_attr(UploadValidator::acceptAttribute($pieceFile))
            . '" aria-label="' . \esc_attr($label) . '"'
            . ($requiredTogether ? ' ' . self::REQUIRED_TOGETHER : '') . '>';
    }
}
