<?php

namespace Botble\DataSynchronize\Tests\Feature;

use Botble\DataSynchronize\Exporter\ExportColumn;
use Botble\DataSynchronize\Exporter\Exporter;
use Botble\DataSynchronize\Importer\ImportColumn;
use Botble\DataSynchronize\Importer\Importer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FormulaInjectionTest extends TestCase
{
    protected const TEXTS = [
        '=1+1',
        '=HYPERLINK("https://example.com/?"&A1,"Order details")',
        '+cmd',
        '-1+A1',
        '@SUM(A1)',
        "\t=1+1",
        '+84901234567',
        '+84 (90) 123-456',
        'https://example.com/?a=1',
        "'quoted'",
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['packages.data-synchronize.data-synchronize.storage.disk' => 'local']);

        Storage::fake('local');
    }

    public static function formats(): array
    {
        return [['xlsx', Excel::XLSX], ['csv', Excel::CSV]];
    }

    #[DataProvider('formats')]
    public function test_an_exported_file_imports_back_unchanged(string $format, string $writerType): void
    {
        $this->store($format, $writerType, array_map(fn (string $text) => ['name' => $text], self::TEXTS));

        $rows = (new FormulaImporter())->getRowsByOffset("rows.$format");

        $this->assertSame(self::TEXTS, array_column($rows, 'name'));
    }

    #[DataProvider('formats')]
    public function test_visitor_text_is_not_written_as_a_formula(string $format, string $writerType): void
    {
        $path = $this->store($format, $writerType, [['name' => '=1+1']]);

        $cell = IOFactory::load($path)->getActiveSheet()->getCell('A2');

        $this->assertSame("'=1+1", $cell->getValue());
        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
    }

    public function test_other_types_keep_their_cells(): void
    {
        $path = $this->store('xlsx', Excel::XLSX, [[
            'name' => -5.2,
            'active' => true,
            'status' => 'draft',
            'created_at' => '2026-08-24 10:00:00',
        ]]);

        $sheet = IOFactory::load($path)->getActiveSheet();

        $this->assertSame(-5.2, $sheet->getCell('A2')->getValue());
        $this->assertSame('Yes', $sheet->getCell('B2')->getValue());
        $this->assertSame('draft', $sheet->getCell('C2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('D2')->getDataType());
        $this->assertSame('"draft,published"', $sheet->getCell('C2')->getDataValidation()->getFormula1());
    }

    protected function store(string $format, string $writerType, array $rows): string
    {
        $exporter = (new FormulaExporter($rows))->format($format);
        $path = config('packages.data-synchronize.data-synchronize.storage.path') . "/rows.$format";

        Storage::disk('local')->put($path, ExcelFacade::raw($exporter, $writerType));

        return Storage::disk('local')->path($path);
    }
}

class FormulaExporter extends Exporter
{
    public function __construct(protected array $rows)
    {
    }

    public function columns(): array
    {
        return [
            ExportColumn::make('name'),
            ExportColumn::make('active')->boolean(),
            ExportColumn::make('status')->dropdown(['draft', 'published']),
            ExportColumn::make('created_at')->dateTime(),
        ];
    }

    public function collection(): Collection
    {
        return collect($this->rows);
    }

    /**
     * Like the product exporter, which does not go through the parent for array rows.
     */
    public function map($row): array
    {
        return isset($row['created_at']) ? parent::map($row) : [$row['name']];
    }
}

class FormulaImporter extends Importer
{
    public function columns(): array
    {
        return [ImportColumn::make('name')];
    }

    public function getValidateUrl(): string
    {
        return '';
    }

    public function getImportUrl(): string
    {
        return '';
    }

    public function handle(array $data): int
    {
        return count($data);
    }
}
