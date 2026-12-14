<?php

declare(strict_types=1);

namespace Orchestra\Library\Frontend;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Library\Capabilities;
use Orchestra\Library\Download\DownloadController;
use Orchestra\Library\File\FileRepository;
use Orchestra\Library\File\LibraryFile;
use Orchestra\Library\Part\Part;
use Orchestra\Library\Part\PartRepository;
use Orchestra\Library\Piece\ArchiveHints;
use Orchestra\Library\Piece\Duration;
use Orchestra\Library\Piece\Piece;
use Orchestra\Library\Piece\PieceForm;
use Orchestra\Library\Piece\PieceRepository;

/**
 * `[orchestra_library]`: search the library and download sheet music. Maintainers also create and
 * edit pieces, parts and files here (`?orchestra_piece=ID` or `new`) and maintain the instruments
 * (`?orchestra_library_view=instruments`).
 */
final class LibraryShortcode
{
    public const TAG = 'orchestra_library';
    public const PIECE_PARAMETER = 'orchestra_piece';
    public const VIEW_PARAMETER = 'orchestra_library_view';
    public const VIEW_INSTRUMENTS = 'instruments';
    /** The tab of the piece editor: {@see TAB_PIECE} (default) or {@see TAB_PARTS}. */
    public const TAB_PARAMETER = 'orchestra_piece_tab';
    public const TAB_PIECE = 'piece';
    public const TAB_PARTS = 'parts';
    /** Since 0.16: where the back link of the piece editor leads instead of the library (same site only). */
    public const BACK_PARAMETER = 'orchestra_back';
    /** Since 0.16: the text of that back link, e.g. the title of a project. */
    public const BACK_LABEL_PARAMETER = 'orchestra_back_label';

    private const QUERY_PARAMETER = 'orchestra_q';
    private const ARCHIVED_PARAMETER = 'orchestra_archived';
    private const MAX_RESULTS = 100;

    public function __construct(
        private readonly PieceRepository $pieces,
        private readonly PartRepository $parts,
        private readonly FileRepository $files,
        private readonly PieceForm $form,
        private readonly InstrumentsView $instruments,
        private readonly ArchiveHints $hints,
    ) {
    }

    public function register(): void
    {
        \add_shortcode(self::TAG, [$this, 'render']);
    }

    /**
     * @internal Shortcode callback.
     */
    public function render(): string
    {
        if (!\is_user_logged_in()) {
            return Html::loginRequired(\__('Please log in to see the library.', 'orchestra-library'));
        }
        if (!\current_user_can(Capabilities::PIECE_READ)) {
            return Html::notAllowed(\__('You are not allowed to see the library.', 'orchestra-library'));
        }

        $canEdit = \current_user_can(Capabilities::PIECE_EDIT);
        if ($canEdit && ($_GET[self::VIEW_PARAMETER] ?? '') === self::VIEW_INSTRUMENTS) {
            return Html::page('<p class="orchestra-back"><a href="' . \esc_url(self::baseUrl()) . '">&larr; '
                . \esc_html__('Library', 'orchestra-library') . '</a></p><h2>'
                . \esc_html__('Instruments', 'orchestra-library') . '</h2>' . $this->instruments->form());
        }

        $requested = \is_string($_GET[self::PIECE_PARAMETER] ?? null) ? $_GET[self::PIECE_PARAMETER] : '';
        if ($requested !== '' && $canEdit) {
            return Html::page($this->editor($requested === 'new' ? 0 : \absint($requested)));
        }

        return Html::page($this->list());
    }

