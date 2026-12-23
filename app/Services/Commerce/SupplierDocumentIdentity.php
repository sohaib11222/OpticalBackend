<?php
namespace App\Services\Commerce;

use App\Models\{Shop,Supplier};

/** The issuer and counterparty snapshots are document metadata, not profile updates. */
final class SupplierDocumentIdentity
{
    public static function rules(string $prefix='company_identity'): array
    {
        return [$prefix=>'sometimes|array:vat_number,tax_code',
            $prefix.'.vat_number'=>'nullable|string|max:32',
            $prefix.'.tax_code'=>'nullable|string|max:32'];
    }
    public static function company(Shop $shop):array
    {
        return $shop->only(['name','address_line1','address_line2','city','postal_code','country','phone']);
    }
    public static function supplier(Supplier $supplier):array
    {
        return $supplier->only(['id','name','code','address','vat_number','tax_code']);
    }
    public static function capture(Shop $shop,Supplier $supplier,?array $identity,?array $existing=null):array
    {
        $company=$existing['company']??self::company($shop);
        $counterparty=(isset($existing['supplier']['id']) && (int)$existing['supplier']['id']===$supplier->id)
            ?$existing['supplier']:self::supplier($supplier);
        if($identity!==null){
            foreach(['vat_number','tax_code'] as $field) if(array_key_exists($field,$identity)){
                $value=trim((string)$identity[$field]);
                $company[$field]=$value!==''?$value:null;
            }
        }
        return ['company'=>$company,'supplier'=>$counterparty];
    }
}
