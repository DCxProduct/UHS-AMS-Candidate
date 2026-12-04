<?php

namespace Chanthoeun\FilamentDocumentBuilder\Services;

use App\Support\CandidateNumber;
use App\Support\FormEntryData;
use App\Support\LocalizedDate;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Support\PdfPreviewImages;
use Chanthoeun\FilamentDocumentBuilder\Support\PdfTableLayout;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as Pdf;
use Picqer\Barcode\BarcodeGeneratorPNG;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class DocumentRenderer
{
    /**
     * Cache for extra data sources during the request lifecycle to prevent N+1 queries across multiple PDFs.
     */
    protected static array $extraDataCache = [];

    protected ?string $renderLocale = null;

    /**
     * Eager load relations used in the template to prevent N+1 queries.
     */
    protected function preloadRelations(?string $content, array|object $data): void
    {
        if (empty($content) || ! ($data instanceof Model)) {
            return;
        }

        // Find all {{ variable.nested }} or {{#foreach variable.nested as ...}}
        preg_match_all('/{{\s*(?:#foreach\s+)?([a-zA-Z0-9_\.]+)/', $content, $matches);

        $relationsToLoad = [];
        foreach ($matches[1] as $match) {
            $parts = explode('.', $match);
            // If there's a dot, the preceding parts are likely relations
            if (count($parts) > 1) {
                array_pop($parts); // Remove the field name
                $relation = implode('.', $parts);
                $relationsToLoad[] = $relation;
            }
        }

        if (! empty($relationsToLoad)) {
            // Only load relations that actually exist on the model to avoid exceptions
            $validRelations = [];
            foreach (array_unique($relationsToLoad) as $rel) {
                if (method_exists($data, explode('.', $rel)[0])) {
                    $validRelations[] = $rel;
                }
            }
            if (! empty($validRelations)) {
                $data->loadMissing($validRelations);
            }
        }
    }

    /**
     * Expand balanced loop blocks, including comment-wrapped markers used in HTML tables.
     */
    protected function replaceLoops(?string $content, array|object $data): ?string
    {
        if (empty($content)) {
            return $content;
        }

        $markerPattern = '{{\s*(?:#foreach\s+[a-zA-Z0-9_\.]+\s+as\s+[a-zA-Z0-9_]+|\/foreach)\s*}}';
        $content = preg_replace('/<!--\s*('.$markerPattern.')\s*-->/i', '$1', $content) ?? $content;

        preg_match_all(
            '/{{\s*(?:#foreach\s+([a-zA-Z0-9_\.]+)\s+as\s+([a-zA-Z0-9_]+)|(\/foreach))\s*}}/i',
            $content,
            $markers,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        $openMarkers = [];
        $closingMarkers = [];

        foreach ($markers as $index => $marker) {
            if ($marker[1][0] !== null) {
                $openMarkers[] = $index;
            } elseif ($openMarkers !== []) {
                $closingMarkers[array_pop($openMarkers)] = $index;
            }
        }

        $result = '';
        $offset = 0;

        for ($index = 0, $count = count($markers); $index < $count; $index++) {
            $opening = $markers[$index];

            if ($opening[1][0] === null) {
                continue;
            }

            // Leave incomplete blocks unchanged rather than consuming another block's closing marker.
            if (! isset($closingMarkers[$index])) {
                break;
            }

            $closingIndex = $closingMarkers[$index];
            $closing = $markers[$closingIndex];
            $blockStart = $opening[0][1] + strlen($opening[0][0]);
            $blockContent = substr($content, $blockStart, $closing[0][1] - $blockStart);
            $items = $this->resolveTemplateValue($data, $opening[1][0]);
            $result .= substr($content, $offset, $opening[0][1] - $offset);

            if (is_iterable($items)) {
                foreach ($items as $item) {
                    // Resource-form rows wrap fields in data; keep explicit outer fields authoritative.
                    if (is_array($item) && is_array($item['data'] ?? null)) {
                        $item += $item['data'];
                    }

                    $loopData = ['_parent' => $data, $opening[2][0] => $item];
                    $rowContent = $this->replaceLoops($blockContent, $loopData);
                    $rowContent = $this->replaceQrCodes($rowContent, $loopData);
                    $rowContent = $this->replaceBarcodes($rowContent, $loopData);
                    $result .= $this->replaceVariables($rowContent, $loopData);
                }
            }

            $offset = $closing[0][1] + strlen($closing[0][0]);
            $index = $closingIndex;
        }

        return $result.substr($content, $offset);
    }

    /**
     * Generate a QR code image tag from a value as an embedded SVG.
     */
    protected function generateQrCodeTag(string $value, int $size): string
    {
        try {
            $svg = (string) QrCode::format('svg')->size($size)->generate($value);

            return '<img src="data:image/svg+xml;base64,'.base64_encode($svg).'" width="'.$size.'" height="'.$size.'" style="display:inline-block;" />';
        } catch (\Throwable $e) {
            report($e);

            return '<!-- QR code generation failed -->';
        }
    }

    protected function resolveTemplateValue(array|object $data, string $key): mixed
    {
        $value = data_get($data, $key);
        $context = $data;

        while ($value === null && is_array($context) && array_key_exists('_parent', $context)) {
            $context = $context['_parent'];
            $value = data_get($context, $key);
        }

        if ($value === null && $context instanceof Model && is_array($context->getAttribute('data'))) {
            $value = data_get($context->getAttribute('data'), $key);
        }

        return $value;
    }

    /**
     * Supported barcode aliases for the barcode generator package.
     *
     * @var array<string, string>
     */
    protected static array $barcodeTypes = [
        'C128' => 'TYPE_CODE_128',
        'C128A' => 'TYPE_CODE_128_A',
        'C128B' => 'TYPE_CODE_128_B',
        'C128C' => 'TYPE_CODE_128_C',
        'C39' => 'TYPE_CODE_39',
        'C39+' => 'TYPE_CODE_39_CHECKSUM',
        'C93' => 'TYPE_CODE_93',
        'EAN13' => 'TYPE_EAN_13',
        'EAN8' => 'TYPE_EAN_8',
        'UPCA' => 'TYPE_UPC_A',
        'UPCE' => 'TYPE_UPC_E',
        'I25' => 'TYPE_INTERLEAVED_2_5',
        'S25' => 'TYPE_STANDARD_2_5',
        'CODABAR' => 'TYPE_CODABAR',
        'MSI' => 'TYPE_MSI',
    ];

    /**
     * Generate a barcode image tag as an embedded PNG.
     */
    protected function generateBarcodeTag(string $value, string $type, int $widthFactor, int $height): string
    {
        try {
            $generator = new BarcodeGeneratorPNG;
            $constant = self::$barcodeTypes[$type] ?? 'TYPE_CODE_128';
            $png = $generator->getBarcode($value, constant(BarcodeGeneratorPNG::class.'::'.$constant), $widthFactor, $height);

            return '<img src="data:image/png;base64,'.base64_encode($png).'" style="display:inline-block; height:'.$height.'px;" />';
        } catch (\Throwable $e) {
            report($e);

            return '<!-- Barcode generation failed -->';
        }
    }

    /**
     * Replace QR code blocks such as {{#qrcode data.student_id size=100}}.
     */
    protected function replaceQrCodes(?string $content, array|object $data): ?string
    {
        if (empty($content)) {
            return $content;
        }

        return preg_replace_callback(
            '/{{\s*#qrcode\s+([a-zA-Z0-9_\.]+)(?:\s+size=(\d+))?\s*}}/i',
            function ($matches) use ($data) {
                $key = trim($matches[1]);
                $size = isset($matches[2]) ? max(10, min(1000, (int) $matches[2])) : 100;
                $value = $this->resolveTemplateValue($data, $key);

                if ($value === null || $value === '') {
                    return '';
                }

                return $this->generateQrCodeTag((string) $value, $size);
            },
            $content
        );
    }

    /**
     * Replace barcode blocks such as {{#barcode data.student_id type=C128 width=2 height=30}}.
     * Multiple fields can be combined with a pipe, for example:
     * {{#barcode first_name|last_name|phone type=C128 width=2 height=30}}.
     */
    protected function mergeAdjacentBarcodes(?string $content): ?string
    {
        if (empty($content)) {
            return $content;
        }

        $tagPattern = '{{\s*#barcode\s+[a-zA-Z0-9_\.]+(?:\|[a-zA-Z0-9_\.]+)*(?:\s+type=[a-zA-Z0-9_]+)?(?:\s+width=\d+)?(?:\s+height=\d+)?\s*}}';

        return preg_replace_callback(
            '/'.$tagPattern.'(?:\s*'.$tagPattern.')+/i',
            function (array $matches): string {
                preg_match_all(
                    '/{{\s*#barcode\s+([a-zA-Z0-9_\.]+(?:\|[a-zA-Z0-9_\.]+)*)(?:\s+type=([a-zA-Z0-9_]+))?(?:\s+width=(\d+))?(?:\s+height=(\d+))?\s*}}/i',
                    $matches[0],
                    $tags,
                    PREG_SET_ORDER
                );

                if (count($tags) < 2) {
                    return $matches[0];
                }

                $type = isset($tags[0][2]) ? strtoupper($tags[0][2]) : 'C128';
                $widthFactor = isset($tags[0][3]) ? max(1, min(10, (int) $tags[0][3])) : 2;
                $height = isset($tags[0][4]) ? max(10, min(200, (int) $tags[0][4])) : 30;
                $keys = [];

                foreach ($tags as $tag) {
                    $tagType = isset($tag[2]) ? strtoupper($tag[2]) : 'C128';
                    $tagWidthFactor = isset($tag[3]) ? max(1, min(10, (int) $tag[3])) : 2;
                    $tagHeight = isset($tag[4]) ? max(10, min(200, (int) $tag[4])) : 30;

                    if ($tagType !== $type || $tagWidthFactor !== $widthFactor || $tagHeight !== $height) {
                        return $matches[0];
                    }

                    $keys = array_merge($keys, explode('|', $tag[1]));
                }

                $keys = array_values(array_unique(array_filter(array_map('trim', $keys))));

                if ($keys === []) {
                    return $matches[0];
                }

                return '{{#barcode '.implode('|', $keys).' type='.$type.' width='.$widthFactor.' height='.$height.'}}';
            },
            $content
        );
    }

    /**
     * Replace barcode blocks after adjacent barcode tags have been combined.
     */
    protected function replaceBarcodes(?string $content, array|object $data): ?string
    {
        if (empty($content)) {
            return $content;
        }

        $content = $this->mergeAdjacentBarcodes($content);

        return preg_replace_callback(
            '/{{\s*#barcode\s+([a-zA-Z0-9_\.]+(?:\|[a-zA-Z0-9_\.]+)*)(?:\s+type=([a-zA-Z0-9_]+))?(?:\s+width=(\d+))?(?:\s+height=(\d+))?\s*}}/i',
            function ($matches) use ($data) {
                $keys = array_values(array_filter(array_map('trim', explode('|', $matches[1]))));
                $type = isset($matches[2]) ? strtoupper($matches[2]) : 'C128';
                $widthFactor = isset($matches[3]) ? max(1, min(10, (int) $matches[3])) : 2;
                $height = isset($matches[4]) ? max(10, min(200, (int) $matches[4])) : 30;

                if ($keys === []) {
                    return '';
                }

                $values = array_map(fn (string $key): mixed => $this->resolveTemplateValue($data, $key), $keys);

                if (count($values) === 1) {
                    $value = $values[0];

                    if ($value === null || $value === '') {
                        return '';
                    }

                    return $this->generateBarcodeTag((string) $value, $type, $widthFactor, $height);
                }

                $combinedValue = implode(' ', array_values(array_filter(
                    array_map(static fn (mixed $value): string => trim((string) $value), $values),
                    static fn (string $value): bool => $value !== ''
                )));

                if ($combinedValue === '') {
                    return '';
                }

                return $this->generateBarcodeTag($combinedValue, $type, $widthFactor, $height);
            },
            $content
        );
    }

    /**
     * Convert TinyMCE page-break markers to the mPDF page-break element.
     */
    protected function replacePageBreaks(?string $content): ?string
    {
        if (empty($content)) {
            return $content;
        }

        $content = preg_replace('/<!--\s*pagebreak\s*-->/i', '<pagebreak />', $content) ?? $content;

        return preg_replace(
            '/<img\b[^>]*class=["\'][^"\']*\bmce-pagebreak\b[^"\']*["\'][^>]*>/i',
            '<pagebreak />',
            $content,
        ) ?? $content;
    }

    /**
     * Replaces string variables like {{ variable.name }} with actual data.
     */
    protected function replaceVariables(?string $content, array|object $data): ?string
    {
        if (empty($content)) {
            return $content;
        }

        // Basic replacement logic for {{ variable }} or {{ variable.key }}
        return preg_replace_callback('/{{(.*?)}}/s', function ($matches) use ($data) {
            $key = trim(strip_tags($matches[1]));
            $key = html_entity_decode(str_replace('&nbsp;', '', $key));
            $key = trim($key);

            if (str_starts_with($key, '#foreach') || str_starts_with($key, '/foreach')
                || str_starts_with($key, '#qrcode') || str_starts_with($key, '/qrcode')
                || str_starts_with($key, '#barcode') || str_starts_with($key, '/barcode')) {
                return $matches[0];
            }

            $valueContext = $data;
            $value = data_get($data, $key);

            $currentContext = $data;
            while ($value === null && is_array($currentContext) && array_key_exists('_parent', $currentContext)) {
                $currentContext = $currentContext['_parent'];
                $value = data_get($currentContext, $key);
                $valueContext = $currentContext;
            }

            if ($value === null && $data instanceof Model && is_array($data->getAttribute('data'))) {
                $value = data_get($data->getAttribute('data'), $key);
                $valueContext = $data;
            }

            if ($value === null && $valueContext instanceof Model && is_array($valueContext->getAttribute('data'))) {
                $value = data_get($valueContext->getAttribute('data'), $key);
            }

            if ($value === null || $value === '') {
                return ''; // Return empty string instead of debug text in production
            }
            if (is_array($value) || is_object($value)) {
                return ''; // Ignore array printing rather than crashing mPDF
            }

            if ($imageHtml = $this->imageHtmlFromValue((string) $value)) {
                return $imageHtml;
            }

            return $this->displayValueForKey($key, $value, $valueContext);
        }, $content);
    }

    protected function displayValueForKey(string $key, mixed $value, array|object $data): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1) {
            return LocalizedDate::dayKhmerMonthYear((string) $value);
        }

        $fieldKey = str_contains($key, '.') ? str($key)->afterLast('.')->toString() : $key;

        if (in_array($fieldKey, ['candidate_id', 'candidate_identifier'], true)) {
            return CandidateNumber::format($value);
        }

        if (in_array($fieldKey, FormEntryData::majorKeys(), true)) {
            $majorLabel = FormEntryData::majorKhmerOptionLabel((string) $value);

            return $majorLabel !== (string) $value
                ? $majorLabel
                : ($this->choiceLabelForKey($key, (string) $value, $data) ?? $majorLabel);
        }

        $geoLocationLabel = $this->geoLocationLabelForKey($key, (string) $value, $data);

        if ($geoLocationLabel !== null) {
            return $geoLocationLabel;
        }

        $choiceLabel = $this->choiceLabelForKey($key, (string) $value, $data);

        return $choiceLabel
            ?? $this->fallbackChoiceLabel($key, (string) $value)
            ?? (string) $value;
    }

    protected function fallbackChoiceLabel(string $key, string $value): ?string
    {
        if (! in_array(strtolower($key), ['gender', 'sibling_gender'], true)) {
            return null;
        }

        $locale = $this->renderLocale ?? app()->getLocale();

        return match (strtolower($value)) {
            'male' => $locale === 'km' ? 'ប្រុស' : 'Male',
            'female' => $locale === 'km' ? 'ស្រី' : 'Female',
            default => null,
        };
    }

    protected function choiceLabelForKey(string $key, string $value, array|object $data): ?string
    {
        if (! Schema::hasTable('custom_form_fields')) {
            return null;
        }

        $entry = $data instanceof Model ? $data : $this->parentModelFromContext($data);

        if (! $entry instanceof Model) {
            return null;
        }

        $formId = $entry->getAttribute('custom_form_id');

        if (! $formId) {
            return null;
        }

        $fieldKeys = array_values(array_unique([
            $key,
            str_contains($key, '.') ? str($key)->afterLast('.')->toString() : $key,
        ]));

        $formIds = $this->formIdsForEntry((int) $formId);

        $field = DB::table('custom_form_fields')
            ->whereIn('custom_form_id', $formIds)
            ->whereIn('name', $fieldKeys)
            ->whereNotNull('options')
            ->orderBy('sort')
            ->first();

        $label = $field ? $this->choiceLabelFromField($field, $value) : null;

        if ($label !== null) {
            return $label;
        }

        $fallbackFields = DB::table('custom_form_fields')
            ->whereIn('name', $fieldKeys)
            ->whereNotNull('options')
            ->orderBy('custom_form_id')
            ->orderBy('sort')
            ->get();

        foreach ($fallbackFields as $fallbackField) {
            $label = $this->choiceLabelFromField($fallbackField, $value);

            if ($label !== null) {
                return $label;
            }
        }

        $label = $this->choiceLabelFromFormOptions($formIds, $value);

        if ($label !== null) {
            return $label;
        }

        return null;
    }

    protected function geoLocationLabelForKey(string $key, string $value, array|object $data): ?string
    {
        if (
            ! Schema::hasTable('custom_form_fields')
            || ! Schema::hasTable('geo_locations')
            || ! is_numeric($value)
        ) {
            return null;
        }

        $entry = $data instanceof Model ? $data : $this->parentModelFromContext($data);

        if (! $entry instanceof Model) {
            return null;
        }

        $formId = $entry->getAttribute('custom_form_id');

        if (! $formId) {
            return null;
        }

        $fieldKeys = array_values(array_unique([
            $key,
            str_contains($key, '.') ? str($key)->afterLast('.')->toString() : $key,
        ]));

        $field = DB::table('custom_form_fields')
            ->whereIn('custom_form_id', $this->formIdsForEntry((int) $formId))
            ->whereIn('name', $fieldKeys)
            ->whereNotNull('options')
            ->orderBy('sort')
            ->first();

        if (! $field || ! $this->isGeoLocationField($field)) {
            return null;
        }

        $location = DB::table('geo_locations')
            ->where('id', $value)
            ->first(['name_kh', 'name_en']);

        if (! $location) {
            return null;
        }

        $locale = $this->renderLocale ?? app()->getLocale();

        return $locale === 'km'
            ? ($location->name_kh ?: $location->name_en ?: null)
            : ($location->name_en ?: $location->name_kh ?: null);
    }

    protected function isGeoLocationField(object $field): bool
    {
        $options = $this->normalizeOptions($field->options ?? []);

        if (filled($options['geo_location_type'] ?? null)) {
            return true;
        }

        $source = (string) ($options['data_source_table'] ?? '');

        return in_array($source, [
            'geo_location',
            'geo_locations',
            'geo_province',
            'geo_district',
            'geo_commune',
            'geo_village',
        ], true);
    }

    protected function parentModelFromContext(mixed $context): ?Model
    {
        while (is_array($context) && array_key_exists('_parent', $context)) {
            $context = $context['_parent'];

            if ($context instanceof Model) {
                return $context;
            }
        }

        return null;
    }

    protected function choiceLabelFromField(object $field, string $value): ?string
    {
        $options = $this->normalizeOptions($field->options ?? []);
        $choices = $this->normalizeChoices($options['choices'] ?? []);

        return array_key_exists($value, $choices)
            ? $this->localizedText($choices[$value])
            : null;
    }

    protected function choiceLabelFromFormOptions(array $formIds, string $value): ?string
    {
        if (empty($formIds)) {
            return null;
        }

        $fields = DB::table('custom_form_fields')
            ->whereIn('custom_form_id', $formIds)
            ->whereNotNull('options')
            ->orderBy('sort')
            ->get();

        foreach ($fields as $field) {
            $label = $this->choiceLabelFromField($field, $value);

            if ($label !== null) {
                return $label;
            }
        }

        return null;
    }

    protected function formIdsForEntry(int $formId): array
    {
        $ids = [$formId];

        if (Schema::hasTable('custom_forms') && Schema::hasColumn('custom_forms', 'custom_form_id')) {
            $childIds = DB::table('custom_forms')
                ->where('custom_form_id', $formId)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $ids = array_merge($ids, $childIds);
        }

        return array_values(array_unique($ids));
    }

    protected function normalizeOptions(mixed $options): array
    {
        if (is_array($options)) {
            return $options;
        }

        if (is_string($options) && $options !== '') {
            $decoded = json_decode($options, true);

            return is_array($decoded) ? $decoded : [];
        }

        if (is_object($options)) {
            return json_decode(json_encode($options), true) ?: [];
        }

        return [];
    }

    protected function normalizeChoices(mixed $choices): array
    {
        if (! is_array($choices)) {
            return [];
        }

        $normalized = [];

        foreach ($choices as $key => $label) {
            if (is_array($label) && array_key_exists('value', $label)) {
                $normalized[(string) $label['value']] = $label['label'] ?? $label['value'];

                continue;
            }

            $normalized[(string) $key] = $label;
        }

        return $normalized;
    }

    protected function imageHtmlFromValue(string $value): ?string
    {
        $localPath = $this->localImagePathFromValue($value);

        if (! $localPath) {
            return null;
        }

        return '<img src="' . e($localPath) . '" style="max-width: 180px; max-height: 120px; object-fit: contain;" />';
    }

    protected function localImagePathFromValue(string $value): ?string
    {
        if (preg_match('~^data:image/(?:jpeg|png|gif|webp);base64,[A-Za-z0-9+/=]+$~D', $value)) {
            return $value;
        }

        $path = trim($value);

        if ($path === '' || ! preg_match('/\.(jpe?g|png|webp|gif)$/i', $path)) {
            return null;
        }

        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        }

        if (preg_match('/^https?:\/\//i', $path)) {
            $publicPath = parse_url($path, PHP_URL_PATH);

            if (is_string($publicPath) && str_starts_with($publicPath, '/storage/')) {
                $path = substr($publicPath, strlen('/storage/'));
            }
        }

        $diskNames = array_unique([
            (string) config('filament-custom-forms.uploads.disk', 'private'),
            (string) config('filament-custom-forms.uploads.legacy_disk', 'public'),
        ]);

        foreach ($diskNames as $diskName) {
            $disk = Storage::disk($diskName);

            if ($disk->exists($path)) {
                return $disk->path($path);
            }
        }

        return null;
    }

    protected function attachmentImagesHtml(array|object $data): string
    {
        if (! $data instanceof Model || ! is_array($data->getAttribute('data'))) {
            return '';
        }

        $images = $this->collectAttachmentImages(
            $data->getAttribute('data'),
            $this->attachmentImageLabels($data)
        );

        if (empty($images)) {
            return '';
        }

        $html = '<div style="page-break-before: always; padding: 6mm; background-color: #f3f4f6; border: 1px solid #d1d5db; min-height: 270mm;">';

        foreach ($images as $label => $path) {
            $html .= '<div style="margin-bottom: 6mm; padding: 4mm; background-color: #ffffff; border: 1px solid #cbd5e1;">'
                . '<img src="' . e($path) . '" style="width: 100%; max-height: 258mm; object-fit: contain; border: 1px solid #e5e7eb;" />'
                . '</div>';
        }

        return $html . '</div>';
    }

    protected function collectAttachmentImages(array $data, array $labels = [], string $prefix = ''): array
    {
        $images = [];

        foreach ($data as $key => $value) {
            $label = $prefix === '' ? (string) $key : $prefix . '.' . $key;

            if (is_array($value)) {
                $images += $this->collectAttachmentImages($value, $labels, $label);

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            $path = $this->localImagePathFromValue($value);

            if ($path) {
                $images[$labels[(string) $key] ?? $label] = $path;
            }
        }

        return $images;
    }

    protected function attachmentImageLabels(Model $entry): array
    {
        if (! class_exists(\Chanthoeun\FilamentCustomForms\Models\CustomFormField::class)) {
            return [];
        }

        $formIds = array_filter([(int) ($entry->custom_form_id ?? 0)]);
        $selection = strtolower((string) data_get($entry->data, 'form_selection'));

        if (
            filled($selection)
            && class_exists(\Chanthoeun\FilamentCustomForms\Models\CustomForm::class)
        ) {
            $subFormId = \Chanthoeun\FilamentCustomForms\Models\CustomForm::query()
                ->where('custom_form_id', $entry->custom_form_id)
                ->where('menu_placement', 'sub_item')
                ->whereRaw('LOWER(sub_item_type) = ?', [$selection])
                ->value('id');

            if ($subFormId) {
                $formIds[] = (int) $subFormId;
            }
        }

        return \Chanthoeun\FilamentCustomForms\Models\CustomFormField::query()
            ->whereIn('custom_form_id', array_unique($formIds))
            ->whereIn('type', ['image', 'image_upload'])
            ->get(['name', 'label'])
            ->mapWithKeys(fn ($field): array => [
                (string) $field->name => $this->localizedText($field->label) ?: (string) $field->name,
            ])
            ->toArray();
    }

    protected function localizedText(mixed $value): string
    {
        if (is_string($value) && str_starts_with(trim($value), '{')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                $value = $decoded;
            }
        }

        if (is_object($value)) {
            $value = json_decode(json_encode($value), true);
        }

        if (is_array($value)) {
            $locale = $this->renderLocale ?? app()->getLocale();

            return (string) (
                $value[$locale]
                ?? $value['km']
                ?? $value['kh']
                ?? $value['en']
                ?? collect($value)->first()
                ?? ''
            );
        }

        return (string) $value;
    }

    protected function withMissingProfileRepeaters(string $content, array|object $data): array|object
    {
        if (
            ! $data instanceof CustomFormEntry
            || ! Schema::hasTable('custom_forms')
            || ! Schema::hasTable('custom_form_fields')
            || ! Schema::hasTable('custom_form_entries')
        ) {
            return $data;
        }

        $entryData = is_array($data->data) ? $data->data : [];
        preg_match_all('/{{\s*#foreach\s+([a-zA-Z0-9_.]+)\s+as\s+[a-zA-Z0-9_]+\s*}}/i', $content, $matches);
        $missingKeys = [];

        foreach ($matches[1] as $path) {
            $key = str_starts_with($path, 'data.') ? substr($path, 5) : $path;

            if ($key !== '' && ! str_contains($key, '.') && ! array_key_exists($key, $entryData)) {
                $missingKeys[$key] = true;
            }
        }

        if ($missingKeys === []) {
            return $data;
        }

        $profileFormId = CustomForm::query()->where('slug', 'profile')->value('id');
        $formId = (int) $data->custom_form_id;

        if (! $profileFormId || $formId <= 0 || $formId === (int) $profileFormId) {
            return $data;
        }

        $columns = Schema::getColumnListing('custom_form_entries');
        $ownerColumns = array_values(array_intersect(['created_by', 'user_id', 'created_by_id'], $columns));
        $attributes = $data->getAttributes();
        $ownerId = null;

        foreach ($ownerColumns as $column) {
            if (isset($attributes[$column]) && is_numeric($attributes[$column]) && (int) $attributes[$column] > 0) {
                $ownerId = (int) $attributes[$column];
                break;
            }
        }

        if ($ownerId === null) {
            return $data;
        }

        $formIds = [$formId];

        if (Schema::hasColumn('custom_forms', 'custom_form_id')) {
            $children = CustomForm::query()->where('custom_form_id', $formId)->where('is_active', true);

            if (Schema::hasColumn('custom_forms', 'menu_placement')) {
                $children->where('menu_placement', 'sub_item');
            }

            $selection = strtolower(trim((string) ($entryData['form_selection'] ?? '')));

            if ($selection !== '' && Schema::hasColumn('custom_forms', 'sub_item_type')) {
                $children->whereRaw('LOWER(sub_item_type) = ?', [$selection]);
            }

            $formIds = array_merge($formIds, $children->pluck('id')->all());
        }

        $targets = array_filter($this->topLevelRepeaterFields($formIds), fn (object $field): bool => isset($missingKeys[$field->name]));
        $profileFields = collect($this->topLevelRepeaterFields([(int) $profileFormId]))->keyBy('name');
        $mappings = [];

        foreach ($targets as $target) {
            $options = $this->normalizeOptions($target->options ?? []);
            $profileKey = (string) $target->name;

            foreach (['profile_keyword', 'profile_field', 'profile_data_key'] as $option) {
                if (is_string($options[$option] ?? null) && trim($options[$option]) !== '') {
                    $profileKey = trim($options[$option]);
                    break;
                }
            }

            if ($profileFields->has($profileKey)) {
                $mappings[(string) $target->name] = $profileKey;
            }
        }

        if ($mappings === []) {
            return $data;
        }

        $query = CustomFormEntry::query()
            ->where('custom_form_id', $profileFormId)
            ->where(function ($query) use ($ownerColumns, $ownerId): void {
                foreach ($ownerColumns as $index => $column) {
                    $query->orWhere(function ($query) use ($ownerColumns, $index, $column, $ownerId): void {
                        foreach (array_slice($ownerColumns, 0, $index) as $preferredColumn) {
                            $query->where(function ($query) use ($preferredColumn): void {
                                $query->whereNull($preferredColumn)->orWhere($preferredColumn, 0);
                            });
                        }

                        $query->where($column, $ownerId);
                    });
                }
            });

        foreach (array_intersect(['review_status', 'status'], $columns) as $column) {
            $query->where(function ($query) use ($column): void {
                $query->whereNull($column)->orWhere($column, '!=', 'draft');
            });
        }

        $profile = $query->where(function ($query): void {
            $query->whereNull('data->registration_status')->orWhere('data->registration_status', '!=', 'draft');
        })->latest('id')->first();
        $profileData = is_array($profile?->data) ? $profile->data : [];
        $fallbacks = [];

        foreach ($mappings as $targetKey => $profileKey) {
            if (array_key_exists($profileKey, $profileData) && is_array($profileData[$profileKey])) {
                $fallbacks[$targetKey] = $profileData[$profileKey];
            }
        }

        if ($fallbacks === []) {
            return $data;
        }

        // Render-only enrichment: never mark or save the caller's entry as changed.
        $renderEntry = clone $data;
        $renderEntry->setAttribute('data', $entryData + $fallbacks);

        return $renderEntry;
    }

    /** @return array<object> */
    protected function topLevelRepeaterFields(array $formIds): array
    {
        $fields = DB::table('custom_form_fields')
            ->whereIn('custom_form_id', $formIds)
            ->get(['id', 'parent_id', 'name', 'type', 'options'])
            ->keyBy('id');

        return $fields->filter(function (object $field) use ($fields): bool {
            if ($field->type !== 'repeater' || trim((string) $field->name) === '') {
                return false;
            }

            $parentId = $field->parent_id;
            $visited = [];

            while ($parentId) {
                if (isset($visited[$parentId])) {
                    return false;
                }

                $visited[$parentId] = true;
                $parent = $fields->get($parentId);

                if (! $parent) {
                    break;
                }

                if ($parent->type === 'repeater') {
                    return false;
                }

                $parentId = $parent->parent_id;
            }

            return true;
        })->values()->all();
    }

    protected function processHtmlContent(DocumentTemplate $template, array|object $data = []): string
    {
        $htmlContent = $template->content ?? '';
        $this->renderLocale = $this->detectRenderLocale($htmlContent);
        $recordData = $data;
        $data = $this->withMissingProfileRepeaters($htmlContent, $data);

        // Eager load relations to prevent N+1 performance bottlenecks
        $this->preloadRelations($htmlContent, $data);

        // Fetch extra data sources defined in the template (Cached statically)
        $extraData = [];
        if (! empty($template->extra_data_sources)) {
            foreach ($template->extra_data_sources as $source) {
                if (! empty($source['variable_name']) && ! empty($source['model_class']) && class_exists($source['model_class'])) {
                    $method = $source['retrieval_method'] ?? 'first';
                    $cacheKey = md5($source['model_class'].'_'.$method);

                    if (! isset(self::$extraDataCache[$cacheKey])) {
                        if ($method === 'latest') {
                            self::$extraDataCache[$cacheKey] = $source['model_class']::latest()->first();
                        } else {
                            self::$extraDataCache[$cacheKey] = $source['model_class']::first();
                        }
                    }

                    $extraData[$source['variable_name']] = self::$extraDataCache[$cacheKey];
                }
            }
        }

        if (! empty($extraData)) {
            $data = array_merge(['_parent' => $data], $extraData);
        }

        $htmlContent = $this->replaceLoops($htmlContent, $data);
        $htmlContent = $this->replaceQrCodes($htmlContent, $data);
        $htmlContent = $this->replaceBarcodes($htmlContent, $data);
        $htmlContent = $this->replaceVariables($htmlContent, $data);
        $htmlContent = $this->replacePageBreaks($htmlContent);
        $htmlContent = $this->localizeFallbackChoiceWords($htmlContent);
        $htmlContent .= $this->attachmentImagesHtml($recordData);
        $htmlContent = PdfTableLayout::preserveCellHeights($htmlContent);

        // mPDF compatibility fixes
        $htmlContent = preg_replace('/display:\s*inline-flex;?/', 'display: inline-block;', $htmlContent);
        $htmlContent = preg_replace('/align-items:\s*center;?/', 'vertical-align: middle;', $htmlContent);
        $htmlContent = preg_replace('/justify-content:\s*center;?/', 'text-align: center;', $htmlContent);

        // Fix Zero Width Space (ZWSP) causing empty rectangle boxes in mPDF Khmer rendering
        $htmlContent = str_replace("\xE2\x80\x8B", '', $htmlContent); // ZWSP
        $htmlContent = str_replace("\xE2\x80\x8C", '', $htmlContent); // ZWNJ
        $htmlContent = str_replace("\xE2\x80\x8D", '', $htmlContent); // ZWJ
        $htmlContent = str_replace("\xEF\xBB\xBF", '', $htmlContent); // BOM
        $htmlContent = str_replace('&#8203;', '', $htmlContent);
        $htmlContent = str_replace('&#8204;', '', $htmlContent);
        $htmlContent = str_replace('&#8205;', '', $htmlContent);
        $htmlContent = str_replace('<wbr>', '', $htmlContent);
        $htmlContent = str_replace('<wbr/>', '', $htmlContent);

        $htmlContent = preg_replace_callback(
            '/<div[^>]*style="([^"]*height:\s*(\d+px)[^"]*)"[^>]*>/i',
            function ($matches) {
                $style = $matches[1];
                $height = $matches[2];
                if (strpos($style, 'line-height') === false) {
                    $newStyle = $style.' line-height: '.$height.';';

                    return str_replace($style, $newStyle, $matches[0]);
                }

                return $matches[0];
            },
            $htmlContent
        );

        // Strip remote Google Fonts @import rules to prevent massive mPDF network delays
        $htmlContent = preg_replace('/@import\s+url\([\'"]?https:\/\/fonts\.googleapis\.com.*?[\'"]?\);?/i', '', $htmlContent);

        // Allow font-family inline styles since we now register the custom fonts in mPDF config

        $appUrl = config('app.url');
        if (! str_ends_with($appUrl, '/')) {
            $appUrl .= '/';
        }

        $htmlContent = preg_replace(
            '/src=["\']('.preg_quote($appUrl, '/').')?\/?storage\/(.*?)["\']/i',
            'src="'.public_path('storage/$2').'"',
            $htmlContent
        );

        return $htmlContent;
    }

    protected function detectRenderLocale(string $content): string
    {
        if (preg_match('/[\x{1780}-\x{17FF}]/u', $content) === 1) {
            return 'km';
        }

        $locale = strtolower((string) app()->getLocale());

        return in_array($locale, ['en', 'km'], true) ? $locale : 'km';
    }

    protected function localizeFallbackChoiceWords(string $htmlContent): string
    {
        if (($this->renderLocale ?? app()->getLocale()) !== 'km') {
            return $htmlContent;
        }

        $htmlContent = preg_replace('/(?<![A-Za-z])female(?![A-Za-z])/i', 'ស្រី', $htmlContent) ?? $htmlContent;

        return preg_replace('/(?<![A-Za-z])male(?![A-Za-z])/i', 'ប្រុស', $htmlContent) ?? $htmlContent;
    }

    protected function generatePdfFromHtml(DocumentTemplate $template, string $htmlContent)
    {
        /** @var view-string $viewName */
        $viewName = 'filament-document-builder::document';
        $settings = $template->getAttribute('page_settings') ?? [];

        $html = view($viewName, [
            'htmlContent' => $htmlContent,
            'settings' => $settings,
        ])->render();

        $format = strtoupper(data_get($settings, 'format', 'a4'));
        $orientation = data_get($settings, 'orientation', 'portrait');

        $pdfConfig = [
            'curlTimeout' => 2,
            'curlExecutionTimeout' => 5,
            'format' => $format,
            'orientation' => $orientation === 'landscape' ? 'L' : 'P',
            'autoScriptToLang' => true,
            'autoLangToFont' => false,
            'default_font' => 'khmerossiemreap',
            'custom_font_dir' => realpath(__DIR__.'/../../resources/fonts').'/',
            'custom_font_data' => [
                'khmerbattambang' => [
                    'R' => 'KhmerOSbattambang.ttf',
                    'useOTL' => 0xFF,
                ],
                'khmerosbattambang' => [
                    'R' => 'KhmerOSbattambang.ttf',
                    'useOTL' => 0xFF,
                ],
                'battambang' => [
                    'R' => 'KhmerOSbattambang.ttf',
                    'useOTL' => 0xFF,
                ],
                'khmermoullight' => [
                    'R' => 'KhmerOSmuollight.ttf',
                    'useOTL' => 0xFF,
                ],
                'khmerosmuollight' => [
                    'R' => 'KhmerOSmuollight.ttf',
                    'useOTL' => 0xFF,
                ],
                'moul' => [
                    'R' => 'KhmerOSmuollight.ttf',
                    'useOTL' => 0xFF,
                ],
                'khmersiemreap' => [
                    'R' => 'KhmerOSsiemreap.ttf',
                    'useOTL' => 0xFF,
                ],
                'khmerossiemreap' => [
                    'R' => 'KhmerOSsiemreap.ttf',
                    'useOTL' => 0xFF,
                ],
                'siemreap' => [
                    'R' => 'KhmerOSsiemreap.ttf',
                    'useOTL' => 0xFF,
                ],
                'calibri' => [
                    'R' => 'FreeSans.ttf',
                    'B' => 'FreeSansBold.ttf',
                    'I' => 'FreeSansOblique.ttf',
                    'BI' => 'FreeSansBoldOblique.ttf',
                ],
                'arial' => [
                    'R' => 'FreeSans.ttf',
                    'B' => 'FreeSansBold.ttf',
                    'I' => 'FreeSansOblique.ttf',
                    'BI' => 'FreeSansBoldOblique.ttf',
                ],
                'timesnewroman' => [
                    'R' => 'FreeSerif.ttf',
                    'B' => 'FreeSerifBold.ttf',
                    'I' => 'FreeSerifItalic.ttf',
                    'BI' => 'FreeSerifBoldItalic.ttf',
                ],
            ],
        ];

        if (is_array($settings)) {
            foreach ($settings as $key => $value) {
                if (! in_array($key, ['format', 'orientation']) && $value !== null && $value !== '') {
                    $pdfConfig[$key] = is_numeric($value) ? (float) $value : $value;
                }
            }
        }

        return Pdf::loadHTML($html, $pdfConfig);
    }

    public function render(DocumentTemplate $template, array|object $data = [])
    {
        $htmlContent = PdfPreviewImages::prepare($this->processHtmlContent($template, $data));

        return $this->generatePdfFromHtml($template, $htmlContent);
    }

    public function renderPreview(DocumentTemplate $template, array|object $data = [])
    {
        $htmlContent = PdfPreviewImages::prepare($this->processHtmlContent($template, $data));
        $preview = clone $template;
        $preview->page_settings = array_merge($template->page_settings ?? [], [
            'curlTimeout' => 2,
            'curlExecutionTimeout' => 5,
        ]);

        return $this->generatePdfFromHtml($preview, $htmlContent);
    }

    public function renderMultiple(DocumentTemplate $template, iterable $records)
    {
        $htmlContent = $template->content ?? '';

        // Convert to Eloquent Collection to enable bulk relation loading
        $eloquentCollection = new Collection($records);
        $firstRecord = $eloquentCollection->first();

        // Bulk load relations for the entire collection to prevent N+1 queries
        if ($firstRecord instanceof Model) {
            preg_match_all('/{{\s*(?:#foreach\s+)?([a-zA-Z0-9_\.]+)/', $htmlContent, $matches);

            $relationsToLoad = [];
            foreach ($matches[1] as $match) {
                $parts = explode('.', $match);
                if (count($parts) > 1) {
                    array_pop($parts);
                    $relationsToLoad[] = implode('.', $parts);
                }
            }

            if (! empty($relationsToLoad)) {
                $validRelations = [];
                foreach (array_unique($relationsToLoad) as $rel) {
                    if (method_exists($firstRecord, explode('.', $rel)[0])) {
                        $validRelations[] = $rel;
                    }
                }
                if (! empty($validRelations)) {
                    $eloquentCollection->loadMissing($validRelations);
                }
            }
        }

        $htmlContents = [];
        foreach ($eloquentCollection as $record) {
            $htmlContents[] = PdfPreviewImages::prepare($this->processHtmlContent($template, $record));
        }

        // Join multiple records with a pagebreak
        $combinedHtml = implode('<pagebreak />', $htmlContents);

        return $this->generatePdfFromHtml($template, $combinedHtml);
    }
}
