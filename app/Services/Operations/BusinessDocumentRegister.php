<?php

namespace App\Services\Operations;

use App\Models\BusinessDocument;
use App\Models\BusinessDocumentType;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\PaymentEntry;
use App\Models\PrivateFile;
use App\Models\PurchaseOrder;
use App\Models\Receivable;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Services\Commerce\Money;
use App\Services\Commerce\ShopLock;
use App\Services\FinancialVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;

class BusinessDocumentRegister
{
    public const TYPES = [
        'retail_invoice','wholesale_invoice','sales_credit_note','quotation','payment_receipt','professional_receipt',
        'outgoing_ddt','wholesale_ddt','receiving_report','supplier_return','location_transfer','internal_movement','internal_document',
    ];

    public const FISCAL_TYPES = ['retail_invoice','wholesale_invoice','sales_credit_note','professional_receipt'];

    public const SOURCE_TYPES = ['fiscal_document','order','payment','stock_movement','stock_transfer','purchase_order'];

    public static function requireAccess(bool $write = false, ?string $type = null): void
    {
        FinancialVisibility::require(FinancialVisibility::ACCOUNTING);
        Access::require('accounting.read');
        if ($write) Access::require('accounting.write');
        if (in_array($type, self::FISCAL_TYPES, true)) {
            Access::require('fiscal.read');
            if ($write) Access::require('fiscal.write');
        }
    }

    public static function canSource(string $source): bool
    {
        return Access::can(match ($source) {
            'fiscal_document'=>'fiscal.read', 'order'=>'orders.read', 'payment'=>'payments.read',
            'stock_transfer','stock_movement'=>'stock.read', 'purchase_order'=>'procurement.read',
            default=>'__missing',
        });
    }

    public static function allowedSources(string $type): array
    {
        return match ($type) {
            'retail_invoice','wholesale_invoice' => ['fiscal_document','order'],
            'sales_credit_note','professional_receipt' => ['fiscal_document'],
            'quotation' => ['order'],
            'payment_receipt' => ['payment'],
            'outgoing_ddt','wholesale_ddt' => ['stock_transfer','stock_movement','order'],
            'receiving_report' => ['stock_movement','purchase_order','stock_transfer'],
            'supplier_return','internal_movement' => ['stock_movement'],
            'location_transfer' => ['stock_transfer'],
            'internal_document' => [],
            default => [],
        };
    }

    public function sourceQuery(string $type, string $source): Builder
    {
        abort_unless(in_array($source, self::allowedSources($type), true), 422, 'Source type does not match this document.');
        abort_unless(self::canSource($source), 403, 'Source operation is not included in your permissions.');
        return match ($source) {
            'fiscal_document'=>FiscalDocument::where('document_type', match ($type) {
                'sales_credit_note'=>'credit_note','professional_receipt'=>'receipt',default=>'invoice',
            })->whereNotIn('status',['void','rejected']),
            'order'=>Order::whereIn('status', match ($type) {
                'quotation'=>['draft'], 'outgoing_ddt','wholesale_ddt'=>['fulfilled'], default=>['confirmed','fulfilled','reversed'],
            }),
            'payment'=>PaymentEntry::where('kind','payment'),
            'stock_transfer'=>StockTransfer::whereIn('status', $type === 'receiving_report' ? ['received'] : ['in_transit','received']),
            'purchase_order'=>PurchaseOrder::whereIn('status',['received','partially_received']),
            'stock_movement'=>StockMovement::whereIn('kind', match ($type) {
                'receiving_report'=>['receipt','purchase_receipt','transfer_in'],
                'supplier_return'=>['purchase_return'],
                'internal_movement'=>['adjustment','adjustment_reversal','transfer_out','transfer_in'],
                default=>['fulfilment','transfer_out','adjustment'],
            })->when(in_array($type,['outgoing_ddt','wholesale_ddt','supplier_return'],true),fn($q)=>$q->where('quantity_delta','<',0))
                ->when($type==='receiving_report',fn($q)=>$q->where('quantity_delta','>',0)),
        };
    }

