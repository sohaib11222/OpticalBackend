<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BusinessDocumentType;
use App\Services\Operations\BusinessDocumentRegister as Register;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessDocumentController extends Controller
{
    public function index(Request $request, Register $register)
    {
        $data=$request->validate([
            'type'=>['nullable',Rule::in(Register::TYPES)],'q'=>'nullable|string|max:200','search'=>'nullable|string|max:200',
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from',
            'template_id'=>'nullable|integer|min:1','page'=>'nullable|integer|min:1',
        ]);
        Register::requireAccess(false,$data['type']??null);
        $query=$register->visibleQuery()->when($data['type']??null,fn($q,$v)=>$q->where('type',$v))
            ->when($data['from']??null,fn($q,$v)=>$q->whereDate('document_on','>=',$v))
            ->when($data['to']??null,fn($q,$v)=>$q->whereDate('document_on','<=',$v))
            ->when($data['template_id']??null,fn($q,$v)=>$q->where('template_id',$v));
        if ($term=$data['q']??$data['search']??null) {
            $like='%'.str_replace(['!','%','_'],['!!','!%', '!_'],$term).'%';
            $restricted=array_values(array_filter(['customer','supplier'],fn($type)=>!\App\Services\Operations\BusinessDocumentDetails::canParty($type)));
            $query->where(fn($q)=>$q->whereRaw("number LIKE ? ESCAPE '!'",[$like])->orWhere(function($party) use($like,$restricted) {
                $party->whereRaw("counterparty LIKE ? ESCAPE '!'",[$like]);
                if ($restricted) $party->where(fn($visible)=>$visible->whereNull('document_details->party->type')->orWhereNotIn('document_details->party->type',$restricted));
            }));
        }
        return $query->orderByDesc('document_on')->orderByDesc('id')->paginate(30)->through(fn($doc)=>$register->serialize($doc));
    }

    public function show(Register $register,int $id)
    {
        Register::requireAccess();
        $doc=$register->visibleQuery()->findOrFail($id);
        return ['data'=>$register->serialize($doc)];
    }

    public function sources(Request $request,Register $register)
    {
        $data=$request->validate([
            'type'=>['required',Rule::in(Register::TYPES)],
            'source_type'=>['nullable',Rule::in(Register::SOURCE_TYPES)],'q'=>'nullable|string|max:200','page'=>'nullable|integer|min:1',
        ]);
        Register::requireAccess(false,$data['type']);
        return $register->sourceSearch($data['type'],$data['source_type']??null,$data['q']??null);
    }

    public function save(Request $request,Register $register,?int $id=null)
    {
        $data=$request->validate([
            'type'=>['required',Rule::in(Register::TYPES)],'number'=>'required|string|max:100','document_on'=>'required|date_format:Y-m-d',
            'counterparty'=>'nullable|string|max:200','notes'=>'nullable|string|max:4000','amount'=>'nullable|string|max:24',
            'source_type'=>['nullable',Rule::in(Register::SOURCE_TYPES)],'source_id'=>'nullable|integer|min:1',
            'template_id'=>'nullable|integer|min:1','template_values'=>'nullable|array|max:40','attachment_id'=>'nullable|integer|min:1',
            'details'=>'sometimes|required|array:company,party,lines,payment',
            'details.company'=>'sometimes|required|array:name,address,vat_number,fiscal_code',
            'details.company.name'=>'sometimes|required|string|max:200','details.company.address'=>'nullable|string|max:1000',
            'details.company.vat_number'=>'nullable|string|max:40','details.company.fiscal_code'=>'nullable|string|max:40',
            'details.party'=>'sometimes|required|array:type,id,name,address,vat_number,fiscal_code',
            'details.party.type'=>'required_with:details.party|in:none,customer,supplier,external','details.party.id'=>'nullable|integer|min:1',
            'details.party.name'=>'nullable|string|max:200','details.party.address'=>'nullable|string|max:1000',
            'details.party.vat_number'=>'nullable|string|max:40','details.party.fiscal_code'=>'nullable|string|max:40',
            'details.lines'=>'sometimes|array|max:100','details.lines.*'=>'required|array:reference,description,quantity,unit_price,vat_basis_points',
            'details.lines.*.reference'=>'nullable|string|max:100','details.lines.*.description'=>'required|string|max:1000',
            'details.lines.*.quantity'=>'required|integer|min:1|max:1000000','details.lines.*.unit_price'=>'nullable|string|max:24',
            'details.lines.*.vat_basis_points'=>'nullable|integer|min:0|max:10000',
            'details.payment'=>'sometimes|required|array:method,terms,due_on',
            'details.payment.method'=>'nullable|string|max:40','details.payment.terms'=>'nullable|string|max:200',
            'details.payment.due_on'=>'nullable|date_format:Y-m-d',
                        'version'=>$id?'required|integer|min:1':'prohibited','shop_id'=>'prohibited',
        ]);
        $doc=$register->save($data,$request->user()->id,$id);
        return response()->json(['data'=>$register->serialize($doc)],$id?200:201);
    }

    public function types(Register $register)
    {
        Register::requireAccess();
        $register->initializeTemplates();
        return ['data'=>BusinessDocumentType::orderBy('id')->get()];
    }

    public function saveType(Request $request,Register $register,?int $id=null)
    {
        $data=$request->validate([
            'code'=>$id?'prohibited':['required','string','max:60','regex:/^[a-z][a-z0-9_]*$/D'],
            'label'=>'required|string|max:120','label_it'=>'required|string|max:120','active'=>'required|boolean',
            'fields'=>'present|array|max:40','fields.*'=>'required|array:key,label,label_it,type,required',
            'fields.*.key'=>['required','string','max:60','regex:/^[a-z][a-z0-9_]*$/D','distinct:strict'],
            'fields.*.label'=>'required|string|max:120','fields.*.label_it'=>'required|string|max:120',
            'fields.*.type'=>['required',Rule::in(['text','long_text','number','date','boolean'])],
            'fields.*.required'=>'required|boolean','version'=>$id?'required|integer|min:1':'prohibited','shop_id'=>'prohibited',
        ]);
        $template=$register->saveTemplate($data,$request->user()->id,$id);
        return response()->json(['data'=>$template],$id?200:201);
    }
}
