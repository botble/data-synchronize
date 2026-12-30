<?php

namespace Botble\DataSynchronize\Exporter;

use Botble\Base\Facades\Assets;
use Botble\Base\Facades\BaseHelper;
use Botble\Base\Supports\Helper;
use Botble\DataSynchronize\Concerns\Exporter\HasEmptyState;
use Botble\DataSynchronize\Enums\ExportColumnType;
use Botble\DataSynchronize\Supports\SpreadsheetFormula;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Cell\IValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Stringable;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

abstract class Exporter implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping
{
    use HasEmptyState;

    protected ?array $acceptedColumns = [];

    protected string $format = 'xlsx';

    protected string $url;

    protected bool $optimizeMemory = true;

    protected int $memoryCheckInterval = 1000;

    protected ?IValueBinder $defaultValueBinder = null;

    /**
     * @return \Botble\DataSynchronize\Exporter\ExportColumn[]
     */
    abstract public function columns(): array;

    public function counters(): array
    {
        return [];
    }

    public function getLabel(): string
    {
        return str(static::class)
            ->afterLast('\\')
            ->snake()
            ->replace('_', ' ')
            ->remove('exporter')
            ->trim()
            ->title();
    }

    public function getHeading(): string
    {
        return trans(
            'packages/data-synchronize::data-synchronize.export.heading',
            ['label' => $this->getLabel()]
        );
    }

    public function getLayout(): string
    {
        return BaseHelper::getAdminMasterLayoutTemplate();
    }

    /**
     * @return \Botble\DataSynchronize\Exporter\ExportCounter[]
     */
    public function getCounters(): array
    {
        return apply_filters('data_synchronize_exporter_counters', $this->counters(), $this);
    }

    public function hasDataToExport(): bool
    {
        return true;
    }

    public function headings(): array
    {
        return array_map(fn (ExportColumn $column) => $column->getLabel(), $this->getAcceptedColumns());
    }

    public function map($row): array
    {
        return array_map(function (ExportColumn $column) use ($row) {
            $value = Arr::get((array) $row, $column->getName());

            return match ($column->getType()) {
                ExportColumnType::BOOLEAN => $value ? $column->getTrueValue() : $column->getFalseValue(),
                ExportColumnType::DATETIME => $this->formatDateTimeValue($value),
                default => $value,
            };
        }, $this->getAcceptedColumns());
    }

    /**
     * Every cell passes here, also those of exporters with their own map().
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value) || $value instanceof Stringable) {
            $text = SpreadsheetFormula::neutralize((string) $value);

            // Written as text: as a number, a phone would lose its plus sign.
            if ($text !== (string) $value || str_starts_with($text, '+')) {
                $cell->setValueExplicit($text, DataType::TYPE_STRING);

                return true;
            }
        }

        $this->defaultValueBinder ??= app(config('excel.value_binder.default', DefaultValueBinder::class));

        return $this->defaultValueBinder->bindValue($cell, $value);
    }

    /**
     * Turn a date column's value into the serial number a spreadsheet expects.
     */
    protected function formatDateTimeValue(mixed $value): float|int|string
    {
        if (blank($value)) {
            return '';
        }

        if (! $value instanceof DateTimeInterface) {
            try {
                $value = Carbon::parse($value);
            } catch (Throwable) {
                // Not a date at all - export it untouched rather than failing the file.
                return (string) $value;
            }
        }

        return Date::dateTimeToExcel($value);
    }

    public function columnFormats(): array
    {
        if ($this->isCsv()) {
            return [];
        }

        $formattedColumns = [];

        foreach ($this->getAcceptedColumns() as $index => $column) {
            $coordinate = Coordinate::stringFromColumnIndex($index + 1);

            $formattedColumns[$coordinate] = match ($column->getType()) {
                ExportColumnType::DATETIME => $column->getDateTimeFormat(),
                default => NumberFormat::FORMAT_TEXT,
            };
        }

        return $formattedColumns;
    }

    public function registerEvents(): array
    {
        if ($this->isCsv()) {
            return [];
        }

        return [
            AfterSheet::class => function (AfterSheet $event) {
                foreach ($this->getAcceptedColumns() as $key => $column) {
                    if (in_array($column->getType(), [ExportColumnType::DROPDOWN, ExportColumnType::BOOLEAN])) {
                        $coordinate = Coordinate::stringFromColumnIndex($key + 1);

                        $validation = new DataValidation();
                        $validation->setType(DataValidation::TYPE_LIST);
                        $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
                        $validation->setAllowBlank(false);
                        $validation->setShowInputMessage(true);
                        $validation->setShowErrorMessage(true);
                        $validation->setShowDropDown(true);
                        if ($column->getValidationErrorTitle()) {
                            $validation->setErrorTitle($column->getValidationErrorTitle());
                        }
                        if ($column->getValidationError()) {
                            $validation->setError($column->getValidationError());
                        }
                        if ($column->getValidationPromptTitle()) {
                            $validation->setPromptTitle($column->getValidationPromptTitle());
                        }
                        if ($column->getValidationPrompt()) {
                            $validation->setPrompt($column->getValidationPrompt());
                        }
                        $validation->setFormula1(sprintf('"%s"', implode(',', $column->getOptions())));

                        // Assign one validation to the whole column range. Sharing a single
                        // DataValidation across cells breaks on PhpSpreadsheet 4+ (validations are
                        // stored per worksheet): each cell's address overwrote the shared object's
                        // range, so only the last row kept it.
                        $lastRow = max(2, $event->sheet->getDelegate()->getHighestRow());

                        $event->sheet->getDelegate()->setDataValidation("{$coordinate}2:{$coordinate}{$lastRow}", $validation);
                    }
                }
            },
        ];
    }

