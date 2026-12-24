<?php

namespace Tests\Feature\Components;

use App\Models\File;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Fluent;

class FileListTest extends ComponentTestCase
{
    private const IMAGE = '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"';

    private const ARCHIVE = 'd="M13.659 22H18a2 2 0 0 0 2-2V8a2.4 2.4 0 0 0-.706-1.706l-3.588-3.588A2.4 2.4 0 0 0 14 2H6a2 2 0 0 0-2 2v11.5"';

    private const TEXT = 'd="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"';

    private const PAPERCLIP = 'd="m16 6-8.414 8.586a2 2 0 0 0 2.829 2.829l8.414-8.586a4 4 0 1 0-5.657-5.657l-8.379 8.551a6 6 0 1 0 8.485 8.485l8.379-8.551"';

    private const FILES = <<<'PHP'
        [
            ['name' => 'informe-final.pdf', 'size' => 1258291, 'href' => '/files/1', 'type' => 'application/pdf'],
            ['name' => 'captura-photocall.png', 'size' => 655360, 'href' => '/files/2', 'type' => 'image/png'],
            ['name' => 'materiales.zip', 'size' => 3670016, 'href' => '/files/3', 'type' => 'application/zip'],
            ['name' => 'guion.docx', 'size' => 90112, 'href' => null, 'type' => null],
        ]
        PHP;

    private function list(string $props = ''): string
    {
        return $this->render('<x-ui.file-list :files="'.self::FILES.'" '.$props.' />');
    }

    public function test_it_is_a_labelled_list_with_a_download_button_named_after_each_file(): void
    {
        $html = $this->list('class="mt-4"');

        $this->assertStringContainsString('<ul aria-label="Archivos adjuntos" class="grid gap-2 mt-4">', $html);
        $this->assertSame(4, substr_count($html, '<li class="glass-2 flex min-w-0 items-center gap-3 rounded-lg px-4 py-3 text-md">'));
        $this->assertStringContainsString('<span class="min-w-0 flex-1 truncate" title="informe-final.pdf">informe-final.pdf</span>', $html);
        $this->assertStringContainsString('aria-label="Descargar informe-final.pdf" title="Descargar informe-final.pdf"', $html);
        $this->assertStringContainsString('aria-label="Descargar materiales.zip"', $html);
        $this->assertSame(3, substr_count($html, '<a '), 'The file without an href has no button');
        $this->assertStringContainsString('href="/files/2"', $html);
        $this->assertStringContainsString('d="M12 15V3"', $html, 'The download icon');
        $this->assertStringContainsString('</ul>', $html);
        $this->assertUniqueIds($html);
        $this->assertNoAutofocus($html);
        $this->assertCspSafe($html);
    }

    public function test_the_size_is_readable_with_a_decimal_comma(): void
    {
        $html = $this->list();

        $this->assertStringContainsString('>1,2 MB</span>', $html);
        $this->assertStringContainsString('>640 KB</span>', $html);
        $this->assertStringContainsString('>3,5 MB</span>', $html);
        $this->assertStringContainsString('>88 KB</span>', $html);
        $this->assertStringContainsString('font-mono text-sm whitespace-nowrap text-ink-muted tabular-nums', $html);

        $size = fn (string $bytes): string => $this->render('<x-ui.file-list :files="[[\'name\' => \'a.txt\', \'size\' => '.$bytes.']]" />');

        $this->assertStringContainsString('>512 B</span>', $size('512'));
        $this->assertStringContainsString('>1 KB</span>', $size('1024'));
        $this->assertStringContainsString('>1 GB</span>', $size('1073741824'));
        $this->assertStringContainsString('>2,5 GB</span>', $size('2684354560'));
        $this->assertStringContainsString('>1.024 TB</span>', $size('1125899906842624'));
        $this->assertStringNotContainsString('tabular-nums', $size('null'));
    }

