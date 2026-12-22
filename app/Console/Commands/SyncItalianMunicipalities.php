<?php

namespace App\Console\Commands;

use App\Models\TerritoryMunicipality;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SyncItalianMunicipalities extends Command
{
    private const DEFAULT_SOURCE = 'https://www.istat.it/storage/codici-unita-amministrative/Elenco-comuni-italiani.xlsx';

    private const DEFAULT_VERSION = 'ISTAT current catalogue';

    protected $signature = 'territories:sync-istat {source? : Local XLSX path or HTTPS source} {--catalogue-version= : Official catalogue publication/version label}';

    protected $description = 'Refresh the local Italian municipality catalogue from the official ISTAT XLSX source.';

    public function handle(): int
    {
        if (! Schema::hasTable('territory_municipalities')) {
            $this->error('The territory municipality table is missing. Run `php artisan migrate` before syncing the ISTAT catalogue.');

            return self::FAILURE;
        }
        $source = $this->argument('source') ?: config('territories.istat_municipalities_url') ?: self::DEFAULT_SOURCE;
        $path = null;
        try {
            $path = $this->localPath($source);
            $sheet = IOFactory::createReaderForFile($path);
            $sheet->setReadDataOnly(true);
            $rows = $sheet->load($path)->getActiveSheet()->toArray('', true, true, false);
            if (count($rows) < 2) {
                throw new \RuntimeException('The ISTAT workbook has no municipality rows.');
            }
            $headers = array_map(fn ($value) => $this->normalise((string) $value), array_shift($rows));
            $columns = [
                'istat_code' => $this->column($headers, ['codicecomuneformatoalfanumerico', 'codicecomuneformatonumerico', 'codiceistatcomune', 'codicecomune']),
                'name' => $this->column($headers, ['denominazioneitalianaestraniera', 'denominazioneinitaliano', 'denominazionecomune', 'denominazione']),
                'province_code' => $this->column($headers, ['siglaautomobilistica', 'siglaprovincia']),
                'region_name' => $this->column($headers, ['denominazioneregione', 'regione']),
                'cadastral_code' => $this->column($headers, ['codicecatastaledelcomune', 'codicecatastale', 'codicecatastalecomune']),
            ];
            if ($columns['istat_code'] === null || $columns['name'] === null) {
                throw new \RuntimeException('The official workbook does not expose recognizable municipality code and name columns.');
            }
            $version = $this->option('catalogue-version') ?: config('territories.istat_source_version') ?: self::DEFAULT_VERSION;
            $records = [];
            $mapped = [];
            $conflicts = 0;
            $existing = TerritoryMunicipality::query()->get(['istat_code', 'cadastral_code'])->keyBy('istat_code');
            foreach ($rows as $row) {
                $code = trim((string) ($row[$columns['istat_code']] ?? ''));
                $name = trim((string) ($row[$columns['name']] ?? ''));
                if (! preg_match('/^\d{1,6}$/D', $code) || $name === '') {
                    continue;
                }
                $code = str_pad($code, 6, '0', STR_PAD_LEFT);
                $legacyCode = (string) (int) $code;
                // Retain existing IDs created by imports which preferred the
                // numeric ISTAT column and lost leading zeros.
                if (! $existing->has($code) && $existing->has($legacyCode)) {
                    $code = $legacyCode;
                }
                $record = [
                    'istat_code' => $code,
                    'name' => $name,
                    'province_code' => $this->value($row, $columns['province_code'], 3),
                    'region_name' => $this->value($row, $columns['region_name'], 100),
                    'active' => true,
                    'source_version' => $version,
                    'updated_at' => now(),
                    'created_at' => now(),
                ];
                $cadastral = strtoupper($this->value($row, $columns['cadastral_code'], 4) ?? '');
                if (preg_match('/^[A-Z]\d{3}$/D', $cadastral)) {
                    $previous = $existing->get($code)?->cadastral_code;
                    if ($previous !== null && $previous !== $cadastral) {
                        $conflicts++;
                    } else {
                        $mapped[] = $record + ['cadastral_code' => $cadastral, 'cadastral_source_version' => $version, 'cadastral_synced_at' => now()];
                        continue;
                    }
                }
                $records[] = $record;
            }
            foreach (array_chunk($records, 500) as $chunk) {
                $update = ['name', 'province_code', 'region_name', 'active', 'source_version', 'updated_at'];
                TerritoryMunicipality::query()->upsert($chunk, ['istat_code'], $update);
            }
            foreach (array_chunk($mapped, 500) as $chunk) {
                TerritoryMunicipality::query()->upsert($chunk, ['istat_code'], ['name', 'province_code', 'region_name', 'active', 'source_version', 'updated_at', 'cadastral_code', 'cadastral_source_version', 'cadastral_synced_at']);
            }
            $this->info('Synced '.(count($records) + count($mapped)).' municipality rows from '.$source.'.');
            if ($conflicts) {
                $this->warn($conflicts.' conflicting existing cadastral mappings were retained for review.');
            }
            if ($columns['cadastral_code'] === null) {
                $this->warn('The supplied ISTAT workbook does not contain cadastral codes. Fiscal-code generation will remain unavailable for municipalities until an approved cadastral mapping is supplied.');
            }

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($path && filter_var($source, FILTER_VALIDATE_URL) && str_starts_with($path, sys_get_temp_dir())) {
                @unlink($path);
            }
        }
    }

    private function localPath(string $source): string
    {
        if (filter_var($source, FILTER_VALIDATE_URL)) {
            abort_unless(str_starts_with($source, 'https://'), 422, 'Only HTTPS catalogue URLs are allowed.');
            $response = Http::accept('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->connectTimeout(10)->timeout(60)->get($source);
            $response->throw();
            $path = tempnam(sys_get_temp_dir(), 'istat-municipalities-');
            file_put_contents($path, $response->body());

            return $path;
        }
        abort_unless(is_file($source), 422, 'The supplied municipality workbook does not exist.');

        return $source;
    }

    private function normalise(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::of($value)->ascii()->lower()->value());
    }

    private function column(array $headers, array $candidates): ?int
    {
        foreach ($candidates as $candidate) {
            if (($index = array_search($candidate, $headers, true)) !== false) {
                return $index;
            }
        }

        return null;
    }

    private function value(array $row, ?int $column, int $max): ?string
    {
        if ($column === null) {
            return null;
        }
        $value = trim((string) ($row[$column] ?? ''));

        return $value === '' ? null : Str::limit($value, $max, '');
    }
}