    private function list(): string
    {
        $query = \is_string($_GET[self::QUERY_PARAMETER] ?? null)
            ? \sanitize_text_field(\wp_unslash($_GET[self::QUERY_PARAMETER]))
            : '';
        $canEdit = \current_user_can(Capabilities::PIECE_EDIT);
        $withArchived = $canEdit && ($_GET[self::ARCHIVED_PARAMETER] ?? '') === '1';
        $pieces = $this->pieces->search($query, $withArchived, self::MAX_RESULTS);

        $pieceIds = \array_map(static fn (Piece $piece): int => $piece->id, $pieces);
        $partsByPiece = $this->parts->forPieces($pieceIds);
        $pieceFiles = $this->files->pieceFilesForPieces($pieceIds);
        $sheetMusic = $this->files->forParts(\array_map(
            static fn (Part $part): int => $part->id,
            \array_merge([], ...\array_values($partsByPiece))
        ));
        $canDownload = \current_user_can(Capabilities::SHEET_MUSIC_DOWNLOAD);
        $hints = $this->hints->for($pieces, $canEdit);
        $base = self::baseUrl();

        $html = '<div class="orchestra-toolbar"><form method="get" class="orchestra-actions" role="search" action="'
            . \esc_url($base) . '">' . self::permalinkQueryFields($base)
            . '<label class="screen-reader-text" for="orchestra-library-query">'
            . \esc_html__('Search pieces', 'orchestra-library') . '</label>'
            . '<input type="search" id="orchestra-library-query" name="' . self::QUERY_PARAMETER . '" value="'
            . \esc_attr($query) . '" placeholder="' . \esc_attr__('Title or composer', 'orchestra-library')
            . '" style="width:auto;min-width:14rem">'
            . ($withArchived ? Form::hidden(self::ARCHIVED_PARAMETER, '1') : '')
            . Form::submit(\__('Search', 'orchestra-library')) . '</form>';
        if ($canEdit) {
            $archivedLabel = $withArchived
                ? \__('Hide archived', 'orchestra-library')
                : \__('Show archived', 'orchestra-library');
            $archivedUrl = \add_query_arg(self::ARCHIVED_PARAMETER, $withArchived ? '0' : '1', $base);
            $newUrl = \add_query_arg(self::PIECE_PARAMETER, 'new', $base);
            $instrumentsUrl = \add_query_arg(self::VIEW_PARAMETER, self::VIEW_INSTRUMENTS, $base);
            $html .= '<div class="orchestra-actions">' . Form::link($archivedUrl, $archivedLabel)
                . Form::link($instrumentsUrl, \__('Instruments', 'orchestra-library'))
                . Form::link($newUrl, \__('New piece', 'orchestra-library'), 'primary') . '</div>';
        }
        $html .= '</div>';

        if ($pieces === []) {
            return $html . Html::empty($query !== ''
                ? \__('No pieces found. Try another title or composer.', 'orchestra-library')
                : \__(
                    'The library is still empty. Pieces appear here once they have been added.',
                    'orchestra-library'
                ));
        }

        $html .= '<div class="orchestra-cards">';
        foreach ($pieces as $piece) {
            // Those who edit pieces open the editor by clicking anywhere on the card; its own buttons and
            // disclosures stay clickable.
            $title = \esc_html($piece->title);
            $linked = $canEdit && \current_user_can('edit_post', $piece->id);
            if ($linked) {
                $title = '<a class="orchestra-card__link" href="'
                    . \esc_url(\add_query_arg(self::PIECE_PARAMETER, $piece->id, $base)) . '">' . $title . '</a>';
            }
            $html .= '<article class="orchestra-card' . ($linked ? ' orchestra-card--linked' : '') . '">'
                . '<div class="orchestra-toolbar"><h3 class="orchestra-card__title">' . $title . '</h3>'
                . ($piece->archived ? Html::badge(\__('Archived', 'orchestra-library'), 'warning') : '')
                . (isset($hints[$piece->id]) ? self::archiveHint($hints[$piece->id]) : '') . '</div>';
            $meta = \array_filter(
                [$piece->composer, $piece->duration === null ? '' : Duration::format($piece->duration)],
                static fn (string $value): bool => $value !== ''
            );
            if ($meta !== []) {
                $html .= '<div class="orchestra-card__meta">' . \esc_html(\implode(' · ', $meta)) . '</div>';
            }

            // Parts and piece files are collapsed, so that the cards stay short.
            $parts = $partsByPiece[$piece->id] ?? [];
            if ($parts !== []) {
                /* translators: %d: number of parts */
                $summary = \sprintf(\_n('%d part', '%d parts', \count($parts), 'orchestra-library'), \count($parts));
                $html .= '<details class="orchestra-disclosure"><summary>' . \esc_html($summary) . '</summary>'
                    . '<ul class="orchestra-list">';
                foreach ($parts as $part) {
                    $file = $sheetMusic[$part->id] ?? null;
                    $download = '';
                    if ($canDownload) {
                        // A part without a file says so, instead of looking like a missing button.
                        $download = $file === null
                            ? '<span class="orchestra-muted">' . \esc_html__('No sheet music', 'orchestra-library')
                                . '</span>'
                            : self::downloadButton($file);
                    }
                    $html .= '<li><span>' . \esc_html($part->name) . '</span>' . $download . '</li>';
                }
                $html .= '</ul></details>';
            }

            // The files of the whole piece, listed like the parts.
            $files = $pieceFiles[$piece->id] ?? [];
            if ($canDownload && $files !== []) {
                /* translators: %d: number of piece files */
                $count = \count($files);
                $summary = \sprintf(\_n('%d piece file', '%d piece files', $count, 'orchestra-library'), $count);
                $html .= '<details class="orchestra-disclosure"><summary>' . \esc_html($summary) . '</summary>'
                    . '<ul class="orchestra-list">';
                foreach ($files as $file) {
                    $html .= '<li><span>' . \esc_html($file->displayName) . '</span>' . self::downloadButton($file)
                        . '</li>';
                }
                $html .= '</ul></details>';
            }
            $html .= '</article>';
        }
        $html .= '</div>';

        if (\count($pieces) >= self::MAX_RESULTS) {
            $html .= '<p class="orchestra-muted">' . \esc_html__(
                'Only the first results are shown. Refine your search to find more pieces.',
                'orchestra-library'
            ) . '</p>';
        }

        return $html;
    }