    public function test_the_icon_follows_the_type_or_the_extension(): void
    {
        $html = $this->list();

        $this->assertSame(1, substr_count($html, self::IMAGE));
        $this->assertSame(1, substr_count($html, self::ARCHIVE));
        $this->assertSame(2, substr_count($html, self::TEXT));

        $extension = fn (string $name, string $type = 'null'): string => $this->render('<x-ui.file-list :files="[[\'name\' => \''.$name.'\', \'type\' => '.$type.']]" />');

        $this->assertStringContainsString(self::IMAGE, $extension('foto.JPG'));
        $this->assertStringContainsString(self::IMAGE, $extension('foto', "'image/webp'"));
        $this->assertStringContainsString(self::ARCHIVE, $extension('copia.tar.gz'));
        $this->assertStringContainsString(self::ARCHIVE, $extension('copia', "'application/x-7z-compressed'"));
        $this->assertStringContainsString(self::TEXT, $extension('hoja.xlsx'));
        $this->assertStringContainsString('aria-hidden="true"', $html);
    }

    public function test_without_files_it_prints_the_empty_state(): void
    {
        $html = $this->render('<x-ui.file-list :files="[]" class="mt-2" />');

        $this->assertStringContainsString(self::PAPERCLIP, $html);
        $this->assertMatchesRegularExpression('/<h3 class="text-base font-bold">\s*No hay pruebas adjuntas\s*<\/h3>/', $html);
        $this->assertStringContainsString('py-6 mt-2', $html);
        $this->assertStringNotContainsString('<ul', $html);

        $custom = $this->render('<x-ui.file-list :files="[]" empty-text="Sin archivos" />');

        $this->assertStringContainsString('Sin archivos', $custom);
    }

    public function test_it_takes_collections_of_arrays_models_or_other_arrayables(): void
    {
        $html = $this->render('<x-ui.file-list :files="$files" />', [
            'files' => collect([
                4 => ['name' => 'informe-final.pdf', 'size' => 1258291, 'href' => '/files/1', 'type' => 'application/pdf'],
                9 => new Fluent(['name' => 'acta.pdf', 'size' => 2048, 'href' => '/files/2', 'type' => 'application/pdf']),
            ]),
        ]);

        $this->assertSame(2, substr_count($html, '<li class="glass-2 flex'));
        $this->assertStringContainsString('aria-label="Descargar informe-final.pdf"', $html);
        $this->assertStringContainsString('aria-label="Descargar acta.pdf"', $html);
        $this->assertStringContainsString('>2 KB</span>', $html);

        $models = $this->render('<x-ui.file-list :files="$files" />', [
            'files' => new EloquentCollection([new File(['name' => 'foto.png', 'size' => 655360, 'type' => 'image/png'])]),
        ]);

        $this->assertStringContainsString('title="foto.png"', $models);
        $this->assertStringContainsString('>640 KB</span>', $models);
        $this->assertStringContainsString(self::IMAGE, $models);

        foreach ([collect(), new EloquentCollection] as $empty) {
            $none = $this->render('<x-ui.file-list :files="$files" />', ['files' => $empty]);

            $this->assertStringContainsString(self::PAPERCLIP, $none);
            $this->assertStringNotContainsString('<ul', $none);
        }
    }

