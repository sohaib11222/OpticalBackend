<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerFamilyMember;
use App\Models\CustomerPrivacyConsent;
use App\Models\TerritoryCountry;
use App\Models\TerritoryMunicipality;
use App\Services\CustomerIdentity;
use App\Services\CustomerRegistry;
use App\Services\ItalianPostalCodes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\Intl\Countries;

class CustomerProfileController extends Controller
{
    private function customer(int $id, string $ability = 'view'): Customer
    {
        $customer = Customer::findOrFail($id);
        Gate::authorize($ability, $customer);

        return $customer;
    }

    public function countries(Request $request)
    {
        Gate::authorize('viewAny', Customer::class);
        $this->ensureCountryCatalogue();
        $data = $request->validate(['query' => 'nullable|string|max:100', 'limit' => 'nullable|integer|min:1|max:100']);
        $query = TerritoryCountry::query();
        if ($term = trim((string) ($data['query'] ?? ''))) {
            $query->where(function ($nested) use ($term) {
                $nested->where('name', 'like', $term.'%')->orWhere('code', 'like', strtoupper($term).'%');
            });
        }

        return ['data' => $query
            ->orderByRaw("CASE WHEN code = 'IT' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->limit($data['limit'] ?? 30)
            ->get(['code', 'name'])];
    }

    public function municipalities(Request $request, ItalianPostalCodes $postalCodes)
    {
        Gate::authorize('viewAny', Customer::class);
        $this->ensureCountryCatalogue();
        $data = $request->validate([
            'query' => 'nullable|string|max:100', 'active' => 'nullable|boolean', 'limit' => 'nullable|integer|min:1|max:100',
            'country' => ['nullable', 'string', 'size:2', Rule::exists('territory_countries', 'code')],
        ]);
        // The maintained reference catalogue is the official Italian ISTAT
        // municipality list. It must never be presented as a city list for a
        // different country.
        if (($data['country'] ?? 'IT') !== 'IT') {
            return ['data' => []];
        }
        $query = TerritoryMunicipality::query()->when(($data['active'] ?? true), fn ($q) => $q->where('active', true));
        if ($term = trim((string) ($data['query'] ?? ''))) {
            $query->where(function ($nested) use ($term) {
                $nested->where('name', 'like', $term.'%')
                    ->orWhere('istat_code', 'like', $term.'%')
                    ->orWhere('province_code', 'like', strtoupper($term).'%');
            });
        }

        $municipalities = $query->orderBy('name')->limit($data['limit'] ?? 30)
            ->get(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code', 'active']);

        return ['data' => $municipalities->map(function (TerritoryMunicipality $municipality) use ($postalCodes) {
            $attributes = $municipality->getAttributes();
            unset($attributes['active']);
            $attributes['postal_codes'] = $postalCodes->forMunicipality(
                $municipality->istat_code,
                $municipality->province_code,
                $municipality->active,
                $municipality->cadastral_code,
            );

            return $attributes;
        })];
    }

    /**
     * A previous migration attempt can create the table before it reaches the
     * country seed.  Repair only that incomplete reference-data state when a
     * selector is actually used.  Existing approved fiscal-place mappings are
     * deliberately not touched by the upsert.
     */
    private function ensureCountryCatalogue(): void
    {
        if (! Schema::hasTable('territory_countries') || TerritoryCountry::query()->count() >= 200) {
            return;
        }

        $now = now();
        $records = [];
        foreach (Countries::getNames('en') as $code => $name) {
            $records[] = [
                'code' => $code,
                'name' => $name,
                'source' => 'ISO 3166-1 / Symfony Intl',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        TerritoryCountry::query()->upsert(
            $records,
            ['code'],
            ['name', 'source', 'updated_at'],
        );
    }

    public function fiscalCode(Request $request, CustomerIdentity $identity)
    {
        Gate::authorize('create', Customer::class);
        $data = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'date_of_birth' => 'required|date_format:Y-m-d|before_or_equal:today',
            'sex' => 'required|string|max:40',
            'birth_municipality_id' => ['nullable', 'integer', Rule::exists('territory_municipalities', 'id')],
            'birth_country_code' => ['nullable', 'string', 'size:2', Rule::exists('territory_countries', 'code')],
        ]);
        abort_if(empty($data['birth_municipality_id']) && empty($data['birth_country_code']), 422, 'Select a birth municipality or country.');
        abort_if(empty($data['birth_municipality_id']) && ($data['birth_country_code'] ?? null) === 'IT', 422, 'Select an Italian birth municipality before generating the Codice Fiscale.');
        // Legacy records can display Italy alongside their municipality, as in
        // the source customer screen.  The municipality is authoritative for
        // the fiscal-code place in that case. A foreign country and an Italian
        // municipality remain mutually exclusive.
        if (! empty($data['birth_municipality_id']) && ! empty($data['birth_country_code'])) {
            abort_unless($data['birth_country_code'] === 'IT', 422, 'Choose either an Italian birth municipality or a foreign country.');
            $data['birth_country_code'] = null;
        }

        return ['data' => ['fiscal_code' => $identity->generate($data)]];
    }

    public function parseHealthCard(Request $request, CustomerIdentity $identity)
    {
        Gate::authorize('create', Customer::class);
        $data = $request->validate(['barcode' => 'required|string|max:512', 'date_of_birth' => 'nullable|date_format:Y-m-d|before_or_equal:today']);

        return ['data' => $identity->decode($identity->parseHealthCard($data['barcode']), $data['date_of_birth'] ?? null)];
    }

    public function family(int $customer)
    {
        $this->customer($customer);

        return ['data' => CustomerFamilyMember::where('customer_id', $customer)
            ->with('relatedCustomer:id,first_name,last_name,date_of_birth,email,phone,status')
            ->orderBy('id')->get()];
    }

    public function linkFamily(Request $request, CustomerRegistry $registry, int $customer)
    {
        $subject = $this->customer($customer, 'update');
        $data = $request->validate([
            'related_customer_id' => 'required|integer|min:1',
            'relationship' => 'required|string|min:2|max:80',
        ]);
        abort_if($subject->id === (int) $data['related_customer_id'], 422, 'A customer cannot be linked to their own family profile.');
        $related = Customer::findOrFail($data['related_customer_id']);

        return DB::transaction(function () use ($request, $registry, $subject, $related, $data) {
            $existing = CustomerFamilyMember::where('customer_id', $subject->id)->where('related_customer_id', $related->id)->first();
            if ($existing && $existing->relationship !== $data['relationship']) {
                abort(409, 'This family member is already linked with a different relationship. Remove the link before changing it.');
            }
            $link = $existing ?: CustomerFamilyMember::create([
                'customer_id' => $subject->id,
                'related_customer_id' => $related->id,
                'relationship' => $data['relationship'],
                'created_by' => $request->user()->id,
            ]);
            if (! $existing) {
                $registry->event($subject, 'family.linked', $request->user()->id, [], $data['relationship'], 'customer_family_member', $link->id);
            }

            return response()->json(['data' => $link->load('relatedCustomer:id,first_name,last_name,date_of_birth,email,phone,status')], $existing ? 200 : 201);
        });
    }

    public function unlinkFamily(CustomerRegistry $registry, int $customer, int $family)
    {
        $subject = $this->customer($customer, 'update');
        $link = CustomerFamilyMember::where('customer_id', $subject->id)->findOrFail($family);
        $relationship = $link->relationship;
        $link->delete();
        $registry->event($subject, 'family.unlinked', request()->user()->id, [], $relationship, 'customer_family_member', $family);

        return response()->noContent();
    }

    public function privacy(int $customer)
    {
        $this->customer($customer);

        return [
            'data' => CustomerPrivacyConsent::where('customer_id', $customer)->orderBy('purpose')->get(),
            'history' => DB::table('customer_privacy_consent_events')->where('customer_id', $customer)->orderByDesc('id')->limit(100)->get(),
        ];
    }

    public function savePrivacy(Request $request, CustomerRegistry $registry, int $customer)
    {
        $subject = $this->customer($customer, 'update');
        $data = $request->validate([
            'purpose' => ['required', Rule::in(['privacy_notice', 'data_processing', 'profiling'])],
            'granted' => 'required|boolean',
            'notice_version' => 'required|string|min:1|max:120',
            'legal_basis' => 'nullable|string|max:120',
            'evidence' => 'required|string|min:3|max:2000',
            'version' => 'nullable|integer|min:1',
        ]);

        return DB::transaction(function () use ($request, $registry, $subject, $data) {
            $current = CustomerPrivacyConsent::where('customer_id', $subject->id)->where('purpose', $data['purpose'])->lockForUpdate()->first();
            if ($current) {
                abort_unless((int) ($data['version'] ?? 0) === $current->version, 409, 'This privacy record changed. Reload before saving.');
                $current->fill($data);
                $current->version++;
            } else {
                abort_if(isset($data['version']), 422, 'A version is only valid when changing an existing privacy record.');
                $current = new CustomerPrivacyConsent([...$data, 'customer_id' => $subject->id, 'recorded_by' => $request->user()->id, 'recorded_at' => now(), 'version' => 1]);
            }
            $current->recorded_by = $request->user()->id;
            $current->recorded_at = now();
            $current->save();
            DB::table('customer_privacy_consent_events')->insert([
                'shop_id' => $subject->shop_id,
                'customer_id' => $subject->id,
                'purpose' => $current->purpose,
                'granted' => $current->granted,
                'notice_version' => $current->notice_version,
                'legal_basis' => $current->legal_basis,
                'evidence' => $current->evidence,
                'recorded_by' => $request->user()->id,
                'recorded_at' => $current->recorded_at,
            ]);
            $registry->event($subject, $current->granted ? 'privacy.granted' : 'privacy.withdrawn', $request->user()->id, [], $current->purpose, 'customer_privacy_consent', $current->id);

            return ['data' => $current->fresh()];
        });
    }
}
