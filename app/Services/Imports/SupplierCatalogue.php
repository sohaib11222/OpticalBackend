<?php

namespace App\Services\Imports;

use App\Models\{Product, ProductCategory, Supplier, SupplierCatalogueImport, SupplierCatalogueItem, SupplierCatalogueProfile};
use App\Services\{Audit, FinancialVisibility};
use App\Services\Commerce\{Money, ShopLock, WarehouseProduct};
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SupplierCatalogue {
    public const GROUPS=['OPTICAL'=>'optical_frames','SUN'=>'sunglasses','CLIP-ON'=>'accessories_spare_parts','EYE ACC'=>'accessories_spare_parts',
        'AUD ACC'=>'accessories_spare_parts','ELE ACC'=>'accessories_spare_parts','ELECTRO'=>'other_products','AUDIO'=>'other_products','SNOW GO'=>'other_products','MX GOGG'=>'other_products'];

    public function profile(int $supplier): array {
        $p=SupplierCatalogueProfile::where('supplier_id',$supplier)->first();
        return ['version'=>$p?->version??0,'groups'=>(object)($p?->groups??[]),'brands'=>(object)($p?->brands??[]),'prices'=>$p?->prices];
    }
    public function saveProfile(int $supplier,array $data,int $actor): array {
        return DB::transaction(function() use($supplier,$data,$actor){
            $shop=ShopLock::acquire();
            Supplier::where('kind','supplier')->where('active',true)->findOrFail($supplier);
            $p=SupplierCatalogueProfile::where('supplier_id',$supplier)->lockForUpdate()->first()??new SupplierCatalogueProfile;
            abort_unless(($p->version??0)===(int)$data['version'],409,'The import profile changed. Reload before saving.');
            foreach($data['groups']??[] as $group=>$mapping) {
                abort_unless(is_string($group)&&preg_match('/^[A-Z0-9 .\/-]{1,16}$/D',$group),422,'Invalid source group.');
                if (isset($mapping['category_id'])) {
                    abort_unless(!empty($mapping['warehouse_category']),422,'Confirm the warehouse category alongside the local category.');
                    ProductCategory::where('status','active')->findOrFail($mapping['category_id']);
                }
            }
            foreach($data['brands']??[] as $code=>$name) {
                abort_unless(preg_match('/^[A-Z0-9 .\/-]{1,16}$/D',(string)$code),422,'Invalid supplier brand code.');
                abort_unless(trim($name)!=='',422,'A verified brand name must not be empty.');
            }
            $prices=$data['prices']??null;
            if ($prices && (!empty($prices['cost_field'])||!empty($prices['retail_field']))) {
                abort_unless(($prices['currency']??null)===$shop->currency,422,'Verified price currency must match the shop currency.');
                abort_unless(isset($prices['scale'],$prices['vat_basis_points']) && !empty(trim($prices['evidence']??''))
                    && (empty($prices['cost_field'])||!empty($prices['cost_vat_basis']))
                    && (empty($prices['retail_field'])||!empty($prices['retail_vat_basis'])),422,'Confirm the price meaning, VAT rate and basis, currency, decimal scale, and evidence.');
                abort_if(($prices['cost_field']??null)!==null && ($prices['cost_field']??null)===($prices['retail_field']??null),422,'A single field cannot represent both cost and retail price.');
                Money::precision($shop->currency);
            } else $prices=null;
            $groups=$data['groups']??[]; $brands=$data['brands']??[]; ksort($groups); ksort($brands);
            $p->fill(['supplier_id'=>$supplier,'version'=>($p->version??0)+1,'groups'=>$groups,'brands'=>$brands,'prices'=>$prices])->save();
            $this->discardStalePreviews($supplier,$shop->id,null,'Import profile changed. Upload and preview the catalogue again.');
            Audit::record('supplier_catalogue.profile_saved',$shop->id,$actor,'supplier',$supplier);
            return $this->profile($supplier);
        },3);
    }
    private function mapped(array $raw,array $profile): array {
        $map=((array)$profile['groups'])[$raw['source_group']]??[];
        $attrs=[]; $warehouse=$map['warehouse_category']??null;
        if (in_array($warehouse,['optical_frames','sunglasses'],true)) {
            $attrs=WarehouseProduct::attributes($warehouse,array_filter(['colour_code'=>$raw['color'],'frame_size'=>$raw['frame_size'],
                'bridge_size'=>$raw['bridge_size'],'temple_length'=>$raw['temple_length']],fn($v)=>$v!==null&&$v!==''));
        }
        $price=$profile['prices'];
        $cost=$retail=null; $vat=$currency=$precision=null;
        if ($price) {
            $currency=$price['currency']; $precision=Money::precision($currency); $vat=(int)$price['vat_basis_points'];
            $cost=$this->amount($price,$raw,'cost',$precision,$vat,'net');
            $retail=$this->amount($price,$raw,'retail',$precision,$vat,'gross');
        }
        $fields=array_intersect_key($raw,array_flip(['source_key','barcode','model','color','source_group','brand_code','size_code','colour_description','frame_size','bridge_size','temple_length','price_a_raw','price_b_raw']));
        $fields+=['name'=>$raw['model_description']?:$raw['model'],'brand'=>((array)$profile['brands'])[$raw['brand_code']]??null,
            'category_id'=>$map['category_id']??null,'warehouse_category'=>$warehouse,'warehouse_attributes'=>$attrs?:null,'raw_fields'=>$raw,
            'cost_minor'=>$cost,'retail_price_minor'=>$retail,'vat_basis_points'=>$vat,'currency'=>$currency,'price_decimals'=>$precision,'active'=>true];
        $fields['content_hash']=hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $fields;
    }
    private function amount(array $price,array $raw,string $kind,int $precision,int $vat,string $desiredBasis): ?int {
        $field=$price[$kind.'_field']??null;
        if (!$field) return null;
        $number=(int)$raw['price_'.strtolower($field).'_raw'];
        if ($number===0) return null; // source zero is an exception, not an approved free sale/cost
        $scale=10**(int)$price['scale'];
        $minor=intdiv($number*(10**$precision)+intdiv($scale,2),$scale);
        $basis=$price[$kind.'_vat_basis'];
        if ($basis!==$desiredBasis) {
            $minor=$basis==='net'?intdiv($minor*(10000+$vat)+5000,10000):intdiv($minor*10000+intdiv(10000+$vat,2),10000+$vat);
        }
        return $minor>0?$minor:null;
    }
    private function lastImport(int $supplier): ?SupplierCatalogueImport {
        return SupplierCatalogueImport::where('supplier_id',$supplier)->where('status','committed')->orderByDesc('id')->first();
    }
    private function issue(array &$issues,int $row,array $fields,string $message): void {
        if (count($issues)<200) $issues[]=['row'=>$row,'source_key'=>$fields['source_key']??null,'barcode'=>$fields['barcode']??null,'message'=>$message];
    }

    /** Durable staging, in batches: catalogue commit or replay never changes stock, prices on local products, or historic documents. */
    public function preview(int $supplier,string $path,string $filename,int $actor,ArticoliReader $reader,bool $skipPurchase=false,bool $skipRetail=false): SupplierCatalogueImport {
        $hash=hash_file('sha256',$path);
        return DB::transaction(function() use($supplier,$path,$filename,$actor,$reader,$hash,$skipPurchase,$skipRetail){
            $shop=ShopLock::acquire();
            Supplier::where('kind','supplier')->where('active',true)->findOrFail($supplier);
            $profile=$this->profile($supplier);
            abort_if($profile['prices'] && $profile['prices']['currency']!==$shop->currency,409,'Shop currency changed. Verify the supplier import profile again.');
            $latest=$this->lastImport($supplier);
            $previous=SupplierCatalogueImport::where('supplier_id',$supplier)->where('hash',$hash)->where('profile_version',$profile['version'])->where('skip_purchase_prices',$skipPurchase)->where('skip_retail_prices',$skipRetail)
                ->where(fn($q)=>$q->where('status','committed')->orWhere(fn($q)=>$q->where('status','preview')->where('base_import_id',$latest?->id)))->orderByDesc('id')->first();
            if ($previous) return $previous;
            $counts=['total'=>0,'valid_ean'=>0,'created'=>0,'updated'=>0,'unchanged'=>0,'conflicts'=>0,'price_exceptions'=>0];
            $issues=$sample=$groups=$brands=$seenKeys=$seenBarcodes=$batch=[];
            $job=SupplierCatalogueImport::create(['supplier_id'=>$supplier,'filename'=>$filename,'hash'=>$hash,'profile_version'=>$profile['version'],'base_import_id'=>$latest?->id,
                'status'=>'preview','skip_purchase_prices'=>$skipPurchase,'skip_retail_prices'=>$skipRetail,'counts'=>$counts,'groups'=>[],'brands'=>[],'issues'=>[],'sample'=>[],'created_by'=>$actor]);
            $records=$reader->read($path); $date=null;
            foreach($records as $row=>$raw) {
                if ($row===1) { $date=$raw['source_date']; continue; }
                $counts['total']++; $counts['valid_ean']++; $groups[$raw['source_group']]=($groups[$raw['source_group']]??0)+1;
                if ($raw['brand_code']!=='') $brands[$raw['brand_code']]=($brands[$raw['brand_code']]??0)+1;
                $zero=(int)$raw['price_a_raw']===0 || (int)$raw['price_b_raw']===0;
                if($zero) $counts['price_exceptions']++;
                $fields=$this->mapped($raw,$profile); $fields['source_date']=$date;
                $normalizedKey=strtoupper(rtrim($raw['source_key']));
                $duplicate=isset($seenKeys[$normalizedKey])||isset($seenBarcodes[$raw['barcode']]);
                $seenKeys[$normalizedKey]=true; $seenBarcodes[$raw['barcode']]=true;
                $batch[$row]=['fields'=>$fields,'duplicate'=>$duplicate,'zero'=>$zero];
                if (count($batch)>=200) { $this->stage($job,$batch,$counts,$issues,$sample); $batch=[]; }
            }
            if ($batch) $this->stage($job,$batch,$counts,$issues,$sample);
            $sourceHash=$records->getReturn();
            if ($latest && $date<$latest->source_date->format('Y-m-d')) {
                $counts['conflicts']++; $this->issue($issues,1,[],'Older catalogue date cannot replace the current revision.');
            }
            // Repacked but identical DAT is the same revision. Remapping a verified profile is explicit.
            $equivalent=SupplierCatalogueImport::where('supplier_id',$supplier)->where('source_hash',$sourceHash)->where('profile_version',$profile['version'])->where('skip_purchase_prices',$skipPurchase)->where('skip_retail_prices',$skipRetail)
                ->where('status','committed')->first();
            if ($equivalent) {
                DB::table('supplier_catalogue_import_rows')->where('shop_id',$shop->id)->where('import_id',$job->id)->delete();
                $job->delete();
                return $equivalent;
            }
            ksort($groups); ksort($brands);
            $job->fill(['source_date'=>$date,'source_hash'=>$sourceHash,'counts'=>$counts,'groups'=>$groups,'brands'=>$brands,'issues'=>$issues,'sample'=>$sample])->save();
            if($counts['conflicts']>0) DB::table('supplier_catalogue_import_rows')->where('shop_id',$shop->id)->where('import_id',$job->id)->delete();
            Audit::record('supplier_catalogue.previewed',$shop->id,$actor,'supplier_catalogue_import',$job->id);
            return $job;
        },3);
    }
    private function stage(SupplierCatalogueImport $job,array $batch,array &$counts,array &$issues,array &$sample): void {
        $data=array_column($batch,'fields'); $keys=array_column($data,'source_key'); $codes=array_column($data,'barcode');
        $normalizedKeys=array_map(fn($key)=>strtoupper(rtrim($key)),$keys);
        $existing=SupplierCatalogueItem::where('supplier_id',$job->supplier_id)->where(fn($q)=>$q->whereIn(DB::raw('UPPER(RTRIM(source_key))'),$normalizedKeys)->orWhereIn('barcode',$codes))->get();
        $byKey=$existing->keyBy(fn($item)=>strtoupper(rtrim($item->source_key))); $byCode=$existing->keyBy('barcode');
        $local=$this->localMatches($codes); $staged=[];
        foreach($batch as $row=>$entry) {
            $fields=$entry['fields']; $a=$byKey->get(strtoupper(rtrim($fields['source_key']))); $b=$byCode->get($fields['barcode']); $target=$a??$b;
            $matches=$local[ltrim($fields['barcode'],'0')]??[];
            $conflict=$entry['duplicate']?'Duplicate source key or EAN in this file.':null;
            if (($a && ($a->barcode!==$fields['barcode']||$a->source_key!==$fields['source_key'])) || ($b && $b->source_key!==$fields['source_key']) || ($a && $b && $a->id!==$b->id)) $conflict='Source key and EAN identity conflict with an existing catalogue item.';
            if (count($matches)>1 || ($target?->product_id && $matches!==[$target->product_id])) $conflict='Catalogue EAN conflicts with an existing local product identity.';
            // Skipping a price retains the previously verified amount, not the new raw figure.
            // Shared currency/decimal/VAT metadata must match to prevent reinterpretation.
            foreach (['cost_minor'=>$job->skip_purchase_prices,'retail_price_minor'=>$job->skip_retail_prices] as $column=>$skip) {
                if (!$skip) continue;
                $previous=$target?->{$column};
                if ($previous!==null && ($target->currency!==$fields['currency'] || $target->price_decimals!==$fields['price_decimals'] || $target->vat_basis_points!==$fields['vat_basis_points'])) {
                    $conflict='Skipped verified price has different currency, precision or VAT metadata. Review the supplier profile before importing.';
                }
                $fields[$column]=$previous;
            }
            if ($job->skip_purchase_prices || $job->skip_retail_prices) {
                $hashFields=array_diff_key($fields,['content_hash'=>true,'source_date'=>true]);
                $fields['content_hash']=hash('sha256',json_encode($hashFields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            }
            if ($conflict) { $action='conflict'; $counts['conflicts']++; $this->issue($issues,$row,$fields,$conflict); }
            else {
                $action=!$target?'create':($target->content_hash===$fields['content_hash']?'unchanged':'update');
                $counts[match($action){'create'=>'created','update'=>'updated',default=>'unchanged'}]++;
                $fields['product_id']=$target?->product_id??($matches[0]??null);
            }
            $staged[]=['shop_id'=>$job->shop_id,'import_id'=>$job->id,'row_number'=>$row,'action'=>$action,'target_id'=>$target?->id,'target_version'=>$target?->version,
                'payload'=>json_encode($fields,JSON_THROW_ON_ERROR)];
            if (count($sample)<20 || (($entry['zero']||$conflict) && count($sample)<60)) {
                $sample[]=array_diff_key($fields,['raw_fields'=>true,'content_hash'=>true])+['row'=>$row,'action'=>$action,'price_exception'=>$entry['zero']];
            }
        }
        foreach (array_chunk($staged,50) as $chunk) DB::table('supplier_catalogue_import_rows')->insert($chunk);
    }
    /** Matches manufacturer GTINs, never SKU/display labels or guessed model names. */
    private function localMatches(array $codes): array {
        $variants=array_values(array_unique(array_merge(...array_map(fn($v)=>WarehouseProduct::equivalentGtins($v),$codes))));
        $result=[];
        foreach(array_chunk($variants,400) as $chunk) {
            foreach(Product::whereIn('barcode',$chunk)->get(['id','barcode']) as $p) {
                if (WarehouseProduct::validGtin($p->barcode)) $result[ltrim($p->barcode,'0')][]=$p->id;
            }
        }
        foreach($result as &$ids) $ids=array_values(array_unique($ids));
        return $result;
    }
    public function commit(int $supplier,int $id,int $actor): SupplierCatalogueImport {
        return DB::transaction(function() use($supplier,$id,$actor){
            $shop=ShopLock::acquire();
            Supplier::where('kind','supplier')->where('active',true)->findOrFail($supplier);
            $job=SupplierCatalogueImport::where('supplier_id',$supplier)->lockForUpdate()->findOrFail($id);
            if($job->status==='committed') return $job;
            abort_unless($job->status==='preview' && $job->counts['conflicts']===0,409,'Resolve catalogue identity conflicts before importing.');
            $profile=$this->profile($supplier); $latest=$this->lastImport($supplier);
            abort_if($profile['prices'] && $profile['prices']['currency']!==$shop->currency,409,'Shop currency changed. Verify the supplier import profile again.');
            abort_unless($profile['version']===$job->profile_version && $latest?->id===$job->base_import_id,409,'Catalogue or profile changed after preview; upload and review it again.');
            abort_unless(!$latest || $job->source_date->gte($latest->source_date),409,'Older catalogue cannot replace current revision.');
            // Confirm all mapped local categories are still active.
            foreach ((array)$profile['groups'] as $map) if(isset($map['category_id'])) ProductCategory::where('status','active')->findOrFail($map['category_id']);
            $rows=DB::table('supplier_catalogue_import_rows')->where('shop_id',$shop->id)->where('import_id',$id);
            abort_unless((clone $rows)->count()===$job->counts['total'],409,'Preview is incomplete; upload the original file again.');
            (clone $rows)->chunkById(100,function($chunk)use($job,$shop){
                $payloads=$chunk->map(fn($r)=>json_decode($r->payload,true,512,JSON_THROW_ON_ERROR));
                $matches=$this->localMatches($payloads->pluck('barcode')->all());
                $targets=SupplierCatalogueItem::whereIn('id',$chunk->pluck('target_id')->filter()->all())->get()->keyBy('id');
                $dbRows=[];
                foreach($chunk as $i=>$row) {
                    $data=$payloads[$i]; $old=$targets->get($row->target_id);
                    if ($row->target_id) abort_unless($old && $old->version===$row->target_version && $old->supplier_id===$job->supplier_id,409,'A catalogue item changed after preview.');
                    $ids=$matches[ltrim($data['barcode'],'0')]??[];
                    abort_if(count($ids)>1||($old?->product_id && $ids!==[$old->product_id]),409,'A local product identity changed after preview.');
                    $linked=$old?->product_id??($ids[0]??null);
                    // The product may have been received while the preview was open; keep the authoritative current link.
                    if ($data['product_id'] && $linked!==$data['product_id']) abort(409,'A product barcode changed after preview; review it again.');
                    $data['product_id']=$linked;
                    $data['version']=$old?($old->version+($row->action==='update'?1:0)):1;
                    $data['warehouse_attributes']=$data['warehouse_attributes']===null?null:json_encode($data['warehouse_attributes'],JSON_THROW_ON_ERROR);
                    $data['raw_fields']=json_encode($data['raw_fields'],JSON_THROW_ON_ERROR);
                    $dbRows[]=$data+['shop_id'=>$shop->id,'supplier_id'=>$job->supplier_id,'last_import_id'=>$job->id,'created_at'=>now(),'updated_at'=>now()];
                }
                foreach(array_chunk($dbRows,30) as $batch){
                    // MySQL's upsert checks every unique index; source-key/GTIN collisions are verified at preview and commit under the shop lock.
                    $update=array_diff(array_keys($batch[0]),['shop_id','supplier_id','source_key','barcode','created_at']);
                    DB::table('supplier_catalogue_items')->upsert($batch,['shop_id','supplier_id','source_key'],$update);
                }
                // Only previously-import-owned legacy cost records are refreshed. Manual records are untouched.
                $linkedOffers=SupplierCatalogueItem::where('supplier_id',$job->supplier_id)->whereIn('source_key',array_column($dbRows,'source_key'))->whereNotNull('product_id')->get();
                if (!$job->skip_purchase_prices) $this->refreshOwnedPrices($linkedOffers,$shop->id);
            });
            $job->fill(['status'=>'committed','committed_at'=>now(),'committed_by'=>$actor])->save();
            $rows->delete();
            $this->discardStalePreviews($supplier,$shop->id,$job->id,'A newer catalogue revision was committed. Upload and preview your file again.');
            Audit::record('supplier_catalogue.committed',$shop->id,$actor,'supplier_catalogue_import',$job->id);
            return $job;
        },3);
    }

    private function discardStalePreviews(int $supplier,int $shopId,?int $except,string $message): void {
        $previews=SupplierCatalogueImport::where('supplier_id',$supplier)->where('status','preview')->when($except,fn($q,$id)=>$q->whereKeyNot($id))->get();
        foreach($previews as $preview) {
            DB::table('supplier_catalogue_import_rows')->where('shop_id',$shopId)->where('import_id',$preview->id)->delete();
            $issues=$preview->issues; $this->issue($issues,1,[],$message);
            $preview->fill(['status'=>'failed','issues'=>$issues])->save();
        }
    }
    private function refreshOwnedPrices($offers,int $shopId): void {
        $ids=$offers->pluck('id')->all();
        if (!$ids) return;
        $owned=DB::table('supplier_price_list_items')->where('shop_id',$shopId)->whereIn('supplier_catalogue_item_id',$ids)->get()->keyBy('supplier_catalogue_item_id');
        foreach($offers as $offer) {
            $row=$owned->get($offer->id);
            if (!$row) continue;
            abort_unless($row->supplier_id===$offer->supplier_id && $row->product_id===$offer->product_id,409,'Imported price ownership conflict.');
            $updates=['active'=>$offer->active&&$offer->cost_minor!==null,'updated_at'=>now()];
            if($offer->cost_minor!==null) $updates+=['cost_minor'=>$offer->cost_minor,'currency'=>$offer->currency,'price_decimals'=>$offer->price_decimals];
            DB::table('supplier_price_list_items')->where('shop_id',$shopId)->where('id',$row->id)->update($updates);
        }
    }
}
