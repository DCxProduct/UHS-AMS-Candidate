<?php

namespace Tests\Feature;

use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentFontSelectionTest extends TestCase
{
    private string $fontCache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fontCache = sys_get_temp_dir().'/uhs-font-selection-'.bin2hex(random_bytes(6));
        config(['pdf.temp_dir' => $this->fontCache]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fontCache);
        parent::tearDown();
    }

    public static function selectedFonts(): array
    {
        $cases = [];
        foreach ([
            'Khmer OS Siemreap' => 'KhmerOSSiemreap',
            'Siemreap' => 'KhmerOSSiemreap',
            'Khmer OS Battambang' => 'KhmerOSbattambang',
            'Battambang' => 'KhmerOSbattambang',
        ] as $family => $embeddedName) {
            foreach ([false, true] as $preview) {
                $cases[$family.($preview ? ' preview' : ' download')] = [$family, $embeddedName, $preview];
            }
        }

        return $cases;
    }

    #[DataProvider('selectedFonts')]
    public function test_preview_and_download_embed_the_font_selected_in_the_editor(string $family, string $embeddedName, bool $preview): void
    {
        $template = new DocumentTemplate([
            'content' => '<p style="font-family:'.$family.'">សាកលវិទ្យាល័យវិទ្យាសាស្ត្រសុខាភិបាល</p>',
            'page_settings' => ['format' => 'a4'],
        ]);
        $before = $template->getAttributes();
        $renderer = new DocumentRenderer;
        $pdf = $preview ? $renderer->renderPreview($template) : $renderer->render($template);

        $this->assertPdfEmbeds($pdf->output(), $embeddedName);
        $this->assertSame($before, $template->getAttributes());
        $this->assertSame(1, $pdf->getMpdf()->page);
    }

    public function test_unformatted_khmer_uses_siemreap_in_both_published_and_package_pdf_layouts(): void
    {
        $template = new DocumentTemplate(['content' => '<h2>ព័ត៌មានបេក្ខជន</h2><p>ថ្ងៃខែឆ្នាំកំណើត</p>']);
        foreach ([resource_path('views/vendor/filament-document-builder'), base_path('packages/chanthoeun/filament-document-builder/resources/views')] as $layoutPath) {
            view()->replaceNamespace('filament-document-builder', [$layoutPath]);
            view()->getFinder()->flush();
            $pdf = (new DocumentRenderer)->render($template)->output();
            $this->assertPdfEmbeds($pdf, 'KhmerOSSiemreap');
            $this->assertStringNotContainsString('KhmerOSbattambang', $pdf);
            $this->assertStringNotContainsString('DejaVuSansCondensed', $pdf);
        }
    }

    public function test_a_document_can_mix_siemreap_battambang_and_moul_without_rewriting_the_template(): void
    {
        $content = '<p style="font-family:Khmer OS Siemreap">ព័ត៌មានបេក្ខជន '
            .'<span style="font-family:Khmer OS Battambang">ថ្ងៃខែឆ្នាំកំណើត</span></p>'
            .'<h2 style="font-family:Khmer OS Muol Light">សាកលវិទ្យាល័យ</h2>';
        $template = new DocumentTemplate(['content' => $content]);
        $pdf = (new DocumentRenderer)->renderPreview($template)->output();
        foreach (['KhmerOSSiemreap', 'KhmerOSbattambang', 'KhmerOSMuolLight'] as $font) {
            $this->assertPdfEmbeds($pdf, $font);
        }
        $this->assertSame($content, $template->content);
    }

    private function assertPdfEmbeds(string $pdf, string $font): void
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertMatchesRegularExpression('~/BaseFont\s*/[^\s/]*'.preg_quote($font, '~').'\b~i', $pdf);
    }
}
