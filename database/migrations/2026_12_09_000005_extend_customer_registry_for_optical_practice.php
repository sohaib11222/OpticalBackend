<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Intl\Countries;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('territory_countries', function (Blueprint $t) {
            $t->id();
            $t->char('code', 2)->unique();
            $t->string('name', 150);
            // Italian fiscal-code foreign-place codes are intentionally kept
            // separate from ISO 3166. They are populated only from an
            // approved Agenzia delle Entrate source.
            $t->char('fiscal_code_place', 4)->nullable()->unique();
            $t->string('source', 100)->default('ISO 3166-1 / Symfony Intl');
            $t->timestamps();
        });

        Schema::create('territory_municipalities', function (Blueprint $t) {
            $t->id();
            $t->string('istat_code', 12)->unique();
            $t->string('name', 150);
            $t->char('province_code', 3)->nullable();
            $t->string('region_name', 100)->nullable();
            // Required by the standard Italian Codice Fiscale algorithm. The
            // ISTAT territorial catalogue and cadastral-code catalogue may be
            // refreshed independently, so this remains nullable until the
            // approved official mapping is imported.
            $t->char('cadastral_code', 4)->nullable()->index();
            $t->boolean('active')->default(true);
            $t->date('valid_from')->nullable();
            $t->date('valid_to')->nullable();
            $t->string('source_version', 120);
            $t->timestamps();
            $t->index(['active', 'name']);
        });

        Schema::table('customers', function (Blueprint $t) {
            $t->string('title', 30)->nullable()->after('last_name');
            $t->char('fiscal_code', 16)->nullable()->after('sex');
            $t->char('birth_country_code', 2)->nullable()->after('fiscal_code');
            $t->foreignId('birth_municipality_id')->nullable()->after('birth_country_code')->constrained('territory_municipalities')->nullOnDelete();
            $t->string('birth_place', 150)->nullable()->after('birth_municipality_id');
            $t->char('birth_province_code', 3)->nullable()->after('birth_place');
            $t->char('residence_country_code', 2)->nullable()->after('postal_code');
            $t->foreignId('residence_municipality_id')->nullable()->after('residence_country_code')->constrained('territory_municipalities')->nullOnDelete();
            $t->char('residence_province_code', 3)->nullable()->after('residence_municipality_id');
            $t->string('billing_name', 200)->nullable()->after('residence_province_code');
            $t->char('billing_fiscal_code', 16)->nullable()->after('billing_name');
            $t->string('billing_vat_number', 32)->nullable()->after('billing_fiscal_code');
            $t->string('billing_pec', 254)->nullable()->after('billing_vat_number');
            $t->string('billing_recipient_code', 7)->nullable()->after('billing_pec');
            $t->string('billing_street_address')->nullable()->after('billing_recipient_code');
            $t->string('billing_city', 100)->nullable()->after('billing_street_address');
            $t->string('billing_postal_code', 32)->nullable()->after('billing_city');
            $t->char('billing_country_code', 2)->nullable()->after('billing_postal_code');
            $t->foreignId('billing_municipality_id')->nullable()->after('billing_country_code')->constrained('territory_municipalities')->nullOnDelete();
            $t->char('billing_province_code', 3)->nullable()->after('billing_municipality_id');
            $t->unique(['shop_id', 'fiscal_code'], 'customers_shop_fiscal_code_unique');
        });

        Schema::create('customer_family_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('related_customer_id');
            $t->string('relationship', 80);
            $t->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $t->foreign(['shop_id', 'related_customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['shop_id', 'customer_id', 'related_customer_id'], 'customer_family_link_unique');
        });

        Schema::create('customer_privacy_consents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('customer_id');
            $t->string('purpose', 40); // privacy_notice, data_processing, profiling
            $t->boolean('granted');
            $t->string('notice_version', 120);
            $t->string('legal_basis', 120)->nullable();
            $t->text('evidence');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('recorded_at');
            $t->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $t->unique(['shop_id', 'customer_id', 'purpose'], 'customer_privacy_current_unique');
        });

        Schema::create('customer_privacy_consent_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('customer_id');
            $t->string('purpose', 40);
            $t->boolean('granted');
            $t->string('notice_version', 120);
            $t->string('legal_basis', 120)->nullable();
            $t->text('evidence');
            $t->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('recorded_at');
            $t->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            // MySQL limits identifiers to 64 characters; Laravel's generated
            // name for this table/column combination exceeds that limit.
            $t->index(['shop_id', 'customer_id', 'recorded_at'], 'customer_privacy_events_shop_customer_recorded_idx');
        });

        $now = now();
        // Use the stable ISO English catalogue at migration time.  The
        // application renders labels in its own locale, and this avoids a
        // runtime dependency on the optional PHP intl extension.
        foreach (Countries::getNames('en') as $code => $name) {
            DB::table('territory_countries')->insert([
                'code' => $code,
                'name' => $name,
                'source' => 'ISO 3166-1 / Symfony Intl',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_privacy_consent_events');
        Schema::dropIfExists('customer_privacy_consents');
        Schema::dropIfExists('customer_family_members');
        Schema::table('customers', function (Blueprint $t) {
            $t->dropUnique('customers_shop_fiscal_code_unique');
            $t->dropConstrainedForeignId('billing_municipality_id');
            $t->dropConstrainedForeignId('residence_municipality_id');
            $t->dropConstrainedForeignId('birth_municipality_id');
            $t->dropColumn([
                'title', 'fiscal_code', 'birth_country_code', 'birth_place',
                'birth_province_code', 'residence_country_code',
                'residence_province_code', 'billing_name', 'billing_fiscal_code',
                'billing_vat_number', 'billing_pec', 'billing_recipient_code',
                'billing_street_address', 'billing_city', 'billing_postal_code',
                'billing_country_code', 'billing_province_code',
            ]);
        });
        Schema::dropIfExists('territory_municipalities');
        Schema::dropIfExists('territory_countries');
    }
};