    private function editor(int $pieceId): string
    {
        $piece = $pieceId > 0 ? $this->pieces->find($pieceId) : null;
        $base = self::baseUrl();
        $return = self::returnArgs();
        $backUrl = $return[self::BACK_PARAMETER] ?? $base;
        $back = '<p class="orchestra-back"><a href="' . \esc_url($backUrl) . '">&larr; '
            . \esc_html($return[self::BACK_LABEL_PARAMETER] ?? \__('Library', 'orchestra-library'))
            . '</a></p>';
        if ($pieceId > 0 && ($piece === null || !\current_user_can('edit_post', $pieceId))) {
            return $back . Html::empty(\__('The piece does not exist.', 'orchestra-library'));
        }

        if ($piece === null) {
            return $back . '<h2>' . \esc_html__('New piece', 'orchestra-library') . '</h2>'
                . $this->pieceTab(null, $backUrl);
        }

        $hint = $this->hints->for([$piece], true)[$piece->id] ?? null;
        $html = $back . ($hint === null
            ? '<h2>' . \esc_html($piece->title) . '</h2>'
            : '<div class="orchestra-toolbar"><h2>' . \esc_html($piece->title) . '</h2>'
                . self::archiveHint($hint) . '</div>');

        // Parts and piece files are on separate tabs, so that working on one cannot touch the other.
        $tabs = [
            self::TAB_PIECE => \__('Piece', 'orchestra-library'),
            self::TAB_PARTS => \__('Parts', 'orchestra-library'),
        ];
        $tab = \is_string($_GET[self::TAB_PARAMETER] ?? null) ? $_GET[self::TAB_PARAMETER] : '';
        $tab = isset($tabs[$tab]) ? $tab : self::TAB_PIECE;
        $html .= Html::tabs($tabs, $tab, static fn (string $key): string => \add_query_arg(
            \array_map('rawurlencode', [self::PIECE_PARAMETER => (string) $piece->id, self::TAB_PARAMETER => $key]
                + $return),
            $base
        ));

        return $html . ($tab === self::TAB_PARTS
            ? $this->partsTab($piece, $backUrl)
            : $this->pieceTab($piece, $backUrl));
    }