    public function sourceItem(string $type, $model): array
    {
        $label = match ($type) {
            'fiscal_document'=>$model->number ?: 'Fiscal #'.$model->id,
            'order','purchase_order','stock_transfer'=>$model->number ?: '#'.$model->id,
            'payment'=>$model->reference ?: 'Payment #'.$model->id,
            'stock_movement'=>'Movement #'.$model->id.' / '.$model->kind,
        };
        $href = match ($type) {
            'fiscal_document'=>'/administration?tab=fiscal&document='.$model->id,
            'order'=>'/orders/'.$model->id,
            'payment'=>'/payments?receivable='.$model->receivable_id,
            'stock_movement'=>'/warehouse/movements?product_id='.$model->product_id.'&location_id='.$model->location_id,
            'stock_transfer'=>'/inventory/operations?section=stock&transfer='.$model->id.'#warehouse-transfers',
            'purchase_order'=>'/inventory/operations?section=orders&order='.$model->id,
        };
        $amount = match ($type) {
            'fiscal_document'=>Money::decimal($model->amount_minor,$model->price_decimals),
            'order'=>Money::decimal($model->total_minor,$model->price_decimals),
            'payment'=>($r=Receivable::find($model->receivable_id)) ? Money::decimal($model->amount_minor,$r->price_decimals) : null,
            default=>null,
        };
        $quantity = match ($type) {
            'stock_movement'=>abs($model->quantity_delta),
            'stock_transfer'=>(int)$model->items()->sum('quantity'),
            'purchase_order'=>(int)$model->items()->sum('received_quantity'),
            'order'=>(int)$model->items()->where('line_type','product')->sum('quantity'),
            default=>null,
        };
        return ['type'=>$type,'id'=>$model->id,'label'=>$label,'status'=>$model->status ?? $model->kind ?? 'posted',
            'href'=>$href,'amount'=>$amount,'quantity'=>$quantity,'currency'=>$model->currency ?? ($type==='payment' ? ($r?->currency) : null)];
    }

    public function sourceSearch(string $type, ?string $source, ?string $search)
    {
        $available = array_values(array_filter(self::allowedSources($type), self::canSource(...)));
        if ($source) {
            abort_unless(in_array($source,$available,true),403,'This source is unavailable.');
        }
        $source ??= $available[0] ?? null;
        if (!$source) {
            return new \Illuminate\Pagination\LengthAwarePaginator([],0,30,1);
        }
        $query = $this->sourceQuery($type,$source);
        if ($search !== null && $search !== '') {
            $term = '%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';
            $column = match ($source) { 'payment'=>'reference','stock_movement'=>'kind',default=>'number' };
            $query->where(function ($q) use ($term,$column,$search) {
                $q->whereRaw("$column LIKE ? ESCAPE '!'",[$term]);
                if (ctype_digit($search)) $q->orWhere('id',(int)$search);
            });
        }
        return $query->orderByDesc('id')->paginate(30)->through(fn($m)=>$this->sourceItem($source,$m));
    }

    public function visibleQuery(): Builder
    {
        $q = BusinessDocument::query();
        if (!Access::can('fiscal.read')) $q->whereNotIn('type',self::FISCAL_TYPES);
        foreach (self::SOURCE_TYPES as $source) {
            if (!self::canSource($source)) {
                $q->where(fn($q)=>$q->whereNull('source_type')->orWhere('source_type','!=',$source));
            }
        }
        return $q;
    }

    public function attachment(int $id): PrivateFile
    {
        Access::require('files.read');
        $file = PrivateFile::findOrFail($id);
        $file->requireDocumentVisibility();
        abort_unless($file->category==='document' && !$file->customer_id && !$file->optical_record_id
            && $file->scan_status==='clean' && !$file->archived_at,422,'Choose a clean, unarchived business document attachment.');
        return $file;
    }