    /**
     * Raise memory_limit to at least $limit. A plain ini_set() would cut a server configured with
     * more memory (or -1) down to the export default and make large exports run out of memory.
     */
    public static function raiseMemoryLimit(string $limit): void
    {
        $current = Helper::convertHrToBytes((string) ini_get('memory_limit'));
        $target = Helper::convertHrToBytes($limit);

        if ($current !== -1 && ($target === -1 || $target > $current)) {
            @ini_set('memory_limit', $limit);
        }
    }

    public static function make(): static
    {
        return new static();
    }

    /**
     * @return \Botble\DataSynchronize\Exporter\ExportColumn[]
     */
    public function getColumns(): array
    {
        return apply_filters('data_synchronize_exporter_columns', $this->columns());
    }

    public function getExportFileName(): string
    {
        return sprintf(
            '%s-%s.%s',
            Str::slug($this->getLabel()),
            BaseHelper::formatDateTime(Carbon::now(), 'Y-m-d-H-i-s'),
            $this->format
        );
    }

    public function render(): View
    {
        Assets::addScriptsDirectly('vendor/core/packages/data-synchronize/js/data-synchronize.js');

        return view($this->getView(), [
            'exporter' => $this,
        ]);
    }

    protected function getView(): string
    {
        $view = 'packages/data-synchronize::export';

        return apply_filters('data_synchronize_exporter_view', $view);
    }

    public function export(): BinaryFileResponse
    {
        BaseHelper::maximumExecutionTimeAndMemoryLimit();

        if ($this->optimizeMemory) {
            $this->configureMemoryOptimization();
        }

        $writeType = match ($this->format) {
            'csv' => Excel::CSV,
            'xlsx' => Excel::XLSX,
        };

        $headers = [
            'Content-Type' => match ($this->format) {
                'csv' => 'text/csv',
                'xlsx' => 'text/xlsx',
            },
        ];

        return ExcelFacade::download($this, $this->getExportFileName(), $writeType, $headers);
    }

    public function acceptedColumns(?array $columns): self
    {
        $this->acceptedColumns = $columns;

        return $this;
    }

    /**
     * @return \Botble\DataSynchronize\Exporter\ExportColumn[]
     */
    public function getAcceptedColumns(): array
    {
        $columns = $this->columns();
        $requiredColumns = array_filter($this->columns(), fn (ExportColumn $column) => $column->isDisabled());

        if ($this->acceptedColumns) {
            return [
                ...$requiredColumns,
                ...array_filter($columns, fn (ExportColumn $column) => in_array($column->getName(), $this->acceptedColumns)),
            ];
        }

        return $columns;
    }

    public function format(string $format): self
    {
        // Callers pass either 'xlsx'/'csv' from the request or the Excel::XLSX /
        // Excel::CSV constants, which are 'Xlsx' and 'Csv' - normalise so the
        // match() arms below and the file extension stay correct either way.
        $this->format = Str::lower($format);

        return $this;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function isCsv(): bool
    {
        return $this->format === 'csv';
    }

    public function url(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getUrl(): string
    {
        if (isset($this->url)) {
            return $this->url;
        }

        return url()->current();
    }

    public function allColumnsIsDisabled(): bool
    {
        return count($this->getAcceptedColumns()) === count(array_filter($this->getAcceptedColumns(), fn (ExportColumn $column) => $column->isDisabled()));
    }

    protected function configureMemoryOptimization(): void
    {
        if ($memoryLimit = config('packages.data-synchronize.data-synchronize.export.memory_limit')) {
            static::raiseMemoryLimit($memoryLimit);
        }

        if ($timeLimit = config('packages.data-synchronize.data-synchronize.export.time_limit')) {
            set_time_limit($timeLimit);
        }

        if (class_exists('DB')) {
            \DB::disableQueryLog();
        }
    }

    public function setOptimizeMemory(bool $optimize): self
    {
        $this->optimizeMemory = $optimize;

        return $this;
    }

    public function setMemoryCheckInterval(int $interval): self
    {
        $this->memoryCheckInterval = $interval;

        return $this;
    }
}
