<?php

namespace App\Services;

use App\Models\TerritoryMunicipality;
use Illuminate\Support\Str;

/** Local fallback for cities missing their verified Belfiore mapping. */
final class ItalianFiscalMunicipalities
{
    public const VERSION = 'Garda 2026-12-18 / ISTAT verified';

    /** @var array<string, array{0:string,1:string,2:string,3:string,4:string}>|null */
    private ?array $data = null;

    public function permitsDate(string $place, string $date): bool
    {
        return ($entry = $this->entry($place)) !== null && $date >= $entry[4];
    }

    public function ensure(string $place, array $dates): void
    {
        $entry = $this->entry($place);
        // The snapshot is verified for current identities only. Vendor history
        // restricts use when a formerly named municipality may be meant.
        if ($entry === null || $dates === [] || ! collect($dates)->every(fn ($date) => $date >= $entry[4])) {
            return;
        }
        [$istat, $name, $province, $region] = $entry;
        $codes = array_unique([$istat, (string) (int) $istat]);
        $matches = TerritoryMunicipality::whereIn('istat_code', $codes)->get();

        // Old ISTAT imports used the numeric column and lost leading zeros.
        // Reuse that exact identity, including its ID and customer relations.
        if ($matches->count() > 1) {
            return;
        }
        if ($matches->count() === 1) {
            $row = $matches->first();
            if (! $row->active || $row->cadastral_code !== null
                || $this->nameKey($row->name) !== $this->nameKey($name)) {
                return;
            }
            TerritoryMunicipality::whereKey($row->id)->whereNull('cadastral_code')->where('active', true)->update([
                'cadastral_code' => $place,
                'cadastral_source_version' => self::VERSION,
                'cadastral_synced_at' => now(),
            ]);

            return;
        }

        // Concurrent scans can encounter the same new reference row. The
        // existing unique ISTAT key makes this idempotent.
        TerritoryMunicipality::query()->insertOrIgnore([
            'istat_code' => $istat, 'name' => $name, 'province_code' => $province,
            'region_name' => $region, 'cadastral_code' => $place, 'active' => true,
            'source_version' => self::VERSION, 'cadastral_source_version' => self::VERSION,
            'cadastral_synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function entry(string $code): ?array
    {
        if ($this->data === null) {
            $path = resource_path('data/italian-cap/belfiore-2026-12-18.json');
            $this->data = is_readable($path) ? json_decode(file_get_contents($path) ?: '', true) ?? [] : [];
        }

        return $this->data[$code] ?? null;
    }

    private function nameKey(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::of($name)->ascii()->lower()->value());
    }
}