    /**
     * Title, details, description and piece files.
     */
    private function pieceTab(?Piece $piece, string $cancelUrl): string
    {
        $post = $piece === null ? null : \get_post($piece->id);

        return self::openForm($piece->id ?? 0, PieceForm::SECTION_PIECE)
            . '<div class="orchestra-card orchestra-stack">'
            . Html::field(
                'orchestra-library-title',
                \__('Title', 'orchestra-library'),
                '<input type="text" id="orchestra-library-title" name="' . PieceController::FIELD_TITLE
                    . '" required value="'
                    . \esc_attr($piece->title ?? '') . '">'
            )
            . $this->form->details($piece)
            . Html::field(
                'orchestra-library-description',
                \__('Description', 'orchestra-library'),
                '<textarea id="orchestra-library-description" name="' . PieceController::FIELD_DESCRIPTION
                    . '" rows="4">'
                    . \esc_textarea($post->post_content ?? '') . '</textarea>'
            )
            . '</div>'
            . '<section class="orchestra-stack"><h3>' . \esc_html__('Piece files', 'orchestra-library') . '</h3>'
            . $this->form->pieceFiles($piece->id ?? 0) . '</section>'
            . self::closeForm($cancelUrl);
    }

    /**
     * The parts with their sheet music.
     */
    private function partsTab(Piece $piece, string $cancelUrl): string
    {
        return self::openForm($piece->id, PieceForm::SECTION_PARTS)
            . '<section class="orchestra-stack"><h3>' . \esc_html__('Parts and sheet music', 'orchestra-library')
            . '</h3>'
            . $this->form->parts($piece->id) . '</section>'
            . self::closeForm($cancelUrl);
    }

    private static function openForm(int $pieceId, string $section): string
    {
        return Form::open(
            PieceController::ACTION,
            PieceController::ACTION,
            ['piece' => $pieceId, PieceForm::FIELD_SECTION => $section],
            ['class' => 'orchestra-form orchestra-form--wide'],
            true
        )
            // Enter in a text field saves instead of pressing the first delete button.
            . '<button type="submit" class="orchestra-default-submit" tabindex="-1" aria-hidden="true">'
            . \esc_html__('Save', 'orchestra-library') . '</button>';
    }

    private static function closeForm(string $cancelUrl): string
    {
        return '<div class="orchestra-actions">' . Form::submit(\__('Save', 'orchestra-library'), 'primary')
            . Form::link($cancelUrl, \__('Cancel', 'orchestra-library')) . '</div></form>';
    }

    private static function baseUrl(): string
    {
        return \remove_query_arg(
            [
                self::PIECE_PARAMETER,
                self::TAB_PARAMETER,
                self::QUERY_PARAMETER,
                self::ARCHIVED_PARAMETER,
                self::VIEW_PARAMETER,
                self::BACK_PARAMETER,
                self::BACK_LABEL_PARAMETER,
            ],
            Redirect::currentUrl()
        );
    }

    /**
     * The back link the editor was opened with (e.g. from the program of a project), kept on its
     * tabs: {@see BACK_PARAMETER} if it points to this site, and its {@see BACK_LABEL_PARAMETER}.
     *
     * @return array<string, string>
     */
    private static function returnArgs(): array
    {
        $url = \is_string($_GET[self::BACK_PARAMETER] ?? null)
            ? \wp_validate_redirect(\wp_unslash($_GET[self::BACK_PARAMETER]), '')
            : '';
        if ($url === '') {
            return [];
        }
        $label = \is_string($_GET[self::BACK_LABEL_PARAMETER] ?? null)
            ? \sanitize_text_field(\wp_unslash($_GET[self::BACK_LABEL_PARAMETER]))
            : '';

        return [self::BACK_PARAMETER => $url] + ($label === '' ? [] : [self::BACK_LABEL_PARAMETER => $label]);
    }

    /**
     * A "?" whose text explains the hint (orchestra-core 0.23), e.g. to archive the piece.
     */
    private static function archiveHint(string $hint): string
    {
        return Html::hint($hint, \__('Archive hint', 'orchestra-library'));
    }

    private static function downloadButton(LibraryFile $file): string
    {
        return Form::link(DownloadController::fileUrl($file->id), \__('Download', 'orchestra-library'), 'small');
    }

    /**
     * Keeps query arguments of plain permalinks (e.g. `?page_id=12`), which a GET form would drop.
     */
    private static function permalinkQueryFields(string $url): string
    {
        $queryString = \wp_parse_url($url, PHP_URL_QUERY);
        if (!\is_string($queryString)) {
            return '';
        }

        \parse_str($queryString, $arguments);
        $html = '';
        foreach ($arguments as $name => $value) {
            if (\is_string($value)) {
                $html .= Form::hidden((string) $name, $value);
            }
        }

        return $html;
    }
}
