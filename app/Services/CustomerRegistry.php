<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerEvent;
use App\Models\Shop;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerRegistry
{
    public function duplicates(array $d, ?int $except = null)
    {
        $phone = preg_replace('/\D/', '', $d['phone'] ?? '');

        return Customer::query()->when($except, fn ($q) => $q->where('id', '!=', $except))->where(function ($q) use ($d, $phone) {
            $q->whereRaw('1=0');
            if (! empty($d['email'])) {
                $q->orWhere('email', strtolower($d['email']));
            }
            if ($phone !== '') {
                $q->orWhere('phone_normalized', $phone);
            }
            if (! empty($d['date_of_birth'])) {
                $q->orWhere(fn ($n) => $n->whereRaw('LOWER(first_name) = ?', [mb_strtolower($d['first_name'] ?? '')])->whereRaw('LOWER(last_name) = ?', [mb_strtolower($d['last_name'] ?? '')])->where('date_of_birth', $d['date_of_birth']));
            }
        })->orderBy('id')->limit(25)->get();
    }

    public function save(array $d, int $actor, ?int $id = null): array
    {
        return DB::transaction(function () use ($d, $actor, $id) {
            // Serializes duplicate review and idempotent creation within this shop.
            Shop::whereKey(app(TenantContext::class)->id())->lockForUpdate()->firstOrFail();
            $c = $id ? Customer::lockForUpdate()->findOrFail($id) : new Customer;
            $fields = $id ? $c->only(Customer::PROFILE_FIELDS) : array_fill_keys(Customer::PROFILE_FIELDS, null);
            foreach (Customer::PROFILE_FIELDS as $field) {
                if (array_key_exists($field, $d)) {
                    $fields[$field] = $d[$field];
                }
            }
            $this->synchroniseFiscalCode($fields, $d, $id !== null);
            $custom = $this->customFields($d['custom_fields'] ?? []);
            // An explicit empty list means synchronized, not unknown.
            // Preserve legacy creation hashes when the new field is omitted.
            $overrides = $d['billing_sync_overrides'] ?? null;
            if ($overrides !== null) {
                sort($overrides, SORT_STRING);
            }
            $hashParts = [$fields, $custom];
            if ($overrides !== null) {
                $hashParts[] = $overrides;
            }
            $hash = hash('sha256', json_encode($hashParts, JSON_THROW_ON_ERROR));
            if (! $id && ($previous = Customer::where('creation_key', $d['creation_key'])->first())) {
                abort_unless(hash_equals($previous->creation_hash, $hash), 409, 'This request key was already used with different details.');

                return [$previous, false];
            }
            if ($id) {
                abort_unless($c->version === $d['version'], 409, 'This customer changed. Refresh before saving.');
                abort_unless($c->status === 'active', 409, 'Restore this customer before editing.');
            }
            abort_if(! ($d['confirm_distinct'] ?? false) && $this->duplicates($fields, $id)->isNotEmpty(), 409, 'Possible duplicate customer. Review the matches and explicitly confirm that this is a distinct record.');
            $c->fill($fields);
            if ($id && ! ($d['replace_custom_fields'] ?? false)) {
                // Imports only include non-empty additional values. Merge them
                // so an update never erases an unrelated profile field.
                $custom = array_replace($c->custom_fields ?? [], $custom);
            }
            $c->custom_fields = $custom ?: null;
            if ($overrides !== null) {
                $c->billing_sync_overrides = $overrides;
            }
            $changed = $id
                ? array_keys($c->getDirty())
                : array_keys(array_filter($fields, fn ($value) => $value !== null && $value !== ''));
            if (! $id && $custom) {
                $changed[] = 'custom_fields';
            }
            if (! $id && $overrides !== null) {
                $changed[] = 'billing_sync_overrides';
            }
            $c->phone_normalized = preg_replace('/\D/', '', $fields['phone'] ?? '') ?: null;
            if (! $id) {
                $c->creation_key = $d['creation_key'];
                $c->creation_hash = $hash;
            } else {
                $c->version++;
            }
            $c->save();
            $c->refresh();
            $this->event($c, $id ? 'customer.updated' : 'customer.created', $actor, $changed);

            return [$c, true];
        }, 3);
    }

    /**
     * A Codice Fiscale displayed on the customer profile is derived from the
     * current identity details by default. An explicitly entered or scanned
     * valid code is retained when the caller opts in to preserving it.
     *
     * Imported and health-card values are retained when an identity is still
     * incomplete.  If someone changes one of the inputs used to derive a
     * complete code, an incomplete replacement clears the previous generated
     * value instead of leaving an inaccurate code on the record.
     *
     * @param  array<string,mixed>  $fields
     * @param  array<string,mixed>  $submitted
     */
    private function synchroniseFiscalCode(array &$fields, array $submitted, bool $isUpdate): void
    {
        if (($submitted['preserve_fiscal_code'] ?? false) && is_string($submitted['fiscal_code'] ?? null)
            && app(CustomerIdentity::class)->isValid($submitted['fiscal_code'])) {
            // An intentionally entered valid code (including omocodia) must
            // survive incomplete/ambiguous DOB and manually edited details.
            $fields['fiscal_code'] = strtoupper(trim($submitted['fiscal_code']));

            return;
        }

        $identityFields = ['first_name', 'last_name', 'date_of_birth', 'sex', 'birth_municipality_id', 'birth_country_code'];
        $identityChanged = ! $isUpdate || collect($identityFields)->contains(fn (string $field) => array_key_exists($field, $submitted));

        if (! $this->hasCompleteFiscalIdentity($fields)) {
            // A newly created customer may have a valid health-card/imported
            // value before all personal details are known. Keep that value.
            // On an existing profile, however, changed identity inputs must
            // never leave a now-stale generated code in place.
            if ($isUpdate && $identityChanged) {
                $fields['fiscal_code'] = null;
            }

            return;
        }

        try {
            $fields['fiscal_code'] = app(CustomerIdentity::class)->generate($fields);
        } catch (ValidationException) {
            // A customer can still be registered while the official territory
            // catalogue lacks a historical municipality/foreign-state mapping.
            // Do not keep a code derived from stale identity details.
            $fields['fiscal_code'] = null;
        }
    }

    /** @param array<string,mixed> $fields */
    private function hasCompleteFiscalIdentity(array $fields): bool
    {
        $sex = strtolower(trim((string) ($fields['sex'] ?? '')));
        // `IT` is the default UI country, not a fiscal place. The automatic
        // calculation must wait for its selected municipality and verified
        // cadastral code instead of attempting the foreign-country branch.
        $hasItalianPlace = ! empty($fields['birth_municipality_id'])
            && in_array(strtoupper((string) ($fields['birth_country_code'] ?? 'IT')), ['IT', ''], true);
        $hasPlace = $hasItalianPlace;

        return trim((string) ($fields['first_name'] ?? '')) !== ''
            && trim((string) ($fields['last_name'] ?? '')) !== ''
            && trim((string) ($fields['date_of_birth'] ?? '')) !== ''
            && in_array($sex, ['female', 'f', 'male', 'm'], true)
            && $hasPlace;
    }

    /** @return array<string,string> */
    private function customFields(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }
        $clean = [];
        foreach (array_slice($values, 0, 20, true) as $key => $value) {
            $key = trim((string) $key);
            if ($key === '' || mb_strlen($key) > 100 || ! is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '' && mb_strlen($value) <= 4096) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    public function changeStatus(int $id, array $d, int $actor): Customer
    {
        return DB::transaction(function () use ($id, $d, $actor) {
            $c = Customer::lockForUpdate()->findOrFail($id);
            abort_unless($c->version === $d['version'], 409, 'This customer changed. Refresh before updating its status.');
            if ($c->status !== $d['status']) {
                $c->status = $d['status'];
                $c->version++;
                $c->save();
                $this->event($c, 'customer.'.$d['status'], $actor, [], $d['reason']);
            }

            return $c;
        });
    }

    public function event(Customer $customer, string $action, int $actor, array $fields = [], ?string $reason = null, ?string $subjectType = null, ?int $subjectId = null): void
    {
        CustomerEvent::create(['customer_id' => $customer->id, 'actor_id' => $actor, 'action' => $action, 'changed_fields' => $fields, 'reason' => $reason, 'subject_type' => $subjectType, 'subject_id' => $subjectId]);
        Audit::record($action, $customer->shop_id, $actor, $subjectType ?? 'customer', $subjectId ?? $customer->id);
    }
}