    public function serialize(BusinessDocument $doc): array
    {
        $source = null;
        if ($doc->source_type && self::canSource($doc->source_type)) {
            // A legitimately linked source can later transition to another status.
            // Keep the historical document, expose only the authorized source projection.
            $class = match ($doc->source_type) {
                'fiscal_document'=>FiscalDocument::class,'order'=>Order::class,'payment'=>PaymentEntry::class,
                'stock_movement'=>StockMovement::class,'stock_transfer'=>StockTransfer::class,'purchase_order'=>PurchaseOrder::class,
            };
            if ($model=$class::find($doc->source_id)) {
                $source=$this->sourceItem($doc->source_type,$model);
                // Preserve the amount and quantity at registration, even if a draft or
                // partially received source is subsequently edited.
                if ($doc->source_snapshot) {
                    $source['amount']=$doc->source_snapshot['amount'];
                    $source['quantity']=$doc->source_snapshot['quantity'];
                    $source['currency']=$doc->source_snapshot['currency'];
                }
            }
        }
        $attachment=null;
        if ($doc->attachment_id && Access::can('files.read')) {
            $f = PrivateFile::visibleDocumentMetadata()->where('category','document')->where('scan_status','clean')->whereNull('archived_at')->whereNull('customer_id')->whereNull('optical_record_id')->find($doc->attachment_id);
            if ($f) $attachment=['id'=>$f->id,'original_name'=>$f->filename];
        }
        if ($source && !BusinessDocumentDetails::canPrice($doc->type)) $source['amount']=null;
        return [
            'id'=>$doc->id,'type'=>$doc->type,'number'=>$doc->number,'document_on'=>$doc->document_on->toDateString(),
            'counterparty'=>BusinessDocumentDetails::canParty($doc->document_details['party']['type']??null)?$doc->counterparty:null,'notes'=>$doc->notes,'status'=>'registered',
            'amount'=>$doc->amount_minor===null || !BusinessDocumentDetails::canPrice($doc->type) ? null : Money::decimal($doc->amount_minor,$doc->price_decimals),
            'details'=>BusinessDocumentDetails::visible($doc->document_details,$doc->type),'price_decimals'=>$doc->price_decimals,
            'currency'=>$doc->currency,'version'=>$doc->version,'source_type'=>$source ? $doc->source_type : null,
            'source_id'=>$source ? $doc->source_id : null,'source'=>$source,'template_id'=>$doc->template_id,
            'template'=>$doc->template_snapshot,'template_values'=>$doc->template_values,
            'attachment_id'=>$attachment ? $doc->attachment_id : null,'attachment'=>$attachment,
        ];
    }