    public function test_the_labels_and_the_names_are_escaped(): void
    {
        $html = $this->render('<x-ui.file-list :files="[[\'name\' => $name, \'href\' => \'/f\']]" :label="$label" download-label="Bajar" />', [
            'name' => '<b>x</b>.pdf',
            'label' => '<i>Pruebas</i>',
        ]);

        $this->assertStringContainsString('aria-label="&lt;i&gt;Pruebas&lt;/i&gt;"', $html);
        $this->assertStringContainsString('title="&lt;b&gt;x&lt;/b&gt;.pdf"', $html);
        $this->assertStringContainsString('aria-label="Bajar &lt;b&gt;x&lt;/b&gt;.pdf"', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function test_the_preview_opens_in_a_modal_with_a_frame_or_an_image(): void
    {
        $html = $this->render('<x-ui.file-list :files="[
            [\'name\' => \'acta.pdf\', \'size\' => 10, \'href\' => \'/files/1\', \'preview\' => \'/proof/view/1\', \'type\' => \'pdf\'],
            [\'name\' => \'cartel.jpg\', \'size\' => 10, \'href\' => \'/files/2\', \'preview\' => \'/proof/view/2\', \'type\' => \'jpg\'],
        ]" />');

        $this->assertSame(2, substr_count($html, '<dialog'));
        $this->assertSame(2, substr_count($html, 'aria-haspopup="dialog"'));
        $this->assertStringContainsString('aria-label="Ver acta.pdf"', $html);
        $this->assertMatchesRegularExpression('/<iframe src="\/proof\/view\/1" title="acta.pdf" loading="lazy"/', $html);
        $this->assertMatchesRegularExpression('/<img src="\/proof\/view\/2" alt="cartel.jpg" loading="lazy"/', $html);
        $this->assertSame(2, substr_count($html, 'target="_blank"'), 'Only the fallback link of each modal opens a new tab');
        $this->assertUniqueIds($html);
        $this->assertCspSafe($html);
    }

    public function test_a_few_files_stay_one_list_even_when_grouped(): void
    {
        $html = $this->list('label="Pruebas" grouped');

        $this->assertStringNotContainsString('data-file-groups', $html);
        $this->assertSame(1, substr_count($html, '<ul'));
        $this->assertStringNotContainsString('<h3', $html);
    }

    public function test_grouped_splits_more_than_four_files_by_kind_under_a_heading_with_the_count(): void
    {
        $files = [
            ['name' => 'cartel.png', 'size' => 10, 'href' => '/f/1', 'type' => 'png'],
            ['name' => 'memoria.pdf', 'size' => 10, 'href' => '/f/2', 'type' => 'pdf'],
            ['name' => 'foto.JPG', 'size' => 10, 'href' => '/f/3', 'type' => 'JPG'],
            ['name' => 'horas.xlsx', 'size' => 10, 'href' => '/f/4', 'type' => null],
            ['name' => 'diseño.psd', 'size' => 10, 'href' => '/f/5', 'type' => 'psd'],
            ['name' => 'acta.pdf', 'size' => 10, 'href' => '/f/6', 'type' => 'application/pdf'],
        ];

        $html = $this->render('<x-ui.file-list :files="$files" label="Pruebas de la evidencia" grouped />', ['files' => $files]);

        $this->assertStringContainsString('data-file-groups', $html);
        $this->assertSame(['image', 'document', 'spreadsheet', 'other'], $this->kindGroups($html), 'In the order of the kinds, Other last');
        $this->assertSame(4, substr_count($html, '<h3'));
        $this->assertSame(4, substr_count($html, '<ul'));
        $this->assertMatchesRegularExpression('/Imágenes\s*<span[^>]*>\s*2\s*</', $html);
        $this->assertMatchesRegularExpression('/Documentos\s*<span[^>]*>\s*2\s*</', $html);
        $this->assertStringContainsString('aria-label="Imágenes · Pruebas de la evidencia"', $html);
        $this->assertSeeInOrderIn($html, ['cartel.png', 'foto.JPG', 'memoria.pdf', 'acta.pdf', 'horas.xlsx', 'diseño.psd']);
        $this->assertUniqueIds($html);
        $this->assertCspSafe($html);
    }

    public function test_many_files_of_one_kind_or_without_grouped_stay_one_list(): void
    {
        $pdfs = array_map(fn (int $i) => ['name' => "acta-{$i}.pdf", 'size' => 10, 'href' => "/f/{$i}", 'type' => 'pdf'], range(1, 6));
        $mixed = [...$pdfs, ['name' => 'foto.png', 'size' => 10, 'href' => '/f/9', 'type' => 'png']];

        foreach ([
            $this->render('<x-ui.file-list :files="$files" grouped />', ['files' => $pdfs]),
            $this->render('<x-ui.file-list :files="$files" />', ['files' => $mixed]),
        ] as $html) {
            $this->assertStringNotContainsString('data-file-groups', $html);
            $this->assertSame(1, substr_count($html, '<ul'));
        }
    }

    /** @return list<string> */
    private function kindGroups(string $html): array
    {
        preg_match_all('/data-file-group="([a-z]+)"/', $html, $matches);

        return $matches[1];
    }

    /** @param  list<string>  $needles */
    private function assertSeeInOrderIn(string $html, array $needles): void
    {
        $offset = 0;
        foreach ($needles as $needle) {
            $position = strpos($html, $needle, $offset);
            $this->assertNotFalse($position, "{$needle} appears after the previous one");
            $offset = $position + strlen($needle);
        }
    }
}
