<?php

namespace App\Console\Commands;

use App\Models\TerritoryMunicipality;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;

/**
 * Imports Italian municipality cadastral codes from the public Agenzia delle
 * Entrate annual instructions. These four-character codes are required by the
 * Codice Fiscale algorithm and deliberately remain separate from ISTAT data.
 */
class SyncItalianCadastralCodes extends Command
{
    private const DEFAULT_SOURCE = 'https://infoprecompilata.agenziaentrate.gov.it/portale/documents/d/guest/730_istruzioni_2026.pdf';

    private const DEFAULT_VERSION = 'Agenzia delle Entrate 730 instructions 2026';

    protected $signature = 'territories:sync-cadastral-codes
        {source? : Local PDF path or HTTPS Agenzia delle Entrate source}
        {--catalogue-version= : Official source publication/version label}
        {--dry-run : Parse and validate the mapping without writing it}
        {--report-unmatched : Show a sample of source entries that could not be reconciled}';

    protected $description = 'Refresh Italian Codice Fiscale cadastral municipality codes from an Agenzia delle Entrate source.';

    public function handle(): int
    {
        if (! Schema::hasTable('territory_municipalities')) {
            $this->error('The territory municipality table is missing. Run `php artisan migrate` before importing cadastral codes.');

            return self::FAILURE;
        }

        $source = $this->argument('source') ?: config('territories.cadastral_codes_url') ?: self::DEFAULT_SOURCE;
        $path = null;

        try {
            $path = $this->localPath($source);
            $mappings = $this->extractMappings($path);
            $this->line('Read '.number_format(count($mappings)).' municipal codes from the official source.');
            if (count($mappings) < 7000) {
                throw new \RuntimeException('The official source produced too few cadastral codes ('.count($mappings).'). Nothing was changed.');
            }

            $municipalities = TerritoryMunicipality::query()
                ->where('active', true)
                ->get(['id', 'name', 'province_code']);
            $byKey = [];
            $byName = [];
            foreach ($municipalities as $municipality) {
                $byKey[$this->key($municipality->name, $municipality->province_code)][] = $municipality->id;
                $byName[$this->nameKey($municipality->name)][] = $municipality->id;
            }

            $updates = [];
            $unmatched = [];
            $provinceFallbacks = 0;
            foreach ($mappings as $mapping) {
                $ids = $byKey[$this->key($mapping['name'], $mapping['province_code'])] ?? [];
                // Province codes occasionally change (notably after a
                // territorial reorganisation).  The name-only fallback is
                // allowed solely when it identifies one current ISTAT record.
                if (count($ids) !== 1) {
                    $ids = $byName[$this->nameKey($mapping['name'])] ?? [];
                    if (count($ids) === 1) {
                        $provinceFallbacks++;
                    }
                }
                if (count($ids) !== 1) {
                    $unmatched[] = $mapping;
                    continue;
                }
                $updates[$ids[0]] = $mapping['code'];
            }

            $coverage = $municipalities->isEmpty() ? 0 : count($updates) / $municipalities->count();
            if ($coverage < 0.94) {
                if ($this->option('report-unmatched')) {
                    $missing = $municipalities
                        ->reject(fn (TerritoryMunicipality $municipality) => isset($updates[$municipality->id]))
                        ->take(30)
                        ->map(fn (TerritoryMunicipality $municipality) => [$municipality->name, $municipality->province_code])
                        ->all();
                    $this->table(['ISTAT municipality', 'Province'], $missing);
                }
                $this->error(sprintf(
                    'Only %d of %d active ISTAT municipalities matched the official cadastral source (%.1f%%). Nothing was changed.',
                    count($updates),
                    $municipalities->count(),
                    $coverage * 100,
                ));

                return self::FAILURE;
            }

            $this->line(sprintf('Matched %d of %d active municipalities (%.1f%%).', count($updates), $municipalities->count(), $coverage * 100));
            if ($provinceFallbacks > 0) {
                $this->line($provinceFallbacks.' unambiguous matches used a current ISTAT municipality name after a province-code change.');
            }
            if ($unmatched !== []) {
                $this->warn(count($unmatched).' source rows were skipped because their current municipality match was not unique.');
                if ($this->option('report-unmatched')) {
                    $this->table(
                        ['Code', 'Municipality', 'Province'],
                        array_map(fn (array $row) => [$row['code'], $row['name'], $row['province_code']], array_slice($unmatched, 0, 30)),
                    );
                }
            }
            if ($this->option('dry-run')) {
                $this->info('Dry run complete. No cadastral code was written.');

                return self::SUCCESS;
            }

            $version = $this->option('catalogue-version') ?: config('territories.cadastral_codes_source_version') ?: self::DEFAULT_VERSION;
            $now = now();
            foreach (array_chunk($updates, 500, true) as $chunk) {
                foreach ($chunk as $id => $code) {
                    TerritoryMunicipality::query()->whereKey($id)->update([
                        'cadastral_code' => $code,
                        'cadastral_source_version' => $version,
                        'cadastral_synced_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $this->info('Imported '.number_format(count($updates)).' approved cadastral codes from '.$source.'.');

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($path && str_starts_with($path, sys_get_temp_dir())) {
                @unlink($path);
            }
        }
    }

    /** @return array<int, array{code: string, name: string, province_code: string}> */
    private function extractMappings(string $path): array
    {
        $text = (new Parser())->parseFile($path)->getText();
        // The source PDF repeats the table headings on each page. A code,
        // municipality and province always remain together in its extracted
        // text. Entries without a two-letter province cannot identify a
        // current municipality safely and are ignored.
        preg_match_all('/^\s*([A-Z][0-9]{3})\s+([^\r\n]+?)\s+([A-Z]{2})\s*$/mu', $text, $matches, PREG_SET_ORDER);

        $mappings = [];
        foreach ($matches as $match) {
            $name = trim(preg_replace('/\s+/', ' ', $match[2]));
            if ($name === '' || Str::startsWith($name, ['COD.', 'COM.'])) {
                continue;
            }
            $mappings[$match[1].'|'.$this->key($name, $match[3])] = [
                'code' => $match[1],
                'name' => $name,
                'province_code' => $match[3],
            ];
        }

        return array_values($mappings);
    }

    private function key(string $name, ?string $province): string
    {
        return $this->nameKey($name).'|'.strtoupper((string) $province);
    }

    private function nameKey(string $name): string
    {
        return Str::of($name)
            ->ascii()
            ->upper()
            ->replaceMatches('/[^A-Z0-9]/', '')
            ->replace('COMUNEDI', '')
            ->value();
    }

    private function localPath(string $source): string
    {
        if (! filter_var($source, FILTER_VALIDATE_URL)) {
            if (! is_file($source)) {
                throw new \RuntimeException('The supplied cadastral-code PDF does not exist.');
            }

            return $source;
        }
        if (! str_starts_with($source, 'https://')) {
            throw new \RuntimeException('Only HTTPS cadastral-code sources are allowed.');
        }

        $response = Http::accept('application/pdf')->connectTimeout(15)->timeout(120)->get($source);
        $response->throw();
        $path = tempnam(sys_get_temp_dir(), 'agenzia-cadastral-codes-');
        file_put_contents($path, $response->body());

        return $path;
    }
}