    public function save(array $data, int $actor, ?int $id): BusinessDocument
    {
        self::requireAccess(true,$data['type']);
        return DB::transaction(function () use($data,$actor,$id) {
            $shop=ShopLock::acquire();
            $doc=$id ? $this->visibleQuery()->lockForUpdate()->findOrFail($id) : new BusinessDocument;
            if ($id) {
                abort_unless($doc->version===(int)$data['version'],409,'Document changed. Refresh before updating.');
                abort_unless($doc->type===$data['type'],422,'Registered document type cannot change.');
                self::requireAccess(true,$doc->type);
            }
            $sourceType=$data['source_type'] ?? null; $sourceId=$data['source_id'] ?? null;
            abort_unless((bool)$sourceType===(bool)$sourceId,422,'Choose both the source type and record.');
            if ($id && ($doc->source_type!==$sourceType || (int)$doc->source_id!==(int)$sourceId)) {
                abort_if($doc->source_id,422,'A registered source cannot be replaced or detached.');
            }
            if ($data['type']==='receiving_report') abort_unless($sourceType,422,'A receiving report must reference a posted stock receipt.');
            $source=null;
            if ($sourceType) {
                if (!$id || !$doc->source_id) {
                    $source=$this->sourceQuery($data['type'],$sourceType)->findOrFail($sourceId);
                } else {
                    $source=match($sourceType) {
                        'fiscal_document'=>FiscalDocument::findOrFail($sourceId),'order'=>Order::findOrFail($sourceId),
                        'payment'=>PaymentEntry::findOrFail($sourceId),'stock_movement'=>StockMovement::findOrFail($sourceId),
                        'stock_transfer'=>StockTransfer::findOrFail($sourceId),'purchase_order'=>PurchaseOrder::findOrFail($sourceId),
                    };
                }
            }
            $attachmentId=$data['attachment_id'] ?? null;
            if ($id && $doc->attachment_id && (!$attachmentId || !Access::can('files.read'))) {
                // Do not accidentally unlink files hidden from the editor.
                $attachmentId=$doc->attachment_id;
            } elseif ($attachmentId && (!$id || (int)$attachmentId!==(int)$doc->attachment_id)) {
                $this->attachment((int)$attachmentId);
            }
            $templateId=$data['template_id'] ?? null;
            if ($templateId) abort_unless($data['type']==='internal_document',422,'Templates are for internal documents only.');
            if ($id) abort_unless((int)$doc->template_id===(int)$templateId,422,'A registered template cannot change.');
            $snapshot=$doc->template_snapshot;
            if ($templateId && !$snapshot) {
                $template=BusinessDocumentType::lockForUpdate()->findOrFail($templateId);
                abort_unless($template->active,422,'This template is inactive.');
                $snapshot=$template->only(['id','code','label','label_it','fields','version']);
            }
            $values=$this->validateValues($snapshot['fields']??[],$data['template_values']??[]);
            $number=trim($data['number']);
            $normalized=mb_strtolower(preg_replace('/\s+/u','',$number));
            abort_if($normalized==='',422,'Enter a document number.');
            $key=hash('sha256',($templateId ?: '').':'.$normalized);
            $year=(int)substr($data['document_on'],0,4);
            abort_if(BusinessDocument::where('type',$data['type'])->where('document_year',$year)->where('number_key',$key)
                ->when($id,fn($q)=>$q->whereKeyNot($id))->exists(),422,'This document number already exists for this type and year.');
            $amount=$data['amount']??null;
            $currency=$id ? $doc->currency : $shop->currency;
            $digits=Money::precision($currency);
            if ($id && $doc->source_id && $doc->source_snapshot && $doc->source_snapshot['amount']!==null) {
                $minor=$doc->amount_minor; $currency=$doc->currency; $digits=$doc->price_decimals;
                if ($amount!==null) abort_unless(Money::parse($amount,$currency,'amount')===$minor,422,'The registered source amount is historical and cannot be changed.');
            } elseif ($source && in_array($sourceType,['fiscal_document','order','payment'],true)) {
                if ($sourceType==='payment') {
                    $receivable=Receivable::findOrFail($source->receivable_id);
                    $minor=$source->amount_minor; $currency=$receivable->currency; $digits=$receivable->price_decimals;
                } else {
                    $minor=$sourceType==='order' ? $source->total_minor : $source->amount_minor;
                    $currency=$source->currency; $digits=$source->price_decimals;
                }
                // Source is authoritative for the financial amount; manual metadata may not override it.
                if ($amount!==null) abort_unless(Money::parse($amount,$currency,'amount')===$minor,422,'Amount must match the source record.');
            } else {
                $minor=$amount===null ? null : Money::parse($amount,$currency,'amount');
            }
            [$details,$structuredGross]=BusinessDocumentDetails::build($shop,$doc,$data,$source,$currency,$digits);
            if ($structuredGross!==null) {
                if ($amount!==null) abort_unless(Money::parse($amount,$currency,'amount')===$structuredGross,422,'Document amount must match the structured line total.');
                $minor=$structuredGross;
            }
            if (!$source && !BusinessDocumentDetails::canPrice($data['type'])) {
                // Restricted operators may maintain document metadata without
                // overwriting hidden prices. Existing unchanged legacy amounts
                // are accepted, but never disclosed.
                if ($amount!==null) abort_unless($id && $minor===$doc->amount_minor,403,'Document prices are not included in your permissions.');
                $minor=$doc->amount_minor;
            }
            if ($source && $details && !in_array($sourceType,['fiscal_document','order','payment'],true)) {
                if ($amount!==null) abort_unless($id && $minor===$doc->amount_minor,422,'Linked stock documents do not create financial amounts.');
                $minor=$id ? $doc->amount_minor : null;
            }
            $counterparty=$details['party']['name']??$data['counterparty']??null;
            if ($id && !BusinessDocumentDetails::canParty($doc->document_details['party']['type']??null)) $counterparty=$doc->counterparty;
            $doc->fill([
                'type'=>$data['type'],'number'=>$number,'number_key'=>$key,'document_year'=>$year,'document_on'=>$data['document_on'],
                'counterparty'=>$counterparty,'document_details'=>$details,'notes'=>$data['notes']??null,'amount_minor'=>$minor,'currency'=>$currency,'price_decimals'=>$digits,
                'source_type'=>$sourceType,'source_id'=>$sourceId,'source_snapshot'=>$doc->source_snapshot ?? ($source ? $this->sourceItem($sourceType,$source) : null),'attachment_id'=>$attachmentId,'template_id'=>$templateId,
                'template_snapshot'=>$snapshot,'template_values'=>$values,'version'=>$id ? $doc->version+1 : 1,'created_by'=>$doc->created_by??$actor,
            ])->save();
            \App\Services\Audit::record($id?'business_document.updated':'business_document.registered',$shop->id,$actor,'business_document',$doc->id);
            return $doc;
        },3);
    }

    private function validateValues(array $fields,array $values): array
    {
        $rules=[];
        foreach($fields as $field) {
            $rules[$field['key']]=[($field['required']??false)?'required':'nullable',match($field['type']){
                'number'=>'numeric','date'=>'date_format:Y-m-d','boolean'=>'boolean',default=>'string',
            }];
            if (in_array($field['type'],['text','long_text'],true)) $rules[$field['key']][]='max:'.($field['type']==='long_text'?4000:200);
        }
        if (array_diff_key($values,$rules)) throw ValidationException::withMessages(['template_values'=>'Some values do not belong to this template version.']);
        return Validator::make($values,$rules)->validate();
    }

    public function defaults(): array
    {
        $field=fn($key,$label,$italian,$type='text',$required=false)=>['key'=>$key,'label'=>$label,'label_it'=>$italian,'type'=>$type,'required'=>$required];
        $reference=$field('reference','Reference','Riferimento','text',true);
        $date=$field('record_date','Record date','Data registrazione','date',true);
        $description=$field('description','Description','Descrizione','long_text');
        return [
            ['code'=>'documento_1','label'=>'Internal document 1','label_it'=>'Documento 1','active'=>true,'fields'=>[$reference,$date,$description]],
            ['code'=>'documento_2','label'=>'Internal document 2','label_it'=>'Documento 2','active'=>true,'fields'=>[$reference,$date,$description,$field('recipient','Recipient','Destinatario')]],
            ['code'=>'cassa_malati','label'=>'Health insurance document','label_it'=>'Cassa Malati','active'=>false,'fields'=>[$reference,$date,$description,$field('insurer','Insurer','Cassa malati'),$field('policy_reference','Policy reference','Riferimento polizza')]],
        ];
    }

    public function initializeTemplates(): void
    {
        if (BusinessDocumentType::whereIn('code',array_column($this->defaults(),'code'))->count()===3) return;
        DB::transaction(function() {
            ShopLock::acquire();
            foreach($this->defaults() as $data) BusinessDocumentType::firstOrCreate(['code'=>$data['code']], $data);
        },3);
    }

    public function saveTemplate(array $data,int $actor,?int $id): BusinessDocumentType
    {
        self::requireAccess(true);
        Access::require('shop.update');
        $this->initializeTemplates();
        return DB::transaction(function () use($data,$actor,$id) {
            $shop=ShopLock::acquire();
            $template=$id ? BusinessDocumentType::lockForUpdate()->findOrFail($id) : new BusinessDocumentType;
            if ($id) abort_unless($template->version===(int)$data['version'],409,'Template changed. Refresh before saving.');
            $code=$id?$template->code:$data['code'];
            abort_if(BusinessDocumentType::where('code',$code)->when($id,fn($q)=>$q->whereKeyNot($id))->exists(),422,'Template code already exists.');
            $template->fill(['code'=>$code,'label'=>$data['label'],'label_it'=>$data['label_it'],'active'=>$data['active'],
                'fields'=>$data['fields'],'version'=>$id?$template->version+1:1])->save();
            \App\Services\Audit::record($id?'business_document_template.updated':'business_document_template.created',$shop->id,$actor,'business_document_type',$template->id);
            return $template;
        },3);
    }
}


